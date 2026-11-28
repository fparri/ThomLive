<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/lib/webcam-token.php';
enforce_request_method('GET');
rate_limit_or_error('webcam-image', 90, 60);

const WEBCAM_IMAGE_TIMEOUT_SECONDS = 12;
const WEBCAM_IMAGE_MAX_BYTES = 5242880;
const WEBCAM_IMAGE_MAX_REDIRECTS = 2;

function webcam_image_error(int $status, string $message): void
{
    http_response_code($status);
    json_headers();
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function webcam_image_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Risolve la destinazione una sola volta e restituisce solo IP pubblici.
 * Gli IP vengono poi fissati nella richiesta cURL per evitare una seconda
 * risoluzione DNS tra controllo e connessione.
 */
function webcam_image_safe_target(string $url): ?array
{
    $parts = parse_url($url);
    if (!is_array($parts)) return null;
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $port = isset($parts['port']) ? (int) $parts['port'] : 443;
    if ($scheme !== 'https' || $host === '' || $port !== 443) return null;

    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return webcam_image_public_ip($host) ? ['host' => $host, 'ips' => [$host], 'literal' => true] : null;
    }

    if (!function_exists('dns_get_record')) return null;
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records) || !$records) return null;

    $ips = [];
    foreach ($records as $record) {
        $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '' || !webcam_image_public_ip($ip)) return null;
        $ips[] = $ip;
    }
    $ips = array_values(array_unique($ips));
    return $ips ? ['host' => $host, 'ips' => $ips, 'literal' => false] : null;
}

function webcam_image_absolute_redirect(string $location, string $baseUrl): string
{
    $location = trim($location);
    if ($location === '') return '';
    if (preg_match('/^https:\/\//i', $location)) return $location;
    $base = parse_url($baseUrl);
    if (!is_array($base) || empty($base['host'])) return '';
    $origin = 'https://' . $base['host'];
    if (substr($location, 0, 2) === '//') return 'https:' . $location;
    if (substr($location, 0, 1) === '/') return $origin . $location;
    $path = (string) ($base['path'] ?? '/');
    $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
    return $origin . $dir . $location;
}

function webcam_image_fetch_once(string $url, array $target): array
{
    if (function_exists('curl_init')) {
        $headers = [];
        $body = '';
        $tooLarge = false;
        $ch = curl_init($url);
        $resolve = [];
        if (empty($target['literal'])) {
            $addresses = [];
            foreach ((array) ($target['ips'] ?? []) as $ip) {
                $addresses[] = strpos((string) $ip, ':') !== false ? '[' . $ip . ']' : $ip;
            }
            if ($addresses) $resolve[] = (string) $target['host'] . ':443:' . implode(',', $addresses);
        }
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => WEBCAM_IMAGE_TIMEOUT_SECONDS,
            CURLOPT_USERAGENT => app_http_user_agent(),
            CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/png,image/jpeg,image/gif'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$headers): int {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > WEBCAM_IMAGE_MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve) $options[CURLOPT_RESOLVE] = $resolve;
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) (curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: ($headers['content-type'] ?? 'application/octet-stream'));
        $error = curl_error($ch);
        curl_close($ch);
        if ($tooLarge) webcam_image_error(413, 'Immagine webcam troppo grande');
        if ($ok === false || $error !== '') webcam_image_error(502, 'Errore caricamento immagine webcam');
        return [$status, $type, (string) ($headers['location'] ?? ''), $body];
    }

    webcam_image_error(503, 'Il proxy immagini richiede l’estensione PHP cURL');
}


$token = trim((string) ($_GET['t'] ?? ''));
$url = webcam_proxy_verify_token($token);
if ($url === null) webcam_image_error(403, 'Token immagine assente, scaduto o non valido');

for ($i = 0; $i <= WEBCAM_IMAGE_MAX_REDIRECTS; $i++) {
    $target = webcam_image_safe_target($url);
    if ($target === null) webcam_image_error(403, 'Destinazione immagine non consentita');
    [$status, $contentType, $location, $body] = webcam_image_fetch_once($url, $target);
    if ($status >= 300 && $status < 400 && $location !== '') {
        $url = webcam_image_absolute_redirect($location, $url);
        continue;
    }
    if ($status < 200 || $status >= 300) webcam_image_error(502, 'Provider webcam non disponibile');
    if (strlen($body) > WEBCAM_IMAGE_MAX_BYTES) webcam_image_error(413, 'Immagine webcam troppo grande');
    $detectedType = strtolower(trim(explode(';', $contentType, 2)[0]));
    if (function_exists('finfo_open') && function_exists('finfo_buffer')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detectedType = (string) finfo_buffer($finfo, $body);
            finfo_close($finfo);
        }
    }
    if (!in_array($detectedType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
        webcam_image_error(415, 'Formato immagine non consentito');
    }

    http_response_code(200);
    header('Content-Type: ' . $detectedType);
    header('Cache-Control: private, max-age=600');
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: default-src \'none\'; sandbox');
    echo $body;
    exit;
}

webcam_image_error(508, 'Troppi redirect immagine webcam');
