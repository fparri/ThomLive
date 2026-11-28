<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/geographic-cache.php';
enforce_request_method('GET');
rate_limit_or_error('ranking', 30, 600);

cache_maybe_prune();

require_once __DIR__ . '/lib/municipalities.php';
require_once __DIR__ . '/lib/ranking-weather.php';

$centerLat = request_float('lat');
$centerLon = request_float('lon');
$radiusKm = request_float('radiusKm', (float) DEFAULT_RADIUS_KM);
$radiusKm = clamp_float($radiusKm, 5.0, 70.0);
$maxPlaces = request_int('maxPlaces', MAX_WEATHER_PLACES);
$maxPlaces = max(10, min(MAX_WEATHER_PLACES, $maxPlaces));
$centerLabel = request_text('label', 'Località selezionata', 120, 0);
$centerName = request_text('name', '', 80, 0);
$source = request_text('source', '', 32, 0);
if ($centerName === '') {
    $centerName = trim(strtok($centerLabel, ',') ?: $centerLabel);
}

if (!is_valid_public_coordinate($centerLat, $centerLon)) {
    api_error('Coordinate non valide.', 422);
}

$placesCacheKey = implode(':', [
    'municipalities-v2-representative-centres',
    round($centerLat, 3),
    round($centerLon, 3),
    round($radiusKm, 1),
    'admin-level-8',
]);

try {
    [$places, $placesCache] = geographic_radius_load('municipalities', $centerLat, $centerLon, $radiusKm, static fn() => load_places_from_overpass($centerLat, $centerLon, $radiusKm));
} catch (Throwable $e) {
    $places = cache_get_stale($placesCacheKey, PLACES_PRUNE_MAX_AGE);
    if ($places === null) api_error('Classifica geografica temporaneamente non disponibile.', 503, ['code'=>'geography_unavailable']);
    $places = geographic_radius_filter($places, $centerLat, $centerLon, $radiusKm);
    $placesCache = 'stale';
}

$totalPlacesFound = count($places);
$places = array_slice($places, 0, $maxPlaces);

if (count($places) === 0) {
    json_response([
        'ok' => true,
        'center' => [
            'label' => $centerLabel,
            'name' => $centerName,
            'lat' => round_coord($centerLat),
            'lon' => round_coord($centerLon),
        ],
        'radiusKm' => $radiusKm,
        'ranking' => [],
        'meta' => [
            'message' => 'Nessun comune OSM trovato nel raggio selezionato.',
            'placesCache' => $placesCache,
            'totalPlacesFound' => $totalPlacesFound,
            'placesUsed' => 0,
            'dataFreshness' => $placesCache === 'stale' ? 'stale' : 'fresh',
        ],
    ]);
}

$weatherResult = fetch_weather_many($places);
$weatherByPlaceId = $weatherResult['weatherByPlaceId'];
$ranking = [];

foreach ($places as $place) {
    if (!isset($weatherByPlaceId[$place['id']])) {
        continue;
    }

    $weather = $weatherByPlaceId[$place['id']];
    $thom = isset($weather['thom']) ? (float) $weather['thom'] : thom_index((float) $weather['tempC'], (float) $weather['humidity']);
    $level = is_array($weather['level'] ?? null) ? $weather['level'] : thom_level($thom);
    $comfortBreakdown = is_array($weather['comfortBreakdown'] ?? null)
        ? $weather['comfortBreakdown']
        : app_comfort_breakdown($thom, $weather['apparentTempC'] ?? null, $weather['windSpeed'] ?? null, $weather['cloudCover'] ?? null, null);
    $best24h = is_array($weather['best24h'] ?? null) ? $weather['best24h'] : null;
    if ($best24h !== null && !is_array($best24h['breakdown'] ?? null)
        && isset($best24h['avgComfortScore'], $best24h['goodHours'], $best24h['hours'], $best24h['worstComfortScore'])) {
        $best24h['breakdown'] = comfort_24h_breakdown(
            (float) $best24h['avgComfortScore'],
            (int) $best24h['goodHours'],
            (int) $best24h['hours'],
            (float) $best24h['worstComfortScore']
        );
    }

    $ranking[] = [
        'id' => $place['id'],
        'name' => $place['name'],
        'lat' => $place['lat'],
        'lon' => $place['lon'],
        'placeType' => $place['placeType'],
        'population' => $place['population'],
        'distanceKm' => $place['distanceKm'],
        'coordinateSource' => $place['coordinateSource'] ?? 'boundary_center',
        'tempC' => $weather['tempC'],
        'humidity' => $weather['humidity'],
        'pressure' => $weather['pressure'],
        'windSpeed' => $weather['windSpeed'],
        'cloudCover' => $weather['cloudCover'] ?? null,
        'precipitation' => $weather['precipitation'] ?? null,
        'weatherDescription' => $weather['description'],
        'weatherIcon' => $weather['icon'],
        'weatherCode' => $weather['weatherCode'] ?? null,
        'weatherTime' => $weather['time'] ?? null,
        'apparentTempC' => $weather['apparentTempC'] ?? null,
        'weatherDt' => $weather['dt'],
        'weatherCache' => $weather['cache'] ?? 'unknown',
        'thom' => round($thom, 1),
        'level' => $level,
        'comfortScore' => (int) ($comfortBreakdown['score'] ?? ($weather['comfortScore'] ?? 0)),
        'comfortLabel' => $weather['comfortLabel'] ?? null,
        'comfortBreakdown' => $comfortBreakdown,
        'hourly' => array_slice(is_array($weather['hourly'] ?? null) ? $weather['hourly'] : [], 0, 1),
        'bestWindow' => $weather['bestWindow'] ?? null,
        'goodWindows' => is_array($weather['goodWindows'] ?? null) ? $weather['goodWindows'] : [],
        'goodHours' => isset($weather['goodHours']) ? (int) $weather['goodHours'] : 0,
        'goodThreshold' => isset($weather['goodThreshold']) ? (float) $weather['goodThreshold'] : (defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9),
        'best24h' => $best24h,
        'best24hScore' => isset($best24h['score']) ? (int) $best24h['score'] : null,
        'best24hBreakdown' => is_array($best24h['breakdown'] ?? null) ? $best24h['breakdown'] : null,
        'worstWindow' => $weather['worstWindow'] ?? null,
        'alerts' => array_slice(is_array($weather['alerts'] ?? null) ? $weather['alerts'] : [], 0, 3),
    ];
}

