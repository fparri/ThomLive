<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
enforce_request_method('POST');
json_headers();
rate_limit_or_error('admin-login', 5, 300);

$raw = file_get_contents('php://input');
$payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
$token = is_array($payload) ? normalize_request_text((string) ($payload['token'] ?? '')) : '';
$csrfToken = admin_login_with_token($token);
app_log_event('admin_login', ['status' => 200]);
json_response([
    'ok' => true,
    'csrfToken' => $csrfToken,
    'expiresIn' => defined('ADMIN_SESSION_TTL') ? (int) ADMIN_SESSION_TTL : 60 * 60 * 8,
]);
