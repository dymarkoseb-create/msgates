<?php
/**
 * Stripe API client — Checkout Sessions for Buy Now flow.
 *
 * Reads STRIPE_SECRET_KEY from .env.
 *
 * Stripe Checkout creates a hosted payment page on stripe.com,
 * we redirect the customer there, Stripe handles card entry + 3D Secure,
 * then redirects back to our success/cancel URLs.
 *
 * After successful payment, Stripe also sends a webhook to /api/stripe-webhook.php.
 *
 * Docs: https://docs.stripe.com/api/checkout/sessions/create
 */

declare(strict_types=1);

class StripeClient
{
    private string $secretKey;
    private string $apiBase = 'https://api.stripe.com/v1';

    public function __construct()
    {
        $this->secretKey = config_required('STRIPE_SECRET_KEY');
    }

    /**
     * Create a Checkout Session for a single gate order.
     *
     * @param array $params {
     *   orderId:        string  — internal order ID (e.g. GT-2026-000123)
     *   amountGbp:      int     — total amount in GBP (whole pounds, e.g. 4500)
     *   productName:    string  — what customer sees on checkout (e.g. "Cantilever Sliding Gate — Composite Infill")
     *   productDesc:    string  — line item description (style, dimensions)
     *   customerEmail:  string  — pre-fills email field on Stripe
     *   successUrl:     string  — full URL to thank-you page
     *   cancelUrl:      string  — full URL if customer abandons
     * }
     * @return array {ok, sessionId, sessionUrl, error}
     */
    public function createCheckoutSession(array $params): array
    {
        $amountPence = (int) round($params['amountGbp'] * 100); // Stripe uses smallest unit

        $formData = [
            'mode'                   => 'payment',
            'payment_method_types[]' => 'card',
            'success_url'            => $params['successUrl'] . '&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url'             => $params['cancelUrl'],
            'customer_email'         => $params['customerEmail'],
            'client_reference_id'    => $params['orderId'],
            'metadata[orderId]'      => $params['orderId'],
            'line_items[0][price_data][currency]'                  => 'gbp',
            'line_items[0][price_data][product_data][name]'        => $params['productName'],
            'line_items[0][price_data][product_data][description]' => $params['productDesc'],
            'line_items[0][price_data][unit_amount]'               => $amountPence,
            'line_items[0][quantity]'                              => 1,
            // Tell Stripe this is a one-time, non-refundable made-to-order item
            'payment_intent_data[description]'                     => 'Order ' . $params['orderId'],
            'payment_intent_data[metadata][orderId]'               => $params['orderId'],
        ];

        $result = $this->request('POST', '/checkout/sessions', $formData);

        if (!$result['ok']) {
            return [
                'ok'         => false,
                'sessionId'  => null,
                'sessionUrl' => null,
                'error'      => $result['error'],
            ];
        }

        return [
            'ok'         => true,
            'sessionId'  => $result['data']['id']  ?? null,
            'sessionUrl' => $result['data']['url'] ?? null,
            'error'      => null,
        ];
    }

    /**
     * Retrieve a Checkout Session by ID — used after Stripe redirects back
     * to verify payment status before showing thank-you page.
     */
    public function getCheckoutSession(string $sessionId): array
    {
        return $this->request('GET', '/checkout/sessions/' . rawurlencode($sessionId), null);
    }

    /**
     * Verify a Stripe webhook signature.
     * Returns true if the signature is valid and timestamp is fresh (< 5 min).
     *
     * @param string $payload         Raw request body (file_get_contents('php://input'))
     * @param string $signatureHeader Value of "Stripe-Signature" header
     * @param string $webhookSecret   The signing secret from Stripe Dashboard (starts with whsec_)
     */
    public static function verifyWebhookSignature(string $payload, string $signatureHeader, string $webhookSecret): bool
    {
        // Stripe-Signature header format: "t=1234567890,v1=abc...,v0=def..."
        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) === 2) {
                $parts[$kv[0]] = $kv[1];
            }
        }

        $timestamp = $parts['t']  ?? null;
        $signature = $parts['v1'] ?? null;

        if (!$timestamp || !$signature) return false;

        // Reject events older than 5 minutes (replay attack protection)
        if (abs(time() - (int) $timestamp) > 300) return false;

        $signedPayload = $timestamp . '.' . $payload;
        $expectedSig   = hash_hmac('sha256', $signedPayload, $webhookSecret);

        return hash_equals($expectedSig, $signature);
    }

    /**
     * Low-level HTTP request to Stripe.
     * Stripe uses application/x-www-form-urlencoded, not JSON.
     */
    private function request(string $method, string $path, ?array $formData): array
    {
        $url = $this->apiBase . $path;
        $ch  = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->secretKey,
                'Stripe-Version: 2024-12-18.acacia',
            ],
            CURLOPT_TIMEOUT        => 20,
        ]);

        if ($formData !== null && in_array($method, ['POST', 'PUT'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($formData));
        }

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            return [
                'ok'     => false,
                'data'   => null,
                'error'  => 'curl_error: ' . $curlErr,
                'status' => 0,
            ];
        }

        $decoded = json_decode($response, true);

        if ($status >= 200 && $status < 300) {
            return [
                'ok'     => true,
                'data'   => $decoded,
                'error'  => null,
                'status' => $status,
            ];
        }

        $errorMessage = $decoded['error']['message'] ?? $decoded['error']['type'] ?? ('http_' . $status);

        return [
            'ok'     => false,
            'data'   => $decoded,
            'error'  => $errorMessage,
            'status' => $status,
        ];
    }
}