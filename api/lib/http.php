<?php
declare(strict_types=1);
require_once __DIR__ . "/provider-metrics.php";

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

    if ($status < 200 || $status >= 300 || !empty($decoded['error'])) {
        $message = $decoded['reason'] ?? $decoded['message'] ?? ('Errore HTTP ' . $status);
        throw new RuntimeException((string) $message);
    }

    return $decoded;
}

function http_get_json(string $url, int $timeoutSeconds = 12): array
{
    $start=microtime(true);
    try { $data=http_get_json_transport($url,$timeoutSeconds); provider_metric_record($url,true,$start); return $data; }
    catch(Throwable $e) {provider_metric_record($url,false,$start);throw $e;}
}
function http_get_json_transport(string $url,int $timeoutSeconds): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT => app_http_user_agent(),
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
            'header' => "User-Agent: " . app_http_user_agent() . "\r\nAccept: application/json\r\n",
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

/**
 * Esegue richieste JSON GET in parallelo quando curl_multi è disponibile.
 * Ogni elemento deve contenere almeno `url`; `id` viene preservato nel risultato.
 */
function http_get_json_many(array $requests, int $timeoutSeconds = 20, int $maxConcurrency = 4): array
{
    if (!$requests) {
        return [];
    }

    $maxConcurrency = max(1, min(8, $maxConcurrency));
    if (!function_exists('curl_multi_init') || !function_exists('curl_init')) {
        $results = [];
        foreach ($requests as $request) {
            $id = (string) ($request['id'] ?? count($results));
            try {
                $results[$id] = ['ok' => true, 'data' => http_get_json((string) $request['url'], $timeoutSeconds)];
            } catch (Throwable $e) {
                $results[$id] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        return $results;
    }

    $results = [];
    foreach (array_chunk($requests, $maxConcurrency) as $wave) {
        $multi = curl_multi_init();
        $handles = [];

        foreach ($wave as $request) {
            $id = (string) ($request['id'] ?? count($handles));
            $url = (string) ($request['url'] ?? '');
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_USERAGENT => app_http_user_agent(),
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_ENCODING => '',
            ]);
            curl_multi_add_handle($multi, $ch);
            $handleKey = is_object($ch) ? spl_object_id($ch) : (int) $ch;
            $handles[$handleKey] = ['id' => $id, 'handle' => $ch, 'url'=>$url,'start'=>microtime(true)];
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.5);
            }
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $entry) {
            $ch = $entry['handle'];
            $id = $entry['id'];
            $raw = curl_multi_getcontent($ch);
            $error = curl_error($ch);
            $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            try {
                if ($raw === false || $error !== '') {
                    throw new RuntimeException('Errore HTTP: ' . $error);
                }
                $results[$id] = ['ok' => true, 'data' => decode_json_response((string) $raw, $httpStatus, 'Open-Meteo')];
            } catch (Throwable $e) {
                $results[$id] = ['ok' => false, 'error' => $e->getMessage(), 'status' => $httpStatus];
            }
            provider_metric_record($entry['url'], (bool)$results[$id]['ok'], $entry['start'], $httpStatus);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
    }

    return $results;
}
