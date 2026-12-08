<?php
/**
 * Simple file-based rate limiter.
 *
 * Strategy: fixed 60-second buckets per IP, stored in a single JSON file.
 * Good enough for MVP — max ~1000 IPs tracked simultaneously.
 *
 * Not suitable for high-scale scenarios; for that, use Redis or Cloudflare.
 */

declare(strict_types=1);

/**
 * Check whether an IP has exceeded the rate limit.
 * Returns true if request should be allowed, false if limited.
 * Increments the counter as a side effect.
 *
 * @param string $bucketName  Distinct bucket (e.g. "delivery") so endpoints don't share counters
 * @param string $ip          Client IP
 * @param int    $limit       Max requests per minute
 */
function rate_limit_check(string $bucketName, string $ip, int $limit): bool
{
    $file = MSG_CACHE_DIR . '/ratelimit-' . preg_replace('/[^a-z0-9_-]/i', '', $bucketName) . '.json';
    $currentMinute = (int) floor(time() / 60);

    // Load existing data
    $data = [];
    if (is_readable($file)) {
        $content = @file_get_contents($file);
        if ($content !== false && $content !== '') {
            $parsed = json_decode($content, true);
            if (is_array($parsed)) {
                $data = $parsed;
            }
        }
    }

    // Clean up stale entries (older than current minute)
    foreach ($data as $key => $entry) {
        if (!is_array($entry) || ($entry['minute'] ?? 0) < $currentMinute) {
            unset($data[$key]);
        }
    }

    $ipKey = hash('sha256', $ip);
    $entry = $data[$ipKey] ?? ['minute' => $currentMinute, 'count' => 0];

    if ($entry['minute'] !== $currentMinute) {
        $entry = ['minute' => $currentMinute, 'count' => 0];
    }

    if ($entry['count'] >= $limit) {
        // Write back the cleaned-up data regardless
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return false;
    }

    $entry['count']++;
    $data[$ipKey] = $entry;

    @file_put_contents($file, json_encode($data), LOCK_EX);
    return true;
}
