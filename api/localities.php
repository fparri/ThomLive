<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/localities.php';
enforce_request_method('GET');
rate_limit_or_error('localities', 20, 600);
cache_maybe_prune();

$centerLat = request_float('lat');
$centerLon = request_float('lon');
$centerName = request_text('name', 'Comune selezionato', 120, 0);
$osmId = request_text('osmId', '', 80, 0);
$osmRef = parse_osm_ref($osmId);
$centerComfortScore = optional_request_float('centerComfortScore');
$centerThom = optional_request_float('centerThom');
$centerTempC = optional_request_float('centerTempC');
$centerElevation = optional_request_float('centerElevation');
$centerBest24hScore = optional_request_float('centerBest24hScore');
$mode = locality_request_mode();
$includeHourly = $mode === 'best-24h';
$baseline = [
    'comfortScore' => $centerComfortScore,
    'thom' => $centerThom,
    'tempC' => $centerTempC,
    'elevation' => $centerElevation,
    'best24hScore' => $centerBest24hScore,
];
if (!is_valid_public_coordinate($centerLat, $centerLon)) {
    api_error('Coordinate non valide.', 422);
}

$placesCacheKey = implode(':', [
    'localities-v2-boundary',
    $osmRef['ref'] ?? ('point:' . round($centerLat, 3) . ':' . round($centerLon, 3)),
    normalize_text_key($centerName),
    'place-village-hamlet-locality-isolated',
]);

$placesCache = 'miss';
$places = cache_get($placesCacheKey, PLACES_CACHE_TTL);

if ($places === null) {
    try {
        $places = load_localities_from_overpass($centerLat, $centerLon, $centerName, $osmRef);
        $placesCache = overpass_last_cache() === 'stale' ? 'stale' : (overpass_last_cache() === 'fresh' ? 'hit' : 'miss');
        if (overpass_last_cache() === 'live') cache_set($placesCacheKey, $places);
    } catch (Throwable $e) {
        $stalePlaces = cache_get_stale($placesCacheKey, PLACES_PRUNE_MAX_AGE);
        if ($stalePlaces !== null) {
            $places = $stalePlaces;
            $placesCache = 'stale';
        } else {
            api_error('Frazioni temporaneamente non disponibili.', 503, ['code'=>'geography_unavailable']);
        }
    }
} else {
    $placesCache = 'hit';
}

$totalPlacesFound = count($places);

if (count($places) === 0) {
    json_response([
        'ok' => true,
        'center' => [
            'name' => $centerName,
            'lat' => round_coord($centerLat),
            'lon' => round_coord($centerLon),
        ],
        'scope' => 'municipality',
        'localities' => [],
        'meta' => [
            'reason' => 'no_osm_places',
            'message' => 'OSM non contiene zone o località mappate per questo comune.',
            'scopeLabel' => 'nel comune',
            'municipalityOsmId' => $osmRef['ref'] ?? null,
            'placesCache' => $placesCache,
            'totalPlacesFound' => $totalPlacesFound,
            'placesUsed' => 0,
            'mode' => $mode,
            'filter' => $mode === 'best-24h' ? 'best24h_equal_or_better_than_municipality' : ($mode === 'good-now' ? 'good_now_equal_or_better_than_municipality' : 'current_equal_or_better_than_municipality'),
            'centerBaseline' => $baseline,
            'dataFreshness' => $placesCache === 'stale' ? 'stale' : 'fresh',
        ],
    ]);
}

$weatherResult = fetch_localities_weather_many($places, $includeHourly);
$weatherByPlaceId = $weatherResult['weatherByPlaceId'];
$localities = [];
$weatherValidCount = 0;
$filteredOutWorse = 0;

