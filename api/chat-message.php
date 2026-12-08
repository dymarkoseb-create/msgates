<?php
declare(strict_types=1);

/**
 * Endpoint: POST /api/chat-message.php
 *
 * Test chat endpoint for MS Gates FAQ/RAG logic.
 * This version does not use OpenAI yet.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';
require_once MSG_LIB_DIR . '/ratelimit.php';
require_once MSG_LIB_DIR . '/faq_search.php';
require_once MSG_LIB_DIR . '/chat_session.php';

function msg_chat_log_error(string $context, string $message, array $extra = []): void
{
    $logFile = MSG_CACHE_DIR . '/chat-error.log';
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

    require_method('POST');

    $rateLimit = config_int('RATE_LIMIT_PER_MINUTE', 20);
    if (!rate_limit_check('chat', $_SERVER['REMOTE_ADDR'] ?? 'unknown', $rateLimit)) {
        json_response(429, [
            'ok' => false,
            'error' => 'rate_limited',
            'message' => 'Too many requests. Please wait a moment and try again.',
        ]);
    }

    $body = read_json_body();
    $message = trim((string)($body['message'] ?? ''));
    $sessionId = trim((string)($body['sessionId'] ?? ''));

    if ($sessionId === '') {
        $sessionId = 'server_' . bin2hex(random_bytes(8));
    }

    $history = $body['history'] ?? [];

    if (!is_array($history)) {
        $history = [];
    }

    $history = array_slice($history, -12);

    if ($message === '') {
        json_response(400, [
            'ok' => false,
            'error' => 'missing_message',
            'message' => 'Message is required.',
        ]);
    }

    if (mb_strlen($message, 'UTF-8') > 1000) {
        json_response(400, [
            'ok' => false,
            'error' => 'message_too_long',
            'message' => 'Message is too long.',
        ]);
    }

    chat_append_message($sessionId, 'user', $message, [
    'source' => 'website_chat',
    'ip' => client_ip(),
]);

    $matches = faq_search($message, 5);
    $best = $matches[0] ?? null;

    if ($best === null) {
        chat_append_message($sessionId, 'assistant', 'I’m not fully sure based on the available FAQ. Please send a few more details or photos of the gate/entrance so MS Gates can review it properly.', [
            'route' => 'human_review',
            'intent' => 'human_contact',
        ]);
        json_response(200, [
            'ok' => true,
            'route' => 'human_review',
            'sessionId' => $sessionId,
            'historyCount' => count($history),
            'answer' => 'I’m not fully sure based on the available FAQ. Please send a few more details or photos of the gate/entrance so MS Gates can review it properly.',
            'faqId' => null,
            'intent' => null,
            'rules' => [],
            'matches' => [],
        ]);
    }

    $route = faq_decide_route($message, $best);

   if ($route['route'] === 'calculator_or_quote') {
    $priceFlow = faq_price_flow_response();

    chat_append_message($sessionId, 'assistant', $priceFlow['answer'], [
        'route' => 'calculator_or_quote',
        'intent' => 'price_question',
    ]);

    json_response(200, [
        'ok' => true,
        'route' => 'calculator_or_quote',
        'sessionId' => $sessionId,
        'historyCount' => count($history),
        'answer' => $priceFlow['answer'],
        'nextQuestions' => $priceFlow['nextQuestions'],
        'calculatorUrl' => $priceFlow['calculatorUrl'],
        'contactUrl' => $priceFlow['contactUrl'],
        'faqId' => null,
        'intent' => 'price_question',
        'rules' => [],
        'matches' => [],
    ]);
}

    if ($route['route'] === 'service_support') {
    $serviceFlow = faq_service_flow_response();
    chat_append_message($sessionId, 'assistant', $serviceFlow['answer'], [
    'route' => 'service_support',
    'intent' => 'service_problem',
          ]);
    json_response(200, [
        'ok' => true,
        'route' => 'service_support',
        'sessionId' => $sessionId,
        'historyCount' => count($history),
        'answer' => $serviceFlow['answer'],
        'nextQuestions' => $serviceFlow['nextQuestions'],
       'faqId' => null,
        'intent' => 'service_problem',
        'rules' => [],
        'matches' => [],
    ]);
}
    $ruleDetails = faq_get_rule_details($best['rules'] ?? []);
    chat_append_message($sessionId, 'assistant', (string)($best['answer'] ?? ''), [
    'route' => $route['route'],
    'faqId' => $best['id'] ?? null,
    'intent' => $best['intent'] ?? null,
    'rules' => $best['rules'] ?? [],
]);
    json_response(200, [
        'ok' => true,
        'route' => $route['route'],
        'sessionId' => $sessionId,
        'historyCount' => count($history),
        'routeNote' => $route['note'],
        'answer' => $best['answer'] ?? '',
        'faqId' => $best['id'] ?? null,
        'question' => $best['question'] ?? '',
        'category' => $best['category_title'] ?? '',
        'intent' => $best['intent'] ?? null,
        'rules' => $best['rules'] ?? [],
        'ruleDetails' => $ruleDetails,
        'matches' => array_map(function ($item) {
            return [
                'id' => $item['id'] ?? null,
                'score' => $item['score'] ?? 0,
                'question' => $item['question'] ?? '',
                'intent' => $item['intent'] ?? null,
                'rules' => $item['rules'] ?? [],
            ];
        }, $matches),
    ]);

} catch (Throwable $e) {
    msg_chat_log_error('chat-message', 'Unhandled exception: ' . $e->getMessage(), [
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