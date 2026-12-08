<?php
/**
 * Endpoint: GET /api/agent-pull.php
 *
 * Odpytywany przez agenta (Contabo) co kilka sekund. Oddaje zlecenia
 * zebrane w kolejce (api/queue/*.json przez send-to-agent.php) i USUWA
 * oddane pliki, żeby nie zostały przetworzone dwa razy.
 *
 * Telegram jest pominięty — bot nie odbiera wiadomości wysłanej własnym
 * tokenem, więc strona zapisuje do kolejki, a agent ją pobiera (pull).
 *
 * Autoryzacja: nagłówek  X-Agent-Secret: <AGENT_PULL_SECRET z .env>
 *   zły/brak klucza -> 403 (nikt obcy nie pobierze zleceń klientów).
 *
 * Response (sukces):
 *   { "ok": true, "orders": [ { "order_id": "...", "quote_input": {...}, "queued_at": "..." }, ... ] }
 *   Pusta kolejka -> { "ok": true, "orders": [] }
 *
 * Response (błąd):
 *   { "ok": false, "error": "..." }
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';

// Katalog kolejki (spójnie z orders.php / config.php): api/queue.
if (!defined('MSG_QUEUE_DIR')) {
    define('MSG_QUEUE_DIR', MSG_API_ROOT . '/queue');
}

/**
 * Logger błędów — jak w pozostałych endpointach (api/cache/error.log).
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

/**
 * Odczyt nagłówka X-Agent-Secret niezależnie od konfiguracji serwera.
 */
function pull_read_secret_header(): string
{
    // Najpewniejsze źródło: $_SERVER['HTTP_X_AGENT_SECRET'].
    if (!empty($_SERVER['HTTP_X_AGENT_SECRET'])) {
        return (string) $_SERVER['HTTP_X_AGENT_SECRET'];
    }
    // Fallback: niektóre serwery trzymają nagłówki tylko w getallheaders().
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'X-Agent-Secret') === 0) {
                return (string) $v;
            }
        }
    }
    return '';
}

try {
    cors_and_preflight();

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        json_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
    }

    // --- Autoryzacja ---
    $expected = config_required('AGENT_PULL_SECRET');
    $provided = pull_read_secret_header();
    if ($provided === '' || !hash_equals($expected, $provided)) {
        json_response(403, ['ok' => false, 'error' => 'forbidden']);
    }

    // --- Kolejka ---
    $dir = MSG_QUEUE_DIR;
    if (!is_dir($dir)) {
        // Brak katalogu = brak zleceń (jeszcze nikt nic nie wysłał).
        json_response(200, ['ok' => true, 'orders' => []]);
    }

    // Ile zleceń oddać na jedno odpytanie (zabezpiecznie przed wielką paczką).
    $maxBatch = 20;

    $files = glob($dir . '/*.json');
    if ($files === false) {
        $files = [];
    }
    sort($files); // FIFO — najstarsze (najmniejszy numer) pierwsze.

    $orders = [];
    $count = 0;
    foreach ($files as $path) {
        if ($count >= $maxBatch) {
            break;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            continue; // plik zniknął/locked — pominie, weźmie następnym razem.
        }
        $record = json_decode($raw, true);
        if (!is_array($record) || !isset($record['quote_input'])) {
            // Uszkodzony plik — odłóż na bok, żeby nie blokował kolejki.
            @unlink($path);
            msg_log_error('agent-pull', 'Bad queue file removed', ['file' => basename($path)]);
            continue;
        }
        $orders[] = $record;
        // Usuwamy dopiero PO udanym odczycie — zlecenie wychodzi do agenta.
        @unlink($path);
        $count++;
    }

    json_response(200, ['ok' => true, 'orders' => $orders]);

} catch (Throwable $e) {
    msg_log_error('agent-pull', 'Unhandled exception: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'class' => get_class($e),
    ]);
    json_response(500, ['ok' => false, 'error' => 'server_error']);
}