foreach ($places as $place) {
    if (!isset($weatherByPlaceId[$place['id']])) {
        continue;
    }

    $weather = $weatherByPlaceId[$place['id']];
    $thom = isset($weather['thom']) ? (float) $weather['thom'] : thom_index((float) $weather['tempC'], (float) $weather['humidity']);
    $comfortBreakdown = is_array($weather['comfortBreakdown'] ?? null)
        ? $weather['comfortBreakdown']
        : app_comfort_breakdown($thom, $weather['apparentTempC'] ?? null, $weather['windSpeed'] ?? null, $weather['cloudCover'] ?? null);
    $score = (int) ($comfortBreakdown['score'] ?? ($weather['comfortScore'] ?? 0));
    $weatherValidCount++;

    $best24h = is_array($weather['best24h'] ?? null) ? $weather['best24h'] : null;
    $best24hScore = isset($weather['best24hScore']) && is_numeric($weather['best24hScore'])
        ? (int) $weather['best24hScore']
        : null;
    $keep = true;

    if ($mode === 'best-24h') {
        if ($best24hScore === null) {
            $keep = false;
        } elseif ($baseline['best24hScore'] !== null && $best24hScore + 0.0001 < (float) $baseline['best24hScore']) {
            $keep = false;
        }
    } else {
        if (localities_has_baseline($baseline) && !locality_is_equal_or_better((float) $score, (float) $thom, $baseline)) {
            $keep = false;
        }
        if ($mode === 'good-now') {
            $threshold = defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9;
            if ($thom >= $threshold) {
                $keep = false;
            }
        }
    }

    if (!$keep) {
        $filteredOutWorse++;
        continue;
    }

    $elevation = $place['elevation'] ?? ($weather['elevation'] ?? null);

    $localities[] = [
        'id' => $place['id'],
        'name' => $place['name'],
        'lat' => $place['lat'],
        'lon' => $place['lon'],
        'placeType' => $place['placeType'],
        'parentName' => $place['parentName'] ?? null,
        'population' => $place['population'] ?? null,
        'distanceKm' => $place['distanceKm'],
        'elevation' => $elevation,
        'tempC' => $weather['tempC'],
        'humidity' => $weather['humidity'],
        'windSpeed' => $weather['windSpeed'] ?? null,
        'cloudCover' => $weather['cloudCover'] ?? null,
        'precipitation' => $weather['precipitation'] ?? null,
        'weatherDescription' => $weather['description'],
        'weatherCode' => $weather['weatherCode'] ?? null,
        'weatherTime' => $weather['time'] ?? null,
        'weatherDt' => $weather['dt'] ?? null,
        'weatherCache' => $weather['cache'] ?? 'unknown',
        'apparentTempC' => $weather['apparentTempC'] ?? null,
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
        'delta' => [
            'tempC' => locality_delta(isset($weather['tempC']) ? (float) $weather['tempC'] : null, $baseline['tempC']),
            'thom' => locality_delta($thom, $baseline['thom']),
            'comfortScore' => locality_delta((float) $score, $baseline['comfortScore'], 0),
            'best24hScore' => locality_delta($best24hScore !== null ? (float) $best24hScore : null, $baseline['best24hScore'], 0),
            'elevation' => locality_delta($elevation !== null ? (float) $elevation : null, $baseline['elevation'], 0),
        ],
    ];
}

if (count($localities) === 0) {
    if ($weatherValidCount > 0) {
        json_response([
            'ok' => true,
            'center' => [
                'name' => $centerName,
                'lat' => round_coord($centerLat),
                'lon' => round_coord($centerLon),
            ],
            'scope' => 'municipality',
            'localities' => [],
            'meta' => [
                'reason' => $mode === 'best-24h' ? 'no_better_24h_localities' : ($mode === 'good-now' ? 'no_good_now_localities' : 'no_better_localities'),
                'message' => $mode === 'best-24h'
                    ? 'Ho trovato località nel comune, ma nessuna ha uno score 24h uguale o migliore del comune selezionato.'
                    : ($mode === 'good-now'
                        ? 'Ho trovato località nel comune, ma nessuna è buona ora e almeno pari al comune selezionato.'
                        : 'Ho trovato località nel comune, ma nessuna è uguale o migliore del comune selezionato con il meteo attuale.'),
                'generatedAt' => gmdate('c'),
                'placesCache' => $placesCache,
                'weatherCacheTtlSeconds' => WEATHER_CACHE_TTL,
                'placesCacheTtlSeconds' => PLACES_CACHE_TTL,
                'totalPlacesFound' => $totalPlacesFound,
                'placesUsed' => count($places),
                'weatherValidCount' => $weatherValidCount,
                'filteredOutWorse' => $filteredOutWorse,
                'rankingCount' => 0,
                'scopeLabel' => 'nel comune',
                'municipalityOsmId' => $osmRef['ref'] ?? null,
                'mode' => $mode,
                'filter' => $mode === 'best-24h' ? 'best24h_equal_or_better_than_municipality' : ($mode === 'good-now' ? 'good_now_equal_or_better_than_municipality' : 'current_equal_or_better_than_municipality'),
                'centerBaseline' => $baseline,
                'dataFreshness' => ($placesCache === 'stale' || (($weatherResult['cacheStale'] ?? 0) > 0)) ? 'stale' : 'fresh',
                'weatherErrors' => array_slice($weatherResult['errors'], 0, 10),
            ],
        ]);
    }

    $firstError = $weatherResult['errors'][0]['message'] ?? 'Nessun dato meteo valido.';
    api_error('Meteo Open-Meteo non disponibile per le località: ' . $firstError, 502, [
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 5),
    ]);
}