if (count($ranking) > 0) {
    foreach ($ranking as &$place) {
        $place['heatResilienceScore'] = (int) ($place['comfortScore'] ?? 0);
    }
    unset($place);
}

if (count($ranking) === 0) {
    $firstError = $weatherResult['errors'][0]['message'] ?? 'Nessun dato meteo valido.';
    api_error('Meteo Open-Meteo non disponibile: ' . $firstError, 502, [
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 5),
    ]);
}

$heatRiskRanking = $ranking;
usort($heatRiskRanking, static function ($a, $b) {
    $thomDiff = ((float) ($b['thom'] ?? 0)) <=> ((float) ($a['thom'] ?? 0));
    if ($thomDiff !== 0) return $thomDiff;
    return ((float) ($a['distanceKm'] ?? 999)) <=> ((float) ($b['distanceKm'] ?? 999));
});

$comfortRanking = $ranking;
usort($comfortRanking, static function ($a, $b) {
    $scoreDiff = ((int) ($b['comfortScore'] ?? 0)) <=> ((int) ($a['comfortScore'] ?? 0));
    if ($scoreDiff !== 0) return $scoreDiff;

    $thomDiff = ((float) ($a['thom'] ?? 99)) <=> ((float) ($b['thom'] ?? 99));
    if ($thomDiff !== 0) return $thomDiff;

    return ((float) ($a['distanceKm'] ?? 999)) <=> ((float) ($b['distanceKm'] ?? 999));
});

// La risposta principale è ordinata per utilità durante un'ondata di calore:
// prima i luoghi dove il caldo pesa meno, non i picchi peggiori dell'area.
$ranking = $comfortRanking;
stats_record_location('ranking', $centerLabel, $centerLat, $centerLon, [
    'name' => $centerName,
    'radiusKm' => $radiusKm,
    'source' => $source,
    'placesUsed' => count($places),
    'rankingCount' => count($ranking),
]);
stats_record_geocode_query($centerLabel, 0, count($ranking), true);

json_response([
    'ok' => true,
    'center' => [
        'label' => $centerLabel,
        'name' => $centerName,
        'lat' => round_coord($centerLat),
        'lon' => round_coord($centerLon),
    ],
    'radiusKm' => $radiusKm,
    'ranking' => $ranking,
    'comfortRanking' => array_slice($comfortRanking, 0, 12),
    'heatRiskRanking' => array_slice($heatRiskRanking, 0, 12),
    'meta' => [
        'generatedAt' => gmdate('c'),
        'placesCache' => $placesCache,
        'weatherCacheTtlSeconds' => WEATHER_CACHE_TTL,
        'placesCacheTtlSeconds' => PLACES_CACHE_TTL,
        'onlyMunicipalities' => true,
        'totalPlacesFound' => $totalPlacesFound,
        'placesUsed' => count($places),
        'rankingCount' => count($ranking),
        'sort' => 'heat_resilience_desc',
        'truncated' => $totalPlacesFound > count($places),
        'truncationMessage' => $totalPlacesFound > count($places) ? 'Classifica anticaldo calcolata sui primi ' . count($places) . ' comuni più vicini su ' . $totalPlacesFound . ' trovati nel raggio.' : null,
        'weatherRequestedLive' => $weatherResult['requestedLive'],
        'weatherCacheHits' => $weatherResult['cacheHits'],
        'weatherCacheStale' => $weatherResult['cacheStale'] ?? 0,
        'dataFreshness' => ($placesCache === 'stale' || (($weatherResult['cacheStale'] ?? 0) > 0)) ? 'stale' : 'fresh',
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 10),
        'weatherBatchCount' => $weatherResult['batchCount'] ?? 0,
        'weatherParallelism' => $weatherResult['parallelism'] ?? 1,
        'representativeCoordinates' => true,
        'scoreExplanation' => [
            'available' => true,
            'currentFormulaVersion' => 'thomlive-current-v1',
            'best24hFormulaVersion' => 'thomlive-24h-v1',
        ],
        'sources' => [
            'places' => 'Comuni OpenStreetMap via Overpass API; punto meteo admin_centre quando disponibile, centro boundary come fallback',
            'weather' => 'Open-Meteo Forecast API current and hourly forecast',
        ],
    ],
]);
