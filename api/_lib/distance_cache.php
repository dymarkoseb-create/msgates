<?php
/**
 * Distance cache — JSON file based.
 *
 * Replaces the old Airtable-based cache.
 * Stores distance lookups in /api/cache/distance_cache.json
 *
 * Cache key format: "{originOutcode}-{destOutcode}" (e.g. "YO15-HU9")
 * TTL: 90 days
 * Max entries: 5000 (LRU eviction)
 */

declare(strict_types=1);

const MSG_CACHE_TTL_DAYS = 90;
const MSG_CACHE_MAX_ENTRIES = 5000;

function msg_cache_file_path(): string {
    return MSG_CACHE_DIR . '/distance_cache.json';
}

/**
 * Load all cache entries from disk.
 * Returns associative array keyed by cache key.
 */
function msg_cache_load(): array {
    $path = msg_cache_file_path();
    if (!file_exists($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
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
 * Save cache to disk atomically.
 * Uses a temp file + rename to avoid corruption on concurrent writes.
 */
function msg_cache_save(array $data): bool {
    $path = msg_cache_file_path();
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $bytes = @file_put_contents($tmp, $json, LOCK_EX);
    if ($bytes === false) {
        return false;
    }

    return @rename($tmp, $path);
}

/**
 * Look up a cached distance.
 * Returns null if not found or expired.
 *
 * @return array|null  ['distanceMiles' => int, 'updatedAt' => string, ...] or null
 */
function distance_cache_get(string $originOutcode, string $destOutcode): ?array {
    $key = strtoupper($originOutcode) . '-' . strtoupper($destOutcode);
    $data = msg_cache_load();

    if (!isset($data[$key])) {
        return null;
    }

    $entry = $data[$key];

    // Check TTL
    if (!isset($entry['updatedAt'])) {
        return null;
    }

    $age = time() - strtotime($entry['updatedAt']);
    $ttl = MSG_CACHE_TTL_DAYS * 86400;
    if ($age > $ttl) {
        return null;
    }

    return $entry;
}

/**
 * Save a distance to cache.
 * Enforces max entries via LRU (oldest by updatedAt removed first).
 */
function distance_cache_set(string $originOutcode, string $destOutcode, int $distanceMiles): bool {
    $key = strtoupper($originOutcode) . '-' . strtoupper($destOutcode);
    $data = msg_cache_load();

    $data[$key] = [
        'key'           => $key,
        'distanceMiles' => $distanceMiles,
        'updatedAt'     => gmdate('c'),
        'originOutcode' => strtoupper($originOutcode),
        'destOutcode'   => strtoupper($destOutcode),
    ];

    // Enforce max entries — LRU eviction
    if (count($data) > MSG_CACHE_MAX_ENTRIES) {
        // Sort by updatedAt ascending (oldest first)
        uasort($data, function($a, $b) {
            return strtotime($a['updatedAt']) <=> strtotime($b['updatedAt']);
        });
        // Drop oldest entries until we're at the limit
        $data = array_slice($data, -MSG_CACHE_MAX_ENTRIES, null, true);
    }

    return msg_cache_save($data);
}
