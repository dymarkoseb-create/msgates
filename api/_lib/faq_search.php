<?php
declare(strict_types=1);

/**
 * MS Gates FAQ search helper.
 *
 * Reads the local FAQ JSON knowledge base and returns the best matching records.
 */

function faq_knowledge_dir(): string
{
    return dirname(MSG_API_ROOT) . '/data/knowledge';
}

function faq_load_json_file(string $filename): array
{
    $path = faq_knowledge_dir() . '/' . $filename;

    if (!is_readable($path)) {
        throw new RuntimeException('Knowledge file is missing or unreadable: ' . $path);
    }

    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        throw new RuntimeException('Knowledge file is empty or unreadable: ' . $path);
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Knowledge file contains invalid JSON: ' . $path);
    }

    return $data;
}

function faq_load_items(): array
{
    $faq = faq_load_json_file('ms-gates-faq-en.json');

    if (!isset($faq['items']) || !is_array($faq['items'])) {
        throw new RuntimeException('FAQ JSON does not contain items array.');
    }

    return $faq['items'];
}

function faq_load_rules(): array
{
    $rulesFile = faq_load_json_file('ms-gates-rules.json');

    if (!isset($rulesFile['core_rules']) || !is_array($rulesFile['core_rules'])) {
        return [];
    }

    return $rulesFile['core_rules'];
}

function faq_tokenize(string $text): array
{
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
    $parts = preg_split('/\s+/', trim($text)) ?: [];

    $stopWords = [
        'a', 'an', 'the', 'is', 'are', 'was', 'were', 'do', 'does', 'can',
        'i', 'you', 'we', 'it', 'this', 'that', 'to', 'for', 'of', 'in',
        'on', 'with', 'and', 'or', 'but', 'be', 'have', 'has', 'had'
    ];

    return array_values(array_filter($parts, function ($word) use ($stopWords) {
        return $word !== '' && mb_strlen($word, 'UTF-8') > 1 && !in_array($word, $stopWords, true);
    }));
}

function faq_score_item(array $item, string $query): int
{
    $queryLower = mb_strtolower($query, 'UTF-8');

    $question = mb_strtolower((string)($item['question'] ?? ''), 'UTF-8');
    $answer = mb_strtolower((string)($item['answer'] ?? ''), 'UTF-8');
    $category = mb_strtolower((string)($item['category_title'] ?? ''), 'UTF-8');
    $topic = mb_strtolower((string)($item['topic'] ?? ''), 'UTF-8');
    $tags = mb_strtolower(implode(' ', $item['tags'] ?? []), 'UTF-8');

    $fullText = trim($question . ' ' . $answer . ' ' . $category . ' ' . $topic . ' ' . $tags);

    $words = faq_tokenize($query);
    $score = 0;

    foreach ($words as $word) {
        if (str_contains($question, $word)) {
            $score += 6;
        }
        if (str_contains($answer, $word)) {
            $score += 3;
        }
        if (str_contains($tags, $word)) {
            $score += 4;
        }
        if (str_contains($fullText, $word)) {
            $score += 1;
        }
    }

    if ($queryLower !== '' && str_contains($fullText, $queryLower)) {
        $score += 20;
    }

    return $score;
}

function faq_search(string $query, int $limit = 5): array
{
    $items = faq_load_items();
    $results = [];

    foreach ($items as $item) {
        $score = faq_score_item($item, $query);

        if ($score > 0) {
            $item['score'] = $score;
            $results[] = $item;
        }
    }

    usort($results, function ($a, $b) {
        return ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
    });

    return array_slice($results, 0, $limit);
}

function faq_decide_route(string $message, ?array $bestItem): array
{
    $text = mb_strtolower(
        $message . ' ' .
        (string)($bestItem['question'] ?? '') . ' ' .
        (string)($bestItem['answer'] ?? ''),
        'UTF-8'
    );

    if (
        str_contains($text, 'price') ||
        str_contains($text, 'cost') ||
        str_contains($text, 'how much') ||
        str_contains($text, 'quote')
    ) {
        return [
            'route' => 'calculator_or_quote',
            'note' => 'Customer may need calculator or quote flow.',
        ];
    }

    if (
        str_contains($text, 'not working') ||
        str_contains($text, 'does not close') ||
        str_contains($text, 'does not open') ||
        str_contains($text, 'fault') ||
        str_contains($text, 'repair')
    ) {
        return [
            'route' => 'service_support',
            'note' => 'Customer may need troubleshooting or service flow.',
        ];
    }

    return [
        'route' => 'rag_answer',
        'note' => 'Answer from FAQ/RAG knowledge base.',
    ];
}

function faq_get_rule_details(array $ruleIds): array
{
    $allRules = faq_load_rules();
    $matched = [];

    foreach ($ruleIds as $ruleId) {
        foreach ($allRules as $rule) {
            if (($rule['id'] ?? '') === $ruleId) {
                $matched[] = $rule;
                break;
            }
        }
    }

    return $matched;
}

function faq_price_flow_response(): array
{
    return [
        'answer' => 'For an accurate price, please use our online calculator. It calculates the gate based on width, height, gate system, style, automation, accessories, delivery and installation options. If your project is unusual, custom, a swing gate, repair, replacement, or you are not sure what will fit, please use the contact form and send photos or details so MS Gates can review it manually.',
        'calculatorUrl' => '/sliding-gates/',
        'contactUrl' => '/contact/',
        'nextQuestions' => [
            'Open the sliding gate calculator',
            'Contact MS Gates for a custom or swing gate quote',
            'Ask a technical question about gates'
        ],
    ];
}
function faq_service_flow_response(): array
{
    return [
        'answer' => 'If your gate does not close, first check whether anything is blocking the gate path, then check the photocells, remote control, power supply and whether the gate moves freely after manual release. If the gate is noisy, rubbing, stopping halfway or behaving unpredictably, it should be inspected before further use.',
        'nextQuestions' => [
            'Is anything physically blocking the gate path?',
            'Are the photocells clean and aligned?',
            'Does the gate open normally but refuse to close?',
            'Does the gate move freely by hand after manual release?',
            'Is there any noise, rubbing, grinding or jerking?',
            'Did the problem start after rain, wind, frost or a power cut?'
        ],
    ];
}