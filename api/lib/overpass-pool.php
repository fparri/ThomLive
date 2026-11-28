<?php
declare(strict_types=1);

/** Shared public Overpass transport, cache and circuit breaker. PHP 8.1+. */
final class ThomOverpassPool
{
    public const GLOBAL_ENDPOINTS = [
        'private-coffee' => 'https://overpass.private.coffee/api/interpreter',
        'fosssgis' => 'https://overpass-api.de/api/interpreter',
        'vk-maps' => 'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
    ];
    public const REGIONAL_ENDPOINTS = [
        'eu' => 'https://ovp.dresel.systems/api/interpreter',
        'na' => 'https://ovp.dresel.systems/api-na/interpreter',
        'ca' => 'https://ovp.dresel.systems/api-ca/interpreter',
        'sa' => 'https://ovp.dresel.systems/api-sa/interpreter',
        'as' => 'https://ovp.dresel.systems/api-as/interpreter',
        'af' => 'https://ovp.dresel.systems/api-af/interpreter',
        'oc' => 'https://ovp.dresel.systems/api-oc/interpreter',
    ];
    private const PROBE = '[out:json][timeout:4];node(1);out count;';
    private const FRESH = 30 * 86400;
    private const STALE = 180 * 86400;
    private const HEALTH_TTL = 600;
    private string $dir;
    private string $agent;
    private Closure $transport;
    private Closure $clock;

    /** $dir must be private (outside the document root). Transport/clock injection is for testing. */
    public function __construct(string $dir, string $agent, ?Closure $transport = null, ?Closure $clock = null)
    {
        if (trim($agent) === '' || preg_match('/[\r\n]/', $agent)) throw new InvalidArgumentException('Invalid User-Agent');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create private cache');
        $this->dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $this->agent = $agent;
        $this->clock = $clock ?? static fn(): int => time();
        $this->transport = $transport ?? fn(array $urls, string $query, int $timeout, bool $probe): array => $this->network($urls, $query, $timeout, $probe);
    }

    /** Exact-query cache. Region only if caller has verified ENTIRE query area is covered. */
    public function query(string $query, ?string $verifiedRegion = null): array
    {
        if ($query === '' || strlen($query) > 65536) throw new InvalidArgumentException('Invalid query');
        if ($verifiedRegion !== null && !isset(self::REGIONAL_ENDPOINTS[$verifiedRegion])) throw new InvalidArgumentException('Unknown verified region');
        $key = hash('sha256', "v1\0" . ($verifiedRegion ?? 'global') . "\0" . $query);
        $path = $this->dir . '/q-' . $key . '.json';
        return $this->locked($this->dir . '/query-' . substr($key, 0, 2) . '.lock', function () use ($query, $verifiedRegion, $path): array {
            $cached = $this->read($path);
            $now = ($this->clock)();
            $age = $now - (int)($cached['storedAt'] ?? 0);
            $usable = $age >= 0 && $age <= self::STALE && self::valid($cached['data'] ?? null);
            if ($usable && $age <= self::FRESH) { $this->cacheMetric('fresh'); return array_replace($cached, ['cache' => 'fresh']); }
            try {
                // Serialize external work across PHP workers; cache hits do not take this lock.
                $result = $this->locked($this->dir . '/network.lock', fn() => $this->fetch($query, $verifiedRegion), 3.0);
                $record = ['data' => $result['data'], 'provider' => $result['provider'], 'storedAt' => ($this->clock)()];
                $this->atomic($path, $record);
                $this->cacheMetric('live');
                return $record + ['cache' => 'live'];
            } catch (RuntimeException $e) {
                if ($usable) { $this->cacheMetric('stale'); return array_replace($cached, ['cache' => 'stale']); }
                $this->cacheMetric('error');
                throw $e;
            }
        }, 60.0);
    }

