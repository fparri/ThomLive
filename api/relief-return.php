<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/relief-return.php';

enforce_request_method('GET');
rate_limit_or_error('relief-return', 36, 60);
cache_maybe_prune();

$lat = request_float('lat');
$lon = request_float('lon');
$name = request_text('name', 'Località', 120, 0);
if (!is_valid_public_coordinate($lat, $lon)) {
    api_error('Coordinate non valide.', 422);
}

$model = defined('OPENMETEO_ENSEMBLE_MODEL') ? (string) OPENMETEO_ENSEMBLE_MODEL : 'icon_seamless_eps';
$forecastHours = defined('RELIEF_RETURN_FORECAST_HOURS') ? (int) RELIEF_RETURN_FORECAST_HOURS : 168;
$skipHours = defined('RELIEF_RETURN_SKIP_HOURS') ? (int) RELIEF_RETURN_SKIP_HOURS : 24;
$minimumHours = defined('RELIEF_RETURN_MIN_CONSECUTIVE_HOURS') ? (int) RELIEF_RETURN_MIN_CONSECUTIVE_HOURS : 2;
$threshold = defined('RELIEF_RETURN_THOM_THRESHOLD') ? (float) RELIEF_RETURN_THOM_THRESHOLD : 21.0;
$clusterHours = defined('RELIEF_RETURN_CLUSTER_HOURS') ? (int) RELIEF_RETURN_CLUSTER_HOURS : 12;
$historyMaxSnapshots = defined('ENSEMBLE_HISTORY_MAX_SNAPSHOTS') ? (int) ENSEMBLE_HISTORY_MAX_SNAPSHOTS : 6;
$historyMaxAge = defined('ENSEMBLE_HISTORY_MAX_AGE') ? (int) ENSEMBLE_HISTORY_MAX_AGE : 60 * 60 * 72;
$cacheTtl = defined('ENSEMBLE_CACHE_TTL') ? (int) ENSEMBLE_CACHE_TTL : 3600;
$staleMaxAge = defined('ENSEMBLE_PRUNE_MAX_AGE') ? (int) ENSEMBLE_PRUNE_MAX_AGE : 43200;

$cacheKey = implode(':', [
    'relief-return-v3',
    round($lat, 3),
    round($lon, 3),
    $model,
    $forecastHours,
    $skipHours,
    $minimumHours,
    number_format($threshold, 1, '.', ''),
    $clusterHours,
]);
$cached = cache_get($cacheKey, $cacheTtl);
if ($cached !== null) {
    json_response(array_merge($cached, ['cache' => 'hit']));
}

$endpoint = defined('OPENMETEO_ENSEMBLE_ENDPOINT')
    ? (string) OPENMETEO_ENSEMBLE_ENDPOINT
    : 'https://ensemble-api.open-meteo.com/v1/ensemble';
$url = $endpoint . '?' . http_build_query([
    'latitude' => number_format($lat, 5, '.', ''),
    'longitude' => number_format($lon, 5, '.', ''),
    'hourly' => 'temperature_2m,relative_humidity_2m',
    'models' => $model,
    'timezone' => 'auto',
    'forecast_hours' => $forecastHours,
    'cell_selection' => 'land',
]);

try {
    $decoded = http_get_json($url, 25);
    $summary = relief_return_summarize($decoded, $threshold, $minimumHours, $skipHours, $clusterHours);
    if (($summary['totalMembers'] ?? 0) < 1) {
        throw new RuntimeException('Nessun membro ensemble disponibile nella risposta.');
    }
} catch (Throwable $e) {
    $stale = cache_get_stale($cacheKey, $staleMaxAge);
    if ($stale !== null) {
        json_response(array_merge($stale, [
            'cache' => 'stale',
            'warning' => 'Previsione ensemble live non disponibile: uso una stima salvata.',
        ]));
    }
    api_error('Previsione ensemble non disponibile: ' . $e->getMessage(), 502);
}

$generatedAt = gmdate('c');
$historyKey = implode(':', [
    'evidence-v2',
    round($lat, 3),
    round($lon, 3),
    $model,
    $forecastHours,
    $skipHours,
    $minimumHours,
    number_format($threshold, 1, '.', ''),
    $clusterHours,
]);
$history = relief_return_history_update(
    $historyKey,
    relief_return_snapshot($summary, $generatedAt) + ['evidence'=>ensemble_history_evidence($decoded,$threshold,$skipHours)],
    $historyMaxSnapshots,
    $historyMaxAge
);
$trend = ensemble_history_public_trend($history,$minimumHours,$clusterHours);
$trend['lastDistinctAt'] = $history[count($history)-1]['generatedAt'] ?? $generatedAt;

$response = [
    'ok' => true,
    'cache' => 'miss',
    'generatedAt' => $generatedAt,
    'place' => [
        'name' => $name,
        'lat' => round_coord($lat),
        'lon' => round_coord($lon),
    ],
    'trend' => $trend,
    'ensemble' => array_merge($summary, [
        'model' => $model,
        'modelLabel' => 'DWD ICON EPS seamless',
    ]),
    'source' => 'Open-Meteo Ensemble API',
];
cache_set($cacheKey, $response);
json_response($response);
