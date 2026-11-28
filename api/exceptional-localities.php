<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/geographic-cache.php';
require_once __DIR__ . '/lib/localities.php';

enforce_request_method('POST');
rate_limit_or_error('exceptional-localities', 10, 600);
cache_maybe_prune();

function exceptional_request_payload(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        api_error('Corpo richiesta mancante.', 400);
    }
    if (strlen($raw) > 131072) {
        api_error('Corpo richiesta troppo grande.', 413);
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        api_error('Corpo JSON non valido.', 400);
    }
    return $payload;
}

function exceptional_payload_float(array $payload, string $key): float
{
    if (!array_key_exists($key, $payload) || !is_numeric($payload[$key])) {
        api_error("Parametro non valido: {$key}", 422);
    }
    return (float) $payload[$key];
}

function exceptional_payload_text(array $payload, string $key, string $default = '', int $maxLength = 120): string
{
    $value = normalize_request_text((string) ($payload[$key] ?? $default));
    return limit_text($value, $maxLength);
}

function normalize_exceptional_municipalities($input): array
{
    if (!is_array($input)) return [];
    $result = [];
    foreach (array_slice($input, 0, MAX_WEATHER_PLACES) as $row) {
        if (!is_array($row) || !isset($row['lat'], $row['lon']) || !is_numeric($row['lat']) || !is_numeric($row['lon'])) continue;
        $lat = (float) $row['lat'];
        $lon = (float) $row['lon'];
        if (!is_valid_public_coordinate($lat, $lon)) continue;
        $name = limit_text(normalize_request_text((string) ($row['name'] ?? '')), 120);
        if ($name === '') continue;
        $result[] = [
            'id' => limit_text(normalize_request_text((string) ($row['id'] ?? '')), 80),
            'name' => $name,
            'lat' => round_coord($lat),
            'lon' => round_coord($lon),
        ];
    }
    return $result;
}

function match_exceptional_municipality_hint(string $hint, array $municipalities): ?array
{
    $hintKey = normalize_text_key($hint);
    if ($hintKey === '') return null;
    $strippedHint = preg_replace('/^(comune|municipality|municipio|commune|gemeinde|dimos)( di| of| de| von)? /u', '', $hintKey) ?? $hintKey;
    foreach ($municipalities as $municipality) {
        $nameKey = normalize_text_key((string) ($municipality['name'] ?? ''));
        if ($nameKey !== '' && ($nameKey === $hintKey || $nameKey === $strippedHint)) {
            return $municipality;
        }
    }
    return null;
}

function exceptional_is_municipality_center(array $place, array $municipalities): bool
{
    $placeName = normalize_text_key((string) ($place['name'] ?? ''));
    if ($placeName === '' || !isset($place['lat'], $place['lon'])) return false;
    foreach ($municipalities as $municipality) {
        if (normalize_text_key((string) ($municipality['name'] ?? '')) !== $placeName) continue;
        $distance = haversine_km(
            (float) $place['lat'],
            (float) $place['lon'],
            (float) $municipality['lat'],
            (float) $municipality['lon']
        );
        if ($distance < 3.0) return true;
    }
    return false;
}

$payload = exceptional_request_payload();
$centerLat = exceptional_payload_float($payload, 'lat');
$centerLon = exceptional_payload_float($payload, 'lon');
$radiusKm = clamp_float(exceptional_payload_float($payload, 'radiusKm'), 5.0, 70.0);
$baselineScore = clamp_float(exceptional_payload_float($payload, 'baselineScore'), 0.0, 100.0);
$baselineName = exceptional_payload_text($payload, 'baselineName', 'Miglior comune', 120);
$mode = exceptional_payload_text($payload, 'mode', 'all', 24);
if (!in_array($mode, ['all', 'good-now', 'best-24h'], true)) $mode = 'all';
$municipalities = normalize_exceptional_municipalities($payload['municipalities'] ?? []);

if (!is_valid_public_coordinate($centerLat, $centerLon)) {
    api_error('Coordinate non valide.', 422);
}

