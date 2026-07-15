<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Stripe integration for the €25 import gate.
 *
 * Uses the Stripe Checkout API directly via curl to avoid pulling in the
 * full stripe-php SDK for a two-endpoint use case. If you want the SDK,
 * swap out these two methods for `Stripe\Checkout\Session::create` and
 * `Stripe\Webhook::constructEvent`.
 */
class Wcpx_stripe
{
    private $CI;
    private $secret;
    private $webhookSecret;

    public function __construct()
    {
        $this->CI = &get_instance();
        $this->CI->config->load('wcpx', true);
        $this->secret        = $this->CI->config->item('wcpx_stripe_secret', 'wcpx');
        $this->webhookSecret = $this->CI->config->item('wcpx_stripe_webhook_secret', 'wcpx');
    }

    /**
     * Create a Stripe Checkout Session for the import fee. Returns the
     * session URL to redirect the user to.
     *
     * @param string $intentToken opaque intent ID from wcpx_model->create_intent()
     * @param int    $amountEur   e.g. 25
     */
    public function create_import_checkout($intentToken, $amountEur, $successUrl, $cancelUrl)
    {
        $data = [
            'mode'                    => 'payment',
            'line_items[0][price_data][currency]'    => 'eur',
            'line_items[0][price_data][unit_amount]' => $amountEur * 100,
            'line_items[0][price_data][product_data][name]' => 'WCPX character import',
            'line_items[0][quantity]' => 1,
            'success_url' => $successUrl . '?intent=' . urlencode($intentToken),
            'cancel_url'  => $cancelUrl,
            'client_reference_id' => $intentToken,
            'metadata[intent]'    => $intentToken,
        ];

        $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $this->secret . ':',
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($status !== 200) {
            log_message('error', "[WCPX] Stripe checkout create failed: $status $response");
            return null;
        }
        $decoded = json_decode($response, true);
        return $decoded['url'] ?? null;
    }

    /**
     * Verify a Stripe webhook signature (Stripe-Signature header + raw body).
     * Returns the decoded event on success, null on failure.
     */
    public function verify_webhook($rawBody, $sigHeader)
    {
        // Stripe-Signature format: t=<ts>,v1=<sig>[,v1=<sig>,...]
        $parts = [];
        foreach (explode(',', $sigHeader) as $p) {
            [$k, $v] = explode('=', $p, 2) + [null, null];
            if ($k && $v) $parts[$k] = $v;
        }
        if (!isset($parts['t'], $parts['v1'])) return null;

        $signed = $parts['t'] . '.' . $rawBody;
        $expected = hash_hmac('sha256', $signed, $this->webhookSecret);
        if (!hash_equals($expected, $parts['v1'])) return null;

        // Anti-replay: reject events older than 5 minutes.
        if (abs(time() - (int) $parts['t']) > 300) return null;

        return json_decode($rawBody, true);
    }
}
