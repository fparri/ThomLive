<?php
declare(strict_types=1);
require_once __DIR__ . "/overpass.php";

function locality_place_types_regex(): string
{
    // In OSM le frazioni italiane non sono uniformi come boundary amministrative.
    // Usiamo i place=* più utili per borghi, frazioni, località e nuclei abitati.
    return '^(village|hamlet|locality|isolated_dwelling)$';
}

function locality_type_priority(string $type): int
{
    $weights = [
        'village' => 1,
        'hamlet' => 2,
        'locality' => 3,
        'isolated_dwelling' => 4,
    ];
    return $weights[$type] ?? 9;
}

function locality_weather_cache_key(float $lat, float $lon, bool $includeHourly = false): string
{
    $variant = $includeHourly ? 'forecast24-v2' : 'current-v2';
    return 'openmeteo-locality-' . $variant . ':' . round($lat, 3) . ':' . round($lon, 3);
}

function locality_request_mode(): string
{
    $mode = request_text('mode', 'all', 24, 0);
    return in_array($mode, ['all', 'good-now', 'best-24h'], true) ? $mode : 'all';
}



function locality_parse_elevation($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_numeric($value)) {
        return round((float) $value, 0);
    }
    $clean = preg_replace('/[^0-9,\.\-]/', '', (string) $value) ?? '';
    $clean = str_replace(',', '.', $clean);
    if ($clean === '' || !is_numeric($clean)) {
        return null;
    }
    return round((float) $clean, 0);
}


function optional_request_float(string $key): ?float
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        return null;
    }
    if (!is_numeric($_GET[$key])) {
        api_error("Parametro non valido: {$key}", 422);
    }
    return (float) $_GET[$key];
}

function localities_has_baseline(array $baseline): bool
{
    return $baseline['comfortScore'] !== null || $baseline['thom'] !== null;
}

function locality_is_equal_or_better(float $score, float $thom, array $baseline): bool
{
    $hasRule = false;

    if ($baseline['comfortScore'] !== null) {
        $hasRule = true;
        if ($score + 0.0001 < (float) $baseline['comfortScore']) {
            return false;
        }
    }

    if ($baseline['thom'] !== null) {
        $hasRule = true;
        if ($thom > (float) $baseline['thom'] + 0.05) {
            return false;
        }
    }

    return true;
}

function locality_delta(?float $value, ?float $baseline, int $decimals = 1): ?float
{
    if ($value === null || $baseline === null) {
        return null;
    }
    return round($value - $baseline, $decimals);
}

function parse_osm_ref(string $ref): ?array
{
    $ref = trim($ref);
    if (!preg_match('/^(relation|way):([0-9]{1,12})$/', $ref, $matches)) {
        return null;
    }
    return [
        'type' => $matches[1],
        'id' => (int) $matches[2],
        'ref' => $matches[1] . ':' . $matches[2],
    ];
}

function overpass_municipality_area_selector(?array $osmRef, float $centerLat, float $centerLon): string
{
    if ($osmRef !== null) {
        $id = (int) $osmRef['id'];
        if ($osmRef['type'] === 'relation') {
            return "relation({$id})->.municipalityBoundary;\n.municipalityBoundary map_to_area -> .municipalityArea;";
        }
        return "way({$id})->.municipalityBoundary;\n.municipalityBoundary map_to_area -> .municipalityArea;";
    }

    // Fallback: usa l'area amministrativa di livello 8 che contiene il punto del comune.
    // È meno preciso dell'OSM id, ma evita di tornare a una ricerca per raggio.
    $lat = number_format($centerLat, 6, '.', '');
    $lon = number_format($centerLon, 6, '.', '');
    return "is_in({$lat},{$lon})->.centerAreas;\narea.centerAreas[\"boundary\"=\"administrative\"][\"admin_level\"=\"8\"]->.municipalityArea;";
}

