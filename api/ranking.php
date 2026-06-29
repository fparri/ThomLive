<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
cache_maybe_prune();

function load_places_from_overpass(float $centerLat, float $centerLon, float $radiusKm): array
{
    // Solo comuni/municipalità: in Italia i comuni sono normalmente boundary=administrative + admin_level=8.
    // Usare le boundary amministrative evita frazioni, quartieri, località minori e place node generici.
    $radiusMeters = (int) round($radiusKm * 1000);
    $lat = number_format($centerLat, 6, '.', '');
    $lon = number_format($centerLon, 6, '.', '');

    $query = <<<OVERPASS
[out:json][timeout:35];
is_in({$lat},{$lon})->.centerAreas;
(
  relation(around:{$radiusMeters},{$lat},{$lon})["boundary"="administrative"]["admin_level"="8"]["name"];
  way(around:{$radiusMeters},{$lat},{$lon})["boundary"="administrative"]["admin_level"="8"]["name"];
  relation(pivot.centerAreas)["boundary"="administrative"]["admin_level"="8"]["name"];
  way(pivot.centerAreas)["boundary"="administrative"]["admin_level"="8"]["name"];
);
out center tags;
OVERPASS;

    $response = http_post_form_json(OVERPASS_ENDPOINT, ['data' => $query], 40);
    $elements = $response['elements'] ?? [];
    if (!is_array($elements)) {
        return [];
    }

    $places = [];
    $seen = [];

    foreach ($elements as $element) {
        $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
        $name = trim((string) ($tags['name'] ?? ''));
        if ($name === '') {
            continue;
        }

        $lat2 = $element['lat'] ?? ($element['center']['lat'] ?? null);
        $lon2 = $element['lon'] ?? ($element['center']['lon'] ?? null);
        if (!is_numeric($lat2) || !is_numeric($lon2)) {
            continue;
        }

        $lat2 = (float) $lat2;
        $lon2 = (float) $lon2;
        $distanceKm = haversine_km($centerLat, $centerLon, $lat2, $lon2);

        // Teniamo solo i comuni il cui centroide OSM ricade nel raggio richiesto.
        if ($distanceKm > $radiusKm) {
            continue;
        }

        $istatCode = (string) ($tags['ref:ISTAT'] ?? $tags['ref:istat'] ?? '');
        $key = $istatCode !== ''
            ? 'istat:' . $istatCode
            : normalize_text_key($name) . ':' . round($lat2, 2) . ':' . round($lon2, 2);

        $candidate = [
            'id' => ($element['type'] ?? 'osm') . ':' . ($element['id'] ?? md5($name . $lat2 . $lon2)),
            'name' => $name,
            'lat' => round_coord($lat2),
            'lon' => round_coord($lon2),
            'placeType' => 'municipality',
            'population' => isset($tags['population']) && is_numeric($tags['population']) ? (int) $tags['population'] : null,
            'distanceKm' => round($distanceKm, 1),
            'adminLevel' => isset($tags['admin_level']) ? (string) $tags['admin_level'] : '8',
            'istatCode' => $istatCode !== '' ? $istatCode : null,
            '_distanceRaw' => $distanceKm,
        ];

        if (!isset($seen[$key])) {
            $seen[$key] = count($places);
            $places[] = $candidate;
            continue;
        }

        $existingIndex = $seen[$key];
        $existing = $places[$existingIndex];

        // Preferiamo le relation rispetto alle way e, a parità, il centroide più vicino.
        $candidateTypePriority = (($element['type'] ?? '') === 'relation') ? 0 : 1;
        $existingTypePriority = substr((string) ($existing['id'] ?? ''), 0, 9) === 'relation:' ? 0 : 1;

        if ($candidateTypePriority < $existingTypePriority || ($candidateTypePriority === $existingTypePriority && $candidate['_distanceRaw'] < $existing['_distanceRaw'])) {
            $places[$existingIndex] = $candidate;
        }
    }

    usort($places, function ($a, $b) {
        return $a['_distanceRaw'] <=> $b['_distanceRaw'];
    });

    foreach ($places as &$place) {
        unset($place['_distanceRaw']);
    }

    return $places;
}


