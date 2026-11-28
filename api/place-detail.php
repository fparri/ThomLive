<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/ranking-weather.php';
enforce_request_method('GET');
rate_limit_or_error('place-detail', 120, 60);
cache_maybe_prune();

function detail_value(array $source, string $key, int $i)
{
    $values = is_array($source[$key] ?? null) ? $source[$key] : [];
    return $values[$i] ?? null;
}

function detail_hourly_rows(array $decoded, int $hours): array
{
    $hourly = is_array($decoded['hourly'] ?? null) ? $decoded['hourly'] : [];
    $times = is_array($hourly['time'] ?? null) ? $hourly['time'] : [];
    $rows = [];
    $limit = min($hours, count($times));
    for ($i = 0; $i < $limit; $i++) {
        $temp = detail_value($hourly, 'temperature_2m', $i);
        $hum = detail_value($hourly, 'relative_humidity_2m', $i);
        if (!is_numeric($temp) || !is_numeric($hum)) continue;
        $apparent = detail_value($hourly, 'apparent_temperature', $i);
        $wind = detail_value($hourly, 'wind_speed_10m', $i);
        $cloud = detail_value($hourly, 'cloud_cover', $i);
        $rain = detail_value($hourly, 'precipitation_probability', $i);
        $precip = detail_value($hourly, 'precipitation', $i);
        $uv = detail_value($hourly, 'uv_index', $i);
        $code = detail_value($hourly, 'weather_code', $i);
        $apparent = is_numeric($apparent) ? (float) $apparent : (float) $temp;
        $wind = is_numeric($wind) ? (float) $wind : null;
        $cloud = is_numeric($cloud) ? (float) $cloud : null;
        $rain = is_numeric($rain) ? (float) $rain : null;
        $code = is_numeric($code) ? (int) $code : null;
        $thom = thom_index((float) $temp, (float) $hum);
        $rows[] = [
            'time' => (string) ($times[$i] ?? ''),
            'tempC' => round((float) $temp, 1),
            'humidity' => (int) round((float) $hum),
            'apparentTempC' => round($apparent, 1),
            'windSpeed' => $wind !== null ? round($wind, 1) : null,
            'cloudCover' => $cloud !== null ? (int) round($cloud) : null,
            'precipitationProbability' => $rain !== null ? (int) round($rain) : null,
            'precipitation' => is_numeric($precip) ? round((float) $precip, 1) : null,
            'uvIndex' => is_numeric($uv) ? round((float) $uv, 1) : null,
            'weatherCode' => $code,
            'weatherDescription' => app_weather_code_label($code),
            'thom' => round($thom, 1),
            'thomRaw' => round($thom, 3),
            'level' => thom_level($thom),
            'comfortScore' => app_comfort_score($thom, $apparent, $wind, $cloud, $rain),
        ];
    }
    return $rows;
}

$lat = request_float('lat');
$lon = request_float('lon');
$name = request_text('name', 'Località', 120, 0);
$hours = request_int('hours', 24);
$hours = max(6, min(48, $hours));
if (!is_valid_public_coordinate($lat, $lon)) {
    api_error('Coordinate non valide.', 422);
}

$cacheKey = 'openmeteo-detail-v3:' . round($lat, 3) . ':' . round($lon, 3) . ':h' . $hours;
$cached = cache_get($cacheKey, WEATHER_CACHE_TTL);
if ($cached !== null) {
    json_response(array_merge($cached, ['cache' => 'hit']));
}

$url = OPENMETEO_FORECAST_ENDPOINT . '?' . http_build_query([
    'latitude' => number_format($lat, 5, '.', ''),
    'longitude' => number_format($lon, 5, '.', ''),
    'current' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,cloud_cover,precipitation',
    'hourly' => 'temperature_2m,relative_humidity_2m,apparent_temperature,weather_code,wind_speed_10m,cloud_cover,precipitation_probability,precipitation,uv_index',
    'timezone' => 'auto',
    'forecast_hours' => $hours,
]);

try {
    $decoded = http_get_json($url, 15);
} catch (Throwable $e) {
    $stale = cache_get_stale($cacheKey, WEATHER_PRUNE_MAX_AGE);
    if ($stale !== null) {
        json_response(array_merge($stale, ['cache' => 'stale', 'warning' => 'Dettaglio live non disponibile: uso cache scaduta.']));
    }
    api_error('Dettaglio meteo non disponibile: ' . $e->getMessage(), 502);
}

$rows = detail_hourly_rows($decoded, $hours);
if (!$rows) {
    api_error('Dettaglio meteo incompleto.', 502);
}

$response = [
    'ok' => true,
    'cache' => 'miss',
    'generatedAt' => gmdate('c'),
    'place' => [
        'name' => $name,
        'lat' => round_coord($lat),
        'lon' => round_coord($lon),
    ],
    'hourly' => $rows,
    'current' => normalize_openmeteo_current_payload($decoded),
    'source' => 'Open-Meteo Forecast API hourly forecast',
];
cache_set($cacheKey, $response);
json_response($response);
