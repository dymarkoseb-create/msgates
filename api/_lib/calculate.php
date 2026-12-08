<?php
/**
 * Server-side price calculation.
 *
 * MUST mirror the frontend `calculatePrice()` from sliding-gates/index.html exactly.
 * If a customer tampers with prices in the browser, this re-validation will catch it.
 *
 * Rules version: v1.2.0
 *
 * Returned shape matches the `pricing` object in buildPayload():
 *   {
 *     basePrice, topFinishPrice, operationPrice,
 *     entryAccessPrice, exitAccessPrice, remoteControlsPrice,
 *     safetyFeaturesPrice, installationPrice, deliveryPrice,
 *     transportSurchargePrice, totalPrice, currency
 *   }
 */

declare(strict_types=1);

const MSG_PRICING_RULES_VERSION = 'v1.2.0';

/**
 * Master PRICING table — must mirror sliding-gates/index.html PRICING object.
 * Update both at the same time when prices change.
 */
function pricing_rules(): array
{
    return [
        'basePrices' => [
            'Vertical Metal Bars'     => 2510,
            'Composite Infill'        => 2810,
            'Horizontal Metal Infill' => 3070,
            'Bars and Composite'      => 3290,
        ],
        'baseWidthMm'     => 3500,
        'baseHeightMm'    => 1600,
        'widthStepMm'     => 250,
        'heightStepMm'    => 200,
        'widthStepPrice'  => 165,
        'heightStepPrice' => 110,
        'topFinish'   => ['Plain Top' => 0, 'Spikes' => 120, 'Spear Tops' => 160],
        'manual'      => ['Without Lock' => 0, 'With Lock' => 85],
        'opener'      => ['Standard Opener' => 750, 'Premium Opener' => 1100],
        'entryAccess' => ['Keypad' => 120, 'Audio Intercom' => 680, 'Video Intercom' => 450],
        'exitAccess'  => ['Keypad' => 120, 'Induction Loop' => 560],
        'remoteUnit'  => 35,
        'safety'      => ['Additional Photocell Line' => 95, 'Additional Safe Edge' => 430],
        'installation' => [
            ['min' => 3000, 'max' => 5000, 'price' => 450],
            ['min' => 5001, 'max' => 6500, 'price' => 650],
            ['min' => 6501, 'max' => 8000, 'price' => 850],
        ],
        'delivery' => [
            ['name' => 'Up to 100 miles',  'min' => 0,   'max' => 100, 'price' => 180],
            ['name' => '101 to 150 miles', 'min' => 101, 'max' => 150, 'price' => 240],
            ['name' => '151 to 200 miles', 'min' => 151, 'max' => 200, 'price' => 280],
            ['name' => '201 to 250 miles', 'min' => 201, 'max' => 250, 'price' => 320],
            ['name' => '251 to 300 miles', 'min' => 251, 'max' => 300, 'price' => 400],
        ],
        'oversizedTransport' => ['minWidthMm' => 6750, 'maxWidthMm' => 8000, 'surcharge' => 150],
    ];
}

/**
 * Round a width/height (mm) up to next pricing step.
 * Mirror of ceilToStep() in JS.
 */
function pricing_ceil_to_step(int $mm, int $base, int $step): int
{
    if ($mm <= $base) return $base;
    $overshoot = $mm - $base;
    $steps = (int) ceil($overshoot / $step);
    return $base + $steps * $step;
}

/**
 * Calculate full price breakdown from a configuration state.
 *
 * @param array $state  Frontend `state` object (from buildPayload.configuration)
 * @return array        Breakdown matching frontend `pricing` shape
 */
