<?php
/**
 * Endpoint: POST /api/create-checkout.php
 *
 * Called by frontend when customer clicks "Buy Now" in the configurator.
 *
 * Request body (JSON):
 *   The full payload from buildPayload('buy_now') in sliding-gates/index.html
 *
 * Response (success):
 *   {
 *     "ok": true,
 *     "stripeUrl": "https://checkout.stripe.com/c/pay/cs_test_...",
 *     "orderId": "GT-2026-000123"
 *   }
 *   → Frontend redirects window.location.href = stripeUrl
 *
 * Response (error):
 *   {
 *     "ok": false,
 *     "error": "Human-readable message",
 *     "errorCode": "validation_failed" | "price_mismatch" | "airtable_failed" | "stripe_failed" | "rate_limited"
 *   }
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';
require_once MSG_LIB_DIR . '/ratelimit.php';
require_once MSG_LIB_DIR . '/calculate.php';
require_once MSG_LIB_DIR . '/airtable.php';
require_once MSG_LIB_DIR . '/stripe.php';
require_once MSG_LIB_DIR . '/orders.php';

/**
 * Internal error logger — writes to api/cache/error.log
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

    // Rate limit per IP — stricter than delivery quote (orders are more sensitive)
    $rateLimit = config_int('RATE_LIMIT_PER_MINUTE', 20);
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!rate_limit_check('checkout', $ip, max(5, (int)($rateLimit / 2)))) {
        json_response(429, [
            'ok'        => false,
            'error'     => 'Too many requests. Please wait a moment and try again.',
            'errorCode' => 'rate_limited',
        ]);
    }

    // Parse JSON body
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);

    if (!is_array($payload)) {
        json_response(400, [
            'ok'        => false,
            'error'     => 'Invalid request body.',
            'errorCode' => 'invalid_json',
        ]);
    }

    // Hand off to orders_create_buy_now() for full flow
    $result = orders_create_buy_now($payload);

    if (!$result['ok']) {
        // Don't leak internal details in the response — they go to log only
        $httpStatus = match ($result['errorCode']) {
            'validation_failed' => 400,
            'invalid_orderType' => 400,
            'price_mismatch'    => 422,
            'airtable_failed'   => 502,
            'stripe_failed'     => 502,
            default             => 500,
        };

        json_response($httpStatus, [
            'ok'        => false,
            'error'     => $result['error'],
            'errorCode' => $result['errorCode'],
            'orderId'   => $result['orderId'],
        ]);
    }

    json_response(200, [
        'ok'        => true,
        'stripeUrl' => $result['stripeUrl'],
        'orderId'   => $result['orderId'],
    ]);

} catch (Throwable $e) {
    msg_log_error('create-checkout', 'Unhandled exception: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'class' => get_class($e),
    ]);
    json_response(500, [
        'ok'        => false,
        'error'     => 'An unexpected error occurred. Please contact us at sales@msgates.co.uk.',
        'errorCode' => 'server_error',
    ]);
}