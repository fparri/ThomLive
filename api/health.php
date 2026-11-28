<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/overpass.php';
enforce_request_method('GET');
json_headers();

$cacheDir = cache_dir();
$checks = [
    'cacheDirExists' => is_dir($cacheDir),
    'cacheDirWritable' => is_writable($cacheDir),
];

$details = request_bool('details', false);
$live = request_bool('live', false);
if ($details || $live) {
    admin_require_token_or_session();
    $checks += [
        'phpVersion' => PHP_VERSION,
        'adminConfigured' => admin_configured_token_value() !== '',
        'curlAvailable' => function_exists('curl_init'),
        'allowUrlFopen' => filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN),
    ];

    $cacheFiles = glob($cacheDir . '/{,*/}*.json', GLOB_BRACE);
    $checks['cacheFileCount'] = is_array($cacheFiles) ? count(array_filter($cacheFiles, 'is_file')) : 0;
    $checks['lastPruneAt'] = is_file($cacheDir . '/.last-prune') ? gmdate('c', (int) filemtime($cacheDir . '/.last-prune')) : null;

    if ($live) {
        try {
            http_get_json(OPENMETEO_GEO_ENDPOINT . '?' . http_build_query(['name' => 'Rimini', 'count' => 1, 'format' => 'json']), 5);
            $checks['openMeteoGeocode'] = true;
        } catch (Throwable $e) {
            $checks['openMeteoGeocode'] = false;
            $checks['openMeteoGeocodeError'] = $e->getMessage();
        }
        try {
            $query = '[out:json][timeout:5];node(44.058,12.565,44.059,12.566);out 1;';
            overpass_fetch($query, overpass_region(44.058,12.565,1));
            $checks['overpass'] = overpass_last_cache() === 'live' ? true : null;
            $checks['overpassCache'] = overpass_last_cache();
            $checks['providerDiagnostics'] = overpass_pool()->diagnostics();
        } catch (Throwable $e) {
            $checks['overpass'] = false;
            $checks['overpassError'] = $e->getMessage();
        }
    }
}

$ok = $checks['cacheDirExists'] && $checks['cacheDirWritable'];
json_response([
    'ok' => $ok,
    'generatedAt' => gmdate('c'),
    'checks' => $checks,
], $ok ? 200 : 503);
