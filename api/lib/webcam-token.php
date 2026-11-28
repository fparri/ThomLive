<?php
declare(strict_types=1);

function webcam_proxy_secret(): string
{
    $secret = trim(defined('WEBCAM_IMAGE_PROXY_SECRET') ? (string) WEBCAM_IMAGE_PROXY_SECRET : '');
    return strlen($secret) >= 32 ? $secret : '';
}

function webcam_proxy_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function webcam_proxy_base64url_decode(string $value): string
{
    $normalized = strtr($value, '-_', '+/');
    $pad = strlen($normalized) % 4;
    if ($pad) $normalized .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode($normalized, true);
    return is_string($decoded) ? $decoded : '';
}

function webcam_proxy_sign_url(string $url, int $ttlSeconds = 2700): ?string
{
    $secret = webcam_proxy_secret();
    if ($secret === '' || !preg_match('/^https:\/\//i', $url)) return null;

    $payload = webcam_proxy_base64url_encode(json_encode([
        'u' => $url,
        'e' => time() + max(60, min(3600, $ttlSeconds)),
    ], JSON_UNESCAPED_SLASHES));
    $signature = hash_hmac('sha256', $payload, $secret, true);
    return $payload . '.' . webcam_proxy_base64url_encode($signature);
}

function webcam_proxy_verify_token(string $token): ?string
{
    $secret = webcam_proxy_secret();
    if ($secret === '' || substr_count($token, '.') !== 1) return null;
    [$payload, $provided] = explode('.', $token, 2);
    $expected = webcam_proxy_base64url_encode(hash_hmac('sha256', $payload, $secret, true));
    if (!hash_equals($expected, $provided)) return null;

    $decoded = json_decode(webcam_proxy_base64url_decode($payload), true);
    if (!is_array($decoded) || !is_string($decoded['u'] ?? null) || !is_numeric($decoded['e'] ?? null)) return null;
    if ((int) $decoded['e'] < time()) return null;
    return (string) $decoded['u'];
}

function webcam_attach_signed_proxy(array $payload): array
{
    foreach (['webcam'] as $field) {
        if (is_array($payload[$field] ?? null)) {
            $token = webcam_proxy_sign_url((string) ($payload[$field]['image'] ?? ''));
            $payload[$field]['imageProxy'] = $token ? 'api/webcam-image.php?t=' . rawurlencode($token) : null;
            unset($payload[$field]['image']);
        }
    }
    if (is_array($payload['alternatives'] ?? null)) {
        foreach ($payload['alternatives'] as &$webcam) {
            if (!is_array($webcam)) continue;
            $token = webcam_proxy_sign_url((string) ($webcam['image'] ?? ''));
            $webcam['imageProxy'] = $token ? 'api/webcam-image.php?t=' . rawurlencode($token) : null;
            unset($webcam['image']);
        }
        unset($webcam);
    }
    return $payload;
}