function load_localities_from_overpass(float $centerLat, float $centerLon, string $centerName, ?array $osmRef = null): array
{
    $placeRegex = locality_place_types_regex();
    $areaSelector = overpass_municipality_area_selector($osmRef, $centerLat, $centerLon);

    $query = <<<OVERPASS
[out:json][timeout:20];
{$areaSelector}
(
  node(area.municipalityArea)["place"~"{$placeRegex}"]["name"];
  way(area.municipalityArea)["place"~"{$placeRegex}"]["name"];
  relation(area.municipalityArea)["place"~"{$placeRegex}"]["name"];
);
out center tags;
OVERPASS;

    $response = overpass_fetch($query);
    $elements = $response['elements'] ?? [];
    if (!is_array($elements)) {
        return [];
    }

    $places = [];
    $seen = [];
    $centerKey = normalize_text_key($centerName);

    foreach ($elements as $element) {
        if (!is_array($element)) {
            continue;
        }
        $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
        $name = limit_text((string) ($tags['name'] ?? ''), 120);
        $placeType = limit_text((string) ($tags['place'] ?? ''), 40);

        if ($name === '' || $placeType === '' || !preg_match('/' . locality_place_types_regex() . '/', $placeType)) {
            continue;
        }

        $lat2 = $element['lat'] ?? ($element['center']['lat'] ?? null);
        $lon2 = $element['lon'] ?? ($element['center']['lon'] ?? null);
        if (!is_numeric($lat2) || !is_numeric($lon2)) {
            continue;
        }

        $lat2 = (float) $lat2;
        $lon2 = (float) $lon2;
        if (!is_valid_public_coordinate($lat2, $lon2)) {
            continue;
        }

        $distanceKm = haversine_km($centerLat, $centerLon, $lat2, $lon2);

        // Escludiamo il punto omonimo del comune quando è sostanzialmente il centro della scheda.
        if ($centerKey !== '' && normalize_text_key($name) === $centerKey && $distanceKm < 3.0) {
            continue;
        }

        $key = normalize_text_key($name) . ':' . round($lat2, 3) . ':' . round($lon2, 3);
        $candidate = [
            'id' => ($element['type'] ?? 'osm') . ':' . ($element['id'] ?? md5($name . $lat2 . $lon2)),
            'name' => $name,
            'lat' => round_coord($lat2),
            'lon' => round_coord($lon2),
            'placeType' => $placeType,
            'distanceKm' => round($distanceKm, 1),
            'elevation' => locality_parse_elevation($tags['ele'] ?? $tags['ele:local'] ?? null),
            'population' => isset($tags['population']) && is_numeric($tags['population']) ? (int) $tags['population'] : null,
            'parentName' => $centerName,
            '_distanceRaw' => $distanceKm,
            '_typePriority' => locality_type_priority($placeType),
        ];

        if (!isset($seen[$key])) {
            $seen[$key] = count($places);
            $places[] = $candidate;
            continue;
        }

        $existingIndex = $seen[$key];
        $existing = $places[$existingIndex];
        $priorityDiff = ((int) $candidate['_typePriority']) <=> ((int) ($existing['_typePriority'] ?? 9));
        if ($priorityDiff < 0 || ($priorityDiff === 0 && $candidate['_distanceRaw'] < (float) ($existing['_distanceRaw'] ?? 999))) {
            $places[$existingIndex] = $candidate;
        }
    }

    usort($places, static function ($a, $b) {
        $priorityDiff = ((int) ($a['_typePriority'] ?? 9)) <=> ((int) ($b['_typePriority'] ?? 9));
        if ($priorityDiff !== 0) return $priorityDiff;
        return ((float) ($a['_distanceRaw'] ?? 999)) <=> ((float) ($b['_distanceRaw'] ?? 999));
    });

    foreach ($places as &$place) {
        unset($place['_distanceRaw'], $place['_typePriority']);
    }
    unset($place);

    return $places;
}

