<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
enforce_request_method('GET');
rate_limit_or_error('geocode', 120, 60);
cache_maybe_prune();

$q = request_text('q', '', 80, 0);
$limit = request_int('limit', 5);
$limit = max(1, min(10, $limit));

$minQueryLength = defined('GEOCODE_MIN_QUERY_LENGTH') ? (int) GEOCODE_MIN_QUERY_LENGTH : 3;
if (string_length_compat($q) < $minQueryLength) {
    json_response([
        'ok' => true,
        'query' => $q,
        'results' => [],
    ]);
}

$cacheKey = 'openmeteo-geocode:' . normalize_text_key($q) . ':limit:' . $limit;
$cached = cache_get($cacheKey, GEOCODE_CACHE_TTL);
if ($cached !== null) {
    $cachedResults = is_array($cached['results'] ?? null) ? $cached['results'] : [];
    stats_record_geocode_query($q, $limit, count($cachedResults));
    json_response(array_merge($cached, ['cache' => 'hit']));
}

$url = OPENMETEO_GEO_ENDPOINT . '?' . http_build_query([
    'name' => $q,
    'count' => $limit,
    'language' => 'it',
    'format' => 'json',
]);

try {
    $payload = http_get_json($url, 12);
} catch (Throwable $e) {
    $stale = cache_get_stale($cacheKey, GEOCODE_PRUNE_MAX_AGE);
    if ($stale !== null) {
        $staleResults = is_array($stale['results'] ?? null) ? $stale['results'] : [];
        stats_record_geocode_query($q, $limit, count($staleResults));
        json_response(array_merge($stale, ['cache' => 'stale', 'warning' => 'Geocoding live non disponibile: uso cache scaduta.']));
    }
    api_error('Geocoding Open-Meteo non disponibile: ' . $e->getMessage(), 502);
}

$rows = is_array($payload['results'] ?? null) ? $payload['results'] : [];
$results = [];

foreach ($rows as $row) {
    if (!isset($row['latitude'], $row['longitude'], $row['name'])) {
        continue;
    }

    $name = limit_text((string) $row['name'], 100);
    $admin1 = isset($row['admin1']) ? limit_text((string) $row['admin1'], 100) : null;
    $admin2 = isset($row['admin2']) ? limit_text((string) $row['admin2'], 100) : null;
    $country = isset($row['country_code']) ? limit_text((string) $row['country_code'], 12) : (isset($row['country']) ? limit_text((string) $row['country'], 80) : null);

    $labelParts = array_values(array_filter([$name, $admin2, $admin1, $country], static fn($v) => $v !== null && $v !== ''));

    $results[] = [
        'id' => isset($row['id']) ? (string) $row['id'] : sha1($name . $row['latitude'] . $row['longitude']),
        'name' => $name,
        'label' => implode(', ', array_unique($labelParts)),
        'lat' => round_coord((float) $row['latitude']),
        'lon' => round_coord((float) $row['longitude']),
        'state' => $admin1,
        'province' => $admin2,
        'country' => $country,
        'population' => isset($row['population']) && is_numeric($row['population']) ? (int) $row['population'] : null,
        'timezone' => isset($row['timezone']) ? limit_text((string) $row['timezone'], 80) : null,
        'source' => 'Open-Meteo Geocoding',
    ];
}

$response = [
    'ok' => true,
    'query' => $q,
    'results' => $results,
    'cache' => 'miss',
];

stats_record_geocode_query($q, $limit, count($results));
cache_set($cacheKey, $response);
json_response($response);
