<?php
/**
 * Airtable API client — Orders table operations.
 *
 * Reads AIRTABLE_API_KEY, AIRTABLE_BASE_ID, AIRTABLE_TABLE_ORDERS from .env.
 *
 * All methods return:
 *   ['ok' => bool, 'data' => array|null, 'error' => string|null, 'status' => int]
 *
 * Field names must match the Orders table schema exactly (case-sensitive).
 */

declare(strict_types=1);

class AirtableOrders
{
    private string $apiKey;
    private string $baseId;
    private string $tableName;
    private string $apiUrl;

    public function __construct()
    {
        $this->apiKey    = config_required('AIRTABLE_API_KEY');
        $this->baseId    = config_required('AIRTABLE_BASE_ID');
        $this->tableName = config('AIRTABLE_TABLE_ORDERS') ?? 'Orders';
        $this->apiUrl    = 'https://api.airtable.com/v0/' . $this->baseId . '/' . rawurlencode($this->tableName);
    }

    /**
     * Create a new order record.
     *
     * @param array $fields  Key-value pairs matching Airtable column names
     * @return array {ok, data, error, status}
     */
    public function create(array $fields): array
    {
        $payload = ['fields' => $this->sanitizeFields($fields)];

        return $this->request('POST', $this->apiUrl, $payload);
    }

    /**
     * Update an existing order by Airtable record ID.
     *
     * @param string $recordId  Airtable record ID (starts with "rec...")
     * @param array  $fields    Fields to update
     */
    public function update(string $recordId, array $fields): array
    {
        $payload = ['fields' => $this->sanitizeFields($fields)];
        $url = $this->apiUrl . '/' . rawurlencode($recordId);

        return $this->request('PATCH', $url, $payload);
    }

    /**
     * Find a record by orderId field.
     * Returns the first matching record or null.
     */
    public function findByOrderId(string $orderId): array
    {
        $formula = rawurlencode("{orderId} = '" . str_replace("'", "\\'", $orderId) . "'");
        $url = $this->apiUrl . '?filterByFormula=' . $formula . '&maxRecords=1';

        $result = $this->request('GET', $url, null);

        if ($result['ok'] && isset($result['data']['records'][0])) {
            $result['data'] = $result['data']['records'][0]; // unwrap single record
        } else {
            $result['data'] = null;
        }

        return $result;
    }

    /**
     * Find a record by Stripe session ID (for webhook lookup).
     */
    public function findByStripeSessionId(string $sessionId): array
    {
        $formula = rawurlencode("{stripeSessionId} = '" . str_replace("'", "\\'", $sessionId) . "'");
        $url = $this->apiUrl . '?filterByFormula=' . $formula . '&maxRecords=1';

        $result = $this->request('GET', $url, null);

        if ($result['ok'] && isset($result['data']['records'][0])) {
            $result['data'] = $result['data']['records'][0];
        } else {
            $result['data'] = null;
        }

        return $result;
    }

    /**
     * Strip null/empty values — Airtable rejects null for some field types,
     * and we don't want to overwrite values with empties on PATCH.
     */
    private function sanitizeFields(array $fields): array
    {
        $clean = [];
        foreach ($fields as $k => $v) {
            // Keep 0, false, '0' — only skip null and empty string
            if ($v === null || $v === '') continue;
            $clean[$k] = $v;
        }
        return $clean;
    }

    /**
     * Low-level HTTP request to Airtable.
     */
    private function request(string $method, string $url, ?array $body): array
    {
        $ch = curl_init($url);
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ];

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 15,
        ]);

        if ($body !== null && in_array($method, ['POST', 'PATCH', 'PUT'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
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