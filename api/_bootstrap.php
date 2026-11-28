<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function json_headers(): void
{
    if (function_exists('header_remove')) {
        header_remove('X-Powered-By');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, must-revalidate');
}

function json_response($payload, int $status = 200): void
{
    http_response_code($status);
    json_headers();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(string $message, int $status = 400, array $extra = []): void
{
    if (function_exists('app_log_event')) {
        app_log_event('api_error', [
            'endpoint' => basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'unknown')),
            'status' => $status,
            'message' => $message,
        ]);
    }

    json_response(array_merge([
        'ok' => false,
        'error' => $message,
    ], $extra), $status);
}


function enforce_request_method(string $method = 'GET'): void
{
    $actual = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $expected = strtoupper($method);
    if ($actual !== $expected) {
        header('Allow: ' . $expected);
        api_error('Metodo non consentito.', 405);
    }
}

function string_length_compat(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function string_substr_compat(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return $length === null ? mb_substr($value, $start, null, 'UTF-8') : mb_substr($value, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($value, $start) : substr($value, $start, $length);
}

function normalize_request_text(string $value): string
{
    $value = str_replace(["\r", "\n", "\t"], ' ', $value);
    $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
}

function request_text(string $key, string $default = '', int $maxLength = 120, int $minLength = 0): string
{
    $raw = isset($_GET[$key]) ? (string) $_GET[$key] : $default;
    $value = normalize_request_text($raw);

    if ($value === '' && $minLength === 0) {
        return $value;
    }

    $length = string_length_compat($value);
    if ($length < $minLength) {
        api_error("Parametro troppo corto: {$key}", 422);
    }
    if ($length > $maxLength) {
        api_error("Parametro troppo lungo: {$key}", 422);
    }

    return $value;
}

function limit_text(string $value, int $maxLength = 120): string
{
    $value = normalize_request_text($value);
    return string_length_compat($value) > $maxLength
        ? string_substr_compat($value, 0, $maxLength)
        : $value;
}

function rate_limit_client_key(): string
{
    // Usiamo REMOTE_ADDR: è più difficile da falsificare rispetto a header come X-Forwarded-For.
    return sha1((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function rate_limit_or_error(string $bucket, int $maxRequests, int $windowSeconds): void
{
    if ($maxRequests <= 0 || $windowSeconds <= 0) {
        return;
    }

    $slot = (int) floor(time() / $windowSeconds);
    $path = cache_typed_dir('rate-limit') . '/rate-' . sha1($bucket . ':' . rate_limit_client_key() . ':' . $slot) . '.json';
    $count = 0;

    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        // Se il file system non permette il rate limit, non blocchiamo l'app.
        return;
    }

    try {
        if (flock($handle, LOCK_EX)) {
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $count = is_array($decoded) && isset($decoded['count']) ? (int) $decoded['count'] : 0;
            $count++;

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode(['count' => $count, 'slot' => $slot], JSON_UNESCAPED_SLASHES));
            fflush($handle);
            flock($handle, LOCK_UN);
        }
    } finally {
        fclose($handle);
    }

    header('X-RateLimit-Limit: ' . $maxRequests);
    header('X-RateLimit-Remaining: ' . max(0, $maxRequests - $count));

    if ($count > $maxRequests) {
        header('Retry-After: ' . $windowSeconds);
        api_error('Troppe richieste. Riprova tra poco.', 429);
    }
}

function ensure_api_key(): void
{
    // Open-Meteo non richiede API key per il piano pubblico/non commerciale.
}

function request_float(string $key, ?float $default = null): float
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        if ($default !== null) {
            return $default;
        }
        api_error("Parametro mancante: {$key}", 422);
    }

    if (!is_numeric($_GET[$key])) {
        api_error("Parametro non valido: {$key}", 422);
    }

    return (float) $_GET[$key];
}

function request_int(string $key, ?int $default = null): int
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        if ($default !== null) {
            return $default;
        }
        api_error("Parametro mancante: {$key}", 422);
    }

    if (filter_var($_GET[$key], FILTER_VALIDATE_INT) === false) {
        api_error("Parametro non valido: {$key}", 422);
    }

    return (int) $_GET[$key];
}

