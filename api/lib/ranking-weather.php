<?php
declare(strict_types=1);

function weather_cache_key(float $lat, float $lon): string
{
    return 'openmeteo-weather-v3-good-windows:' . round($lat, 3) . ':' . round($lon, 3);
}

function openmeteo_weather_code_label(?int $code): ?string
{
    return app_weather_code_label($code);
}

function weather_value(array $source, string $key, $default = null)
{
    return array_key_exists($key, $source) ? $source[$key] : $default;
}

function normalize_hourly_forecast(array $decoded, int $limit = 24, ?string $fromTime = null): array
{
    $hourly = is_array($decoded['hourly'] ?? null) ? $decoded['hourly'] : [];
    $times = is_array($hourly['time'] ?? null) ? $hourly['time'] : [];
    $rows = [];

    $indices = [];
    foreach ($times as $idx => $timeValue) {
        $timeValue = (string) $timeValue;
        if ($fromTime !== null && $timeValue < $fromTime) {
            continue;
        }
        $indices[] = $idx;
        if (count($indices) >= $limit) {
            break;
        }
    }
    if (!$indices) {
        $fallbackCount = min(count($times), $limit);
        $indices = $fallbackCount > 0 ? range(0, $fallbackCount - 1) : [];
    }

    foreach ($indices as $i) {
        $temp = weather_value($hourly, 'temperature_2m');
        $hum = weather_value($hourly, 'relative_humidity_2m');
        if (!is_array($temp) || !is_array($hum) || !isset($temp[$i], $hum[$i]) || !is_numeric($temp[$i]) || !is_numeric($hum[$i])) {
            continue;
        }

        $thom = thom_index((float) $temp[$i], (float) $hum[$i]);
        $apparent = is_array($hourly['apparent_temperature'] ?? null) && isset($hourly['apparent_temperature'][$i]) && is_numeric($hourly['apparent_temperature'][$i])
            ? (float) $hourly['apparent_temperature'][$i]
            : (float) $temp[$i];
        $wind = is_array($hourly['wind_speed_10m'] ?? null) && isset($hourly['wind_speed_10m'][$i]) && is_numeric($hourly['wind_speed_10m'][$i])
            ? (float) $hourly['wind_speed_10m'][$i]
            : null;
        $cloud = is_array($hourly['cloud_cover'] ?? null) && isset($hourly['cloud_cover'][$i]) && is_numeric($hourly['cloud_cover'][$i])
            ? (float) $hourly['cloud_cover'][$i]
            : null;
        $precipProbability = is_array($hourly['precipitation_probability'] ?? null) && isset($hourly['precipitation_probability'][$i]) && is_numeric($hourly['precipitation_probability'][$i])
            ? (float) $hourly['precipitation_probability'][$i]
            : null;
        $precipitation = is_array($hourly['precipitation'] ?? null) && isset($hourly['precipitation'][$i]) && is_numeric($hourly['precipitation'][$i])
            ? (float) $hourly['precipitation'][$i]
            : null;
        $uvIndex = is_array($hourly['uv_index'] ?? null) && isset($hourly['uv_index'][$i]) && is_numeric($hourly['uv_index'][$i])
            ? (float) $hourly['uv_index'][$i]
            : null;
        $weatherCode = is_array($hourly['weather_code'] ?? null) && isset($hourly['weather_code'][$i]) && is_numeric($hourly['weather_code'][$i])
            ? (int) $hourly['weather_code'][$i]
            : null;

        $rows[] = [
            'time' => (string) $times[$i],
            'tempC' => round((float) $temp[$i], 1),
            'humidity' => (int) round((float) $hum[$i]),
            'apparentTempC' => round($apparent, 1),
            'windSpeed' => $wind !== null ? round($wind, 1) : null,
            'cloudCover' => $cloud !== null ? (int) round($cloud) : null,
            'precipitationProbability' => $precipProbability !== null ? (int) round($precipProbability) : null,
            'precipitation' => $precipitation !== null ? round($precipitation, 1) : null,
            'uvIndex' => $uvIndex !== null ? round($uvIndex, 1) : null,
            'weatherCode' => $weatherCode,
            'weatherDescription' => openmeteo_weather_code_label($weatherCode),
            'thom' => round($thom, 1),
            'level' => thom_level($thom),
            'comfortScore' => comfort_score($thom, $apparent, $wind, $cloud, $precipProbability),
        ];
    }

    return $rows;
}