function locality_normalize_hourly_forecast(array $decoded, int $limit = 24, ?string $fromTime = null): array
{
    $hourly = is_array($decoded['hourly'] ?? null) ? $decoded['hourly'] : [];
    $times = is_array($hourly['time'] ?? null) ? $hourly['time'] : [];
    $indices = [];

    foreach ($times as $index => $timeValue) {
        $timeValue = (string) $timeValue;
        if ($fromTime !== null && $timeValue < $fromTime) {
            continue;
        }
        $indices[] = $index;
        if (count($indices) >= $limit) {
            break;
        }
    }

    if (!$indices && $times) {
        $indices = range(0, min(count($times), $limit) - 1);
    }

    $rows = [];
    foreach ($indices as $index) {
        $temperatures = is_array($hourly['temperature_2m'] ?? null) ? $hourly['temperature_2m'] : [];
        $humidities = is_array($hourly['relative_humidity_2m'] ?? null) ? $hourly['relative_humidity_2m'] : [];
        if (!isset($temperatures[$index], $humidities[$index]) || !is_numeric($temperatures[$index]) || !is_numeric($humidities[$index])) {
            continue;
        }

        $temp = (float) $temperatures[$index];
        $humidity = (float) $humidities[$index];
        $apparent = isset($hourly['apparent_temperature'][$index]) && is_numeric($hourly['apparent_temperature'][$index])
            ? (float) $hourly['apparent_temperature'][$index]
            : $temp;
        $wind = isset($hourly['wind_speed_10m'][$index]) && is_numeric($hourly['wind_speed_10m'][$index])
            ? (float) $hourly['wind_speed_10m'][$index]
            : null;
        $cloud = isset($hourly['cloud_cover'][$index]) && is_numeric($hourly['cloud_cover'][$index])
            ? (float) $hourly['cloud_cover'][$index]
            : null;
        $precipProbability = isset($hourly['precipitation_probability'][$index]) && is_numeric($hourly['precipitation_probability'][$index])
            ? (float) $hourly['precipitation_probability'][$index]
            : null;
        $thom = thom_index($temp, $humidity);

        $rows[] = [
            'time' => (string) ($times[$index] ?? ''),
            'tempC' => round($temp, 1),
            'humidity' => (int) round($humidity),
            'thom' => round($thom, 1),
            'comfortScore' => app_comfort_score($thom, $apparent, $wind, $cloud, $precipProbability),
        ];
    }

    return $rows;
}

function locality_summarize_24h_quality(array $hourly): ?array
{
    $rows = array_values(array_filter(array_slice($hourly, 0, 24), static function ($row): bool {
        return isset($row['comfortScore'], $row['thom']) && is_numeric($row['comfortScore']) && is_numeric($row['thom']);
    }));
    $count = count($rows);
    if ($count === 0) {
        return null;
    }

    $threshold = defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9;
    $scoreSum = 0.0;
    $thomSum = 0.0;
    $goodHours = 0;
    $worstScore = 100.0;
    $maxThom = 0.0;

    foreach ($rows as $row) {
        $score = (float) $row['comfortScore'];
        $thom = (float) $row['thom'];
        $scoreSum += $score;
        $thomSum += $thom;
        $worstScore = min($worstScore, $score);
        $maxThom = max($maxThom, $thom);
        if ($thom < $threshold) {
            $goodHours++;
        }
    }

    $avgScore = $scoreSum / $count;
    $avgThom = $thomSum / $count;
    $breakdown = comfort_24h_breakdown($avgScore, $goodHours, $count, $worstScore);

    return [
        'score' => (int) $breakdown['score'],
        'avgComfortScore' => round($avgScore, 1),
        'worstComfortScore' => (int) round($worstScore),
        'avgThom' => round($avgThom, 1),
        'maxThom' => round($maxThom, 1),
        'goodHours' => $goodHours,
        'hours' => $count,
        'breakdown' => $breakdown,
    ];
}

function localities_openmeteo_batch_url(array $places, bool $includeHourly = false): string
{
    $latitudes = [];
    $longitudes = [];

    foreach ($places as $place) {
        $latitudes[] = number_format((float) $place['lat'], 5, '.', '');
        $longitudes[] = number_format((float) $place['lon'], 5, '.', '');
    }

    $params = [
        'latitude' => implode(',', $latitudes),
        'longitude' => implode(',', $longitudes),
        'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,cloud_cover,precipitation',
        'timezone' => 'auto',
    ];
    if ($includeHourly) {
        $params['hourly'] = 'temperature_2m,relative_humidity_2m,apparent_temperature,wind_speed_10m,cloud_cover,precipitation_probability';
        $params['forecast_hours'] = 24;
    }

    return OPENMETEO_FORECAST_ENDPOINT . '?' . http_build_query($params);
}

