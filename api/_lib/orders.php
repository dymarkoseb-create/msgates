<?php
/**
 * Orders — high-level logic for creating and updating orders.
 *
 * Orchestrates:
 *   1. Validate payload from frontend
 *   2. Re-calculate price server-side (calculate.php)
 *   3. Map state → Airtable fields
 *   4. Create Airtable record (status: pending_payment)
 *   5. Create Stripe Checkout Session
 *   6. Patch Airtable with stripeSessionId
 *   7. Return Stripe URL to frontend
 *
 * ----------------------------------------------------------------------------
 *  DODANE (Cantix): wysyłka danych bramy do agenta osobistego na Telegramie.
 *  Sekcja na końcu pliku — szukaj nagłówka:
 *    "=== CANTIX — wysyłka do agenta (Pobierz wycenę PDF) ==="
 * ----------------------------------------------------------------------------
 */

declare(strict_types=1);

// Katalog kolejki zleceń ze strony (pliki JSON pobierane przez agenta).
// Spójnie z MSG_CACHE_DIR w config.php: MSG_API_ROOT . '/queue' -> api/queue.
// Definicja warunkowa, żeby nie kolidować, gdyby trafiła do config.php.
if (!defined('MSG_QUEUE_DIR')) {
    define('MSG_QUEUE_DIR', MSG_API_ROOT . '/queue');
}

/**
 * Validate the frontend payload shape.
 * Returns array of error messages (empty = valid).
 */