    private function fetch(string $query, ?string $region): array
    {
        $urls = self::GLOBAL_ENDPOINTS;
        if (isset(self::REGIONAL_ENDPOINTS[$region ?? ''])) {
            // Include only the regional mirror with verified full query coverage.
            $urls = ['private-coffee' => $urls['private-coffee'], 'dresel-' . $region => self::REGIONAL_ENDPOINTS[$region]] + $urls;
        }
        $deadline = microtime(true) + 55;
        $tried = [];
        while (microtime(true) < $deadline - 1) {
            $state = $this->diagnostics();
            $now = ($this->clock)();
            $eligible = array_filter($urls, static fn($url, $id) => !isset($tried[$id]) && (int)($state[$id]['blockedUntil'] ?? 0) <= $now && self::withinBudget($id, $state[$id] ?? [], $now), ARRAY_FILTER_USE_BOTH);
            if (!$eligible) break;
            $healthy = array_filter($eligible, static fn($url, $id) => (int)($state[$id]['healthyUntil'] ?? 0) > $now, ARRAY_FILTER_USE_BOTH);
            $id = null;
            if ($healthy) {
                // Stable ordering with recently successful servers preferred; no gratuitous probes.
                uksort($healthy, static fn($a, $b) => (($state[$a]['probeMs'] ?? $state[$a]['lastMs'] ?? PHP_INT_MAX) <=> ($state[$b]['probeMs'] ?? $state[$b]['lastMs'] ?? PHP_INT_MAX)));
                $id = array_key_first($healthy);
            } else {
                // Cross-request guard: no concurrent probe storms from PHP workers.
                $id = $this->locked($this->dir . '/probe.lock', function () use ($eligible, $deadline, &$tried): ?string {
                    $s = $this->diagnostics();
                    $now = ($this->clock)();
                    $eligible = array_filter($eligible, static fn($url, $key) => (int)($s[$key]['blockedUntil'] ?? 0) <= $now, ARRAY_FILTER_USE_BOTH);
                    foreach ($eligible as $key => $url) if ((int)($s[$key]['healthyUntil'] ?? 0) > $now) return $key;
                    if (!$eligible || microtime(true) >= $deadline - 1) return null;
                    $pair = $eligible;
                    $results = ($this->transport)($pair, self::PROBE, max(1, min(5, (int)($deadline - microtime(true)))), true);
                    $winner = null;
                    foreach ($results as $key => $r) {
                        if (!isset($pair[$key])) continue;
                        $ok = $this->record($key, $r, true);
                        if ($ok && $winner === null) $winner = $key;
                        if (!$ok) $tried[$key] = true;
                    }
                    // A canceled probe is not a server failure; avoid looping on absent results.
                    if ($winner === null) foreach ($pair as $key => $url) $tried[$key] = true;
                    return $winner;
                });
                if ($id === null) continue;
            }
            if (microtime(true) >= $deadline - 1) break;
            $tried[$id] = true;
            // One full query at a time. Fail over only after it has failed.
            $r = ($this->transport)([$id => $urls[$id]], $query, max(1, min(24, (int)($deadline - microtime(true)))), false)[$id] ?? [];
            if ($this->record($id, $r, false)) {
                if (str_starts_with($id,'dresel-') && empty($r['data']['elements'])) continue;
                return ['data' => $r['data'], 'provider' => $id];
            }
            // A malformed query is not cured by retrying on other servers.
            if ((int)($r['status'] ?? 0) === 400) throw new RuntimeException('Overpass ha rifiutato la query (HTTP 400)');
        }
        throw new RuntimeException('Overpass temporaneamente non disponibile');
    }

    public static function valid(mixed $data): bool
    {
        return is_array($data) && isset($data['elements']) && is_array($data['elements']) && array_is_list($data['elements'])
            && empty($data['remark']) && empty($data['error']);
    }

    private static function validProbe(array $data): bool
    {
        $count = $data['elements'][0] ?? [];
        return count($data['elements']) === 1 && ($count['type'] ?? null) === 'count'
            && isset($count['tags']['total']) && preg_match('/^\d+$/', (string)$count['tags']['total']) === 1;
    }

