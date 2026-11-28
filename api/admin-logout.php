<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
enforce_request_method('POST');
json_headers();
admin_clear_session_cookie();
app_log_event('admin_logout', ['status' => 200]);
json_response(['ok' => true]);