function orders_validate_payload(array $payload): array
{
    $errors = [];

    // Top-level required keys
    foreach (['orderId', 'orderType', 'configuration', 'pricing', 'customer'] as $key) {
        if (!isset($payload[$key])) {
            $errors[] = "missing_$key";
        }
    }
    if (!empty($errors)) return $errors;

    $cfg  = $payload['configuration'];
    $cust = $payload['customer'];

    // Order type must be one of the allowed values
    if (!in_array($payload['orderType'], ['buy_now', 'place_order', 'request_quote'], true)) {
        $errors[] = 'invalid_orderType';
    }

    // Required configuration fields
    if (empty($cfg['gateSystem']))    $errors[] = 'missing_gateSystem';
    if (empty($cfg['gateStyle']))     $errors[] = 'missing_gateStyle';
    if (empty($cfg['gateWidthMm']))   $errors[] = 'missing_gateWidthMm';
    if (empty($cfg['totalHeightMm'])) $errors[] = 'missing_totalHeightMm';
    if (empty($cfg['operationType'])) $errors[] = 'missing_operationType';
    if (empty($cfg['billedWidthMm'])) $errors[] = 'missing_billedWidthMm';
    if (empty($cfg['billedHeightMm']))$errors[] = 'missing_billedHeightMm';

    // Required customer fields
    if (empty($cust['fullName']))    $errors[] = 'missing_customer_name';
    if (empty($cust['email']) || !filter_var($cust['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'invalid_customer_email';
    }
    if (empty($cust['phoneNumber'])) $errors[] = 'missing_customer_phone';

    // Dimension sanity bounds
    $w = (int)($cfg['gateWidthMm']   ?? 0);
    $h = (int)($cfg['totalHeightMm'] ?? 0);
    if ($w < 3000 || $w > 8000) $errors[] = 'width_out_of_range';
    if ($h < 1000 || $h > 2400) $errors[] = 'height_out_of_range';

    return $errors;
}

/**
 * Map frontend payload to flat Airtable record fields.
 * Field names must match the Orders table schema exactly.
 */
function orders_map_to_airtable(array $payload, array $serverPricing): array
{
    $cfg  = $payload['configuration'];
    $cust = $payload['customer'];
    $intl = $payload['internal'] ?? [];

    return [
        'orderId'           => $payload['orderId'],
        'createdAt'         => $payload['createdAt'] ?? gmdate('c'),
        'status'            => $payload['status'] ?? 'pending_payment',
        'paymentMethod'     => $payload['orderType'],
        'orderType'         => $payload['orderType'],

        // Customer
        'customerName'      => $cust['fullName']      ?? '',
        'customerEmail'     => $cust['email']         ?? '',
        'customerPhone'     => $cust['phoneNumber']   ?? '',
        'customerCompany'   => $cust['companyName']   ?? '',
        'addressLine'       => $cust['addressLine1']  ?? '',
        'city'              => $cust['city']          ?? '',
        'postcode'          => $cust['postcode']      ?? '',
        'customerNotes'     => $cust['notes']         ?? '',

        // Gate configuration
        'gateSystem'        => $cfg['gateSystem']     ?? '',
        'gateStyle'         => $cfg['gateStyle']      ?? '',
        'activeCardKey'     => $cfg['activeCardKey']  ?? '',
        'gateWidthMm'       => (int)($cfg['gateWidthMm']   ?? 0),
        'totalHeightMm'     => (int)($cfg['totalHeightMm'] ?? 0),
        'topFinish'         => $cfg['topFinish']        ?? 'Plain Top',
        'operationType'     => $cfg['operationType']    ?? '',
        'manualLockOption'  => $cfg['manualLockOption'] ?? '',
        'openerType'        => $cfg['openerType']       ?? '',
        'gateColour'        => $cfg['gateColour']       ?? '',
        'frameColour'       => $cfg['frameColour']      ?? '',
        'frameOtherText'    => $cfg['frameOtherText']   ?? '',
        'infillStyle'       => $cfg['infillStyle']      ?? '',
        'infillColour'      => $cfg['infillColour']     ?? '',
        'entryAccess'              => implode(', ', (array)($cfg['entryAccess']    ?? [])),
        'exitAccess'               => implode(', ', (array)($cfg['exitAccess']     ?? [])),
        'additionalRemoteControls' => (int)($cfg['additionalRemoteControls'] ?? 0),
        'safetyFeatures'           => implode(', ', (array)($cfg['safetyFeatures'] ?? [])),

        // Fulfilment
        'fulfilmentMethod'        => $cfg['fulfilmentMethod']     ?? 'Collection',
        'deliveryPostcode'        => $cfg['deliveryPostcode']     ?? '',
        'deliveryBand'            => $cfg['deliveryBand']         ?? '',
        'deliveryDistanceMiles'   => $cfg['deliveryDistanceMiles']!== null ? (int) $cfg['deliveryDistanceMiles'] : null,
        'deliveryPrice'           => (int)($serverPricing['deliveryPrice'] ?? 0),
        'installation'            => $cfg['installation']          ?? 'Without Installation',
        'foundationConfirmed'     => (bool)($cfg['foundationConfirmed'] ?? false),

        // Pricing (server-calculated)
        'basePrice'           => (int)($serverPricing['basePrice']           ?? 0),
        'topFinishPrice'      => (int)($serverPricing['topFinishPrice']      ?? 0),
        'operationPrice'      => (int)($serverPricing['operationPrice']      ?? 0),
        'entryAccessPrice'    => (int)($serverPricing['entryAccessPrice']    ?? 0),
        'exitAccessPrice'     => (int)($serverPricing['exitAccessPrice']     ?? 0),
        'remoteControlsPrice' => (int)($serverPricing['remoteControlsPrice'] ?? 0),
        'safetyFeaturesPrice' => (int)($serverPricing['safetyFeaturesPrice'] ?? 0),
        'installationPrice'   => (int)($serverPricing['installationPrice']   ?? 0),
        'totalPrice'          => (int)($serverPricing['totalPrice']          ?? 0),
        'currency'            => 'GBP',

        // Internal (manufacturing, logistics)
        'estimatedWeightKg' => isset($intl['estimatedWeightKg']) ? (int) $intl['estimatedWeightKg'] : null,
        'transportLengthMm' => isset($intl['transportLengthMm']) ? (int) $intl['transportLengthMm'] : null,
        'fulfilmentRoute'   => $intl['fulfilmentRoute'] ?? '',
        'leadTime'          => '',
        'rulesVersion'      => $intl['rulesVersion'] ?? MSG_PRICING_RULES_VERSION,

        // Payment fields (filled later by webhook)
        'paymentStatus'     => 'pending',
        'approved'          => false,
    ];
}

/**
 * Build a short, human-readable product description for Stripe checkout.
 */
function orders_build_product_summary(array $configuration): array
{
    $cfg = $configuration;

    $name = ($cfg['gateSystem'] ?? 'Sliding Gate') . ' — ' . ($cfg['gateStyle'] ?? '');

    $parts = [];
    if (!empty($cfg['gateWidthMm']) && !empty($cfg['totalHeightMm'])) {
        $parts[] = number_format($cfg['gateWidthMm'] / 1000, 2) . 'm wide × '
                 . number_format($cfg['totalHeightMm'] / 1000, 2) . 'm tall';
    }
    if (!empty($cfg['operationType'])) {
        $op = $cfg['operationType'];
        if ($op === 'Electric' && !empty($cfg['openerType'])) {
            $op .= ' (' . $cfg['openerType'] . ')';
        }
        $parts[] = $op;
    }
    if (!empty($cfg['topFinish']) && $cfg['topFinish'] !== 'Plain Top') {
        $parts[] = $cfg['topFinish'];
    }
    if (!empty($cfg['fulfilmentMethod']) && $cfg['fulfilmentMethod'] === 'Delivery') {
        $parts[] = 'Delivery to ' . ($cfg['deliveryPostcode'] ?? '');
    }
    if (!empty($cfg['installation']) && $cfg['installation'] === 'With Installation') {
        $parts[] = 'With Installation';
    }

    return [
        'name' => trim($name, ' —'),
        'desc' => implode(' · ', $parts),
    ];
}

/**
 * Create a Buy Now order — full flow from validation to Stripe URL.
 *
 * @return array {
 *   ok:         bool,
 *   stripeUrl:  string|null,    // redirect customer here
 *   orderId:    string|null,
 *   error:      string|null,
 *   errorCode:  string|null,    // machine-readable: validation_failed, price_mismatch, airtable_failed, stripe_failed
 *   details:    array|null,     // additional context (validation errors, price diff, etc.)
 * }
 */
function orders_create_buy_now(array $payload): array
{
    // 1. Validate payload structure
    $validationErrors = orders_validate_payload($payload);
    if (!empty($validationErrors)) {
        return [
            'ok'        => false,
            'stripeUrl' => null,
            'orderId'   => null,
            'error'     => 'Invalid order data',
            'errorCode' => 'validation_failed',
            'details'   => ['errors' => $validationErrors],
        ];
    }

    if ($payload['orderType'] !== 'buy_now') {
        return [
            'ok'        => false,
            'stripeUrl' => null,
            'orderId'   => null,
            'error'     => 'orderType must be "buy_now"',
            'errorCode' => 'invalid_orderType',
            'details'   => null,
        ];
    }

    // 2. Re-calculate price server-side
    $priceCheck = validate_price($payload['configuration'], $payload['pricing']);
    if (!$priceCheck['match']) {
        msg_log_error('orders', 'Price mismatch', [
            'orderId'     => $payload['orderId'],
            'serverTotal' => $priceCheck['server']['totalPrice'],
            'clientTotal' => $priceCheck['client']['totalPrice'] ?? null,
            'diff'        => $priceCheck['diff'],
        ]);
        return [
            'ok'        => false,
            'stripeUrl' => null,
            'orderId'   => $payload['orderId'],
            'error'     => 'Price mismatch detected. Please refresh the page and try again.',
            'errorCode' => 'price_mismatch',
            'details'   => [
                'serverTotal' => $priceCheck['server']['totalPrice'],
                'clientTotal' => $priceCheck['client']['totalPrice'] ?? 0,
            ],
        ];
    }

    $serverPricing = $priceCheck['server'];

    // 3. Map to Airtable fields
    $fields = orders_map_to_airtable($payload, $serverPricing);

    // 4. Create record in Airtable (status: pending_payment)
    $airtable = new AirtableOrders();
    $createResult = $airtable->create($fields);

    if (!$createResult['ok']) {
        msg_log_error('orders', 'Airtable create failed', [
            'orderId' => $payload['orderId'],
            'error'   => $createResult['error'],
            'status'  => $createResult['status'],
        ]);
        return [
            'ok'        => false,
            'stripeUrl' => null,
            'orderId'   => $payload['orderId'],
            'error'     => 'Could not save your order. Please try again or contact us.',
            'errorCode' => 'airtable_failed',
            'details'   => null,
        ];
    }

    $airtableRecordId = $createResult['data']['id'] ?? null;

    // 5. Create Stripe Checkout Session
    $stripe   = new StripeClient();
    $summary  = orders_build_product_summary($payload['configuration']);
    $totalGbp = $serverPricing['totalPrice'];

    $sessionResult = $stripe->createCheckoutSession([
        'orderId'       => $payload['orderId'],
        'amountGbp'     => $totalGbp,
        'productName'   => $summary['name'] ?: 'MS Gates Sliding Gate',
        'productDesc'   => $summary['desc'] ?: 'Custom made-to-order gate',
        'customerEmail' => $payload['customer']['email'],
        'successUrl'    => 'https://msgates.co.uk/thank-you-purchase/?id=' . urlencode($payload['orderId']) . '&value=' . $totalGbp,
        'cancelUrl'     => 'https://msgates.co.uk/payment-cancelled/?id=' . urlencode($payload['orderId']),
    ]);

    if (!$sessionResult['ok']) {
        msg_log_error('orders', 'Stripe session create failed', [
            'orderId' => $payload['orderId'],
            'error'   => $sessionResult['error'],
        ]);
        // Mark Airtable record as failed so we know about it
        if ($airtableRecordId) {
            $airtable->update($airtableRecordId, [
                'status'      => 'cancelled',
                'adminNotes'  => 'Stripe checkout creation failed: ' . $sessionResult['error'],
            ]);
        }
        return [
            'ok'        => false,
            'stripeUrl' => null,
            'orderId'   => $payload['orderId'],
            'error'     => 'Could not start payment session. Please try again or contact us.',
            'errorCode' => 'stripe_failed',
            'details'   => null,
        ];
    }

    // 6. Patch Airtable with Stripe session ID (so webhook can find it)
    if ($airtableRecordId && $sessionResult['sessionId']) {
        $airtable->update($airtableRecordId, [
            'stripeSessionId' => $sessionResult['sessionId'],
        ]);
    }

    // 7. Return Stripe URL to frontend
    return [
        'ok'        => true,
        'stripeUrl' => $sessionResult['sessionUrl'],
        'orderId'   => $payload['orderId'],
        'error'     => null,
        'errorCode' => null,
        'details'   => null,
    ];
}


/* ============================================================================
 * === CANTIX — wysyłka do agenta (Pobierz wycenę PDF) ========================
 * ============================================================================
 *
 *  Klient klika "Pobierz wycenę PDF" w konfiguratorze -> strona wysyła dane
 *  bramy do agenta osobistego na Telegramie. Agent generuje ofertę + BOM +
 *  rysunki i wysyła je na e-mail właściciela (Sebastiana). E-mail klienta
 *  ląduje na ofercie jako kontakt.
 *
 *  NIE używa: Stripe, Airtable, kontroli ceny (brak screena/vision = nie ma
 *  czego porównywać; silnik przelicza całość sam z quote_input).
 *
 *  .env (po stronie strony):
 *    TELEGRAM_TOKEN = token bota agenta osobistego
 *    TELEGRAM_CHAT_ID   = 8613678705
 *
 *  Źródła prawdy mapowania (z sliding-gates/index.html):
 *    CARD_STYLE_MAP : activeCardKey -> { base (cennik), label (dla silnika) }
 *    STYLE_TO_FOLDER: activeCardKey -> folder zdjęcia
 *    COLOUR_TO_SLUG : nazwa koloru  -> slug pliku
 *  Ścieżka zdjęcia: /images/gates/{spikes}/{styleFolder}/{colourSlug}.webp
 * ============================================================================ */

/**
 * Mapowanie karty na styl dla SILNIKA (label) — używamy 'label', NIE 'base',
 * bo 'base' (np. "Composite Infill") jest niejednoznaczny: nie odróżnia
 * kompozytu pionowego od poziomego (Typ 2 vs Typ 3). 'label' to rozróżnia,
 * a msgates_quote.py + quote_to_gate.py akceptują dokładnie te napisy.
 */
const MSG_CARD_TO_ENGINE_STYLE = [
    'vertical-bars'        => 'Vertical Bars',
    'palisade'             => 'Palisade',
    'bars-and-composite'   => 'Bars & Composite',
    'vertical-composite'   => 'Vertical Composite',
    'horizontal-composite' => 'Horizontal Composite',
    'horizontal-panels'    => 'Horizontal Panels',
];

/** activeCardKey -> folder zdjęcia (z STYLE_TO_FOLDER w index.html). */
const MSG_CARD_TO_FOLDER = [
    'vertical-bars'        => 'vertical-bars',
    'palisade'             => 'palisade',
    'bars-and-composite'   => 'bars-and-composite',
    'vertical-composite'   => 'vertical-composite',
    'horizontal-composite' => 'horizontal-composite',
    'horizontal-panels'    => 'horizontal-panels',
];

/** Nazwa koloru -> slug pliku (z COLOUR_TO_SLUG w index.html). */
const MSG_COLOUR_TO_SLUG = [
    'Black' => 'black', 'Green' => 'green', 'Grey' => 'grey',
    'Silver' => 'silver', 'Brown' => 'brown', 'White' => 'white',
    'Slate Grey' => 'slate-grey', 'Mocha' => 'mocha',
    'Sand' => 'sand', 'Light Brown' => 'light-brown',
];

/** Numer, od którego startuje licznik ofert, gdy plik jeszcze nie istnieje. */
const MSG_QUOTE_START_NUMBER = 215;


/**
 * Atomowy licznik numerów ofert. Stan w api/cache/quote_counter.txt.
 * LOCK_EX gwarantuje unikalność nawet przy równoczesnych kliknięciach.
 *
 * Zwraca samą liczbę (int): 215, 216, ...
 *   -> quote_no dla silnika : "00215"  (PDF dostaje "MSG-2026-00215")
 *   -> orderId dla logu/UI  : "GT-2026-00215"
 *
 * @throws RuntimeException gdy nie da się zapisać (by NIE wydać duplikatu)
 */
function orders_next_quote_number(): int
{
    $file = MSG_CACHE_DIR . '/quote_counter.txt';

    $fh = @fopen($file, 'c+');               // 'c+': utwórz jeśli brak, nie obcinaj
    if ($fh === false) {
        throw new RuntimeException('quote_counter_open_failed');
    }

    try {
        if (!flock($fh, LOCK_EX)) {
            throw new RuntimeException('quote_counter_lock_failed');
        }

        $raw  = stream_get_contents($fh);
        $last = (int) trim((string) $raw);

        // Pierwsze uruchomienie -> start od (START - 1), by pierwszy numer = 215.
        if ($last < (MSG_QUOTE_START_NUMBER - 1)) {
            $last = MSG_QUOTE_START_NUMBER - 1;
        }

        $next = $last + 1;

        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) $next);
        fflush($fh);

        return $next;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}


/**
 * Buduje publiczny URL zdjęcia bramy — 1:1 z updatePreviewImage() z index.html.
 * Zwraca null, gdy nie da się jednoznacznie zbudować ścieżki (brak karty/koloru)
 * — np. dla mesh (siatka nie ma zdjęcia); wtedy agent dopyta o zdjęcie.
 *
 * @param array $cfg  payload.configuration (= frontowy state)
 * @return string|null  pełny https URL .webp albo null
 */
function orders_gate_photo_url(array $cfg): ?string
{
    $cardKey = $cfg['activeCardKey'] ?? null;
    if (!$cardKey || !isset(MSG_CARD_TO_FOLDER[$cardKey])) {
        return null;
    }

    // Kolor: dla "Vertical Metal Bars" liczy się gateColour, inaczej infillColour.
    $base = $cfg['gateStyle'] ?? null;
    $colourName = ($base === 'Vertical Metal Bars')
        ? ($cfg['gateColour']   ?? null)
        : ($cfg['infillColour'] ?? null);

    if (!$colourName) {
        return null;
    }

    // Mesh nie ma zdjęcia bramy (kolor "mesh 358"/"mesh 868") -> null, agent dopyta.
    if (str_starts_with(strtolower(trim((string)$colourName)), 'mesh')) {
        return null;
    }

    $spikesFolder = (($cfg['topFinish'] ?? 'Plain Top') === 'Spikes'
                  || ($cfg['topFinish'] ?? '') === 'Spear Tops')
        ? 'with-spikes' : 'no-spikes';

    $styleFolder = MSG_CARD_TO_FOLDER[$cardKey];
    $colourSlug  = MSG_COLOUR_TO_SLUG[$colourName]
        ?? strtolower(preg_replace('/\s+/', '-', $colourName));

    return 'https://msgates.co.uk/images/gates/'
        . $spikesFolder . '/' . $styleFolder . '/' . $colourSlug . '.webp';
}


/**
 * Składa czytelny opis kolorów na ofertę.
 *   Vertical Metal Bars -> jeden kolor (gateColour)
 *   pozostałe           -> Frame + Infill
 */
function orders_format_colours(array $cfg): string
{
    if (($cfg['gateStyle'] ?? '') === 'Vertical Metal Bars') {
        return (string)($cfg['gateColour'] ?? '');
    }
    $frame  = $cfg['frameColour'] ?? '';
    $other  = !empty($cfg['frameOtherText']) ? ' (' . $cfg['frameOtherText'] . ')' : '';
    $infill = $cfg['infillColour'] ?? '';
    $parts = [];
    if ($frame)  $parts[] = 'Frame: ' . $frame . $other;
    if ($infill) $parts[] = 'Infill: ' . $infill;
    return implode(' / ', $parts);
}


/**
 * Mapuje frontowy payload na quote_input — dokładny kontrakt msgates_quote.py.
 * Tylko pola, które skrypt oferty realnie czyta (zweryfikowane z kodu silnika).
 * Bez expected_total: brak screena/vision = nie ma czego porównywać; silnik
 * przelicza całość sam. delivery_price z serwera tylko po to, by oferta
 * pokazała tę samą kwotę dostawy co kalkulator.
 *
 * @param array  $payload        cały payload z frontu (buildPayload)
 * @param array  $serverPricing  wynik calculate_price() (źródło delivery_price)
 * @param int    $quoteNumber    numer z orders_next_quote_number()
 * @return array quote_input gotowy do wysłania agentowi
 */
function orders_map_to_quote_input(array $payload, array $serverPricing, int $quoteNumber): array
{
    $cfg  = $payload['configuration'] ?? [];
    $cust = $payload['customer'] ?? [];

    $cardKey = $cfg['activeCardKey'] ?? '';
    // Styl dla silnika z 'label' (rozróżnia composite poziomy/pionowy).
    $engineStyle = MSG_CARD_TO_ENGINE_STYLE[$cardKey] ?? ($cfg['gateStyle'] ?? '');

    $operation = ($cfg['operationType'] ?? '') === 'Electric' ? 'Electric' : 'Manual';

    $qi = [
        // --- identyfikacja oferty ---
        'quote_no'       => sprintf('%05d', $quoteNumber),   // "00215" -> PDF: MSG-2026-00215
        'customer'       => $cust['fullName']    ?? '',
        'customer_email' => $cust['email']       ?? '',
        'customer_phone' => $cust['phoneNumber'] ?? '',

        // --- brama: styl + wymiary (mm -> m) ---
        'gate_system' => $cfg['gateSystem'] ?? 'Cantilever Sliding Gate',
        'gate_style'  => $engineStyle,
        'width_m'     => round(((int)($cfg['gateWidthMm']   ?? 0)) / 1000, 2),
        'height_m'    => round(((int)($cfg['totalHeightMm'] ?? 0)) / 1000, 2),
        'top_finish'  => $cfg['topFinish'] ?? 'Plain Top',

        // --- operacja ---
        'operation' => $operation,

        // --- dostęp i bezpieczeństwo (listy) ---
        'entry_access'    => array_values((array)($cfg['entryAccess']    ?? [])),
        'exit_access'     => array_values((array)($cfg['exitAccess']     ?? [])),
        'extra_remotes'   => (int)($cfg['additionalRemoteControls'] ?? 0),
        'safety_features' => array_values((array)($cfg['safetyFeatures'] ?? [])),

        // --- kolory (czytelny opis na ofercie) ---
        'colours' => orders_format_colours($cfg),

        // --- dostawa / odbiór ---
        'fulfilment' => ($cfg['fulfilmentMethod'] ?? 'Collection') === 'Delivery'
            ? 'Delivery' : 'Collection',
        'postcode'       => $cfg['deliveryPostcode'] ?? '',
        'delivery_price' => (int)($serverPricing['deliveryPrice'] ?? 0),

        // --- zdjęcie bramy (agent pobierze z URL; null dla mesh) ---
        'gate_photo_url' => orders_gate_photo_url($cfg),
    ];

    // Pola warunkowe — dokładamy tylko gdy mają sens.
    if ($operation === 'Electric' && !empty($cfg['openerType'])) {
        $qi['opener_type'] = $cfg['openerType'];          // "Standard Opener"|"Premium Opener"
    }
    if ($operation === 'Manual' && !empty($cfg['manualLockOption'])) {
        $qi['manual_lock'] = $cfg['manualLockOption'];    // "With Lock"|"Without Lock"
    }
    if (($cfg['installation'] ?? '') === 'With Installation') {
        $qi['installation'] = true;
    }

    // MESH: w UI mesh to "kolor" w bramie Horizontal Panels ("mesh 358"/"mesh 868").
    // Karta ta sama (horizontal-panels -> "Horizontal Panels" -> domyślnie metal_panel),
    // więc nośnikiem "to siatka" jest KOLOR. Kolor zaczynający się od "mesh" ->
    // override materiału -> mostek ustawi type3_fill_material=mesh.
    // Cena dla klienta bez zmian; różni się tylko materiał w BOM.
    $infill = strtolower(trim((string)($cfg['infillColour'] ?? '')));
    if (str_starts_with($infill, 'mesh')) {
        $qi['type3_fill_material_override'] = 'mesh';
    }

    return $qi;
}


/**
 * Wysyła dane bramy do agenta przez Telegram. Główna funkcja endpointu
 * /api/send-to-agent.php. Bez Stripe/Airtable/kontroli ceny.
 *
 * @param array $payload  pełny payload z frontu (buildPayload)
 * @return array {ok, quoteNo, error, errorCode}
 */
function orders_send_to_agent(array $payload): array
{
    // 1. Minimalna walidacja: konfiguracja + e-mail klienta (ląduje na ofercie).
    $cfg  = $payload['configuration'] ?? null;
    $cust = $payload['customer'] ?? null;

    if (!is_array($cfg) || !is_array($cust)) {
        return ['ok' => false, 'quoteNo' => null,
                'error' => 'Invalid request data.', 'errorCode' => 'invalid_payload'];
    }
    $email = trim((string)($cust['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'quoteNo' => null,
                'error' => 'A valid email address is required.', 'errorCode' => 'missing_email'];
    }
    if (empty($cfg['gateStyle']) || empty($cfg['gateWidthMm']) || empty($cfg['totalHeightMm'])) {
        return ['ok' => false, 'quoteNo' => null,
                'error' => 'Please complete the gate configuration first.',
                'errorCode' => 'incomplete_config'];
    }

    // 2. Numer oferty (atomowy licznik). Start 215.
    try {
        $quoteNumber = orders_next_quote_number();
    } catch (Throwable $e) {
        msg_log_error('send-to-agent', 'Quote counter failed: ' . $e->getMessage());
        return ['ok' => false, 'quoteNo' => null,
                'error' => 'Could not generate quote number. Please try again.',
                'errorCode' => 'counter_failed'];
    }
    $orderId = 'GT-' . date('Y') . '-' . sprintf('%05d', $quoteNumber);

    // 3. Cena serwerowa — tylko po to, by przekazać delivery_price do mapowania.
    $serverPricing = calculate_price($cfg);

    // 4. Mapowanie state -> quote_input.
    $quoteInput = orders_map_to_quote_input($payload, $serverPricing, $quoteNumber);

    // 5. Zapis zlecenia do kolejki (plik JSON). Agent ją odpytuje i przetwarza.
    //    NIE wysyłamy na Telegram — bot nie odbiera wiadomości wysłanej własnym
    //    tokenem (Telegram getUpdates ich nie zwraca). Kolejka + pull to omija.
    $queued = orders_enqueue_for_agent($quoteInput, $orderId);
    if (!$queued['ok']) {
        msg_log_error('send-to-agent', 'Enqueue failed', [
            'orderId' => $orderId, 'error' => $queued['error'],
        ]);
        return ['ok' => false, 'quoteNo' => $orderId,
                'error' => 'Could not submit your request. Please try again or contact us.',
                'errorCode' => 'enqueue_failed'];
    }

    return ['ok' => true, 'quoteNo' => $orderId, 'error' => null, 'errorCode' => null];
}


/**
 * Niskopoziomowa wysyłka na Telegram Bot API (sendMessage).
 * Tekst = "CANTIX_ORDER {orderId}\n{JSON quote_input}".
 * Agent rozpoznaje prefiks i parsuje resztę jako quote_input.
 *
 * @param array  $quoteInput  gotowy quote_input
 * @param string $orderId     "GT-2026-00215"
 * @return array {ok, error}
 */
/**
 * Zapisuje zlecenie do kolejki jako plik JSON w api/queue/.
 * Agent odpytuje endpoint agent-pull.php, pobiera te pliki i przetwarza.
 *
 * Format pliku = ten sam quote_input, który wcześniej leciał na Telegram,
 * więc handle_web_order w agencie czyta go bez zmian. Dokładamy tylko
 * order_id (do nazwy i identyfikacji).
 *
 * Zapis atomowy: piszemy do .tmp, potem rename — agent nigdy nie odczyta
 * pliku w połowie zapisu.
 */
function orders_enqueue_for_agent(array $quoteInput, string $orderId): array
{
    $dir = MSG_QUEUE_DIR;
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'queue dir missing and mkdir failed'];
        }
    }
    // Sanityzacja order_id na nazwę pliku (tylko bezpieczne znaki).
    $safeId = preg_replace('/[^A-Za-z0-9_\-]/', '', $orderId);
    if ($safeId === '') {
        return ['ok' => false, 'error' => 'invalid order id'];
    }
    $record = [
        'order_id'    => $orderId,
        'quote_input' => $quoteInput,
        'queued_at'   => gmdate('c'),
    ];
    $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return ['ok' => false, 'error' => 'json encode failed'];
    }
    $final = $dir . '/' . $safeId . '.json';
    $tmp   = $dir . '/' . $safeId . '.json.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return ['ok' => false, 'error' => 'write tmp failed'];
    }
    if (!@rename($tmp, $final)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'rename failed'];
    }
    return ['ok' => true, 'error' => null];
}


function telegram_send_cantix_order(array $quoteInput, string $orderId): array
{
    $token  = config_required('TELEGRAM_BOT_TOKEN');
    $chatId = config_required('TELEGRAM_CHAT_ID');

    $json = json_encode($quoteInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $text = "CANTIX_ORDER " . $orderId . "\n" . $json;

    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'chat_id' => $chatId,
            'text'    => $text,
            // BEZ parse_mode — JSON nie ma być interpretowany jako Markdown/HTML.
        ]),
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['ok' => false, 'error' => 'curl: ' . $curlErr];
    }
    if ($status < 200 || $status >= 300) {
        $decoded = json_decode((string)$response, true);
        $desc = $decoded['description'] ?? ('http_' . $status);
        return ['ok' => false, 'error' => $desc];
    }
    return ['ok' => true, 'error' => null];
}