$minimumDelta = defined('EXCEPTIONAL_LOCALITY_MIN_SCORE_DELTA') ? (float) EXCEPTIONAL_LOCALITY_MIN_SCORE_DELTA : 10.0;
$maxResults = defined('EXCEPTIONAL_LOCALITY_MAX_RESULTS') ? (int) EXCEPTIONAL_LOCALITY_MAX_RESULTS : 3;
$maxPerMunicipality = defined('EXCEPTIONAL_LOCALITY_MAX_PER_MUNICIPALITY') ? (int) EXCEPTIONAL_LOCALITY_MAX_PER_MUNICIPALITY : 2;
$nearDuplicateKm = defined('EXCEPTIONAL_LOCALITY_NEAR_DUPLICATE_KM') ? (float) EXCEPTIONAL_LOCALITY_NEAR_DUPLICATE_KM : 1.0;
$candidateLimit = defined('EXCEPTIONAL_LOCALITY_CANDIDATE_LIMIT') ? (int) EXCEPTIONAL_LOCALITY_CANDIDATE_LIMIT : 180;

if ($baselineScore + $minimumDelta > 100.0001) {
    json_response([
        'ok' => true,
        'localities' => [],
        'meta' => [
            'reason' => 'threshold_above_score_ceiling',
            'mode' => $mode,
            'baselineScore' => $baselineScore,
            'baselineName' => $baselineName,
            'minimumDelta' => $minimumDelta,
            'thresholdScore' => $baselineScore + $minimumDelta,
            'generatedAt' => gmdate('c'),
        ],
    ]);
}

$placesCacheKey = implode(':', [
    'exceptional-localities-v2-near-dedupe',
    round($centerLat, 3),
    round($centerLon, 3),
    round($radiusKm, 1),
    locality_place_types_regex(),
]);
try {
    [$places, $placesCache] = geographic_radius_load('localities', $centerLat, $centerLon, $radiusKm, static fn() => load_localities_from_radius_overpass($centerLat, $centerLon, $radiusKm));
} catch (Throwable $e) {
    $places = cache_get_stale($placesCacheKey, PLACES_PRUNE_MAX_AGE);
    if ($places === null) api_error('Classifica geografica temporaneamente non disponibile.', 503, ['code'=>'geography_unavailable']);
    $places = geographic_radius_filter($places, $centerLat, $centerLon, $radiusKm);
    $placesCache = 'stale';
}

$totalPlacesFound = count($places);
$placesBeforeCenterFilter = count($places);
$places = array_values(array_filter($places, static fn(array $place): bool => !exceptional_is_municipality_center($place, $municipalities)));
$filteredMunicipalityCenters = $placesBeforeCenterFilter - count($places);
$places = select_exceptional_locality_candidate_pool($places, $candidateLimit);
$includeHourly = $mode === 'best-24h';
$weatherResult = fetch_localities_weather_many($places, $includeHourly);
$rows = [];