function ensure_center_place(array $places, string $centerLabel, float $centerLat, float $centerLon): array
{
    // Versione solo comuni: non aggiungiamo località artificiali, frazioni o punti generici.
    // Il comune che contiene il centro ricerca viene recuperato direttamente dalla query Overpass con is_in().
    return $places;
}


function weather_cache_key(float $lat, float $lon): string
{
    return 'openmeteo-weather:' . round($lat, 3) . ':' . round($lon, 3);
}

function openmeteo_weather_code_label(?int $code): ?string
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

function normalize_openmeteo_current_payload(array $decoded): ?array
{
    $current = is_array($decoded['current'] ?? null) ? $decoded['current'] : [];
    if (!isset($current['temperature_2m'], $current['relative_humidity_2m'])) {
        return null;
    }

    $weatherCode = isset($current['weather_code']) && is_numeric($current['weather_code']) ? (int) $current['weather_code'] : null;
    $timeString = isset($current['time']) ? (string) $current['time'] : null;

    return [
        'tempC' => round((float) $current['temperature_2m'], 1),
        'humidity' => (int) round((float) $current['relative_humidity_2m']),
        'apparentTempC' => isset($current['apparent_temperature']) ? round((float) $current['apparent_temperature'], 1) : null,
        'pressure' => null,
        'windSpeed' => isset($current['wind_speed_10m']) ? round((float) $current['wind_speed_10m'], 1) : null,
        'description' => openmeteo_weather_code_label($weatherCode),
        'icon' => null,
        'weatherCode' => $weatherCode,
        'dt' => $timeString ? strtotime($timeString) : time(),
        'time' => $timeString,
        'fetchedAt' => time(),
    ];
}

function openmeteo_current_batch_url(array $places): string
{
    $latitudes = [];
    $longitudes = [];

    foreach ($places as $place) {
        $latitudes[] = number_format((float) $place['lat'], 5, '.', '');
        $longitudes[] = number_format((float) $place['lon'], 5, '.', '');
    }

    return OPENMETEO_FORECAST_ENDPOINT . '?' . http_build_query([
        'latitude' => implode(',', $latitudes),
        'longitude' => implode(',', $longitudes),
        'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m',
        'timezone' => 'auto',
        'forecast_days' => 1,
    ]);
}

function fetch_weather_many(array $places): array
{
    $weatherByPlaceId = [];
    $pending = [];
    $errors = [];
    $cacheHits = 0;

    foreach ($places as $place) {
        $key = weather_cache_key((float) $place['lat'], (float) $place['lon']);
        $cached = cache_get($key, WEATHER_CACHE_TTL);
        if ($cached !== null) {
            $weatherByPlaceId[$place['id']] = $cached + ['cache' => 'hit'];
            $cacheHits++;
            continue;
        }

        $pending[] = $place;
    }

    foreach (array_chunk($pending, OPENMETEO_BATCH_SIZE) as $batch) {
        $url = openmeteo_current_batch_url($batch);

        try {
            $decoded = http_get_json($url, 20);
        } catch (Throwable $e) {
            foreach ($batch as $place) {
                $errors[] = [
                    'place' => $place['name'],
                    'status' => 0,
                    'message' => 'Open-Meteo: ' . $e->getMessage(),
                ];
            }
            continue;
        }

        // Con coordinate multiple Open-Meteo restituisce una lista di strutture; con una sola, una singola struttura.
        $rows = is_list_array_compat($decoded) ? $decoded : [$decoded];

        foreach ($batch as $index => $place) {
            $row = is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $weather = normalize_openmeteo_current_payload($row);
            if ($weather === null) {
                $errors[] = [
                    'place' => $place['name'],
                    'status' => 200,
                    'message' => 'Dati Open-Meteo incompleti',
                ];
                continue;
            }

            cache_set(weather_cache_key((float) $place['lat'], (float) $place['lon']), $weather);
            $weatherByPlaceId[$place['id']] = $weather + ['cache' => 'miss'];
        }
    }

    return [
        'weatherByPlaceId' => $weatherByPlaceId,
        'errors' => $errors,
        'cacheHits' => $cacheHits,
        'requestedLive' => count($pending),
    ];
}