    private function record(string $id, array $r, bool $probe): bool
    {
        $status = (int)($r['status'] ?? 0);
        $ok = $status >= 200 && $status < 300 && self::valid($r['data'] ?? null) && empty($r['error'])
            && (!$probe || self::validProbe($r['data']));
        $path = $this->dir . '/providers.json';
        $this->locked($path . '.lock', function () use ($path, $id, $r, $probe, $ok, $status): void {
            $s = $this->read($path);
            $v = $s[$id] ?? [];
            $now = ($this->clock)();
            $v['requests'] = (int)($v['requests'] ?? 0) + 1;
            $v['probes'] = (int)($v['probes'] ?? 0) + (int)$probe;
            $v['successes'] = (int)($v['successes'] ?? 0) + (int)$ok;
            $v['lastAt'] = $now;
            $v['lastHttp'] = $status;
            $v['lastMs'] = (int)($r['ms'] ?? 0);
            $v['totalMs'] = (int)($v['totalMs'] ?? 0) + $v['lastMs'];
            if ($probe && $ok) $v['probeMs'] = $v['lastMs'];
            $day = gmdate('Y-m-d', $now);
            if (($v['day'] ?? '') !== $day) { $v['day'] = $day; $v['dayRequests'] = 0; $v['dayBytes'] = 0; $v['dayMs'] = 0; }
            $v['dayRequests'] = (int)($v['dayRequests'] ?? 0) + 1;
            $v['dayBytes'] = (int)($v['dayBytes'] ?? 0) + (int)($r['bytes'] ?? 0);
            $v['dayMs'] = (int)($v['dayMs'] ?? 0) + $v['lastMs'];
            $v['lastError'] = $ok ? null : ($status ? ($status === 200 ? 'Invalid or incomplete JSON' : 'HTTP ' . $status) : 'Transport error');
            if ($ok) {
                $v['failures'] = 0; $v['blockedUntil'] = 0;
                if ($probe) $v['healthyUntil'] = $now + self::HEALTH_TTL;
            } elseif ($status === 400 && !$probe) {
                // Bad query is not evidence of an unhealthy provider.
            } else {
                $n = min(4, (int)($v['failures'] ?? 0) + 1);
                $v['failures'] = $n; $v['healthyUntil'] = 0;
                $v['blockedUntil'] = $now + max([300, 900, 1800, 3600][$n-1], (int)($r['retryAfter'] ?? 0));
            }
            $s[$id] = $v; $this->atomic($path, $s);
        });
        return $ok;
    }

    public function diagnostics(): array { return $this->read($this->dir . '/providers.json'); }
    public function cacheDiagnostics(): array { return $this->read($this->dir . '/cache-stats.json'); }

    private function cacheMetric(string $key): void
    {
        $path = $this->dir . '/cache-stats.json';
        $this->locked($path . '.lock', function () use ($path, $key): void {
            $v = $this->read($path); $v[$key] = (int)($v[$key] ?? 0) + 1; $this->atomic($path, $v);
        });
    }
    private static function withinBudget(string $id, array $state, int $now): bool
    {
        // Conservative self-imposed FOSSGIS shared-app budget, not a guaranteed quota.
        if ($id !== 'fosssgis' || ($state['day'] ?? '') !== gmdate('Y-m-d', $now)) return true;
        return (int)($state['dayRequests'] ?? 0) < 80 && (int)($state['dayBytes'] ?? 0) < 8_000_000
            && (int)($state['dayMs'] ?? 0) < 480_000;
    }

