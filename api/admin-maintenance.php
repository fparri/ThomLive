<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
enforce_request_method('POST');
json_headers();
admin_require_token_or_session();
admin_require_csrf_header();

$raw = file_get_contents('php://input');
$payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
$action = is_array($payload) ? normalize_request_text((string) ($payload['action'] ?? 'pruneExpired')) : 'pruneExpired';

function maintenance_delete_matching(callable $predicate): array
{
    $files = glob(cache_dir() . '/{,*/}*.json', GLOB_BRACE);
    if (!is_array($files)) $files = [];
    $deleted = 0;
    $freed = 0;
    foreach ($files as $file) {
        if (!is_file($file) || !$predicate($file)) continue;
        $size = filesize($file);
        if (@unlink($file)) {
            $deleted++;
            $freed += $size !== false ? (int) $size : 0;
        }
    }
    return ['deleted' => $deleted, 'freedBytes' => $freed];
}

$result = null;
switch ($action) {
    case 'pruneExpired':
        $result = cache_prune(null, 0);
        break;
    case 'purgeNullIsland':
        $path = stats_file_path();
        $removed = 0;
        atomic_json_update($path, function (array $data) use (&$removed): array {
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            foreach ($items as $key => $item) {
                $lat = $item['lat'] ?? null;
                $lon = $item['lon'] ?? null;
                if (is_numeric($lat) && is_numeric($lon) && is_null_island((float) $lat, (float) $lon)) {
                    unset($items[$key]);
                    $removed++;
                }
            }
            $data['items'] = $items;
            $data['updatedAt'] = gmdate('c');
            return $data;
        }, ['version' => 2, 'items' => []]);
        $result = ['removed' => $removed];
        break;
    case 'purgeAllCache':
        $result = cache_purge_all_runtime_files();
        break;
    case 'purgeExpiredWeather':
        $now = time();
        $maxAge = cache_type_max_age_seconds('weather');
        $result = maintenance_delete_matching(static function (string $file) use ($now, $maxAge): bool {
            return cache_type_from_file($file) === 'weather' && ($now - (filemtime($file) ?: 0)) > $maxAge;
        });
        break;
    case 'resetGeocodeStats':
        @unlink(stats_search_file_path());
        $result = ['reset' => true, 'file' => 'stats-geocode.json'];
        break;
    case 'purgeOldStats':
        $days = defined('STATS_RETENTION_DAYS') ? (int) STATS_RETENTION_DAYS : 180;
        $cutoff = time() - max(1, $days) * 86400;
        $paths = [stats_file_path(), stats_search_file_path()];
        $removed = 0;
        foreach ($paths as $path) {
            atomic_json_update($path, function (array $data) use (&$removed, $cutoff): array {
                $items = is_array($data['items'] ?? null) ? $data['items'] : [];
                foreach ($items as $key => $item) {
                    $last = strtotime((string) ($item['lastSeen'] ?? ''));
                    if ($last !== false && $last < $cutoff) {
                        unset($items[$key]);
                        $removed++;
                    }
                }
                $data['items'] = $items;
                $data['updatedAt'] = gmdate('c');
                return $data;
            }, ['items' => []]);
        }
        $result = ['removed' => $removed, 'retentionDays' => $days];
        break;
    default:
        api_error('Azione manutenzione non valida.', 422);
}

if ($action !== 'purgeAllCache') {
    app_log_event('admin_maintenance', ['status' => 200, 'action' => $action]);
}
json_response(['ok' => true, 'action' => $action, 'result' => $result, 'generatedAt' => gmdate('c')]);