function comfort_score(float $thom, ?float $apparentTempC = null, ?float $windSpeed = null, ?float $cloudCover = null, ?float $precipProbability = null): int
{
    return app_comfort_score($thom, $apparentTempC, $windSpeed, $cloudCover, $precipProbability);
}

function comfort_label(int $score): string
{
    return app_comfort_label($score);
}

function summarize_best_window(array $hourly, bool $best = true): ?array
{
    if (count($hourly) < 2) {
        return null;
    }

    $bestWindow = null;
    for ($i = 0; $i < count($hourly); $i++) {
        $slice = array_slice($hourly, $i, 3);
        if (count($slice) < 2) {
            continue;
        }
        $avg = array_sum(array_map(static fn($row) => (float) ($row['comfortScore'] ?? 0), $slice)) / count($slice);
        $thomAvg = array_sum(array_map(static fn($row) => (float) ($row['thom'] ?? 0), $slice)) / count($slice);
        $candidate = [
            'start' => (string) ($slice[0]['time'] ?? ''),
            'end' => (string) ($slice[count($slice) - 1]['time'] ?? ''),
            'comfortScore' => (int) round($avg),
            'thom' => round($thomAvg, 1),
        ];

        if ($bestWindow === null) {
            $bestWindow = $candidate;
            continue;
        }

        if ($best && $candidate['comfortScore'] > $bestWindow['comfortScore']) {
            $bestWindow = $candidate;
        }
        if (!$best && $candidate['comfortScore'] < $bestWindow['comfortScore']) {
            $bestWindow = $candidate;
        }
    }

    return $bestWindow;
}

function thom_window_end_time(string $time): string
{
    if ($time === '') {
        return '';
    }

    try {
        return (new DateTimeImmutable($time))->modify('+1 hour')->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return $time;
    }
}

function summarize_good_windows(array $hourly, ?float $threshold = null): array
{
    $threshold = $threshold ?? (defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9);
    $windows = [];
    $current = null;

    foreach ($hourly as $row) {
        $thom = isset($row['thom']) && is_numeric($row['thom']) ? (float) $row['thom'] : null;
        $time = isset($row['time']) ? (string) $row['time'] : '';
        $isGood = $thom !== null && $thom < $threshold && $time !== '';

        if ($isGood) {
            if ($current === null) {
                $current = [
                    'start' => $time,
                    'end' => thom_window_end_time($time),
                    'hours' => 0,
                    'thomSum' => 0.0,
                    'minThom' => $thom,
                    'maxThom' => $thom,
                ];
            }
            $current['end'] = thom_window_end_time($time);
            $current['hours']++;
            $current['thomSum'] += $thom;
            $current['minThom'] = min((float) $current['minThom'], $thom);
            $current['maxThom'] = max((float) $current['maxThom'], $thom);
            continue;
        }

        if ($current !== null) {
            $hours = max(1, (int) $current['hours']);
            $windows[] = [
                'start' => $current['start'],
                'end' => $current['end'],
                'hours' => $hours,
                'avgThom' => round(((float) $current['thomSum']) / $hours, 1),
                'minThom' => round((float) $current['minThom'], 1),
                'maxThom' => round((float) $current['maxThom'], 1),
            ];
            $current = null;
        }
    }

    if ($current !== null) {
        $hours = max(1, (int) $current['hours']);
        $windows[] = [
            'start' => $current['start'],
            'end' => $current['end'],
            'hours' => $hours,
            'avgThom' => round(((float) $current['thomSum']) / $hours, 1),
            'minThom' => round((float) $current['minThom'], 1),
            'maxThom' => round((float) $current['maxThom'], 1),
        ];
    }

    return $windows;
}

