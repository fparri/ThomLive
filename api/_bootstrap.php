<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function json_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, must-revalidate');
}

function json_response($payload, int $status = 200): void
{
    http_response_code($status);
    json_headers();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function api_error(string $message, int $status = 400, array $extra = []): void
{
    json_response(array_merge([
        'ok' => false,
        'error' => $message,
    ], $extra), $status);
}

function ensure_api_key(): void
{
    // Open-Meteo non richiede API key per il piano pubblico/non commerciale.
}

function request_float(string $key, ?float $default = null): float
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        if ($default !== null) {
            return $default;
        }
        api_error("Parametro mancante: {$key}", 422);
    }

    if (!is_numeric($_GET[$key])) {
        api_error("Parametro non valido: {$key}", 422);
    }

    return (float) $_GET[$key];
}

function request_int(string $key, ?int $default = null): int
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        if ($default !== null) {
            return $default;
        }
        api_error("Parametro mancante: {$key}", 422);
    }

    if (!is_numeric($_GET[$key])) {
        api_error("Parametro non valido: {$key}", 422);
    }

    return (int) $_GET[$key];
}

function request_bool(string $key, bool $default = false): bool
{
    if (!isset($_GET[$key])) {
        return $default;
    }

    $value = strtolower((string) $_GET[$key]);
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function cache_dir(): string
{
    $dir = __DIR__ . '/cache';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function cache_path(string $key): string
{
    return cache_dir() . '/' . sha1($key) . '.json';
}

function cache_get(string $key, int $ttlSeconds)
{
    $path = cache_path($key);
    if (!is_file($path)) {
        return null;
    }

    if ((time() - filemtime($path)) > $ttlSeconds) {
        return null;
    }

    $content = file_get_contents($path);
    if ($content === false) {
        return null;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : null;
}

function cache_set(string $key, $payload): void
{
    $path = cache_path($key);
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return;
    }

    file_put_contents($path, $encoded, LOCK_EX);
}

function cache_prune(?int $maxAgeSeconds = null, ?int $intervalSeconds = null): array
{
    $dir = cache_dir();
    $now = time();
    $maxAgeSeconds = $maxAgeSeconds ?? (defined('CACHE_PRUNE_MAX_AGE') ? CACHE_PRUNE_MAX_AGE : 60 * 60 * 24 * 15);
    $intervalSeconds = $intervalSeconds ?? (defined('CACHE_PRUNE_INTERVAL') ? CACHE_PRUNE_INTERVAL : 60 * 60);
    $stampPath = $dir . '/.last-prune';

    $lastRun = is_file($stampPath) ? (int) filemtime($stampPath) : 0;
    if ($intervalSeconds > 0 && ($now - $lastRun) < $intervalSeconds) {
        return [
            'ran' => false,
            'deleted' => 0,
            'scanned' => 0,
            'freedBytes' => 0,
        ];
    }

    @touch($stampPath);

    $deleted = 0;
    $scanned = 0;
    $freedBytes = 0;
    $files = glob($dir . '/*.json');
    if ($files === false) {
        $files = [];
    }

    foreach ($files as $file) {
        if (!is_file($file)) {
            continue;
        }

        $scanned++;
        $modifiedAt = filemtime($file);
        if ($modifiedAt === false || ($now - $modifiedAt) <= $maxAgeSeconds) {
            continue;
        }

        $size = filesize($file);
        if (@unlink($file)) {
            $deleted++;
            $freedBytes += $size !== false ? (int) $size : 0;
        }
    }

    return [
        'ran' => true,
        'deleted' => $deleted,
        'scanned' => $scanned,
        'freedBytes' => $freedBytes,
    ];
}

function cache_maybe_prune(): void
{
    try {
        cache_prune();
    } catch (Throwable $e) {
        // La pulizia cache non deve mai bloccare gli endpoint live.
    }
}


function is_list_array_compat(array $value): bool
{
    $expected = 0;
    foreach ($value as $key => $_) {
        if ($key !== $expected) {
            return false;
        }
        $expected++;
    }
    return true;
}

function parse_http_status_from_headers(array $headers): int
{
    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches)) {
            return (int) $matches[1];
        }
    }
    return 0;
}

