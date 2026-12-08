<?php
/**
 * UK postcode utilities.
 *
 * UK postcode format: {outcode} {incode}
 *   outcode: 1-4 chars (area + district)     e.g. "YO15", "SW1A", "M1"
 *   incode : 3 chars (sector + unit)         e.g. "3QY"
 *
 * Normalization: uppercase, single space between outcode and incode.
 */

declare(strict_types=1);

/**
 * Normalize a user-entered postcode.
 * Strips whitespace, uppercases, re-inserts single space before the last 3 chars.
 * Returns null if input cannot be a valid UK postcode.
 */
function normalize_postcode(string $input): ?string
{
    $clean = strtoupper(preg_replace('/\s+/', '', $input));
    if ($clean === null || $clean === '') {
        return null;
    }

    // Minimum length: 5 chars (e.g. "M11AA"), max 7 chars (e.g. "SW1A1AA")
    $len = strlen($clean);
    if ($len < 5 || $len > 7) {
        return null;
    }

    // Structural regex (RFC-compatible subset, pragmatic)
    // Outcode: 1-2 letters, then 1-2 digits or 1 digit + 1 letter
    // Incode: 1 digit + 2 letters
    $pattern = '/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/';
    if (!preg_match($pattern, $clean, $m)) {
        return null;
    }

    return $m[1] . ' ' . $m[2];
}

/**
 * Validate a UK postcode string.
 */
function is_valid_postcode(string $input): bool
{
    return normalize_postcode($input) !== null;
}

/**
 * Extract the outcode (first part before the space) from a normalized postcode.
 * e.g. "YO15 3QY" -> "YO15"
 */
function postcode_outcode(string $normalized): string
{
    $parts = explode(' ', $normalized, 2);
    return $parts[0];
}