function normalize_locality_current_weather(array $decoded, bool $includeHourly = false): ?array
{
    $current = is_array($decoded['current'] ?? null) ? $decoded['current'] : [];
    if (!isset($current['temperature_2m'], $current['relative_humidity_2m']) || !is_numeric($current['temperature_2m']) || !is_numeric($current['relative_humidity_2m'])) {
        return null;
    }

    $weatherCode = isset($current['weather_code']) && is_numeric($current['weather_code']) ? (int) $current['weather_code'] : null;
    $timeString = isset($current['time']) ? (string) $current['time'] : null;
    $temp = (float) $current['temperature_2m'];
    $humidity = (float) $current['relative_humidity_2m'];
    $apparent = isset($current['apparent_temperature']) && is_numeric($current['apparent_temperature']) ? (float) $current['apparent_temperature'] : $temp;
    $wind = isset($current['wind_speed_10m']) && is_numeric($current['wind_speed_10m']) ? (float) $current['wind_speed_10m'] : null;
    $cloud = isset($current['cloud_cover']) && is_numeric($current['cloud_cover']) ? (float) $current['cloud_cover'] : null;
    $precipitation = isset($current['precipitation']) && is_numeric($current['precipitation']) ? (float) $current['precipitation'] : null;
    $thom = thom_index($temp, $humidity);
    $comfortBreakdown = app_comfort_breakdown($thom, $apparent, $wind, $cloud);
    $score = (int) $comfortBreakdown['score'];
    $hourly = $includeHourly ? locality_normalize_hourly_forecast($decoded, 24, $timeString) : [];
    $best24h = $includeHourly ? locality_summarize_24h_quality($hourly) : null;

    return [
        'tempC' => round($temp, 1),
        'humidity' => (int) round($humidity),
        'apparentTempC' => round($apparent, 1),
        'windSpeed' => $wind !== null ? round($wind, 1) : null,
        'cloudCover' => $cloud !== null ? (int) round($cloud) : null,
        'precipitation' => $precipitation !== null ? round($precipitation, 1) : null,
        'weatherCode' => $weatherCode,
        'description' => app_weather_code_label($weatherCode),
        'time' => $timeString,
        'dt' => $timeString ? strtotime($timeString) : time(),
        'elevation' => isset($decoded['elevation']) && is_numeric($decoded['elevation']) ? round((float) $decoded['elevation'], 0) : null,
        'thom' => round($thom, 1),
        'level' => thom_level($thom),
        'comfortScore' => $score,
        'comfortLabel' => app_comfort_label($score),
        'comfortBreakdown' => $comfortBreakdown,
        'best24h' => $best24h,
        'best24hBreakdown' => is_array($best24h['breakdown'] ?? null) ? $best24h['breakdown'] : null,
        'best24hScore' => is_array($best24h) && isset($best24h['score']) ? (int) $best24h['score'] : null,
    ];
}

