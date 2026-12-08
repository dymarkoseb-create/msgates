<?php
/**
 * Endpoint: GET /api/health.php
 *
 * Returns basic deployment info. Safe to call publicly — does not expose secrets.
 * Use this first after deploy to verify PHP is running, .env is loaded, curl works.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';

try {
    cors_and_preflight();

    $checks = [
        'php_version'    => PHP_VERSION,
        'curl_loaded'    => extension_loaded('curl'),
        'openssl_loaded' => extension_loaded('openssl'),
        'env_loaded'     => config('APP_ENV') !== null,
        'origin_set'     => config('ORIGIN_POSTCODE') !== null,
        'google_key_set' => config('GOOGLE_MAPS_API_KEY') !== null,
        'cache_writable' => is_writable(MSG_CACHE_DIR),
    ];

    $allOk = !in_array(false, $checks, true) && !in_array(null, $checks, true);

    json_response(200, [
        'ok'     => $allOk,
        'checks' => $checks,
        'time'   => gmdate('c'),
    ]);
} catch (Throwable $e) {
    json_response(500, [
        'ok' => false,
        'error' => $e->getMessage(),
    ]);
}