usort($localities, static function ($a, $b) use ($mode) {
    if ($mode === 'best-24h') {
        $scoreDiff = ((int) ($b['best24hScore'] ?? 0)) <=> ((int) ($a['best24hScore'] ?? 0));
        if ($scoreDiff !== 0) return $scoreDiff;
        $hoursDiff = ((int) ($b['goodHours24h'] ?? 0)) <=> ((int) ($a['goodHours24h'] ?? 0));
        if ($hoursDiff !== 0) return $hoursDiff;
        $stabilityDiff = ((int) ($b['worstComfortScore24h'] ?? 0)) <=> ((int) ($a['worstComfortScore24h'] ?? 0));
        if ($stabilityDiff !== 0) return $stabilityDiff;
    } else {
        $scoreDiff = ((int) ($b['comfortScore'] ?? 0)) <=> ((int) ($a['comfortScore'] ?? 0));
        if ($scoreDiff !== 0) return $scoreDiff;
        $thomDiff = ((float) ($a['thom'] ?? 99)) <=> ((float) ($b['thom'] ?? 99));
        if ($thomDiff !== 0) return $thomDiff;
    }

    return ((float) ($a['distanceKm'] ?? 999)) <=> ((float) ($b['distanceKm'] ?? 999));
});

json_response([
    'ok' => true,
    'center' => [
        'name' => $centerName,
        'lat' => round_coord($centerLat),
        'lon' => round_coord($centerLon),
    ],
    'scope' => 'municipality',
    'localities' => $localities,
    'meta' => [
        'generatedAt' => gmdate('c'),
        'placesCache' => $placesCache,
        'weatherCacheTtlSeconds' => WEATHER_CACHE_TTL,
        'placesCacheTtlSeconds' => PLACES_CACHE_TTL,
        'totalPlacesFound' => $totalPlacesFound,
        'placesUsed' => count($places),
        'weatherValidCount' => $weatherValidCount,
        'filteredOutWorse' => $filteredOutWorse,
        'rankingCount' => count($localities),
        'scopeLabel' => 'nel comune',
        'municipalityOsmId' => $osmRef['ref'] ?? null,
        'mode' => $mode,
        'filter' => $mode === 'best-24h' ? 'best24h_equal_or_better_than_municipality' : ($mode === 'good-now' ? 'good_now_equal_or_better_than_municipality' : 'current_equal_or_better_than_municipality'),
        'centerBaseline' => $baseline,
        'sort' => $mode === 'best-24h' ? 'best24h_score_desc_good_hours_desc_stability_desc_distance_asc' : 'comfort_score_desc_thom_asc_distance_asc',
        'truncated' => false,
        'truncationMessage' => null,
        'weatherRequestedLive' => $weatherResult['requestedLive'],
        'weatherCacheHits' => $weatherResult['cacheHits'],
        'weatherCacheStale' => $weatherResult['cacheStale'] ?? 0,
        'dataFreshness' => ($placesCache === 'stale' || (($weatherResult['cacheStale'] ?? 0) > 0)) ? 'stale' : 'fresh',
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 10),
        'sources' => [
            'places' => 'OpenStreetMap via Overpass API, place=village|hamlet|locality|isolated_dwelling dentro boundary amministrativa del comune',
            'weather' => $includeHourly ? 'Open-Meteo Forecast API current and next 24 hours' : 'Open-Meteo Forecast API current weather',
        ],
    ],
]);