function fetch_localities_weather_many(array $places, bool $includeHourly = false): array
{
    $weatherByPlaceId = [];
    $pending = [];
    $errors = [];
    $cacheHits = 0;

    foreach ($places as $place) {
        $key = locality_weather_cache_key((float) $place['lat'], (float) $place['lon'], $includeHourly);
        $cached = cache_get($key, WEATHER_CACHE_TTL);
        if ($cached !== null) {
            $weatherByPlaceId[$place['id']] = array_merge($cached, ['cache' => 'hit']);
            $cacheHits++;
            continue;
        }
        $pending[] = $place;
    }

    $batches = array_values(array_chunk($pending, OPENMETEO_BATCH_SIZE));
    $requests = [];
    foreach ($batches as $index => $batch) {
        $requests[] = [
            'id' => 'batch-' . $index,
            'url' => localities_openmeteo_batch_url($batch, $includeHourly),
        ];
    }

    $responses = http_get_json_many(
        $requests,
        22,
        defined('OPENMETEO_MAX_CONCURRENCY') ? (int) OPENMETEO_MAX_CONCURRENCY : 4
    );

    foreach ($batches as $batchIndex => $batch) {
        $result = $responses['batch-' . $batchIndex] ?? ['ok' => false, 'error' => 'Risposta batch assente'];
        if (!($result['ok'] ?? false)) {
            foreach ($batch as $place) {
                $stale = cache_get_stale(
                    locality_weather_cache_key((float) $place['lat'], (float) $place['lon'], $includeHourly),
                    WEATHER_PRUNE_MAX_AGE
                );
                if ($stale !== null) {
                    $weatherByPlaceId[$place['id']] = array_merge($stale, ['cache' => 'stale']);
                    continue;
                }
                $errors[] = [
                    'place' => $place['name'],
                    'status' => (int) ($result['status'] ?? 0),
                    'message' => 'Open-Meteo: ' . (string) ($result['error'] ?? 'richiesta non riuscita'),
                ];
            }
            continue;
        }

        $decoded = is_array($result['data'] ?? null) ? $result['data'] : [];
        $rows = is_list_array_compat($decoded) ? $decoded : [$decoded];
        foreach ($batch as $index => $place) {
            $row = is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $weather = normalize_locality_current_weather($row, $includeHourly);
            if ($weather === null) {
                $errors[] = [
                    'place' => $place['name'],
                    'status' => 200,
                    'message' => 'Dati Open-Meteo incompleti',
                ];
                continue;
            }

            cache_set(locality_weather_cache_key((float) $place['lat'], (float) $place['lon'], $includeHourly), $weather);
            $weatherByPlaceId[$place['id']] = array_merge($weather, ['cache' => 'miss']);
        }
    }

    return [
        'weatherByPlaceId' => $weatherByPlaceId,
        'errors' => $errors,
        'cacheHits' => $cacheHits,
        'cacheStale' => count(array_filter($weatherByPlaceId, static fn($row) => ($row['cache'] ?? '') === 'stale')),
        'requestedLive' => count($pending),
        'batchCount' => count($batches),
        'parallelism' => function_exists('curl_multi_init')
            ? max(1, min(8, defined('OPENMETEO_MAX_CONCURRENCY') ? (int) OPENMETEO_MAX_CONCURRENCY : 4))
            : 1,
    ];
}

function locality_parent_hint_from_tags(array $tags): ?string
{
    foreach (['addr:municipality', 'is_in:municipality', 'addr:city'] as $key) {
        $value = limit_text((string) ($tags[$key] ?? ''), 120);
        if ($value !== '') {
            return $value;
        }
    }

    $isIn = limit_text((string) ($tags['is_in'] ?? ''), 160);
    if ($isIn !== '') {
        $parts = preg_split('/[,;]+/', $isIn) ?: [];
        $first = trim((string) ($parts[0] ?? ''));
        return $first !== '' ? limit_text($first, 120) : null;
    }

    return null;
}

function load_localities_from_radius_overpass(float $centerLat, float $centerLon, float $radiusKm): array
{
    $placeRegex = locality_place_types_regex();
    $radiusMeters = (int) round(clamp_float($radiusKm, 5.0, 70.0) * 1000);
    $lat = number_format($centerLat, 6, '.', '');
    $lon = number_format($centerLon, 6, '.', '');

    $query = <<<OVERPASS
[out:json][timeout:20];
(
  node(around:{$radiusMeters},{$lat},{$lon})["place"~"{$placeRegex}"]["name"];
  way(around:{$radiusMeters},{$lat},{$lon})["place"~"{$placeRegex}"]["name"];
  relation(around:{$radiusMeters},{$lat},{$lon})["place"~"{$placeRegex}"]["name"];
);
out center tags;
OVERPASS;

    $response = overpass_fetch($query, overpass_region($centerLat, $centerLon, $radiusKm));
    $elements = $response['elements'] ?? [];
    if (!is_array($elements)) {
        return [];
    }

    $places = [];
    $seen = [];
    foreach ($elements as $element) {
        if (!is_array($element)) continue;
        $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
        $name = limit_text((string) ($tags['name'] ?? ''), 120);
        $placeType = limit_text((string) ($tags['place'] ?? ''), 40);
        if ($name === '' || $placeType === '' || !preg_match('/' . locality_place_types_regex() . '/', $placeType)) continue;

        $lat2 = $element['lat'] ?? ($element['center']['lat'] ?? null);
        $lon2 = $element['lon'] ?? ($element['center']['lon'] ?? null);
        if (!is_numeric($lat2) || !is_numeric($lon2)) continue;
        $lat2 = (float) $lat2;
        $lon2 = (float) $lon2;
        if (!is_valid_public_coordinate($lat2, $lon2)) continue;

        $distanceKm = haversine_km($centerLat, $centerLon, $lat2, $lon2);
        if ($distanceKm > $radiusKm + 0.15) continue;

        $key = normalize_text_key($name) . ':' . round($lat2, 3) . ':' . round($lon2, 3);
        $candidate = [
            'id' => ($element['type'] ?? 'osm') . ':' . ($element['id'] ?? md5($name . $lat2 . $lon2)),
            'name' => $name,
            'lat' => round_coord($lat2),
            'lon' => round_coord($lon2),
            'placeType' => $placeType,
            'distanceKm' => round($distanceKm, 1),
            'elevation' => locality_parse_elevation($tags['ele'] ?? $tags['ele:local'] ?? null),
            'population' => isset($tags['population']) && is_numeric($tags['population']) ? (int) $tags['population'] : null,
            'parentHint' => locality_parent_hint_from_tags($tags),
            '_distanceRaw' => $distanceKm,
            '_typePriority' => locality_type_priority($placeType),
        ];

        if (!isset($seen[$key])) {
            $seen[$key] = count($places);
            $places[] = $candidate;
            continue;
        }

        $existingIndex = $seen[$key];
        if ((int) $candidate['_typePriority'] < (int) ($places[$existingIndex]['_typePriority'] ?? 9)) {
            $places[$existingIndex] = $candidate;
        }
    }

    foreach ($places as &$place) {
        unset($place['_typePriority']);
    }
    unset($place);

    return $places;
}

