<?php
/**
 * Endpoint: POST /api/stripe-webhook.php
 *
 * Called by Stripe (not by frontend!) after various payment events.
 *
 * Configured in Stripe Dashboard → Developers → Webhooks → Add endpoint:
 *   URL: https://msgates.co.uk/api/stripe-webhook.php
 *   Events to send:
 *     - checkout.session.completed   ← main event we care about
 *     - checkout.session.expired     ← optional: customer abandoned
 *
 * After registering, Stripe shows a "Signing secret" (starts with whsec_).
 * That goes into .env as STRIPE_WEBHOOK_SECRET.
 *
 * What this endpoint does:
 *   1. Verify the request actually came from Stripe (signature check)
 *   2. Parse the event
 *   3. Find the matching order in Airtable (by stripeSessionId)
 *   4. Update order status to "paid"
 *   5. Send confirmation email to customer
 *   6. Send notification email to sales@msgates.co.uk
 *   7. Return 200 to Stripe (otherwise it retries)
 *
 * IMPORTANT: Always return 200 quickly. If we fail to send email or update
 * Airtable, log it but still return 200 — otherwise Stripe retries the same
 * event repeatedly and we send duplicate emails.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/config.php';
require_once MSG_LIB_DIR . '/response.php';
require_once MSG_LIB_DIR . '/airtable.php';
require_once MSG_LIB_DIR . '/stripe.php';
require_once MSG_LIB_DIR . '/mailer.php';

function msg_log_error(string $context, string $message, array $extra = []): void
{
    $logFile = MSG_CACHE_DIR . '/error.log';
    $entry = sprintf(
        "[%s] [%s] %s %s\n",
        gmdate('c'), $context, $message,
        !empty($extra) ? json_encode($extra, JSON_UNESCAPED_SLASHES) : ''
    );
    @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
}

function msg_log_info(string $context, string $message, array $extra = []): void
{
    $logFile = MSG_CACHE_DIR . '/webhook.log';
    $entry = sprintf(
        "[%s] [%s] %s %s\n",
        gmdate('c'), $context, $message,
        !empty($extra) ? json_encode($extra, JSON_UNESCAPED_SLASHES) : ''
    );
    @file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
}

try {
    // Only POST allowed
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }

    // Read raw body — needed for signature verification
    $payload = file_get_contents('php://input');
    if (!$payload) {
        http_response_code(400);
        exit;
    }

    // Verify signature
    $signature = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $webhookSecret = config('STRIPE_WEBHOOK_SECRET');

    if (!$webhookSecret) {
        msg_log_error('webhook', 'STRIPE_WEBHOOK_SECRET not set in .env');
        http_response_code(500);
        exit;
    }

    if (!StripeClient::verifyWebhookSignature($payload, $signature, $webhookSecret)) {
        msg_log_error('webhook', 'Invalid signature', ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
        http_response_code(400);
        exit;
    }

    $event = json_decode($payload, true);
    if (!is_array($event)) {
        msg_log_error('webhook', 'Invalid JSON payload');
        http_response_code(400);
        exit;
    }

    $eventType = $event['type'] ?? '';
    msg_log_info('webhook', 'Event received', ['type' => $eventType, 'id' => $event['id'] ?? '']);

    // We only care about successful checkouts for now
    if ($eventType !== 'checkout.session.completed') {
        // Return 200 so Stripe doesn't retry
        http_response_code(200);
        echo json_encode(['ok' => true, 'ignored' => true, 'eventType' => $eventType]);
        exit;
    }

    $session = $event['data']['object'] ?? null;
    if (!$session) {
        msg_log_error('webhook', 'No session object in event');
        http_response_code(200); // 200 to prevent retries
        exit;
    }

    $sessionId  = $session['id']                ?? '';
    $orderId    = $session['client_reference_id'] ?? $session['metadata']['orderId'] ?? '';
    $paymentStatus = $session['payment_status'] ?? '';
    $paymentIntentId = $session['payment_intent'] ?? '';
    $amountTotal = (int)(($session['amount_total'] ?? 0) / 100); // pence → pounds

    if (!$orderId) {
        msg_log_error('webhook', 'No orderId in session metadata', ['sessionId' => $sessionId]);
        http_response_code(200);
        exit;
    }

    // Only proceed if actually paid
    if ($paymentStatus !== 'paid') {
        msg_log_info('webhook', 'Session not paid', [
            'orderId' => $orderId,
            'paymentStatus' => $paymentStatus,
        ]);
        http_response_code(200);
        exit;
    }

    // Find the Airtable record
    $airtable = new AirtableOrders();
    $findResult = $airtable->findByOrderId($orderId);

    if (!$findResult['ok'] || !$findResult['data']) {
        msg_log_error('webhook', 'Order not found in Airtable', [
            'orderId' => $orderId,
            'sessionId' => $sessionId,
            'error' => $findResult['error'] ?? 'no_match',
        ]);
        // Still return 200 — Stripe retrying won't fix Airtable
        http_response_code(200);
        exit;
    }

    $record = $findResult['data'];
    $recordId = $record['id'];
    $existingStatus = $record['fields']['status'] ?? '';

    // Idempotency — don't process already-paid orders twice
    if ($existingStatus === 'paid') {
        msg_log_info('webhook', 'Order already marked paid (duplicate event)', ['orderId' => $orderId]);
        http_response_code(200);
        exit;
    }

    // Update Airtable record → paid
    $updateResult = $airtable->update($recordId, [
        'status'                => 'paid',
        'paymentStatus'         => 'paid',
        'stripePaymentIntentId' => $paymentIntentId,
        'paidAt'                => gmdate('c'),
    ]);

    if (!$updateResult['ok']) {
        msg_log_error('webhook', 'Airtable update failed', [
            'orderId' => $orderId,
            'error' => $updateResult['error'],
        ]);
        // Continue anyway — we'd rather send emails than miss them
    }

    // Send emails (don't fail webhook on email errors)
    $fields = $record['fields'];

    try {
        send_customer_confirmation($fields, $amountTotal);
    } catch (Throwable $e) {
        msg_log_error('webhook', 'Customer email failed: ' . $e->getMessage(), ['orderId' => $orderId]);
    }

    try {
        send_internal_notification($fields, $amountTotal);
    } catch (Throwable $e) {
        msg_log_error('webhook', 'Internal email failed: ' . $e->getMessage(), ['orderId' => $orderId]);
    }

    msg_log_info('webhook', 'Order processed successfully', ['orderId' => $orderId, 'amount' => $amountTotal]);

    http_response_code(200);
    echo json_encode(['ok' => true, 'orderId' => $orderId]);
    exit;

} catch (Throwable $e) {
    msg_log_error('webhook', 'Unhandled exception: ' . $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    // Return 200 anyway so Stripe doesn't retry the same broken event
    http_response_code(200);
    exit;
}


/**
 * Email to customer — order confirmation.
 */
