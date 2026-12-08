<?php
declare(strict_types=1);

/**
 * Endpoint: POST /api/delivery-quote.php
 *
 * Calculates delivery price based on UK postcode.
 * Uses Google Routes API for distance, JSON file for cache.
 *
 * Request:
 *   POST { "postcode": "HU9 4HP" }
 *
 * Response (success):
 *   { "ok": true, "distanceMiles": 47, "band": "Up to 100 miles",
 *     "price": 180, "currency": "GBP", "cached": false, "outOfRange": false }
 *
 * Response (error):
 *   { "ok": false, "error": "invalid_postcode", "message": "..." }
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';
require_once MSG_LIB_DIR . '/postcode.php';
require_once MSG_LIB_DIR . '/routes.php';
require_once MSG_LIB_DIR . '/distance_cache.php';
require_once MSG_LIB_DIR . '/delivery_bands.php';
require_once MSG_LIB_DIR . '/ratelimit.php';

/**
 * Internal error logger — writes to api/cache/error.log
 * Folder is protected by .htaccess (deny all from web).
 */
function msg_log_error(string $context, string $message, array $extra = []): void
{
    $logFile = MSG_CACHE_DIR . '/error.log';
    $entry = sprintf(
        "[%s] [%s] %s %s\n",
        gmdate('c'),
        $context,
        $message,
        !empty($extra) ? json_encode($extra, JSON_UNESCAPED_SLASHES) : ''
    );
    @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
}

try {
    cors_and_preflight();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
    }

    // Rate limit per IP
    $rateLimit = config_int('RATE_LIMIT_PER_MINUTE', 20);
    if (!rate_limit_check('delivery', $_SERVER['REMOTE_ADDR'] ?? 'unknown', $rateLimit)) {
        json_response(429, [
            'ok' => false,
            'error' => 'rate_limited',
            'message' => 'Too many requests. Please wait a moment and try again.',
        ]);
    }

    // Parse JSON body
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body) || empty($body['postcode'])) {
        json_response(400, [
            'ok' => false,
            'error' => 'missing_postcode',
            'message' => 'Postcode is required.',
        ]);
    }

    $rawPostcode = trim((string) $body['postcode']);

    // Validate + normalize postcode
    $normalized = normalize_postcode($rawPostcode);
    if ($normalized === null) {
        json_response(400, [
            'ok' => false,
            'error' => 'invalid_postcode',
            'message' => 'Please enter a valid UK postcode (e.g. HU1 1AA).',
        ]);
    }

    $destOutcode = postcode_outcode($normalized);

    $originPostcode = config_required('ORIGIN_POSTCODE');
    $originOutcode = postcode_outcode(normalize_postcode($originPostcode) ?? $originPostcode);

    // Check cache first
    $cached = distance_cache_get($originOutcode, $destOutcode);
    $distanceMiles = null;
    $fromCache = false;

    if ($cached !== null && isset($cached['distanceMiles'])) {
        $distanceMiles = (int) $cached['distanceMiles'];
        $fromCache = true;
    } else {
        // Call Google Routes API
        $routes = new RoutesApi();
        $result = $routes->computeDistance($originPostcode, $normalized);

        if (!$result['ok']) {
            msg_log_error('routes', 'Google Routes API failed', [
                'origin' => $originPostcode,
                'destination' => $normalized,
                'error' => $result['error'] ?? 'unknown',
            ]);
            json_response(502, [
                'ok' => false,
                'error' => 'distance_lookup_failed',
                'message' => 'Could not calculate delivery distance. Please contact us.',
            ]);
        }

        $distanceMiles = $result['distanceMiles'];
        @distance_cache_set($originOutcode, $destOutcode, $distanceMiles);
    }

    // Match to delivery band
    $band = find_delivery_band($distanceMiles);

    if ($band === null) {
        // Out of range (>300 miles)
        json_response(200, [
            'ok'            => true,
            'distanceMiles' => $distanceMiles,
            'band'          => null,
            'price'         => 0,
            'currency'      => 'GBP',
            'cached'        => $fromCache,
            'outOfRange'    => true,
        ]);
    }

    json_response(200, [
        'ok'            => true,
        'distanceMiles' => $distanceMiles,
        'band'          => $band['name'],
        'price'         => $band['price'],
        'currency'      => 'GBP',
        'cached'        => $fromCache,
        'outOfRange'    => false,
    ]);

} catch (Throwable $e) {
    msg_log_error('delivery-quote', 'Unhandled exception: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'class' => get_class($e),
    ]);
    json_response(500, [
        'ok' => false,
        'error' => 'server_error',
        'message' => 'An unexpected error occurred. Please contact us.',
    ]);
}