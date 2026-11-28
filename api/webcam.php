<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/webcam-token.php';
enforce_request_method('GET');
rate_limit_or_error('webcam', 60, 60);
cache_maybe_prune();

function webcam_api_key(): string
{
    $constant = defined('WINDY_WEBCAMS_API_KEY') ? (string) WINDY_WEBCAMS_API_KEY : '';
    $env = getenv('WINDY_WEBCAMS_API_KEY') ?: getenv('WINDY_API_KEY') ?: '';
    return trim($constant !== '' ? $constant : (string) $env);
}

function webcam_endpoint(): string
{
    $endpoint = defined('WINDY_WEBCAMS_ENDPOINT') ? (string) WINDY_WEBCAMS_ENDPOINT : 'https://api.windy.com/webcams/api/v3/webcams';
    return preg_match('/^https:\/\//i', $endpoint) ? $endpoint : 'https://api.windy.com/webcams/api/v3/webcams';
}

function webcam_fetch_json(string $url, string $apiKey, int $timeoutSeconds = 15): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => app_http_user_agent(),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'x-windy-api-key: ' . $apiKey],
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $error !== '') {
            throw new RuntimeException('Errore Windy Webcams: ' . $error);
        }
        return decode_json_response((string) $raw, $status, 'Windy Webcams');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeoutSeconds,
            'header' => "User-Agent: " . app_http_user_agent() . "\r\nAccept: application/json\r\nx-windy-api-key: " . $apiKey . "\r\n",
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $context);
    $headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
    $status = parse_http_status_from_headers($headers);
    if ($raw === false) {
        throw new RuntimeException('Errore Windy Webcams: richiesta non riuscita.');
    }
    return decode_json_response((string) $raw, $status, 'Windy Webcams');
}

function webcam_collect_urls($value, array &$urls): void
{
    if (is_string($value)) {
        if (preg_match('/^https:\/\//i', $value)) $urls[] = $value;
        return;
    }
    if (!is_array($value)) return;
    foreach ($value as $child) webcam_collect_urls($child, $urls);
}

function webcam_first_url($value): string
{
    $urls = [];
    webcam_collect_urls($value, $urls);
    return $urls[0] ?? '';
}

function webcam_is_list(array $array): bool
{
    $i = 0;
    foreach ($array as $key => $_) {
        if ($key !== $i++) return false;
    }
    return true;
}

function webcam_extract_items(array $data): array
{
    if (isset($data['webcams']) && is_array($data['webcams'])) return $data['webcams'];
    if (isset($data['data']) && is_array($data['data'])) return $data['data'];
    if (isset($data['result']['webcams']) && is_array($data['result']['webcams'])) return $data['result']['webcams'];
    return webcam_is_list($data) ? $data : [];
}

function webcam_pick_image(array $webcam): string
{
    $groups = [
        $webcam['images']['current'] ?? null,
        $webcam['images']['daylight'] ?? null,
        $webcam['image']['current'] ?? null,
        $webcam['image']['daylight'] ?? null,
        $webcam['images'] ?? null,
        $webcam['image'] ?? null,
    ];
    foreach ($groups as $group) {
        if (!is_array($group)) continue;
        foreach (['full', 'large', 'preview', 'medium', 'small', 'thumbnail', 'icon'] as $key) {
            $url = $group[$key] ?? '';
            if (is_string($url) && preg_match('/^https:\/\//i', $url)) return $url;
        }
    }
    foreach ($groups as $group) {
        $found = webcam_first_url($group);
        if ($found !== '') return $found;
    }
    return '';
}

function webcam_pick_open_url(array $webcam): string
{
    $candidates = [
        $webcam['urls']['detail'] ?? null,
        $webcam['url']['current']['desktop'] ?? null,
        $webcam['url']['current']['mobile'] ?? null,
        $webcam['player']['live']['link'] ?? null,
        $webcam['player']['live']['embed'] ?? null,
        $webcam['player'] ?? null,
    ];
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && preg_match('/^https:\/\//i', $candidate)) return $candidate;
        $found = webcam_first_url($candidate);
        if ($found !== '') return $found;
    }
    return '';
}