function request_bool(string $key, bool $default = false): bool
{
    if (!isset($_GET[$key])) {
        return $default;
    }

    $value = strtolower((string) $_GET[$key]);
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function cache_dir(): string
{
    $dir = getenv('THOMLIVE_CACHE_DIR') ?: __DIR__ . '/cache';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function app_log_dir(): string
{
    $dir = cache_dir() . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function app_log_event(string $event, array $context = []): void
{
    try {
        $allowed = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $allowed[(string) $key] = is_string($value) ? limit_text($value, 240) : $value;
            }
        }
        $row = [
            'ts' => gmdate('c'),
            'event' => limit_text($event, 80),
            'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            'path' => basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')),
            'status' => $allowed['status'] ?? null,
            'context' => $allowed,
        ];
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line !== false) {
            file_put_contents(app_log_dir() . '/app-' . gmdate('Y-m') . '.log', $line . "
", FILE_APPEND | LOCK_EX);
        }
    } catch (Throwable $e) {
        // Il logging non deve bloccare mai una richiesta applicativa.
    }
}

function app_http_user_agent(): string
{
    $agent = defined('APP_HTTP_USER_AGENT') ? (string) APP_HTTP_USER_AGENT : '';
    return $agent !== '' ? $agent : 'ThomLive/80 (+https://www.fabioparri.it/apps/thomlive/)';
}

function cache_public_name(string $path): string
{
    return basename($path);
}

function read_json_file_assoc(string $path): ?array
{
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function atomic_json_update(string $path, callable $mutator, array $default = []): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        return;
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            return;
        }

        rewind($handle);
        $raw = stream_get_contents($handle);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $data = $default;
        }

        $next = $mutator($data);
        if (!is_array($next)) {
            $next = $data;
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }
}

