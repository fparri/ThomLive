<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
cache_maybe_prune();

$q = trim((string) ($_GET['q'] ?? ''));
$limit = request_int('limit', 5);
$limit = max(1, min(10, $limit));

if (strlen($q) < 2) {
    json_response([
        'ok' => true,
        'query' => $q,
        'results' => [],
    ]);
}

$cacheKey = 'openmeteo-geocode:' . normalize_text_key($q) . ':limit:' . $limit;
$cached = cache_get($cacheKey, GEOCODE_CACHE_TTL);
if ($cached !== null) {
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
    api_error('Geocoding Open-Meteo non disponibile: ' . $e->getMessage(), 502);
}

$rows = is_array($payload['results'] ?? null) ? $payload['results'] : [];
$results = [];

foreach ($rows as $row) {
    if (!isset($row['latitude'], $row['longitude'], $row['name'])) {
        continue;
    }

    $name = (string) $row['name'];
    $admin1 = $row['admin1'] ?? null;
    $admin2 = $row['admin2'] ?? null;
    $country = $row['country_code'] ?? ($row['country'] ?? null);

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
        'timezone' => $row['timezone'] ?? null,
        'source' => 'Open-Meteo Geocoding',
    ];
}

$response = [
    'ok' => true,
    'query' => $q,
    'results' => $results,
    'cache' => 'miss',
];

cache_set($cacheKey, $response);
json_response($response);