function webcam_normalize(array $webcam, float $originLat, float $originLon): ?array
{
    $loc = is_array($webcam['location'] ?? null) ? $webcam['location'] : [];
    $lat = isset($loc['latitude']) && is_numeric($loc['latitude']) ? (float) $loc['latitude'] : null;
    $lon = isset($loc['longitude']) && is_numeric($loc['longitude']) ? (float) $loc['longitude'] : null;
    if ($lat === null || $lon === null || !is_valid_public_coordinate($lat, $lon)) return null;

    $image = webcam_pick_image($webcam);
    if ($image === '') return null;
    $distance = webcam_distance_km($originLat, $originLon, $lat, $lon);

    return [
        'id' => limit_text((string) ($webcam['webcamId'] ?? $webcam['id'] ?? ''), 80),
        'title' => limit_text((string) ($webcam['title'] ?? 'Webcam vicina'), 120),
        'status' => limit_text((string) ($webcam['status'] ?? ''), 32),
        'image' => $image,
        'url' => webcam_pick_open_url($webcam),
        'city' => limit_text((string) ($loc['city'] ?? ''), 80),
        'region' => limit_text((string) ($loc['region'] ?? ''), 80),
        'country' => limit_text((string) ($loc['country'] ?? ''), 80),
        'lat' => round_coord($lat),
        'lon' => round_coord($lon),
        'distanceKm' => round($distance, 1),
        'lastUpdatedOn' => limit_text((string) ($webcam['lastUpdatedOn'] ?? ''), 64),
    ];
}

function webcam_distance_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earth = 6371.0088;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $earth * 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
}

$lat = request_float('lat');
$lon = request_float('lon');
$radius = request_float('radius', 25.0);
$radius = max(1.0, min(80.0, $radius));
$limit = request_int('limit', 8);
$limit = max(1, min(20, $limit));
$lang = request_text('lang', 'it', 8, 0);
$lang = preg_match('/^[a-z]{2}$/i', $lang) ? strtolower($lang) : 'it';

if (!is_valid_public_coordinate($lat, $lon)) {
    api_error('Coordinate non valide.', 422);
}

$apiKey = webcam_api_key();
if ($apiKey === '') {
    json_response([
        'ok' => true,
        'configured' => false,
        'found' => false,
        'message' => 'Webcam non configurata: imposta WINDY_WEBCAMS_API_KEY o WINDY_API_KEY sul server.',
        'provider' => 'windy',
    ]);
}

$cacheKey = 'windy-webcam-v1:' . round($lat, 2) . ':' . round($lon, 2) . ':r' . round($radius) . ':l' . $lang;
$cached = cache_get($cacheKey, defined('WEBCAM_CACHE_TTL') ? (int) WEBCAM_CACHE_TTL : 1800);
if ($cached !== null) {
    json_response(webcam_attach_signed_proxy(array_merge($cached, ['cache' => 'hit'])));
}

$radiusForProvider = rtrim(rtrim(number_format($radius, 2, '.', ''), '0'), '.');
$params = [
    'nearby' => number_format($lat, 5, '.', '') . ',' . number_format($lon, 5, '.', '') . ',' . $radiusForProvider,
    'limit' => (string) $limit,
    'include' => 'images,location,player,urls,categories',
    'lang' => $lang,
    'sortKey' => 'popularity',
    'sortDirection' => 'desc',
];
$url = webcam_endpoint() . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

try {
    $decoded = webcam_fetch_json($url, $apiKey, 15);
} catch (Throwable $e) {
    $stale = cache_get_stale($cacheKey, defined('WEATHER_PRUNE_MAX_AGE') ? (int) WEATHER_PRUNE_MAX_AGE : 10800);
    if ($stale !== null) {
        json_response(webcam_attach_signed_proxy(array_merge($stale, ['cache' => 'stale', 'warning' => 'Webcam live non disponibile: uso cache scaduta.'])));
    }
    api_error('Webcam non disponibile: ' . $e->getMessage(), 502);
}

$items = [];
foreach (webcam_extract_items($decoded) as $webcam) {
    if (!is_array($webcam)) continue;
    if (isset($webcam['status']) && strtolower((string) $webcam['status']) !== 'active') continue;
    $normalized = webcam_normalize($webcam, $lat, $lon);
    if ($normalized !== null) $items[] = $normalized;
}

usort($items, static function (array $a, array $b): int {
    return ((float) $a['distanceKm'] <=> (float) $b['distanceKm']) ?: strcmp((string) $a['title'], (string) $b['title']);
});

$response = [
    'ok' => true,
    'configured' => true,
    'found' => count($items) > 0,
    'provider' => 'windy',
    'webcam' => $items[0] ?? null,
    'alternatives' => array_slice($items, 1, 3),
    'radiusKm' => $radius,
    'generatedAt' => gmdate('c'),
    'cache' => 'miss',
    'attribution' => [
        'label' => 'Webcams provided by Windy.com',
        'url' => 'https://www.windy.com/',
    ],
];

cache_set($cacheKey, $response);
json_response(webcam_attach_signed_proxy($response));