function cache_typed_dir(string $type): string
{
    $type = preg_replace('/[^a-z0-9_-]/i', '', $type) ?: 'misc';
    $dir = cache_dir() . '/' . $type;
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function cache_type_for_key(string $key): string
{
    if (strpos($key, 'openmeteo-geocode:') === 0) return 'geocode';
    if (preg_match('/^(municipalities-|localities-|exceptional-localities-)/', $key)) return 'places';
    if (strpos($key, 'openmeteo-weather-') === 0) return 'weather';
    if (strpos($key, 'openmeteo-detail-') === 0) return 'weather';
    if (strpos($key, 'openmeteo-locality-') === 0) return 'weather';
    if (strpos($key, 'windy-webcam-') === 0) return 'weather';
    if (strpos($key, 'relief-return-v') === 0) return 'ensemble';
    return 'misc';
}

function stats_file_path(): string
{
    return cache_typed_dir('stats') . '/stats-locations.json';
}

function stats_search_file_path(): string
{
    return cache_typed_dir('stats') . '/stats-geocode.json';
}

function legacy_stats_file_path(): string
{
    return cache_dir() . '/stats-locations.json';
}

function is_null_island(float $lat, float $lon): bool
{
    return abs($lat) < 0.00001 && abs($lon) < 0.00001;
}

function is_valid_public_coordinate(float $lat, float $lon): bool
{
    return $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180 && !is_null_island($lat, $lon);
}

function stats_normalize_label(string $label): string
{
    $label = limit_text($label, 140);
    return $label !== '' ? $label : 'Località senza nome';
}

function stats_location_key(string $label, ?float $lat = null, ?float $lon = null): string
{
    $name = normalize_text_key(strtok($label, ',') ?: $label);
    if ($lat !== null && $lon !== null) {
        return sha1($name . ':' . round($lat, 2) . ':' . round($lon, 2));
    }
    return sha1($name);
}

function geocode_query_key(string $query, int $limit = 0): string
{
    $normalized = normalize_text_key($query);
    return sha1($normalized . ($limit > 0 ? ':limit:' . $limit : ''));
}

function stats_is_current_position(string $label, array $extra = []): bool
{
    $source = normalize_text_key((string) ($extra['source'] ?? ''));
    $normalized = normalize_text_key($label);
    return $source === 'geolocation'
        || $normalized === 'posizione attuale'
        || $normalized === 'current position'
        || $normalized === 'current location';
}

function stats_record_location(string $type, string $label, ?float $lat = null, ?float $lon = null, array $extra = []): void
{
    if ($type !== 'ranking') {
        return;
    }

    if ($lat !== null && $lon !== null && is_null_island($lat, $lon)) {
        return;
    }

    $privacySensitive = stats_is_current_position($label, $extra);
    $label = $privacySensitive ? 'Posizione attuale' : stats_normalize_label($label);
    $storedLat = (!$privacySensitive && $lat !== null) ? round_coord($lat, 2) : null;
    $storedLon = (!$privacySensitive && $lon !== null) ? round_coord($lon, 2) : null;
    $key = stats_location_key($label, $storedLat, $storedLon);
    $now = time();
    $maxItems = defined('ADMIN_STATS_MAX_ITEMS') ? max(50, (int) ADMIN_STATS_MAX_ITEMS) : 500;

    atomic_json_update(stats_file_path(), function (array $data) use ($key, $label, $storedLat, $storedLon, $extra, $now, $maxItems): array {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $item = is_array($items[$key] ?? null) ? $items[$key] : [
            'label' => $label,
            'lat' => $storedLat,
            'lon' => $storedLon,
            'count' => 0,
            'rankingCount' => 0,
            'geocodeCount' => 0,
            'firstSeen' => gmdate('c', $now),
            'lastSeen' => gmdate('c', $now),
            'lastExtra' => [],
        ];

        $item['label'] = $label;
        $item['lat'] = $storedLat;
        $item['lon'] = $storedLon;
        $item['count'] = (int) ($item['count'] ?? 0) + 1;
        $item['rankingCount'] = (int) ($item['rankingCount'] ?? 0) + 1;
        $item['geocodeCount'] = (int) ($item['geocodeCount'] ?? 0);
        $item['lastSeen'] = gmdate('c', $now);
        $item['lastExtra'] = array_slice($extra, 0, 12, true);
        $items[$key] = $item;

        uasort($items, static function ($a, $b) {
            $countDiff = ((int) ($b['rankingCount'] ?? $b['count'] ?? 0)) <=> ((int) ($a['rankingCount'] ?? $a['count'] ?? 0));
            if ($countDiff !== 0) return $countDiff;
            return strcmp((string) ($b['lastSeen'] ?? ''), (string) ($a['lastSeen'] ?? ''));
        });

        if (count($items) > $maxItems) {
            $items = array_slice($items, 0, $maxItems, true);
        }

        return [
            'version' => 2,
            'updatedAt' => gmdate('c', $now),
            'items' => $items,
        ];
    }, ['version' => 2, 'items' => []]);
}

function stats_record_geocode_query(string $query, int $limit, int $resultCount, bool $confirmedSearch = false): void
{
    $query = stats_normalize_search_query($query);
    if (string_length_compat($query) < 3 || $resultCount <= 0) {
        return;
    }

    // Le richieste autocomplete arrivano a ogni battuta e producono conteggi rumorosi
    // (es. "Mira", "Miram", "Mirama"). Da ora si contano solo le ricerche confermate,
    // cioè quelle che hanno prodotto una classifica valida.
    if (!$confirmedSearch) {
        return;
    }

    $key = geocode_query_key($query, 0);
    $now = time();
    $maxItems = defined('ADMIN_STATS_MAX_ITEMS') ? max(50, (int) ADMIN_STATS_MAX_ITEMS) : 500;

    atomic_json_update(stats_search_file_path(), function (array $data) use ($key, $query, $resultCount, $now, $maxItems): array {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $item = is_array($items[$key] ?? null) ? $items[$key] : [
            'query' => $query,
            'count' => 0,
            'confirmedSearch' => true,
            'source' => 'ranking',
            'firstSeen' => gmdate('c', $now),
            'lastSeen' => gmdate('c', $now),
            'lastResultCount' => $resultCount,
        ];

        $item['query'] = $query;
        $item['count'] = (int) ($item['count'] ?? 0) + 1;
        $item['confirmedSearch'] = true;
        $item['source'] = 'ranking';
        $item['lastSeen'] = gmdate('c', $now);
        $item['lastResultCount'] = $resultCount;
        $items[$key] = $item;

        uasort($items, static function ($a, $b) {
            $countDiff = ((int) ($b['count'] ?? 0)) <=> ((int) ($a['count'] ?? 0));
            if ($countDiff !== 0) return $countDiff;
            return strcmp((string) ($b['lastSeen'] ?? ''), (string) ($a['lastSeen'] ?? ''));
        });

        if (count($items) > $maxItems) {
            $items = array_slice($items, 0, $maxItems, true);
        }

        return [
            'version' => 2,
            'updatedAt' => gmdate('c', $now),
            'items' => $items,
        ];
    }, ['version' => 2, 'items' => []]);
}

function stats_normalize_search_query(string $query): string
{
    $query = limit_text($query, 120);
    $firstPart = trim((string) strtok($query, ','));
    return $firstPart !== '' ? $firstPart : $query;
}

function cache_path(string $key): string
{
    return cache_typed_dir(cache_type_for_key($key)) . '/' . sha1($key) . '.json';
}

function legacy_cache_path(string $key): string
{
    return cache_dir() . '/' . sha1($key) . '.json';
}

function cache_decode_path(string $path): ?array
{
    $content = @file_get_contents($path);
    if ($content === false || $content === '') {
        return null;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : null;
}

function cache_existing_path(string $key): ?string
{
    $path = cache_path($key);
    if (is_file($path)) {
        return $path;
    }

    $legacyPath = legacy_cache_path($key);
    if(is_file($legacyPath))return $legacyPath;
    $old=cache_dir().'/misc/'.sha1($key).'.json';
    return is_file($old)?$old:null;
}

function cache_get(string $key, int $ttlSeconds)
{
    $path = cache_existing_path($key);
    if ($path === null) {
        return null;
    }

    $mtime = filemtime($path);
    if ($mtime === false || (time() - $mtime) > $ttlSeconds) {
        return null;
    }

    return cache_decode_path($path);
}

function cache_get_stale(string $key, int $maxAgeSeconds)
{
    $path = cache_existing_path($key);
    if ($path === null) {
        return null;
    }

    $mtime = filemtime($path);
    if ($mtime === false || (time() - $mtime) > $maxAgeSeconds) {
        return null;
    }

    $decoded = cache_decode_path($path);
    if ($decoded === null) {
        return null;
    }

    if (array_is_list($decoded)) return $decoded;
    return $decoded + [
        '_cacheMeta' => [
            'stale' => true,
            'modifiedAt' => gmdate('c', $mtime),
            'ageSeconds' => max(0, time() - $mtime),
        ],
    ];
}

function cache_set(string $key, $payload): void
{
    $path = cache_path($key);
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return;
    }

    cache_write_atomic($path, $payload);
}

function cache_write_atomic(string $path, $payload): void {
    $json=json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json===false) return;
    $tmp=tempnam(dirname($path), '.tmp-');
    if ($tmp===false) return;
    try { if (file_put_contents($tmp,$json)===strlen($json)) rename($tmp,$path); } finally { if (is_file($tmp)) @unlink($tmp); }
}

