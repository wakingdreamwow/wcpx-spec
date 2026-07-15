<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * DB layer for WCPX-related state on the FCMS side (CI-4 flavored FusionCMS).
 *
 * Tables (see install/install.sql):
 *   wcpx_payment_intents  — upload → preview → stripe → import intent lifecycle
 *   wcpx_audit_log        — every export + import attempt (success or failure)
 *
 * Passphrase encryption at rest: AES-256-CBC with a server-wide secret from
 * wcpx config. Only FCMS can decrypt. Intents expire after 15 minutes.
 */
class Wcpx_model extends CI_Model
{
    const INTENT_TTL_MINUTES = 15;

    // -- Passphrase at-rest encryption ---------------------------------

    private function _keyMaterial()
    {
        $this->config->load('wcpx', true);
        $secret = $this->config->item('wcpx_at_rest_secret', 'wcpx');
        if (empty($secret) || strlen($secret) < 32) {
            log_message('error', '[WCPX] wcpx_at_rest_secret missing or too short');
            return null;
        }
        return hash('sha256', $secret, true);
    }

    private function _encrypt($plaintext)
    {
        $key = $this->_keyMaterial();
        if (!$key) return null;
        $iv = random_bytes(16);
        $ct = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $ct);
    }

    private function _decrypt($blob)
    {
        $key = $this->_keyMaterial();
        if (!$key || empty($blob)) return null;
        $raw = base64_decode($blob);
        if (strlen($raw) < 17) return null;
        $iv = substr($raw, 0, 16);
        $ct = substr($raw, 16);
        $pt = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $pt === false ? null : $pt;
    }

    // -- Intent lifecycle -----------------------------------------------

    public function create_preview_intent($accountId, $fileBytes, $passphrase, $previewJson)
    {
        $token = bin2hex(random_bytes(16));
        $expires = date('Y-m-d H:i:s', time() + self::INTENT_TTL_MINUTES * 60);
        $this->db->table('wcpx_payment_intents')->insert([
            'intent_token'         => $token,
            'account_id'           => $accountId,
            'file_bytes'           => $fileBytes,
            'passphrase_encrypted' => $this->_encrypt($passphrase),
            'preview_json'         => $previewJson,
            'status'               => 'previewed',
            'created_at'           => date('Y-m-d H:i:s'),
            'expires_at'           => $expires,
        ]);
        return $token;
    }

    public function get_intent($token)
    {
        $q = $this->db->table('wcpx_payment_intents')->where('intent_token', $token)->get();
        $row = null;
        if ($q) {
            $rows = $q->getResultArray();
            $row = $rows[0] ?? null;
        }
        if (!$row) return null;
        if (strtotime($row['expires_at']) < time()) $row['status'] = 'expired';
        return $row;
    }

    public function decrypt_passphrase($intentRow)
    {
        return $this->_decrypt($intentRow['passphrase_encrypted']);
    }

    public function mark_pending($token, $paymentId)
    {
        // Provider-agnostic column name is stripe_session_id (legacy). For
        // PayPal this holds the PAY-… paymentId.
        $this->db->table('wcpx_payment_intents')->where('intent_token', $token)->update([
            'status'            => 'pending',
            'stripe_session_id' => $paymentId,
        ]);
    }

    public function mark_paid($token, $paymentId)
    {
        $this->db->table('wcpx_payment_intents')->where('intent_token', $token)->update([
            'status'            => 'paid',
            'stripe_session_id' => $paymentId,
            'paid_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    public function mark_imported($token, $newCharacterId)
    {
        $this->db->table('wcpx_payment_intents')->where('intent_token', $token)->update([
            'status'               => 'imported',
            'new_character_id'     => $newCharacterId,
            'imported_at'          => date('Y-m-d H:i:s'),
            'passphrase_encrypted' => null,
        ]);
    }

    public function mark_failed($token, $error)
    {
        $this->db->table('wcpx_payment_intents')->where('intent_token', $token)->update([
            'status'     => 'failed',
            'last_error' => substr($error, 0, 500),
            'failed_at'  => date('Y-m-d H:i:s'),
        ]);
    }

    public function cleanup_expired()
    {
        $this->db->table('wcpx_payment_intents')
            ->where('expires_at <', date('Y-m-d H:i:s'))
            ->whereIn('status', ['previewed', 'pending', 'paid'])
            ->update([
                'status'               => 'expired',
                'passphrase_encrypted' => null,
            ]);
    }

    // -- Audit log ------------------------------------------------------

    public function log_event($accountId, $kind, $status, $details = [])
    {
        $this->db->table('wcpx_audit_log')->insert([
            'account_id' => $accountId,
            'kind'       => $kind,
            'status'     => $status,
            'details'    => json_encode($details),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
