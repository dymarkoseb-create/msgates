<?php
/**
 * MS Gates UK — Central configuration loader.
 *
 * Responsibilities:
 *   - Parse .env into environment variables
 *   - Expose helper config() for safe access
 *   - Configure error reporting based on APP_ENV
 *   - Define base paths
 *
 * This file MUST be required by every endpoint as the first thing.
 */

declare(strict_types=1);

// ---------------------------------------------------------------
// Base paths
// ---------------------------------------------------------------
define('MSG_API_ROOT', __DIR__);
define('MSG_LIB_DIR',   MSG_API_ROOT . '/_lib');
define('MSG_CACHE_DIR', MSG_API_ROOT . '/cache');

// ---------------------------------------------------------------
// .env loader (minimal, no external dependencies)
// ---------------------------------------------------------------
/**
 * Parse a .env file into $_ENV.
 * Supports:
 *   KEY=value
 *   KEY="value with spaces"
 *   # comments on their own line
 *   empty lines
 *
 * Ignores: inline comments after values, variable interpolation, export prefixes.
 */
function msg_load_env(string $path): void
{
    if (!is_readable($path)) {
        throw new RuntimeException('.env file is missing or unreadable at: ' . $path);
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException('Failed to read .env file.');
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === '#') {
            continue;
        }
        if (!str_contains($trimmed, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $trimmed, 2);
        $key = trim($key);
        $value = trim($value);

        // Strip surrounding quotes if present
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            if (substr($value, -1) === $quote) {
                $value = substr($value, 1, -1);
            }
        }

        // Do not override variables already set by the webserver
        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

msg_load_env(MSG_API_ROOT . '/.env');

// ---------------------------------------------------------------
// Config accessor
// ---------------------------------------------------------------
/**
 * Read a config value with type-safe default.
 * Looks in $_ENV first, then falls back to getenv().
 */
function config(string $key, ?string $default = null): ?string
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }
    return $value;
}

function config_int(string $key, int $default): int
{
    $value = config($key);
    if ($value === null) {
        return $default;
    }
    return (int) $value;
}

function config_required(string $key): string
{
    $value = config($key);
    if ($value === null) {
        throw new RuntimeException("Missing required config: {$key}");
    }
    return $value;
}

// ---------------------------------------------------------------
// Error reporting — driven by APP_ENV
// ---------------------------------------------------------------
$appEnv = config('APP_ENV', 'production');

if ($appEnv === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
    ini_set('display_errors', '0');
}

// Log errors to a file we can read later (never to the response body)
ini_set('log_errors', '1');
ini_set('error_log', MSG_CACHE_DIR . '/php-errors.log');

// ---------------------------------------------------------------
// Ensure cache directory is writable (fail fast with clear message)
// ---------------------------------------------------------------
if (!is_dir(MSG_CACHE_DIR)) {
    @mkdir(MSG_CACHE_DIR, 0755, true);
}
if (!is_writable(MSG_CACHE_DIR)) {
    throw new RuntimeException('Cache directory is not writable: ' . MSG_CACHE_DIR);
}