function cache_type_max_age_seconds(string $type, ?int $fallback = null): int
{
    $fallback = $fallback ?? (defined('CACHE_PRUNE_MAX_AGE') ? (int) CACHE_PRUNE_MAX_AGE : 60 * 60 * 24 * 15);

    $map = [
        'geocode' => defined('GEOCODE_PRUNE_MAX_AGE') ? (int) GEOCODE_PRUNE_MAX_AGE : (defined('GEOCODE_CACHE_TTL') ? (int) GEOCODE_CACHE_TTL + 60 * 60 * 24 : 60 * 60 * 48),
        'overpass' => 86400 * 180,
        'ensemble' => defined('ENSEMBLE_PRUNE_MAX_AGE') ? ENSEMBLE_PRUNE_MAX_AGE : 43200,
        'places' => defined('PLACES_PRUNE_MAX_AGE') ? (int) PLACES_PRUNE_MAX_AGE : (defined('PLACES_CACHE_TTL') ? (int) PLACES_CACHE_TTL + 60 * 60 * 24 : $fallback),
        'weather' => defined('WEATHER_PRUNE_MAX_AGE') ? (int) WEATHER_PRUNE_MAX_AGE : 60 * 60 * 3,
        'rate-limit' => defined('RATE_LIMIT_CACHE_MAX_AGE') ? (int) RATE_LIMIT_CACHE_MAX_AGE : 60 * 60 * 24,
        'logs' => defined('LOG_PRUNE_MAX_AGE') ? (int) LOG_PRUNE_MAX_AGE : 60 * 60 * 24 * 60,
        'ensemble-history' => defined('ENSEMBLE_HISTORY_MAX_AGE') ? (int) ENSEMBLE_HISTORY_MAX_AGE : 60 * 60 * 72,
        'misc' => $fallback,
    ];

    return max(60, $map[$type] ?? $fallback);
}