    private function read(string $path): array
    {
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }
    private function locked(string $path, Closure $fn, ?float $wait = null): mixed
    {
        $f = fopen($path, 'c');
        if (!$f) throw new RuntimeException('Cannot lock cache');
        try {
            if ($wait === null) { if (!flock($f, LOCK_EX)) throw new RuntimeException('Cannot lock cache'); }
            else {
                $end = microtime(true) + $wait;
                while (!flock($f, LOCK_EX | LOCK_NB)) {
                    if (microtime(true) >= $end) throw new RuntimeException('Overpass occupato, riprovare');
                    usleep(50_000);
                }
            }
            return $fn();
        }
        finally { flock($f, LOCK_UN); fclose($f); }
    }
    private function atomic(string $path, array $data): void
    {
        $tmp = tempnam($this->dir, '.tmp-');
        if ($tmp === false) throw new RuntimeException('Cannot create temporary cache');
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) throw new RuntimeException('Cannot write cache');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }

    private function network(array $urls, string $query, int $timeout, bool $probe): array
    {
        $body = http_build_query(['data' => $query]);
        if (!function_exists('curl_multi_init')) {
            $out = []; $deadline = microtime(true) + $timeout;
            foreach ($urls as $id => $url) {
                $remaining = (int)ceil($deadline - microtime(true));
                if ($remaining <= 0) break;
                $start = microtime(true);
                $ctx = stream_context_create(['http' => ['method'=>'POST','timeout'=>$remaining,'follow_location'=>0,'ignore_errors'=>true,'header'=>"User-Agent: {$this->agent}\r\nContent-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",'content'=>$body]]);
                unset($http_response_header);
                $raw = @file_get_contents($url, false, $ctx, 0, 12*1024*1024+1);
                $headers = $http_response_header ?? [];
                $status = 0; $retry = 0;
                foreach ($headers as $line) { if (preg_match('/^HTTP\/\S+\s+(\d+)/i',$line,$m)) $status=(int)$m[1]; if (stripos($line,'Retry-After:')===0) $retry=self::retry(substr($line,12)); }
                $out[$id] = self::response($raw, $status, $retry, $start);
                // Sequential fallback: use the first valid probe within the shared deadline.
                if ($probe && $status===200 && self::valid($out[$id]['data']) && self::validProbe($out[$id]['data'])) break;
            }
            return $out;
        }
        $multi = curl_multi_init(); $active = []; $results = []; $buffers = []; $headers = [];
        try {
            foreach ($urls as $id => $url) {
                $ch = curl_init($url); $start = microtime(true); $buffers[$id] = ''; $headers[$id] = '';
                curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>false,CURLOPT_HEADER=>false,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$buffers,$id): int { if(strlen($buffers[$id])+strlen($chunk)>12*1024*1024) return 0; $buffers[$id].=$chunk; return strlen($chunk); },CURLOPT_HEADERFUNCTION=>static function($ch,string $line) use (&$headers,$id): int { if(strlen($headers[$id])+strlen($line)>65536) return 0; $headers[$id].=$line; return strlen($line); },CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>min(4,$timeout),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_USERAGENT=>$this->agent,CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],CURLOPT_ENCODING=>'']);
                curl_multi_add_handle($multi,$ch); $active[$id]=[$ch,$start];
            }
            do {
                $code=curl_multi_exec($multi,$running);
                while ($info=curl_multi_info_read($multi)) {
                    $ch=$info['handle']; $id=null;
                    foreach($active as $k=>$entry) if($entry[0]===$ch){$id=$k;break;}
                    if ($id===null) continue;
                    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $retry=0;
                    if (preg_match('/^Retry-After:\s*(.+)$/mi',$headers[$id],$m)) $retry=self::retry($m[1]);
                    $results[$id]=self::response($buffers[$id],$status,$retry,$active[$id][1]);
                    unset($buffers[$id], $headers[$id]);
                    if ($info['result']!==CURLE_OK) $results[$id]['error']='transport';
                    curl_multi_remove_handle($multi,$ch); unset($active[$id]);
                    // Collect all probe outcomes within the short deadline; first valid completion wins.
                }
                if ($running && curl_multi_select($multi,0.2)===-1) usleep(20000);
            } while ($running && $code===CURLM_OK);
            return $results;
        } finally { foreach($active as [$ch]) curl_multi_remove_handle($multi,$ch); curl_multi_close($multi); }
    }
    private static function retry(string $value): int
    {
        $value=trim($value); return ctype_digit($value) ? (int)$value : max(0, (int)strtotime($value)-time());
    }
    private static function response(string|false $raw,int $status,int $retry,float $start): array
    {
        $data=is_string($raw) && strlen($raw)<=12*1024*1024 ? json_decode($raw,true) : null;
        return ['status'=>$status,'data'=>$data,'retryAfter'=>$retry,'bytes'=>is_string($raw) ? strlen($raw) : 0,'ms'=>(int)((microtime(true)-$start)*1000)];
    }
}