foreach ($places as $place) {
    $weather = $weatherResult['weatherByPlaceId'][$place['id']] ?? null;
    if (!is_array($weather)) continue;

    $thom = isset($weather['thom']) && is_numeric($weather['thom'])
        ? (float) $weather['thom']
        : thom_index((float) $weather['tempC'], (float) $weather['humidity']);
    $comfortBreakdown = is_array($weather['comfortBreakdown'] ?? null)
        ? $weather['comfortBreakdown']
        : app_comfort_breakdown($thom, $weather['apparentTempC'] ?? null, $weather['windSpeed'] ?? null, $weather['cloudCover'] ?? null);
    $score = (int) ($comfortBreakdown['score'] ?? ($weather['comfortScore'] ?? 0));
    $best24h = is_array($weather['best24h'] ?? null) ? $weather['best24h'] : null;
    $best24hScore = isset($weather['best24hScore']) && is_numeric($weather['best24hScore']) ? (int) $weather['best24hScore'] : null;

    $nearestMunicipality = nearest_municipality_for_locality($place, $municipalities);
    $parentHint = limit_text(normalize_request_text((string) ($place['parentHint'] ?? '')), 120);
    $hintMunicipality = $parentHint !== '' ? match_exceptional_municipality_hint($parentHint, $municipalities) : null;
    $resolvedMunicipality = $hintMunicipality ?? $nearestMunicipality;
    $parentName = (string) ($resolvedMunicipality['name'] ?? '');
    $parentSource = $hintMunicipality !== null ? 'osm_tag' : ($nearestMunicipality !== null ? 'nearest_municipality' : 'unknown');
    $elevation = $place['elevation'] ?? ($weather['elevation'] ?? null);

    $rows[] = [
        'id' => $place['id'],
        'name' => $place['name'],
        'lat' => $place['lat'],
        'lon' => $place['lon'],
        'placeType' => $place['placeType'],
        'parentName' => $parentName !== '' ? $parentName : null,
        'parentSource' => $parentSource,
        'parentDistanceKm' => $resolvedMunicipality['distanceKm'] ?? ($nearestMunicipality['distanceKm'] ?? null),
        'municipalityOsmId' => $resolvedMunicipality['id'] ?? null,
        'population' => $place['population'] ?? null,
        'distanceKm' => $place['distanceKm'],
        'elevation' => $elevation,
        'tempC' => $weather['tempC'],
        'humidity' => $weather['humidity'],
        'apparentTempC' => $weather['apparentTempC'] ?? null,
        'windSpeed' => $weather['windSpeed'] ?? null,
        'cloudCover' => $weather['cloudCover'] ?? null,
        'precipitation' => $weather['precipitation'] ?? null,
        'weatherDescription' => $weather['description'] ?? null,
        'weatherCode' => $weather['weatherCode'] ?? null,
        'weatherTime' => $weather['time'] ?? null,
        'weatherDt' => $weather['dt'] ?? null,
        'weatherCache' => $weather['cache'] ?? 'unknown',
        'thom' => round($thom, 1),
        'level' => is_array($weather['level'] ?? null) ? $weather['level'] : thom_level($thom),
        'comfortScore' => $score,
        'heatResilienceScore' => $score,
        'comfortLabel' => $weather['comfortLabel'] ?? app_comfort_label($score),
        'comfortBreakdown' => $comfortBreakdown,
        'best24h' => $best24h,
        'best24hScore' => $best24hScore,
        'best24hBreakdown' => is_array($best24h['breakdown'] ?? null) ? $best24h['breakdown'] : ($weather['best24hBreakdown'] ?? null),
        'goodHours24h' => is_array($best24h) ? (int) ($best24h['goodHours'] ?? 0) : null,
        'avgThom24h' => is_array($best24h) && isset($best24h['avgThom']) ? (float) $best24h['avgThom'] : null,
        'worstComfortScore24h' => is_array($best24h) && isset($best24h['worstComfortScore']) ? (int) $best24h['worstComfortScore'] : null,
    ];
}

$selected = select_exceptional_localities($rows, $mode, $baselineScore, $minimumDelta, $maxResults, $maxPerMunicipality, $nearDuplicateKm);

json_response([
    'ok' => true,
    'localities' => $selected,
    'meta' => [
        'generatedAt' => gmdate('c'),
        'mode' => $mode,
        'baselineScore' => $baselineScore,
        'baselineName' => $baselineName,
        'minimumDelta' => $minimumDelta,
        'thresholdScore' => $baselineScore + $minimumDelta,
        'maxResults' => $maxResults,
        'maxPerMunicipality' => $maxPerMunicipality,
        'nearDuplicateKm' => $nearDuplicateKm,
        'totalPlacesFound' => $totalPlacesFound,
        'candidatePlacesUsed' => count($places),
        'filteredMunicipalityCenters' => $filteredMunicipalityCenters,
        'weatherValidCount' => count($rows),
        'rankingCount' => count($selected),
        'placesCache' => $placesCache,
        'weatherCacheHits' => $weatherResult['cacheHits'] ?? 0,
        'weatherCacheStale' => $weatherResult['cacheStale'] ?? 0,
        'weatherBatchCount' => $weatherResult['batchCount'] ?? 0,
        'weatherParallelism' => $weatherResult['parallelism'] ?? 1,
        'dataFreshness' => ($placesCache === 'stale' || (($weatherResult['cacheStale'] ?? 0) > 0)) ? 'stale' : 'fresh',
        'parentResolution' => 'OSM municipality tag when available; nearest ranked municipality as explicit fallback',
        'sources' => [
            'places' => 'OpenStreetMap via Overpass API, place=village|hamlet|locality|isolated_dwelling nel raggio della ricerca',
            'weather' => $includeHourly ? 'Open-Meteo current and next 24 hours' : 'Open-Meteo current weather',
        ],
    ],
]);