function cache_type_from_file(string $file): string
{
    $relative = str_replace(cache_dir() . '/', '', $file);
    $firstDir = strtok($relative, DIRECTORY_SEPARATOR) ?: '';
    if ($firstDir !== '' && strpos($relative, DIRECTORY_SEPARATOR) !== false) {
        return $firstDir;
    }
    if (strpos(basename($file), 'rate-') === 0) {
        return 'rate-limit';
    }
    return 'misc';
}

function cache_prune(?int $maxAgeSeconds = null, ?int $intervalSeconds = null): array
{
    $dir = cache_dir();
    $now = time();
    $fallbackMaxAge = $maxAgeSeconds ?? (defined('CACHE_PRUNE_MAX_AGE') ? (int) CACHE_PRUNE_MAX_AGE : 60 * 60 * 24 * 15);
    $intervalSeconds = $intervalSeconds ?? (defined('CACHE_PRUNE_INTERVAL') ? (int) CACHE_PRUNE_INTERVAL : 60 * 60);
    $stampPath = $dir . '/.last-prune';

    $lastRun = is_file($stampPath) ? (int) filemtime($stampPath) : 0;
    if ($intervalSeconds > 0 && ($now - $lastRun) < $intervalSeconds) {
        return [
            'ran' => false,
            'deleted' => 0,
            'scanned' => 0,
            'freedBytes' => 0,
            'byType' => [],
        ];
    }

    @touch($stampPath);

    $deleted = 0;
    $scanned = 0;
    $freedBytes = 0;
    $byType = [];
    $files = glob($dir . '/{,*/}*.{json,log}', GLOB_BRACE);
    if ($files === false) {
        $files = [];
    }

    foreach ($files as $file) {
        if (!is_file($file)) {
            continue;
        }

        $scanned++;
        $type = cache_type_from_file($file);
        $base = basename($file);
        if ($type === 'stats' || $base === 'stats-locations.json' || $base === 'stats-geocode.json') {
            continue;
        }

        $modifiedAt = filemtime($file);
        $fileMaxAge = cache_type_max_age_seconds($type, $fallbackMaxAge);
        if ($modifiedAt === false || ($now - $modifiedAt) <= $fileMaxAge) {
            continue;
        }

        $size = filesize($file);
        if (@unlink($file)) {
            $deleted++;
            $freedBytes += $size !== false ? (int) $size : 0;
            $byType[$type] = (int) ($byType[$type] ?? 0) + 1;
        }
    }

    return [
        'ran' => true,
        'deleted' => $deleted,
        'scanned' => $scanned,
        'freedBytes' => $freedBytes,
        'byType' => $byType,
    ];
}


function cache_purge_all_runtime_files(): array
{
    $dir = cache_dir();
    $deleted = 0;
    $scanned = 0;
    $freedBytes = 0;
    $removedDirs = 0;
    $byType = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isFile()) {
            continue;
        }
        $file = $item->getPathname();
        $base = $item->getBasename();
        if ($base === '.htaccess' || $base === '.gitkeep' || $base === 'index.html' || str_ends_with($base,'.lock')) {
            continue;
        }
        $scanned++;
        $type = $base === '.last-prune' ? 'misc' : cache_type_from_file($file);
        $size = $item->getSize();
        if (@unlink($file)) {
            $deleted++;
            $freedBytes += $size;
            $byType[$type] = (int) ($byType[$type] ?? 0) + 1;
        }
    }

    $dirIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    $root = realpath($dir);
    foreach ($dirIterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isDir()) {
            continue;
        }
        $path = $item->getPathname();
        if (realpath($path) === $root) {
            continue;
        }
        if (@rmdir($path)) {
            $removedDirs++;
        }
    }

    return [
        'ran' => true,
        'deleted' => $deleted,
        'scanned' => $scanned,
        'freedBytes' => $freedBytes,
        'removedDirs' => $removedDirs,
        'byType' => $byType,
    ];
}

function cache_maybe_prune(): void
{
    try {
        cache_prune();
    } catch (Throwable $e) {
        // La pulizia cache non deve mai bloccare gli endpoint live.
    }
}


function is_list_array_compat(array $value): bool
{
    $expected = 0;
    foreach ($value as $key => $_) {
        if ($key !== $expected) {
            return false;
        }
        $expected++;
    }
    return true;
}

require_once __DIR__ . '/lib/http.php';

