<?php
/**
 * Resend API client — sends emails via Resend (Amazon SES under the hood).
 *
 * Reads RESEND_API_KEY from .env.
 * Domain msgates.co.uk is verified in Resend (region eu-west-1).
 *
 * Docs: https://resend.com/docs/api-reference/emails/send-email
 */

declare(strict_types=1);

class Mailer
{
    private string $apiKey;
    private string $endpoint = 'https://api.resend.com/emails';

    // Default addresses used across the site
    public const FROM_ORDERS   = 'MS Gates <orders@msgates.co.uk>';
    public const REPLY_TO      = 'sales@msgates.co.uk';
    public const NOTIFY_INTERNAL = 'sales@msgates.co.uk';

    public function __construct()
    {
        $this->apiKey = config_required('RESEND_API_KEY');
    }

    /**
     * Send a single email.
     *
     * @param array $params {
     *   to:      string|array  — recipient(s)
     *   subject: string
     *   html:    string         — HTML body
     *   from:    string|null    — defaults to FROM_ORDERS
     *   replyTo: string|null    — defaults to REPLY_TO
     *   cc:      string|array|null
     *   bcc:     string|array|null
     * }
     * @return array {ok, emailId, error, status}
     */
    public function send(array $params): array
    {
        $to = (array) ($params['to'] ?? []);
        if (empty($to)) {
            return ['ok' => false, 'emailId' => null, 'error' => 'no_recipient', 'status' => 0];
        }

        $payload = [
            'from'    => $params['from']    ?? self::FROM_ORDERS,
            'to'      => $to,
            'subject' => $params['subject'] ?? '(no subject)',
            'html'    => $params['html']    ?? '',
            'reply_to' => $params['replyTo'] ?? self::REPLY_TO,
        ];

        if (!empty($params['cc']))  $payload['cc']  = (array) $params['cc'];
        if (!empty($params['bcc'])) $payload['bcc'] = (array) $params['bcc'];

        $ch = curl_init($this->endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
        ]);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            return [
                'ok'      => false,
                'emailId' => null,
                'error'   => 'curl_error: ' . $curlErr,
                'status'  => 0,
            ];
        }

        $decoded = json_decode($response, true);

        if ($status >= 200 && $status < 300) {
            return [
                'ok'      => true,
                'emailId' => $decoded['id'] ?? null,
                'error'   => null,
                'status'  => $status,
            ];
        }

        $errorMessage = $decoded['message'] ?? $decoded['name'] ?? ('http_' . $status);

        return [
            'ok'      => false,
            'emailId' => null,
            'error'   => $errorMessage,
            'status'  => $status,
        ];
    }

    /**
     * Build a minimal, branded HTML email template.
     * Used by both customer confirmations and internal notifications.
     *
     * @param string $title      Bold accent heading
     * @param string $bodyHtml   Main content (already escaped HTML)
     * @param string $footerText Optional small footer text
     */
    public static function renderTemplate(string $title, string $bodyHtml, string $footerText = ''): string
    {
        $accent     = '#a8862e';
        $textColor  = '#222';
        $mutedColor = '#666';
        $bgColor    = '#fafafa';
        $year       = date('Y');

        $footer = $footerText
            ? '<p style="color:' . $mutedColor . ';font-size:12px;margin-top:30px;line-height:1.5;">' . $footerText . '</p>'
            : '';

        return '
            <div style="background:' . $bgColor . ';padding:40px 20px;font-family:Arial,Helvetica,sans-serif;">
                <div style="max-width:600px;margin:0 auto;background:#fff;border-radius:10px;padding:36px 32px;box-shadow:0 2px 8px rgba(0,0,0,0.04);">
                    <div style="text-align:center;margin-bottom:24px;">
                        <span style="display:inline-block;font-size:22px;font-weight:700;color:' . $textColor . ';letter-spacing:0.5px;">
                            MS <span style="color:' . $accent . ';">Gates</span>
                        </span>
                    </div>
                    <h1 style="color:' . $accent . ';font-size:22px;margin:0 0 18px;font-weight:600;">' . $title . '</h1>
                    <div style="color:' . $textColor . ';font-size:15px;line-height:1.6;">
                        ' . $bodyHtml . '
                    </div>
                    ' . $footer . '
                    <hr style="margin:30px 0 20px;border:none;border-top:1px solid #eee;">
                    <p style="color:' . $mutedColor . ';font-size:12px;margin:0;text-align:center;">
                        MS Gates — a trading brand of Buzzwind Ltd (Co. No. 16249284)<br>
                        Unit 4, Abraxus Court, Carnaby, Bridlington, YO15 3QY<br>
                        <a href="https://msgates.co.uk" style="color:' . $accent . ';text-decoration:none;">msgates.co.uk</a>
                        &nbsp;·&nbsp;
                        <a href="mailto:sales@msgates.co.uk" style="color:' . $accent . ';text-decoration:none;">sales@msgates.co.uk</a>
                        &nbsp;·&nbsp;
                        +447950695780<br>
                        © ' . $year . ' MS Gates. All rights reserved.
                    </p>
                </div>
            </div>
        ';
    }

    /**
     * Escape user-supplied text for safe HTML inclusion.
     */
    public static function esc(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Format an integer GBP amount as "£1,234".
     */
    public static function gbp(int $amount): string
    {
        return '£' . number_format($amount, 0, '.', ',');
    }
}