<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Thin HTTP client for the worldserver-side WCPX mod's REST API.
 *
 * All methods return an associative array:
 *   [
 *     'ok'      => bool,
 *     'status'  => int,        # HTTP status
 *     'data'    => mixed,      # decoded response (JSON) or raw bytes
 *     'error'   => string|null,
 *   ]
 */
class Wcpx_client
{
    private $CI;
    private $endpoint;
    private $token;
    private $timeout;

    public function __construct()
    {
        $this->CI = &get_instance();
        $this->CI->config->load('wcpx', true);
        $this->endpoint = rtrim($this->CI->config->item('wcpx_mod_endpoint', 'wcpx'), '/');
        $this->token    = $this->CI->config->item('wcpx_mod_bearer_token', 'wcpx');
        $this->timeout  = (int) $this->CI->config->item('wcpx_mod_timeout_sec', 'wcpx');
    }

    public function status()
    {
        return $this->request('GET', '/status');
    }

    public function export($characterId, $passphrase, $bypassQuota = false)
    {
        $body = json_encode([
            'character_id' => (int) $characterId,
            'passphrase'   => (string) $passphrase,
            'bypass_quota' => (bool) $bypassQuota,
        ]);
        return $this->request('POST', '/export', $body, ['Content-Type: application/json'],
                              /* rawResponse */ true);
    }

    public function preview($fileBytes, $passphrase)
    {
        $boundary = '----wcpx' . bin2hex(random_bytes(8));
        $parts = [];
        $parts[] = "--$boundary";
        $parts[] = 'Content-Disposition: form-data; name="file"; filename="preview.wcpx"';
        $parts[] = 'Content-Type: application/x.wcpx';
        $parts[] = '';
        $parts[] = $fileBytes;
        $parts[] = "--$boundary";
        $parts[] = 'Content-Disposition: form-data; name="passphrase"';
        $parts[] = '';
        $parts[] = $passphrase;
        $parts[] = "--$boundary--";
        $parts[] = '';
        $body = implode("\r\n", $parts);
        return $this->request('POST', '/preview', $body,
            ['Content-Type: multipart/form-data; boundary=' . $boundary]);
    }

    public function import($fileBytes, $passphrase, $targetAccountId, $paidToken = null)
    {
        $boundary = '----wcpx' . bin2hex(random_bytes(8));
        $parts = [];
        $parts[] = "--$boundary";
        $parts[] = 'Content-Disposition: form-data; name="file"; filename="upload.wcpx"';
        $parts[] = 'Content-Type: application/x.wcpx';
        $parts[] = '';
        $parts[] = $fileBytes;
        foreach (['passphrase' => $passphrase,
                  'target_account_id' => (int)$targetAccountId,
                  'paid_token' => $paidToken] as $k => $v) {
            if ($v === null) continue;
            $parts[] = "--$boundary";
            $parts[] = 'Content-Disposition: form-data; name="' . $k . '"';
            $parts[] = '';
            $parts[] = $v;
        }
        $parts[] = "--$boundary--";
        $parts[] = '';
        $body = implode("\r\n", $parts);
        return $this->request('POST', '/import', $body,
            ['Content-Type: multipart/form-data; boundary=' . $boundary]);
    }

    public function trustPending()
    {
        return $this->request('GET', '/trust/pending');
    }

    public function trustApprove($pubkeyB64)
    {
        return $this->request('POST', '/trust/approve',
            json_encode(['pubkey' => $pubkeyB64]),
            ['Content-Type: application/json']);
    }

    // -----------------------------------------------------------------------
    private function request($method, $path, $body = null, $extraHeaders = [], $rawResponse = false)
    {
        $url = $this->endpoint . $path;
        $ch = curl_init($url);

        $headers = array_merge([
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
        ], $extraHeaders);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err];
        }

        $data = $rawResponse ? $response : (json_decode($response, true) ?? $response);
        return [
            'ok'     => ($status >= 200 && $status < 300),
            'status' => $status,
            'data'   => $data,
            'error'  => ($status >= 400 && is_array($data) && isset($data['error'])) ? $data['error'] : null,
        ];
    }
}