function clamp_float(float $value, float $min, float $max): float
{
    return max($min, min($max, $value));
}

function haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);

    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

    return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function thom_index(float $tempC, float $humidity): float
{
    // Indice Thom / Discomfort Index con temperatura °C e umidità relativa %.
    return $tempC - (0.55 - 0.0055 * $humidity) * ($tempC - 14.5);
}

function thom_level(float $thom): array
{
    if ($thom >= 29) {
        return ['key' => 'extreme', 'label' => 'Disagio molto forte'];
    }
    if ($thom >= 27) {
        return ['key' => 'high', 'label' => 'Disagio forte'];
    }
    if ($thom >= 24) {
        return ['key' => 'medium', 'label' => 'Disagio moderato'];
    }
    if ($thom >= 21) {
        return ['key' => 'low', 'label' => 'Disagio lieve'];
    }
    return ['key' => 'none', 'label' => 'Benessere'];
}

function app_weather_code_label(?int $code): ?string
{
    if ($code === null) {
        return null;
    }

    $labels = [
        0 => 'sereno',
        1 => 'prevalentemente sereno',
        2 => 'parzialmente nuvoloso',
        3 => 'coperto',
        45 => 'nebbia',
        48 => 'nebbia con brina',
        51 => 'pioviggine leggera',
        53 => 'pioviggine moderata',
        55 => 'pioviggine intensa',
        61 => 'pioggia leggera',
        63 => 'pioggia moderata',
        65 => 'pioggia intensa',
        71 => 'neve leggera',
        73 => 'neve moderata',
        75 => 'neve intensa',
        80 => 'rovesci leggeri',
        81 => 'rovesci moderati',
        82 => 'rovesci violenti',
        95 => 'temporale',
        96 => 'temporale con grandine',
        99 => 'temporale con grandine forte',
    ];

    return $labels[$code] ?? ('codice meteo ' . $code);
}

function app_comfort_breakdown(float $thom, ?float $apparentTempC = null, ?float $windSpeed = null, ?float $cloudCover = null, ?float $precipProbability = null): array
{
    $baseScore = 100.0;
    $rawScore = $baseScore;
    $factors = [];

    $thomPoints = -max(0.0, $thom - 19.5) * 6.6;
    $rawScore += $thomPoints;
    $factors[] = [
        'key' => 'thom',
        'state' => $thomPoints < 0 ? 'penalty' : 'neutral',
        'value' => round($thom, 1),
        'unit' => 'index',
        'points' => round($thomPoints, 1),
        'available' => true,
    ];

    if ($apparentTempC === null) {
        $factors[] = [
            'key' => 'apparentTemperature',
            'state' => 'unavailable',
            'value' => null,
            'unit' => 'celsius',
            'points' => null,
            'available' => false,
        ];
    } else {
        $apparentPoints = 0.0;
        $apparentState = 'neutral';
        if ($apparentTempC > 27.0) {
            $apparentPoints = -($apparentTempC - 27.0) * 2.0;
            $apparentState = 'hot';
        } elseif ($apparentTempC < 18.0) {
            $apparentPoints = (18.0 - $apparentTempC) * 0.5;
            $apparentState = 'cool';
        }
        $rawScore += $apparentPoints;
        $factors[] = [
            'key' => 'apparentTemperature',
            'state' => $apparentState,
            'value' => round($apparentTempC, 1),
            'unit' => 'celsius',
            'points' => round($apparentPoints, 1),
            'available' => true,
        ];
    }

    if ($windSpeed === null) {
        $factors[] = [
            'key' => 'wind',
            'state' => 'unavailable',
            'value' => null,
            'unit' => 'kmh',
            'points' => null,
            'available' => false,
        ];
    } else {
        $windPoints = 0.0;
        $windState = 'neutral';
        if ($windSpeed >= 5.0 && $windSpeed <= 18.0) {
            $windPoints = 5.0;
            $windState = 'favorable';
        } elseif ($windSpeed > 28.0) {
            $windPoints = -min(12.0, ($windSpeed - 28.0) * 0.8);
            $windState = 'strong';
        }
        $rawScore += $windPoints;
        $factors[] = [
            'key' => 'wind',
            'state' => $windState,
            'value' => round($windSpeed, 1),
            'unit' => 'kmh',
            'points' => round($windPoints, 1),
            'available' => true,
        ];
    }

    if ($cloudCover === null) {
        $factors[] = [
            'key' => 'cloudCover',
            'state' => 'unavailable',
            'value' => null,
            'unit' => 'percent',
            'points' => null,
            'available' => false,
        ];
    } else {
        $cloudPoints = ($cloudCover >= 25.0 && $cloudCover <= 70.0 && $thom >= 23.0) ? 3.0 : 0.0;
        $rawScore += $cloudPoints;
        $factors[] = [
            'key' => 'cloudCover',
            'state' => $cloudPoints > 0 ? 'favorable' : 'neutral',
            'value' => round($cloudCover, 1),
            'unit' => 'percent',
            'points' => round($cloudPoints, 1),
            'available' => true,
        ];
    }

    if ($precipProbability === null) {
        $factors[] = [
            'key' => 'precipitationProbability',
            'state' => 'unavailable',
            'value' => null,
            'unit' => 'percent',
            'points' => null,
            'available' => false,
        ];
    } else {
        $precipPoints = -min(18.0, max(0.0, $precipProbability) * 0.18);
        $rawScore += $precipPoints;
        $factors[] = [
            'key' => 'precipitationProbability',
            'state' => $precipPoints < 0 ? 'penalty' : 'neutral',
            'value' => round($precipProbability, 1),
            'unit' => 'percent',
            'points' => round($precipPoints, 1),
            'available' => true,
        ];
    }

    $roundedScore = (int) round($rawScore);
    $score = max(0, min(100, $roundedScore));
    $positivePoints = 0.0;
    $penaltyPoints = 0.0;
    foreach ($factors as $factor) {
        if (!isset($factor['points']) || !is_numeric($factor['points'])) {
            continue;
        }
        $points = (float) $factor['points'];
        if ($points > 0) {
            $positivePoints += $points;
        } elseif ($points < 0) {
            $penaltyPoints += $points;
        }
    }

    return [
        'formulaVersion' => 'thomlive-current-v1',
        'baseScore' => (int) $baseScore,
        'rawScore' => round($rawScore, 1),
        'score' => $score,
        'clamped' => $score !== $roundedScore,
        'positivePoints' => round($positivePoints, 1),
        'penaltyPoints' => round($penaltyPoints, 1),
        'factors' => $factors,
    ];
}

