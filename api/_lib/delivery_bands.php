<?php
/**
 * Delivery bands — distance to price mapping.
 *
 * STAGE 1: hardcoded here to ship delivery quickly.
 * STAGE 2 TODO: load from Airtable PricingRules table so bands can be edited without redeploy.
 *
 * Bands MUST be in ascending `maxMiles` order for the lookup to work.
 */

declare(strict_types=1);

/**
 * @return array Bands: each {name, minMiles, maxMiles, price}
 */
function delivery_bands(): array
{
   return [
        ['name' => 'Up to 100 miles',  'minMiles' => 0,   'maxMiles' => 100, 'price' => 180],
        ['name' => '101 to 150 miles', 'minMiles' => 101, 'maxMiles' => 150, 'price' => 240],
        ['name' => '151 to 200 miles', 'minMiles' => 151, 'maxMiles' => 200, 'price' => 280],
        ['name' => '201 to 250 miles', 'minMiles' => 201, 'maxMiles' => 250, 'price' => 320],
        ['name' => '251 to 300 miles', 'minMiles' => 251, 'maxMiles' => 300, 'price' => 400],
    ];
}

/**
 * Find the band matching a given distance.
 *
 * @return array|null  Band entry, or null if distance exceeds all bands (out of range).
 */
function find_delivery_band(int $distanceMiles): ?array
{
    foreach (delivery_bands() as $band) {
        if ($distanceMiles >= $band['minMiles'] && $distanceMiles <= $band['maxMiles']) {
            return $band;
        }
    }
    return null;
}