function decode_json_response(string $raw, int $status, string $sourceLabel): array
{
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException($sourceLabel . ' ha restituito una risposta JSON non valida. HTTP ' . $status);
    }

    if ($status >= 400) {
        $message = $decoded['message'] ?? $decoded['error'] ?? ('Errore HTTP ' . $status);
        throw new RuntimeException((string) $message);
    }

    return $decoded;
}

function http_get_json(string $url, int $timeoutSeconds = 12): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => 'ThomLivePWA/1.0 (+https://example.com)',
        ]);

        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            throw new RuntimeException('Errore HTTP: ' . $error);
        }

        return decode_json_response((string) $raw, $status, 'Open-Meteo');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeoutSeconds,
            'header' => "User-Agent: ThomLivePWA/1.0 (+https://example.com)\r\nAccept: application/json\r\n",
            'ignore_errors' => true,
        ],
    ]);

    $raw = @file_get_contents($url, false, $context);
    $headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
    $status = parse_http_status_from_headers($headers);

    if ($raw === false) {
        throw new RuntimeException('Errore HTTP: richiesta non riuscita. Verifica cURL o allow_url_fopen sul server.');
    }

    return decode_json_response((string) $raw, $status, 'Open-Meteo');
}

function http_post_form_json(string $url, array $formData, int $timeoutSeconds = 30): array
{
    $body = http_build_query($formData);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_USERAGENT => 'ThomLivePWA/1.0 (+https://example.com)',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);

        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            throw new RuntimeException('Errore Overpass: ' . $error);
        }

        return decode_json_response((string) $raw, $status, 'Overpass');
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'timeout' => $timeoutSeconds,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: ThomLivePWA/1.0 (+https://example.com)\r\nAccept: application/json\r\n",
            'content' => $body,
            'ignore_errors' => true,
        ],
    ]);

    $raw = @file_get_contents($url, false, $context);
    $headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
    $status = parse_http_status_from_headers($headers);

    if ($raw === false) {
        throw new RuntimeException('Errore Overpass: richiesta non riuscita. Verifica cURL o allow_url_fopen sul server.');
    }

    return decode_json_response((string) $raw, $status, 'Overpass');
}


function clamp_float(float $value, float $min, float $max): float
{
    return max($min, min($max, $value));
}

function haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);

    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

    return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function thom_index(float $tempC, float $humidity): float
{
    // Indice Thom / Discomfort Index con temperatura °C e umidità relativa %.
    return $tempC - (0.55 - 0.0055 * $humidity) * ($tempC - 14.5);
}

function thom_level(float $thom): array
{
    if ($thom >= 29) {
        return ['key' => 'extreme', 'label' => 'Disagio molto forte'];
    }
    if ($thom >= 27) {
        return ['key' => 'high', 'label' => 'Disagio forte'];
    }
    if ($thom >= 24) {
        return ['key' => 'medium', 'label' => 'Disagio moderato'];
    }
    if ($thom >= 21) {
        return ['key' => 'low', 'label' => 'Disagio lieve'];
    }
    return ['key' => 'none', 'label' => 'Benessere'];
}

function normalize_text_key(string $value): string
{
    $value = trim(function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value));
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return $value;
}

function place_sort_priority(string $placeType): int
{
    $weights = [
        'selected' => 0,
        'city' => 1,
        'town' => 2,
        'village' => 3,
        'hamlet' => 4,
        'suburb' => 5,
        'neighbourhood' => 6,
    ];

    return $weights[$placeType] ?? 9;
}

function round_coord(float $value, int $precision = 5): float
{
    return (float) number_format($value, $precision, '.', '');
}