function app_comfort_score(float $thom, ?float $apparentTempC = null, ?float $windSpeed = null, ?float $cloudCover = null, ?float $precipProbability = null): int
{
    return (int) app_comfort_breakdown($thom, $apparentTempC, $windSpeed, $cloudCover, $precipProbability)['score'];
}

function comfort_24h_breakdown(float $avgScore, int $goodHours, int $hours, float $worstScore): array
{
    $safeHours = max(1, $hours);
    $averagePoints = $avgScore * 0.60;
    $goodHoursPoints = ($goodHours / $safeHours) * 25.0;
    $worstHourPoints = $worstScore * 0.15;
    $rawScore = $averagePoints + $goodHoursPoints + $worstHourPoints;
    $roundedScore = (int) round($rawScore);
    $score = max(0, min(100, $roundedScore));

    return [
        'formulaVersion' => 'thomlive-24h-v1',
        'rawScore' => round($rawScore, 1),
        'score' => $score,
        'clamped' => $score !== $roundedScore,
        'components' => [
            [
                'key' => 'averageComfort',
                'sourceValue' => round($avgScore, 1),
                'weight' => 0.60,
                'points' => round($averagePoints, 1),
            ],
            [
                'key' => 'goodHours',
                'sourceValue' => $goodHours,
                'hours' => $safeHours,
                'weight' => 25.0,
                'points' => round($goodHoursPoints, 1),
            ],
            [
                'key' => 'worstHour',
                'sourceValue' => round($worstScore, 1),
                'weight' => 0.15,
                'points' => round($worstHourPoints, 1),
            ],
        ],
    ];
}

function app_comfort_label(int $score): string
{
    if ($score >= 82) return 'ottimo';
    if ($score >= 68) return 'buono';
    if ($score >= 52) return 'discreto';
    if ($score >= 36) return 'pesante';
    return 'critico';
}

function normalize_text_key(string $value): string
{
    $value = trim(function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value));
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return $value;
}