function count_good_window_hours(array $windows): int
{
    return array_sum(array_map(static fn($window) => (int) ($window['hours'] ?? 0), $windows));
}


function summarize_24h_quality(array $hourly): ?array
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
    $minScore = 100.0;
    $maxThom = 0.0;

    foreach ($rows as $row) {
        $score = (float) $row['comfortScore'];
        $thom = (float) $row['thom'];
        $scoreSum += $score;
        $thomSum += $thom;
        $minScore = min($minScore, $score);
        $maxThom = max($maxThom, $thom);
        if ($thom < $threshold) {
            $goodHours++;
        }
    }

    $avgScore = $scoreSum / $count;
    $avgThom = $thomSum / $count;
    $goodRatio = $goodHours / $count;

    // Non è una media semplice: premia stabilità e ore buone, ma penalizza le ore peggiori.
    $breakdown = comfort_24h_breakdown($avgScore, $goodHours, $count, $minScore);

    return [
        'score' => (int) $breakdown['score'],
        'avgComfortScore' => round($avgScore, 1),
        'worstComfortScore' => (int) round($minScore),
        'avgThom' => round($avgThom, 1),
        'maxThom' => round($maxThom, 1),
        'goodHours' => $goodHours,
        'hours' => $count,
        'breakdown' => $breakdown,
    ];
}

function summarize_avoid_window(array $hourly): ?array
{
    $window = summarize_best_window($hourly, false);
    if ($window === null) {
        return null;
    }

    $thom = isset($window['thom']) ? (float) $window['thom'] : null;
    if ($thom === null || $thom < (defined('THOM_HEAT_AVOID_THRESHOLD') ? (float) THOM_HEAT_AVOID_THRESHOLD : 24.0)) {
        return null;
    }

    return $window;
}

function weather_alerts(array $weather): array
{
    $alerts = [];
    $thom = isset($weather['thom']) ? (float) $weather['thom'] : null;
    $apparent = isset($weather['apparentTempC']) && $weather['apparentTempC'] !== null ? (float) $weather['apparentTempC'] : null;
    $currentScore = isset($weather['comfortScore']) ? (int) $weather['comfortScore'] : null;

    if ($thom !== null && $thom >= 29.0) {
        $alerts[] = ['level' => 'extreme', 'title' => 'Afa molto forte', 'message' => 'Indice Thom sopra 29: limita sforzi ed esposizione nelle ore calde.'];
    } elseif ($thom !== null && $thom >= 27.0) {
        $alerts[] = ['level' => 'high', 'title' => 'Afa forte', 'message' => 'Indice Thom sopra 27: meglio programmare attività leggere e pause frequenti.'];
    } elseif ($thom !== null && $thom >= 24.0) {
        $alerts[] = ['level' => 'medium', 'title' => 'Disagio moderato', 'message' => 'Caldo percepibile: valuta le fasce orarie più fresche.'];
    }

    if ($apparent !== null && $apparent >= 35.0) {
        $alerts[] = ['level' => 'high', 'title' => 'Temperatura percepita elevata', 'message' => 'La temperatura apparente supera 35 °C.'];
    }

    if ($currentScore !== null && $currentScore <= 35) {
        $alerts[] = ['level' => 'high', 'title' => 'Comfort basso', 'message' => 'L’Indice ThomLive è critico: cerca ombra, ventilazione e orari serali.'];
    }

    return array_slice($alerts, 0, 3);
}

