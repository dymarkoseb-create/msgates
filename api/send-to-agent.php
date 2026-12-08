<?php
/**
 * Endpoint: POST /api/send-to-agent.php
 *
 * Wołany przez frontend, gdy klient kliknie "Chcę wycenę PDF" w konfiguratorze.
 * Wysyła dane bramy do agenta osobistego na Telegramie, który generuje
 * ofertę + BOM + rysunki i wysyła je na e-mail właściciela (Sebastiana).
 *
 * Request body (JSON): pełny payload z buildPayload('pdf_quote').
 *
 * Response (sukces):
 *   { "ok": true, "quoteNo": "GT-2026-00215" }
 *
 * Response (błąd):
 *   { "ok": false, "error": "...", "errorCode": "missing_email|incomplete_config|telegram_failed|..." }
 *
 * Wzorzec 1:1 z create-checkout.php (cienki endpoint -> gruba funkcja w _lib/orders.php).
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';
require_once MSG_LIB_DIR . '/ratelimit.php';
require_once MSG_LIB_DIR . '/calculate.php';
require_once MSG_LIB_DIR . '/orders.php';

/**
 * Internal error logger — writes to api/cache/error.log
 * (Identyczna definicja jak w create-checkout.php — msg_log_error nie jest
 * funkcją globalną z _lib, więc każdy endpoint definiuje ją u siebie.)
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

    // Rate limit per IP — jak w innych endpointach formularzowych.
    $rateLimit = config_int('RATE_LIMIT_PER_MINUTE', 20);
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!rate_limit_check('send_to_agent', $ip, $rateLimit)) {
        json_response(429, [
            'ok'        => false,
            'error'     => 'Too many requests. Please wait a moment and try again.',
            'errorCode' => 'rate_limited',
        ]);
    }

    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        json_response(400, [
            'ok'        => false,
            'error'     => 'Invalid request body.',
            'errorCode' => 'invalid_json',
        ]);
    }

    $result = orders_send_to_agent($payload);

    if (!$result['ok']) {
        $httpStatus = match ($result['errorCode']) {
            'missing_email', 'incomplete_config', 'invalid_payload' => 400,
            'telegram_failed', 'counter_failed'                     => 502,
            default                                                 => 500,
        };
        json_response($httpStatus, [
            'ok'        => false,
            'error'     => $result['error'],
            'errorCode' => $result['errorCode'],
            'quoteNo'   => $result['quoteNo'],
        ]);
    }

    json_response(200, [
        'ok'      => true,
        'quoteNo' => $result['quoteNo'],
    ]);

} catch (Throwable $e) {
    msg_log_error('send-to-agent', 'Unhandled exception: ' . $e->getMessage(), [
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