function calculate_price(array $state): array
{
    $rules = pricing_rules();

    $breakdown = [
        'basePrice'               => 0,
        'topFinishPrice'          => 0,
        'operationPrice'          => 0,
        'entryAccessPrice'        => 0,
        'exitAccessPrice'         => 0,
        'remoteControlsPrice'     => 0,
        'safetyFeaturesPrice'     => 0,
        'installationPrice'       => 0,
        'deliveryPrice'           => 0,
        'transportSurchargePrice' => 0,
        'totalPrice'              => 0,
    ];

    // Base price = base + width steps + height steps
    $gateStyle      = $state['gateStyle']      ?? null;
    $billedWidthMm  = isset($state['billedWidthMm'])  ? (int) $state['billedWidthMm']  : null;
    $billedHeightMm = isset($state['billedHeightMm']) ? (int) $state['billedHeightMm'] : null;

    if ($gateStyle && $billedWidthMm && $billedHeightMm && isset($rules['basePrices'][$gateStyle])) {
        $base = $rules['basePrices'][$gateStyle];
        $ws = max(0, ($billedWidthMm  - $rules['baseWidthMm'])  / $rules['widthStepMm']);
        $hs = max(0, ($billedHeightMm - $rules['baseHeightMm']) / $rules['heightStepMm']);
        $breakdown['basePrice'] = (int) round(
            $base + $ws * $rules['widthStepPrice'] + $hs * $rules['heightStepPrice']
        );
    }

    // Top finish
    $topFinish = $state['topFinish'] ?? 'Plain Top';
    $breakdown['topFinishPrice'] = $rules['topFinish'][$topFinish] ?? 0;

    // Operation (manual lock OR electric opener)
    $operationType = $state['operationType'] ?? null;
    if ($operationType === 'Manual') {
        $lock = $state['manualLockOption'] ?? null;
        if ($lock) {
            $breakdown['operationPrice'] = $rules['manual'][$lock] ?? 0;
        }
    } elseif ($operationType === 'Electric') {
        $opener = $state['openerType'] ?? null;
        if ($opener) {
            $breakdown['operationPrice'] = $rules['opener'][$opener] ?? 0;
        }
    }

    // Entry access (multi-select)
    foreach ((array)($state['entryAccess'] ?? []) as $a) {
        $breakdown['entryAccessPrice'] += $rules['entryAccess'][$a] ?? 0;
    }

    // Exit access (multi-select)
    foreach ((array)($state['exitAccess'] ?? []) as $a) {
        $breakdown['exitAccessPrice'] += $rules['exitAccess'][$a] ?? 0;
    }

    // Remote controls (counter)
    $remotes = (int)($state['additionalRemoteControls'] ?? 0);
    $remotes = max(0, min(20, $remotes)); // mirror JS limits
    $breakdown['remoteControlsPrice'] = $remotes * $rules['remoteUnit'];

    // Safety features (multi-select)
    foreach ((array)($state['safetyFeatures'] ?? []) as $s) {
        $breakdown['safetyFeaturesPrice'] += $rules['safety'][$s] ?? 0;
    }

    // Installation
    $installation    = $state['installation']    ?? 'Without Installation';
    $customerWidthMm = isset($state['gateWidthMm']) ? (int) $state['gateWidthMm'] : null;
    if ($installation === 'With Installation' && $customerWidthMm) {
        foreach ($rules['installation'] as $band) {
            if ($customerWidthMm >= $band['min'] && $customerWidthMm <= $band['max']) {
                $breakdown['installationPrice'] = $band['price'];
                break;
            }
        }
    }

    // Delivery — frontend already calls /api/delivery-quote.php so this value comes from state
    // We trust state.deliveryPrice IF state.deliveryBand matches our delivery_bands.php for distance
    // But to be safe, re-derive from distance:
    $deliveryMiles = isset($state['deliveryDistanceMiles']) ? (int) $state['deliveryDistanceMiles'] : null;
    if (($state['fulfilmentMethod'] ?? 'Collection') === 'Delivery' && $deliveryMiles !== null) {
        foreach ($rules['delivery'] as $band) {
            if ($deliveryMiles >= $band['min'] && $deliveryMiles <= $band['max']) {
                $breakdown['deliveryPrice'] = $band['price'];
                break;
            }
        }
    }

    // Oversized transport surcharge — mirror frontend PRICING.oversizedTransport.
    // Applies only on a valid in-range delivery for wide gates.
    if (($state['fulfilmentMethod'] ?? 'Collection') === 'Delivery'
        && $breakdown['deliveryPrice'] > 0
        && $customerWidthMm !== null
        && $customerWidthMm >= $rules['oversizedTransport']['minWidthMm']
        && $customerWidthMm <= $rules['oversizedTransport']['maxWidthMm']) {
        $breakdown['transportSurchargePrice'] = $rules['oversizedTransport']['surcharge'];
    }

    // Total = sum of all components
    $breakdown['totalPrice'] = array_sum($breakdown);

    return $breakdown;
}

/**
 * Compare frontend pricing claim vs server calculation.
 * Tolerates rounding differences of up to £1 (rare edge case).
 *
 * @return array {
 *   match: bool,
 *   server: array,   // server-calculated breakdown
 *   client: array,   // what frontend claimed
 *   diff:   int,     // server.totalPrice - client.totalPrice
 * }
 */
function validate_price(array $state, array $clientPricing): array
{
    $server = calculate_price($state);
    $clientTotal = (int)($clientPricing['totalPrice'] ?? 0);
    $serverTotal = $server['totalPrice'];
    $diff = $serverTotal - $clientTotal;

    return [
        'match'  => abs($diff) <= 1,
        'server' => $server,
        'client' => $clientPricing,
        'diff'   => $diff,
    ];
}