<?php
declare(strict_types=1);
require_once __DIR__ . '/overpass-pool.php';
function overpass_pool(): ThomOverpassPool {
    static $pool;
    return $pool ??= new ThomOverpassPool(cache_typed_dir('overpass'), app_http_user_agent());
}
// Conservative interior envelopes; outside these use global mirrors, not guessed coverage.
function overpass_region(float $lat, float $lon, float $radius): ?string {
    $dy = ($radius + 20) / 110;
    $dx = $dy / max(0.1, cos(deg2rad(min(89.0, abs($lat) + $dy))));
    $boxes = ['eu'=>[38, 60, -8, 25], 'na'=>[30, 58, -125, -67], 'ca'=>[10, 17, -89, -83],
        'sa'=>[-50, 7, -77, -36], 'as'=>[12, 54, 78, 130], 'af'=>[-32, 29, -15, 38], 'oc'=>[-39, -15, 114, 151]];
    foreach ($boxes as $region => [$south,$north,$west,$east]) {
        if ($lat-$dy>$south && $lat+$dy<$north && $lon-$dx>$west && $lon+$dx<$east) return $region;
    }
    return null;
}
function overpass_fetch(string $query, ?string $region = null): array {
    $result = overpass_pool()->query($query, $region);
    $GLOBALS['thom_overpass_last'] = $result['cache'];
    return $result['data'];
}
function overpass_last_cache(): string { return $GLOBALS['thom_overpass_last'] ?? 'live'; }