function select_exceptional_locality_candidate_pool(array $places, int $limit = 180): array
{
    $limit = max(20, min(250, $limit));
    if (count($places) <= $limit) {
        return array_values($places);
    }

    $selected = [];
    $add = static function (array $rows, int $take) use (&$selected): void {
        foreach (array_slice($rows, 0, $take) as $row) {
            $selected[(string) ($row['id'] ?? md5(json_encode($row)))] = $row;
        }
    };

    $nearest = $places;
    usort($nearest, static fn($a, $b) => ((float) ($a['_distanceRaw'] ?? $a['distanceKm'] ?? 999)) <=> ((float) ($b['_distanceRaw'] ?? $b['distanceKm'] ?? 999)));
    $add($nearest, 80);

    $highest = $places;
    usort($highest, static function ($a, $b) {
        $aHas = isset($a['elevation']) && is_numeric($a['elevation']);
        $bHas = isset($b['elevation']) && is_numeric($b['elevation']);
        if ($aHas !== $bHas) return $bHas <=> $aHas;
        if ($aHas && $bHas) {
            $diff = ((float) $b['elevation']) <=> ((float) $a['elevation']);
            if ($diff !== 0) return $diff;
        }
        return ((float) ($a['distanceKm'] ?? 999)) <=> ((float) ($b['distanceKm'] ?? 999));
    });
    $add($highest, 70);

    $outer = $places;
    usort($outer, static fn($a, $b) => ((float) ($b['_distanceRaw'] ?? $b['distanceKm'] ?? 0)) <=> ((float) ($a['_distanceRaw'] ?? $a['distanceKm'] ?? 0)));
    $add($outer, 50);

    if (count($selected) < $limit) {
        foreach ($nearest as $row) {
            $selected[(string) ($row['id'] ?? md5(json_encode($row)))] = $row;
            if (count($selected) >= $limit) break;
        }
    }

    $result = array_values(array_slice($selected, 0, $limit, true));
    foreach ($result as &$place) unset($place['_distanceRaw']);
    unset($place);
    return $result;
}

function nearest_municipality_for_locality(array $place, array $municipalities): ?array
{
    $lat = (float) ($place['lat'] ?? 0);
    $lon = (float) ($place['lon'] ?? 0);
    $best = null;
    $bestDistance = INF;
    foreach ($municipalities as $municipality) {
        if (!isset($municipality['lat'], $municipality['lon']) || !is_numeric($municipality['lat']) || !is_numeric($municipality['lon'])) continue;
        $distance = haversine_km($lat, $lon, (float) $municipality['lat'], (float) $municipality['lon']);
        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $municipality;
        }
    }
    if ($best === null) return null;
    $best['distanceKm'] = round($bestDistance, 1);
    return $best;
}

function exceptional_locality_score(array $row, string $mode): ?float
{
    $value = $mode === 'best-24h' ? ($row['best24hScore'] ?? null) : ($row['comfortScore'] ?? null);
    return is_numeric($value) ? (float) $value : null;
}