function place_sort_priority(string $placeType): int
{
    $weights = [
        'selected' => 0,
        'city' => 1,
        'town' => 2,
        'village' => 3,
        'hamlet' => 4,
        'suburb' => 5,
        'neighbourhood' => 6,
    ];

    return $weights[$placeType] ?? 9;
}

function round_coord(float $value, int $precision = 5): float
{
    return (float) number_format($value, $precision, '.', '');
}

function admin_configured_token_value(): string
{
    return defined('ADMIN_STATS_TOKEN') ? (string) ADMIN_STATS_TOKEN : '';
}

function admin_session_cookie_name(): string
{
    return 'thomlive_admin';
}

function base64url_encode_string(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64url_decode_string(string $value): string
{
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    return is_string($decoded) ? $decoded : '';
}

function admin_cookie_secure_enabled(): bool
{
    if (defined('ADMIN_FORCE_SECURE_COOKIES') && (bool) ADMIN_FORCE_SECURE_COOKIES) {
        return true;
    }
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
    return $forwardedProto === 'https' || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on';
}

function admin_session_secret(): string
{
    $configured = defined('ADMIN_SESSION_SECRET') ? trim((string) ADMIN_SESSION_SECRET) : '';
    if ($configured !== '') {
        return hash('sha256', 'thomlive-admin-session-secret:' . $configured);
    }
    return hash('sha256', 'thomlive-admin-session:' . admin_configured_token_value());
}

function admin_session_sign(string $payload): string
{
    return hash_hmac('sha256', $payload, admin_session_secret());
}

function admin_random_hex(int $bytes = 24): string
{
    try {
        return bin2hex(random_bytes($bytes));
    } catch (Throwable $e) {
        return hash('sha256', uniqid('admin-csrf-', true) . ':' . microtime(true));
    }
}

function admin_create_session_cookie(): string
{
    $ttl = defined('ADMIN_SESSION_TTL') ? (int) ADMIN_SESSION_TTL : 60 * 60 * 8;
    $expires = time() + max(300, $ttl);
    $payload = json_encode([
        'iat' => time(),
        'exp' => $expires,
        'csrf' => admin_random_hex(24),
    ], JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        api_error('Errore creazione sessione admin.', 500);
    }
    $value = base64url_encode_string($payload) . '.' . admin_session_sign($payload);
    setcookie(admin_session_cookie_name(), $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => admin_cookie_secure_enabled(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $decoded = json_decode($payload, true);
    return is_array($decoded) ? (string) ($decoded['csrf'] ?? '') : '';
}

function admin_clear_session_cookie(): void
{
    setcookie(admin_session_cookie_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => admin_cookie_secure_enabled(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function admin_session_payload(): ?array
{
    $raw = (string) ($_COOKIE[admin_session_cookie_name()] ?? '');
    if ($raw === '') {
        return null;
    }
    $parts = explode('.', $raw, 2);
    if (count($parts) !== 2) {
        return null;
    }
    [$encodedPayload, $signature] = $parts;
    $payload = base64url_decode_string($encodedPayload);
    if ($payload === '' || !hash_equals(admin_session_sign($payload), $signature)) {
        return null;
    }
    $decoded = json_decode($payload, true);
    if (!is_array($decoded) || !isset($decoded['exp'], $decoded['csrf']) || !is_numeric($decoded['exp'])) {
        return null;
    }
    if ((int) $decoded['exp'] < time()) {
        return null;
    }
    return $decoded;
}

function admin_session_is_valid(): bool
{
    return admin_session_payload() !== null;
}

function admin_session_csrf_token(): string
{
    $payload = admin_session_payload();
    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
}

function admin_require_token_or_session(): void
{
    if (admin_configured_token_value() === '') {
        api_error('Admin non configurato: imposta ADMIN_STATS_TOKEN.', 503);
    }
    if (!admin_session_is_valid()) {
        api_error('Non autorizzato.', 401);
    }
}

function admin_require_csrf_header(): void
{
    $expected = admin_session_csrf_token();
    $provided = normalize_request_text((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        api_error('CSRF token mancante o non valido.', 403);
    }
}

function admin_login_with_token(string $provided): string
{
    $configured = admin_configured_token_value();
    if ($configured === '') {
        api_error('Admin non configurato: imposta ADMIN_STATS_TOKEN.', 503);
    }
    if ($provided === '' || !hash_equals($configured, $provided)) {
        api_error('Non autorizzato.', 401);
    }
    return admin_create_session_cookie();
}

