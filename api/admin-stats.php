<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/overpass.php';
enforce_request_method('GET');
json_headers();

function cache_json_files(): array
{
    $dir = cache_dir();
    $files = glob($dir . '/{,*/}*.json', GLOB_BRACE);
    return is_array($files) ? array_values(array_filter($files, 'is_file')) : [];
}

function cache_bucket_from_file(string $file, ?array $payload): string
{
    $base = basename($file);
    $relative = str_replace(cache_dir() . '/', '', $file);
    $firstDir = strtok($relative, DIRECTORY_SEPARATOR) ?: '';

    if ($firstDir === 'geocode') return 'geocodeFiles';
    if ($firstDir === 'places') return 'placesFiles';
    if ($firstDir === 'weather') return 'weatherFiles';
    if ($firstDir === 'rate-limit' || strpos($base, 'rate-') === 0) return 'rateLimitFiles';
    if ($firstDir === 'stats' || $base === 'stats-locations.json' || $base === 'stats-geocode.json') return 'statsFiles';

    if (is_array($payload)) {
        if (isset($payload['query'], $payload['results']) && is_array($payload['results'])) return 'geocodeFiles';
        if (isset($payload['tempC'], $payload['humidity'])) return 'weatherFiles';
        if (is_list_array_compat($payload) && (empty($payload) || isset($payload[0]['placeType']))) return 'placesFiles';
    }

    return 'unknownFiles';
}

function cache_file_summary(): array
{
    $files = cache_json_files();

    $summary = [
        'totalFiles' => 0,
        'totalBytes' => 0,
        'geocodeFiles' => 0,
        'placesFiles' => 0,
        'weatherFiles' => 0,
        'rateLimitFiles' => 0,
        'statsFiles' => 0,
        'unknownFiles' => 0,
        'oldestModifiedAt' => null,
        'newestModifiedAt' => null,
    ];
    $geocodeQueries = [];

    foreach ($files as $file) {
        if (!is_file($file)) continue;
        $summary['totalFiles']++;
        $summary['totalBytes'] += (int) (filesize($file) ?: 0);
        $mtime = filemtime($file) ?: time();
        $iso = gmdate('c', $mtime);
        if ($summary['oldestModifiedAt'] === null || strcmp($iso, $summary['oldestModifiedAt']) < 0) $summary['oldestModifiedAt'] = $iso;
        if ($summary['newestModifiedAt'] === null || strcmp($iso, $summary['newestModifiedAt']) > 0) $summary['newestModifiedAt'] = $iso;

        $payload = read_json_file_assoc($file);
        $bucket = cache_bucket_from_file($file, $payload);
        $summary[$bucket]++;

        if (is_array($payload) && isset($payload['query'], $payload['results']) && is_array($payload['results'])) {
            $query = limit_text((string) $payload['query'], 100);
            if ($query !== '') {
                $limit = count($payload['results']);
                $key = geocode_query_key($query, $limit);
                if (!isset($geocodeQueries[$key])) {
                    $geocodeQueries[$key] = [
                        'label' => $query,
                        'count' => 0,
                        'cacheFiles' => 0,
                        'lastSeen' => $iso,
                    ];
                }
                $geocodeQueries[$key]['count']++;
                $geocodeQueries[$key]['cacheFiles']++;
                if (strcmp($iso, (string) $geocodeQueries[$key]['lastSeen']) > 0) $geocodeQueries[$key]['lastSeen'] = $iso;
            }
        }
    }

    uasort($geocodeQueries, static function ($a, $b) {
        $countDiff = ((int) $b['count']) <=> ((int) $a['count']);
        if ($countDiff !== 0) return $countDiff;
        return strcmp((string) $b['lastSeen'], (string) $a['lastSeen']);
    });

    return [
        'summary' => $summary,
        'geocodeQueriesFromCache' => array_values(array_slice($geocodeQueries, 0, 25, true)),
    ];
}

function sorted_stats_rows(string $path, int $limit = 50): array
{
    $payload = read_json_file_assoc($path);
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    $rows = array_values($items);
    usort($rows, static function ($a, $b) {
        $countDiff = ((int) ($b['count'] ?? $b['rankingCount'] ?? 0)) <=> ((int) ($a['count'] ?? $a['rankingCount'] ?? 0));
        if ($countDiff !== 0) return $countDiff;
        return strcmp((string) ($b['lastSeen'] ?? ''), (string) ($a['lastSeen'] ?? ''));
    });
    return array_slice($rows, 0, $limit);
}

function persisted_location_stats(): array
{
    return sorted_stats_rows(stats_file_path(), 50);
}

function persisted_search_stats(): array
{
    $rows = sorted_stats_rows(stats_search_file_path(), 250);
    $rows = array_values(array_filter($rows, static function ($row): bool {
        return !empty($row['confirmedSearch']) || (($row['source'] ?? '') === 'ranking');
    }));
    return array_slice($rows, 0, 50);
}

admin_require_token_or_session();
$prune = cache_prune(null, 0);
$cache = cache_file_summary();

json_response([
    'ok' => true,
    'generatedAt' => gmdate('c'),
    'csrfToken' => admin_session_csrf_token(),
    'note' => 'Le località consultate e le query di ricerca includono solo richieste ranking valide. Le battute autocomplete non vengono conteggiate.',
    'topRankingLocations' => persisted_location_stats(),
    'topSearchQueries' => persisted_search_stats(),
    'cache' => $cache['summary'],
    'providers' => overpass_pool()->diagnostics(),
    'overpassCache' => overpass_pool()->cacheDiagnostics(),
    'weatherProviders' => provider_metrics_read(),
    'prune' => $prune,
    'geocodeQueriesFromCache' => $cache['geocodeQueriesFromCache'],
]);
