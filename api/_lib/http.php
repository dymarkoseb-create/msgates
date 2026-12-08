<?php
/**
 * HTTP helper — thin wrapper around curl.
 *
 * Why a wrapper:
 *   - Consistent timeouts across all external calls
 *   - Structured error handling (no exceptions thrown across layers)
 *   - Central place to add retries / metrics later
 *
 * Usage:
 *   $result = http_request('POST', $url, ['h1: v1'], ['key' => 'value']);
 *   if ($result['ok']) { ... use $result['data'] ... }
 */

declare(strict_types=1);

/**
 * Execute an HTTP request.
 *
 * @param string $method   'GET' | 'POST' | 'PATCH' | 'DELETE'
 * @param string $url      Full URL including query string
 * @param array  $headers  Array of "Header-Name: value" strings
 * @param mixed  $body     Array (will be JSON-encoded) or raw string or null
 * @param int    $timeout  Seconds (default 15)
 *
 * @return array {
 *   ok:         bool,       // true if HTTP 2xx
 *   status:    int,         // HTTP status code (0 on network error)
 *   data:      mixed,       // Parsed JSON response body, or null if not JSON
 *   raw:       string,      // Raw response body
 *   error:     string|null  // Error message, or null on success
 * }
 */
function http_request(
    string $method,
    string $url,
    array $headers = [],
    mixed $body = null,
    int $timeout = 15
): array {
    $ch = curl_init();

    $method = strtoupper($method);
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_USERAGENT, 'MSGates-API/1.0');

    // Body handling
    $finalHeaders = $headers;
    if ($body !== null) {
        if (is_array($body)) {
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                curl_close($ch);
                return [
                    'ok' => false, 'status' => 0, 'data' => null, 'raw' => '',
                    'error' => 'Failed to JSON-encode request body: ' . json_last_error_msg(),
                ];
            }
            $finalHeaders[] = 'Content-Type: application/json; charset=utf-8';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }
    }

    switch ($method) {
        case 'POST':
            curl_setopt($ch, CURLOPT_POST, true);
            break;
        case 'GET':
            // default
            break;
        default:
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }

    if (!empty($finalHeaders)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $finalHeaders);
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return [
            'ok' => false, 'status' => 0, 'data' => null, 'raw' => '',
            'error' => 'Network error: ' . $curlErr,
        ];
    }

    // Best-effort JSON parse
    $data = null;
    if ($raw !== '') {
        $parsed = json_decode((string) $raw, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $data = $parsed;
        }
    }

    $ok = $status >= 200 && $status < 300;
    return [
        'ok' => $ok,
        'status' => $status,
        'data' => $data,
        'raw' => (string) $raw,
        'error' => $ok ? null : ('HTTP ' . $status),
    ];
}