function send_customer_confirmation(array $fields, int $amountTotal): void
{
    $customerEmail = $fields['customerEmail'] ?? '';
    if (!$customerEmail || !filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $orderId        = Mailer::esc($fields['orderId'] ?? '');
    $customerName   = Mailer::esc($fields['customerName'] ?? 'Customer');
    $gateSystem     = Mailer::esc($fields['gateSystem'] ?? '');
    $gateStyle      = Mailer::esc($fields['gateStyle'] ?? '');
    $widthMm        = (int)($fields['gateWidthMm'] ?? 0);
    $heightMm       = (int)($fields['totalHeightMm'] ?? 0);
    $widthM         = number_format($widthMm / 1000, 2);
    $heightM        = number_format($heightMm / 1000, 2);
    $operationType  = Mailer::esc($fields['operationType'] ?? '');
    $fulfilment     = Mailer::esc($fields['fulfilmentMethod'] ?? 'Collection');
    $deliveryPC     = Mailer::esc($fields['deliveryPostcode'] ?? '');
    $installation   = Mailer::esc($fields['installation'] ?? 'Without Installation');

    $body = '
        <p>Hi ' . $customerName . ',</p>
        <p>Thank you for your order — your payment has been received and your gate is now in production.</p>

        <table style="width:100%;border-collapse:collapse;margin:20px 0;">
            <tr><td style="padding:8px 0;color:#666;width:40%;">Order ID</td><td style="padding:8px 0;font-weight:600;">' . $orderId . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Total Paid</td><td style="padding:8px 0;font-weight:600;">' . Mailer::gbp($amountTotal) . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Gate System</td><td style="padding:8px 0;">' . $gateSystem . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Gate Style</td><td style="padding:8px 0;">' . $gateStyle . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Dimensions</td><td style="padding:8px 0;">' . $widthM . 'm × ' . $heightM . 'm</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Operation</td><td style="padding:8px 0;">' . $operationType . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Fulfilment</td><td style="padding:8px 0;">' . $fulfilment . ($deliveryPC ? ' (' . $deliveryPC . ')' : '') . '</td></tr>
            <tr><td style="padding:8px 0;color:#666;">Installation</td><td style="padding:8px 0;">' . $installation . '</td></tr>
        </table>

        <h3 style="color:#222;font-size:16px;margin-top:30px;">What happens next</h3>
        <ol style="line-height:1.7;padding-left:20px;">
            <li><strong>Within 1 working day:</strong> Our team will review your order and contact you to confirm details (frame colour if you selected "Other", site access, delivery slot).</li>
            <li><strong>Production:</strong> Lead time is typically 4-6 weeks for standard orders, 5-7 weeks with installation or premium opener.</li>
            <li><strong>Dispatch:</strong> We will email you when the gate is ready and arrange a delivery or collection date.</li>
        </ol>

        <p style="margin-top:24px;">If you have any questions in the meantime, just reply to this email or contact us:</p>
        <p>
            📞 <a href="tel:+447950695780" style="color:#a8862e;text-decoration:none;">+447950695780</a><br>
            ✉ <a href="mailto:sales@msgates.co.uk" style="color:#a8862e;text-decoration:none;">sales@msgates.co.uk</a><br>
            💬 <a href="https://wa.me/447950695780" style="color:#a8862e;text-decoration:none;">WhatsApp</a>
        </p>

        <p style="margin-top:24px;">Thank you for choosing MS Gates.</p>
    ';

    $mailer = new Mailer();
    $mailer->send([
        'to'      => $customerEmail,
        'subject' => 'Order Confirmation — ' . ($fields['orderId'] ?? ''),
        'html'    => Mailer::renderTemplate('Order Confirmed', $body),
    ]);
}

/**
 * Email to sales@msgates.co.uk — internal order notification.
 */
function send_internal_notification(array $fields, int $amountTotal): void
{
    $orderId      = Mailer::esc($fields['orderId'] ?? '');
    $customerName = Mailer::esc($fields['customerName'] ?? '');
    $customerEmail = Mailer::esc($fields['customerEmail'] ?? '');
    $customerPhone = Mailer::esc($fields['customerPhone'] ?? '');
    $customerCompany = Mailer::esc($fields['customerCompany'] ?? '');
    $addressLine = Mailer::esc($fields['addressLine'] ?? '');
    $city = Mailer::esc($fields['city'] ?? '');
    $postcode = Mailer::esc($fields['postcode'] ?? '');
    $customerNotes = Mailer::esc($fields['customerNotes'] ?? '');

    $gateSystem    = Mailer::esc($fields['gateSystem'] ?? '');
    $gateStyle     = Mailer::esc($fields['gateStyle'] ?? '');
    $widthMm       = (int)($fields['gateWidthMm'] ?? 0);
    $heightMm      = (int)($fields['totalHeightMm'] ?? 0);
    $billedWidthMm = (int)($fields['billedWidthMm'] ?? 0);
    $billedHeightMm = (int)($fields['billedHeightMm'] ?? 0);
    $topFinish     = Mailer::esc($fields['topFinish'] ?? '');
    $operationType = Mailer::esc($fields['operationType'] ?? '');
    $opener        = Mailer::esc($fields['openerType'] ?? '');
    $lock          = Mailer::esc($fields['manualLockOption'] ?? '');
    $gateColour    = Mailer::esc($fields['gateColour'] ?? '');
    $frameColour   = Mailer::esc($fields['frameColour'] ?? '');
    $frameOtherText = Mailer::esc($fields['frameOtherText'] ?? '');
    $infillColour  = Mailer::esc($fields['infillColour'] ?? '');
    $entryAccess   = Mailer::esc($fields['entryAccess'] ?? '');
    $exitAccess    = Mailer::esc($fields['exitAccess'] ?? '');
    $remotes       = (int)($fields['additionalRemoteControls'] ?? 0);
    $safety        = Mailer::esc($fields['safetyFeatures'] ?? '');
    $fulfilment    = Mailer::esc($fields['fulfilmentMethod'] ?? '');
    $deliveryPC    = Mailer::esc($fields['deliveryPostcode'] ?? '');
    $deliveryBand  = Mailer::esc($fields['deliveryBand'] ?? '');
    $deliveryMiles = (int)($fields['deliveryDistanceMiles'] ?? 0);
    $installation  = Mailer::esc($fields['installation'] ?? '');
    $route         = Mailer::esc($fields['fulfilmentRoute'] ?? '');
    $weight        = (int)($fields['estimatedWeightKg'] ?? 0);
    $transportLen  = (int)($fields['transportLengthMm'] ?? 0);

    $widthM = number_format($widthMm / 1000, 2);
    $heightM = number_format($heightMm / 1000, 2);

    $body = '
        <p style="font-size:18px;font-weight:600;color:#0a8a00;margin:0 0 16px;">
            ✓ Payment received — ' . Mailer::gbp($amountTotal) . '
        </p>

        <h3 style="color:#222;font-size:16px;margin:24px 0 8px;">Customer</h3>
        <table style="width:100%;border-collapse:collapse;">
            <tr><td style="padding:4px 0;color:#666;width:35%;">Name</td><td style="padding:4px 0;font-weight:600;">' . $customerName . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Email</td><td style="padding:4px 0;"><a href="mailto:' . $customerEmail . '" style="color:#a8862e;">' . $customerEmail . '</a></td></tr>
            <tr><td style="padding:4px 0;color:#666;">Phone</td><td style="padding:4px 0;"><a href="tel:' . $customerPhone . '" style="color:#a8862e;">' . $customerPhone . '</a></td></tr>
            ' . ($customerCompany ? '<tr><td style="padding:4px 0;color:#666;">Company</td><td style="padding:4px 0;">' . $customerCompany . '</td></tr>' : '') . '
            ' . ($addressLine ? '<tr><td style="padding:4px 0;color:#666;">Address</td><td style="padding:4px 0;">' . $addressLine . ', ' . $city . ', ' . $postcode . '</td></tr>' : '') . '
        </table>

        <h3 style="color:#222;font-size:16px;margin:24px 0 8px;">Gate Configuration</h3>
        <table style="width:100%;border-collapse:collapse;">
            <tr><td style="padding:4px 0;color:#666;width:35%;">System</td><td style="padding:4px 0;">' . $gateSystem . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Style</td><td style="padding:4px 0;">' . $gateStyle . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Width</td><td style="padding:4px 0;">' . $widthM . ' m (' . $widthMm . ' mm, billed ' . $billedWidthMm . ' mm)</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Height</td><td style="padding:4px 0;">' . $heightM . ' m (' . $heightMm . ' mm, billed ' . $billedHeightMm . ' mm)</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Top Finish</td><td style="padding:4px 0;">' . $topFinish . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Operation</td><td style="padding:4px 0;">' . $operationType . ($opener ? ' — ' . $opener : '') . ($lock ? ' — ' . $lock : '') . '</td></tr>
            ' . ($gateColour ? '<tr><td style="padding:4px 0;color:#666;">Colour</td><td style="padding:4px 0;">' . $gateColour . '</td></tr>' : '') . '
            ' . ($frameColour ? '<tr><td style="padding:4px 0;color:#666;">Frame Colour</td><td style="padding:4px 0;">' . $frameColour . ($frameOtherText ? ' (' . $frameOtherText . ')' : '') . '</td></tr>' : '') . '
            ' . ($infillColour ? '<tr><td style="padding:4px 0;color:#666;">Infill Colour</td><td style="padding:4px 0;">' . $infillColour . '</td></tr>' : '') . '
            ' . ($entryAccess ? '<tr><td style="padding:4px 0;color:#666;">Entry Access</td><td style="padding:4px 0;">' . $entryAccess . '</td></tr>' : '') . '
            ' . ($exitAccess ? '<tr><td style="padding:4px 0;color:#666;">Exit Access</td><td style="padding:4px 0;">' . $exitAccess . '</td></tr>' : '') . '
            ' . ($remotes ? '<tr><td style="padding:4px 0;color:#666;">Remote Controls</td><td style="padding:4px 0;">' . $remotes . '×</td></tr>' : '') . '
            ' . ($safety ? '<tr><td style="padding:4px 0;color:#666;">Safety</td><td style="padding:4px 0;">' . $safety . '</td></tr>' : '') . '
        </table>

        <h3 style="color:#222;font-size:16px;margin:24px 0 8px;">Fulfilment</h3>
        <table style="width:100%;border-collapse:collapse;">
            <tr><td style="padding:4px 0;color:#666;width:35%;">Method</td><td style="padding:4px 0;">' . $fulfilment . '</td></tr>
            ' . ($deliveryPC ? '<tr><td style="padding:4px 0;color:#666;">Postcode</td><td style="padding:4px 0;">' . $deliveryPC . ' (' . $deliveryMiles . ' mi, ' . $deliveryBand . ')</td></tr>' : '') . '
            <tr><td style="padding:4px 0;color:#666;">Installation</td><td style="padding:4px 0;">' . $installation . '</td></tr>
            <tr><td style="padding:4px 0;color:#666;">Route</td><td style="padding:4px 0;">' . $route . '</td></tr>
            ' . ($weight ? '<tr><td style="padding:4px 0;color:#666;">Est. Weight</td><td style="padding:4px 0;">' . $weight . ' kg</td></tr>' : '') . '
            ' . ($transportLen ? '<tr><td style="padding:4px 0;color:#666;">Transport Length</td><td style="padding:4px 0;">' . number_format($transportLen / 1000, 2) . ' m</td></tr>' : '') . '
        </table>

        ' . ($customerNotes ? '
        <h3 style="color:#222;font-size:16px;margin:24px 0 8px;">Customer Notes</h3>
        <p style="background:#fff8e1;padding:12px;border-left:4px solid #a8862e;border-radius:4px;">' . nl2br($customerNotes) . '</p>
        ' : '') . '

        <p style="margin-top:24px;font-size:13px;color:#666;">
            Full order details are available in Airtable. Order ID: <strong>' . $orderId . '</strong>
        </p>
    ';

    $mailer = new Mailer();
    $mailer->send([
        'to'      => Mailer::NOTIFY_INTERNAL,
        'subject' => '[NEW PAID] ' . $orderId . ' — ' . Mailer::gbp($amountTotal) . ' — ' . $customerName,
        'html'    => Mailer::renderTemplate('New Paid Order', $body),
        'replyTo' => $customerEmail ?: Mailer::REPLY_TO,
    ]);
}