$centerLat = request_float('lat');
$centerLon = request_float('lon');
$radiusKm = request_float('radiusKm', (float) DEFAULT_RADIUS_KM);
$radiusKm = clamp_float($radiusKm, 5.0, 70.0);
$maxPlaces = request_int('maxPlaces', MAX_WEATHER_PLACES);
$maxPlaces = max(10, min(MAX_WEATHER_PLACES, $maxPlaces));
$centerLabel = trim((string) ($_GET['label'] ?? 'Località selezionata'));
$centerName = trim((string) ($_GET['name'] ?? ''));
if ($centerName === '') {
    $centerName = trim(strtok($centerLabel, ',') ?: $centerLabel);
}

if ($centerLat < -90 || $centerLat > 90 || $centerLon < -180 || $centerLon > 180) {
    api_error('Coordinate non valide.', 422);
}

$placesCacheKey = implode(':', [
    'municipalities-v1',
    round($centerLat, 3),
    round($centerLon, 3),
    round($radiusKm, 1),
    'admin-level-8',
]);

$placesCache = 'miss';
$places = cache_get($placesCacheKey, PLACES_CACHE_TTL);

if ($places === null) {
    try {
        $places = load_places_from_overpass($centerLat, $centerLon, $radiusKm);
        cache_set($placesCacheKey, $places);
    } catch (Throwable $e) {
        api_error('Elenco comuni non disponibile da Overpass: ' . $e->getMessage(), 502);
    }
} else {
    $placesCache = 'hit';
}

// Niente fallback artificiali: la query Overpass include già il comune contenente il centro ricerca con is_in().
$places = ensure_center_place($places, $centerLabel, $centerLat, $centerLon);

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
    $thom = thom_index((float) $weather['tempC'], (float) $weather['humidity']);
    $level = thom_level($thom);

    $ranking[] = [
        'id' => $place['id'],
        'name' => $place['name'],
        'lat' => $place['lat'],
        'lon' => $place['lon'],
        'placeType' => $place['placeType'],
        'population' => $place['population'],
        'distanceKm' => $place['distanceKm'],
        'tempC' => $weather['tempC'],
        'humidity' => $weather['humidity'],
        'pressure' => $weather['pressure'],
        'windSpeed' => $weather['windSpeed'],
        'weatherDescription' => $weather['description'],
        'weatherIcon' => $weather['icon'],
        'weatherCode' => $weather['weatherCode'] ?? null,
        'weatherTime' => $weather['time'] ?? null,
        'apparentTempC' => $weather['apparentTempC'] ?? null,
        'weatherDt' => $weather['dt'],
        'weatherCache' => $weather['cache'] ?? 'unknown',
        'thom' => round($thom, 1),
        'level' => $level,
    ];
}

usort($ranking, function ($a, $b) {
    $thomDiff = $b['thom'] <=> $a['thom'];
    if ($thomDiff !== 0) {
        return $thomDiff;
    }
    return $a['distanceKm'] <=> $b['distanceKm'];
});

if (count($ranking) === 0) {
    $firstError = $weatherResult['errors'][0]['message'] ?? 'Nessun dato meteo valido.';
    api_error('Meteo Open-Meteo non disponibile: ' . $firstError, 502, [
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 5),
    ]);
}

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
    'meta' => [
        'generatedAt' => gmdate('c'),
        'placesCache' => $placesCache,
        'weatherCacheTtlSeconds' => WEATHER_CACHE_TTL,
        'placesCacheTtlSeconds' => PLACES_CACHE_TTL,
        'onlyMunicipalities' => true,
        'totalPlacesFound' => $totalPlacesFound,
        'placesUsed' => count($places),
        'rankingCount' => count($ranking),
        'truncated' => $totalPlacesFound > count($places),
        'weatherRequestedLive' => $weatherResult['requestedLive'],
        'weatherCacheHits' => $weatherResult['cacheHits'],
        'weatherErrors' => array_slice($weatherResult['errors'], 0, 10),
        'sources' => [
            'places' => 'Comuni OpenStreetMap via Overpass API, boundary=administrative admin_level=8',
            'weather' => 'Open-Meteo Forecast API current conditions',
        ],
    ],
]);