function normalize_openmeteo_current_payload(array $decoded): ?array
{
    $current = is_array($decoded['current'] ?? null) ? $decoded['current'] : [];
    if (!isset($current['temperature_2m'], $current['relative_humidity_2m'])) {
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
    $currentThom = thom_index($temp, $humidity);
    $hourly = normalize_hourly_forecast($decoded, 24, $timeString);
    $comfortBreakdown = app_comfort_breakdown($currentThom, $apparent, $wind, $cloud, null);
    $comfortScore = (int) $comfortBreakdown['score'];

    $payload = [
        'tempC' => round($temp, 1),
        'humidity' => (int) round($humidity),
        'apparentTempC' => round($apparent, 1),
        'pressure' => null,
        'windSpeed' => $wind !== null ? round($wind, 1) : null,
        'cloudCover' => $cloud !== null ? (int) round($cloud) : null,
        'precipitation' => $precipitation !== null ? round($precipitation, 1) : null,
        'description' => openmeteo_weather_code_label($weatherCode),
        'icon' => null,
        'weatherCode' => $weatherCode,
        'dt' => $timeString ? strtotime($timeString) : time(),
        'time' => $timeString,
        'fetchedAt' => time(),
        'thom' => round($currentThom, 1),
        'level' => thom_level($currentThom),
        'comfortScore' => $comfortScore,
        'comfortLabel' => comfort_label($comfortScore),
        'comfortBreakdown' => $comfortBreakdown,
        'hourly' => $hourly,
        'bestWindow' => summarize_best_window($hourly, true),
        'goodWindows' => summarize_good_windows($hourly),
        'best24h' => summarize_24h_quality($hourly),
        'worstWindow' => summarize_avoid_window($hourly),
    ];
    $payload['goodHours'] = count_good_window_hours($payload['goodWindows']);
    $payload['goodThreshold'] = defined('THOM_OUTDOOR_GOOD_THRESHOLD') ? (float) THOM_OUTDOOR_GOOD_THRESHOLD : 23.9;
    $payload['alerts'] = weather_alerts($payload);

    return $payload;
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
        'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,cloud_cover,precipitation',
        'hourly' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,cloud_cover,precipitation_probability,precipitation,uv_index',
        'timezone' => 'auto',
        'forecast_hours' => 24,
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
            $weatherByPlaceId[$place['id']] = array_merge($cached, ['cache' => 'hit']);
            $cacheHits++;
        } else {
            $pending[] = $place;
        }
    }

    $batches = array_values(array_chunk($pending, OPENMETEO_BATCH_SIZE));
    $requests = [];
    foreach ($batches as $index => $batch) {
        $requests[] = ['id' => 'batch-' . $index, 'url' => openmeteo_current_batch_url($batch)];
    }

    $concurrency = defined('OPENMETEO_MAX_CONCURRENCY') ? (int) OPENMETEO_MAX_CONCURRENCY : 4;
    $responses = http_get_json_many($requests, 20, $concurrency);

    foreach ($batches as $batchIndex => $batch) {
        $result = $responses['batch-' . $batchIndex] ?? ['ok' => false, 'error' => 'Risposta batch mancante'];
        if (empty($result['ok']) || !is_array($result['data'] ?? null)) {
            foreach ($batch as $place) {
                $stale = cache_get_stale(weather_cache_key((float) $place['lat'], (float) $place['lon']), WEATHER_PRUNE_MAX_AGE);
                if ($stale !== null) {
                    $weatherByPlaceId[$place['id']] = array_merge($stale, ['cache' => 'stale']);
                    continue;
                }
                $errors[] = [
                    'place' => $place['name'],
                    'status' => (int) ($result['status'] ?? 0),
                    'message' => 'Open-Meteo: ' . (string) ($result['error'] ?? 'errore sconosciuto'),
                ];
            }
            continue;
        }

        $decoded = $result['data'];
        $rows = is_list_array_compat($decoded) ? $decoded : [$decoded];
        foreach ($batch as $index => $place) {
            $row = is_array($rows[$index] ?? null) ? $rows[$index] : [];
            $weather = normalize_openmeteo_current_payload($row);
            if ($weather === null) {
                $errors[] = ['place' => $place['name'], 'status' => 200, 'message' => 'Dati Open-Meteo incompleti'];
                continue;
            }
            cache_set(weather_cache_key((float) $place['lat'], (float) $place['lon']), $weather);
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
        'parallelism' => function_exists('curl_multi_init') ? max(1, min(8, $concurrency)) : 1,
    ];
}
