<?php
declare(strict_types=1);

/**
 * MS Gates chat session storage.
 *
 * Stores chat conversations as JSON files in api/cache/chat-sessions.
 */

function chat_sessions_dir(): string
{
    return MSG_CACHE_DIR . '/chat-sessions';
}

function chat_safe_session_id(string $sessionId): string
{
    $sessionId = trim($sessionId);

    if ($sessionId === '') {
        return 'server_' . bin2hex(random_bytes(8));
    }

    return preg_replace('/[^a-zA-Z0-9_\-]/', '_', $sessionId) ?? 'server_' . bin2hex(random_bytes(8));
}

function chat_session_path(string $sessionId): string
{
    $dir = chat_sessions_dir();

    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    return $dir . '/' . chat_safe_session_id($sessionId) . '.json';
}

function chat_load_session(string $sessionId): array
{
    $path = chat_session_path($sessionId);

    if (!is_readable($path)) {
        return [
            'sessionId' => chat_safe_session_id($sessionId),
            'createdAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
            'messages' => [],
        ];
    }

    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [
            'sessionId' => chat_safe_session_id($sessionId),
            'createdAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
            'messages' => [],
        ];
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        return [
            'sessionId' => chat_safe_session_id($sessionId),
            'createdAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
            'messages' => [],
        ];
    }

    if (!isset($data['messages']) || !is_array($data['messages'])) {
        $data['messages'] = [];
    }

    return $data;
}

function chat_save_session(array $session): void
{
    $sessionId = chat_safe_session_id((string)($session['sessionId'] ?? ''));
    $session['sessionId'] = $sessionId;
    $session['updatedAt'] = gmdate('c');

    if (!isset($session['createdAt'])) {
        $session['createdAt'] = gmdate('c');
    }

    if (!isset($session['messages']) || !is_array($session['messages'])) {
        $session['messages'] = [];
    }

    $path = chat_session_path($sessionId);

    file_put_contents(
        $path,
        json_encode($session, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

function chat_append_message(string $sessionId, string $role, string $content, array $meta = []): array
{
    $safeSessionId = chat_safe_session_id($sessionId);
    $session = chat_load_session($safeSessionId);

    $session['sessionId'] = $safeSessionId;

    $session['messages'][] = array_merge([
        'role' => $role,
        'content' => $content,
        'time' => gmdate('c'),
    ], $meta);

    if (count($session['messages']) > 100) {
        $session['messages'] = array_slice($session['messages'], -100);
    }

    chat_save_session($session);

    return $session;
}