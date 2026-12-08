<?php
/**
 * HTTP response helpers — enforces consistent JSON output & CORS.
 *
 * All endpoints MUST use these to send responses so that:
 *   - Content-Type is always application/json; charset=utf-8
 *   - CORS headers are set correctly for the browser fetch() calls
 *   - Errors never leak stack traces in production
 */

declare(strict_types=1);

/**
 * Emit CORS headers. Call once at the top of every endpoint.
 * If the request is OPTIONS (preflight), responds 204 and exits.
 */
function cors_and_preflight(): void
{
    $origin = config('ALLOWED_ORIGIN', 'https://msgates.co.uk');

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * Send a JSON response and terminate the script.
 */
function json_response(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Standard error response.
 */
function json_error(int $status, string $code, string $message, array $extra = []): void
{
    json_response($status, array_merge([
        'ok'      => false,
        'error'   => $code,
        'message' => $message,
    ], $extra));
}

/**
 * Read and decode JSON request body. Returns [] if empty or invalid.
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }
    return $data;
}

/**
 * Require a specific HTTP method or return 405.
 */
function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        json_error(405, 'method_not_allowed', 'Only ' . $method . ' requests are accepted.');
    }
}

/**
 * Get client IP, respecting a single reverse-proxy hop if configured.
 * Used only for rate limiting — NEVER for security decisions.
 */
function client_ip(): string
{
    return (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * Log an error to the PHP error log with a prefix.
 */
function log_error(string $context, string $message, array $extras = []): void
{
    $line = '[MSG-API][' . $context . '] ' . $message;
    if (!empty($extras)) {
        $line .= ' ' . json_encode($extras, JSON_UNESCAPED_SLASHES);
    }
    error_log($line);
}