function exceptional_locality_parent_key(array $row, int $fallbackIndex = 0): string
{
    $municipalityOsmId = trim((string) ($row['municipalityOsmId'] ?? ''));
    if ($municipalityOsmId !== '') {
        return 'osm:' . $municipalityOsmId;
    }

    $parentName = normalize_text_key((string) ($row['parentName'] ?? ''));
    if ($parentName !== '') {
        return 'name:' . $parentName;
    }

    return 'unknown:' . (string) ($row['id'] ?? $fallbackIndex);
}

function exceptional_locality_is_near_selected(array $row, array $selectedForParent, float $nearDuplicateKm): bool
{
    if ($nearDuplicateKm <= 0.0 || !isset($row['lat'], $row['lon']) || !is_numeric($row['lat']) || !is_numeric($row['lon'])) {
        return false;
    }

    $lat = (float) $row['lat'];
    $lon = (float) $row['lon'];
    foreach ($selectedForParent as $selectedRow) {
        if (!isset($selectedRow['lat'], $selectedRow['lon']) || !is_numeric($selectedRow['lat']) || !is_numeric($selectedRow['lon'])) {
            continue;
        }
        $distance = haversine_km($lat, $lon, (float) $selectedRow['lat'], (float) $selectedRow['lon']);
        if ($distance <= $nearDuplicateKm) {
            return true;
        }
    }

    return false;
}

function select_exceptional_localities(
    array $rows,
    string $mode,
    float $baselineScore,
    float $minimumDelta = 10.0,
    int $maxResults = 3,
    int $maxPerMunicipality = 2,
    float $nearDuplicateKm = 1.0
): array {
    $threshold = $baselineScore + $minimumDelta;
    $goodThreshold = defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9;
    $eligible = [];

    foreach ($rows as $row) {
        $score = exceptional_locality_score($row, $mode);
        if ($score === null || $score + 0.0001 < $threshold) continue;
        if ($mode === 'good-now' && (!isset($row['thom']) || !is_numeric($row['thom']) || (float) $row['thom'] >= $goodThreshold)) continue;
        $row['scoreDeltaOverBestMunicipality'] = (int) round($score - $baselineScore);
        $eligible[] = $row;
    }

    usort($eligible, static function ($a, $b) use ($mode) {
        $scoreDiff = (exceptional_locality_score($b, $mode) ?? -INF) <=> (exceptional_locality_score($a, $mode) ?? -INF);
        if ($scoreDiff !== 0) return $scoreDiff;
        if ($mode === 'best-24h') {
            $hoursDiff = ((int) ($b['goodHours24h'] ?? 0)) <=> ((int) ($a['goodHours24h'] ?? 0));
            if ($hoursDiff !== 0) return $hoursDiff;
            $stabilityDiff = ((int) ($b['worstComfortScore24h'] ?? 0)) <=> ((int) ($a['worstComfortScore24h'] ?? 0));
            if ($stabilityDiff !== 0) return $stabilityDiff;
        } else {
            $thomDiff = ((float) ($a['thom'] ?? 99)) <=> ((float) ($b['thom'] ?? 99));
            if ($thomDiff !== 0) return $thomDiff;
        }
        return ((float) ($a['distanceKm'] ?? 999)) <=> ((float) ($b['distanceKm'] ?? 999));
    });

    $selected = [];
    $parentCounts = [];
    $selectedByParent = [];
    $seen = [];
    foreach ($eligible as $index => $row) {
        $parentKey = exceptional_locality_parent_key($row, $index);
        if (($parentCounts[$parentKey] ?? 0) >= $maxPerMunicipality) continue;
        if (exceptional_locality_is_near_selected($row, $selectedByParent[$parentKey] ?? [], $nearDuplicateKm)) continue;

        $dedupeKey = normalize_text_key((string) ($row['name'] ?? '')) . ':' . $parentKey;
        if (isset($seen[$dedupeKey])) continue;

        $seen[$dedupeKey] = true;
        $parentCounts[$parentKey] = ($parentCounts[$parentKey] ?? 0) + 1;
        $selectedByParent[$parentKey][] = $row;
        $selected[] = $row;
        if (count($selected) >= $maxResults) break;
    }

    return $selected;
}
