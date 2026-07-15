<?php defined('BASEPATH') OR exit('No direct script access allowed');

use MX\MX_Controller;
use App\Config\Services;

/**
 * WCPX module controller.
 *
 * Import flow (preview-first, PayPal Payments V1):
 *   GET  /wcpx/import              upload form
 *   POST /wcpx/upload              calls /preview -> stores intent -> redirects
 *   GET  /wcpx/preview/<token>     shows preview + Confirm button
 *   POST /wcpx/confirm/<token>     creates PayPal payment, redirects to PayPal
 *   GET  /wcpx/finalize            PayPal return URL - executes payment + runs import
 *   GET  /wcpx/cancel/<token>      PayPal cancel URL - back to preview
 */
class Wcpx extends MX_Controller
{
    private $races = [1=>'Human', 2=>'Orc', 3=>'Dwarf', 4=>'Night Elf', 5=>'Undead',
                      6=>'Tauren', 7=>'Gnome', 8=>'Troll', 10=>'Blood Elf', 11=>'Draenei'];
    private $classes = [1=>'Warrior', 2=>'Paladin', 3=>'Hunter', 4=>'Rogue', 5=>'Priest',
                        6=>'Death Knight', 7=>'Shaman', 8=>'Mage', 9=>'Warlock', 11=>'Druid'];

    public function __construct()
    {
        parent::__construct();
        $this->config->load('wcpx', true);
        $this->load->library('wcpx_client');
        $this->load->library('wcpx_paypal');
        $this->load->model('wcpx_model');
        $this->load->helper('url');
    }

    // ------------------------------------------------------------------
    public function index()
    {
        redirect(base_url('wcpx/import'));
    }

    public function export()
    {
        requirePermission('view');
        $this->template->setTitle('WCPX Export');

        // Flatten FCMS realm-grouped character list into a simple list the
        // Smarty template can iterate. Skip realms with no characters.
        $flat = [];
        $raw = $this->user->getCharacters($this->user->getId());
        if (is_array($raw)) {
            foreach ($raw as $realm) {
                if (empty($realm['characters']) || !is_array($realm['characters'])) continue;
                foreach ($realm['characters'] as $c) {
                    $flat[] = [
                        'guid'       => (int) $c['guid'],
                        'name'       => $c['name'] ?? '',
                        'level'      => (int) ($c['level'] ?? 0),
                        'class_name' => $this->classes[(int) ($c['class'] ?? 0)] ?? '',
                        'race_name'  => $this->races[(int) ($c['race'] ?? 0)] ?? '',
                        'realm_id'   => (int) $realm['realmId'],
                        'realm_name' => $realm['realmName'] ?? '',
                    ];
                }
            }
        }

        $data = [
            'characters'      => $flat,
            'url_submit'      => site_url('wcpx/do_export'),
            'extra_price_eur' => (int) $this->config->item('wcpx_extra_export_price_eur', 'wcpx'),
            'error'           => Services::session()->getFlashdata('error'),
        ];
        $out = $this->template->loadPage('export.tpl', $data);
        $this->template->view($out);
    }

    public function do_export()
    {
        requirePermission('view');
        $charId     = (int) $this->input->post('character_id');
        $passphrase = (string) $this->input->post('passphrase');
        if (strlen($passphrase) < 12) {
            Services::session()->setFlashdata('error', 'Passphrase must be at least 12 characters.');
            redirect(base_url('wcpx/export')); return;
        }
        $res = $this->wcpx_client->export($charId, $passphrase, false);
        $this->wcpx_model->log_event($this->user->getId(), 'export',
            $res['ok'] ? 'ok' : 'fail', ['status' => $res['status']]);
        if (!$res['ok']) {
            $msg = ($res['status'] === 402)
                ? 'Free export quota used this month.'
                : 'Export failed: ' . ($res['error'] ?? 'unknown');
            Services::session()->setFlashdata('error', $msg);
            redirect(base_url('wcpx/export')); return;
        }
        $filename = 'wcpx-export-' . time() . '.wcpx';
        header('Content-Type: application/x.wcpx');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($res['data']));
        echo $res['data'];
        exit;
    }

    // ------------------------------------------------------------------
    public function import()
    {
        requirePermission('view');
        $this->template->setTitle('WCPX Import');
        $data = [
            'url_upload' => site_url('wcpx/upload'),
            'price_eur'  => (int) $this->config->item('wcpx_import_price_eur', 'wcpx'),
            'error'      => Services::session()->getFlashdata('error'),
        ];
        $out = $this->template->loadPage('upload.tpl', $data);
        $this->template->view($out);
    }

    public function upload()
    {
        requirePermission('view');
        $file = $_FILES['wcpx_file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] < 32 || $file['size'] > 5*1024*1024) {
            Services::session()->setFlashdata('error', 'Invalid .wcpx file.');
            redirect(base_url('wcpx/import')); return;
        }
        $bytes = file_get_contents($file['tmp_name']);
        if (substr($bytes, 0, 4) !== 'WCPX') {
            Services::session()->setFlashdata('error', 'File is not a valid WCPX container.');
            redirect(base_url('wcpx/import')); return;
        }
        $passphrase = (string) $this->input->post('passphrase');
        if (strlen($passphrase) < 4) {
            Services::session()->setFlashdata('error', 'Passphrase required.');
            redirect(base_url('wcpx/import')); return;
        }

        $res = $this->wcpx_client->preview($bytes, $passphrase);
        $this->wcpx_model->log_event($this->user->getId(), 'preview',
            $res['ok'] ? 'ok' : 'fail', ['status' => $res['status']]);

        if (!$res['ok']) {
            $msg = is_array($res['data']) ? ($res['data']['message'] ?? $res['data']['error'] ?? 'Preview failed')
                                          : ($res['error'] ?? 'Preview failed');
            Services::session()->setFlashdata('error', 'Preview failed: ' . $msg);
            redirect(base_url('wcpx/import')); return;
        }

        $token = $this->wcpx_model->create_preview_intent(
            $this->user->getId(), $bytes, $passphrase, json_encode($res['data']));
        redirect(base_url('wcpx/preview/' . $token));
    }

    public function preview($token = null)
    {
        requirePermission('view');
        $intent = $this->wcpx_model->get_intent($token);
        if (!$intent || (int)$intent['account_id'] !== $this->user->getId()) { show_404(); return; }
        if ($intent['status'] === 'expired') {
            Services::session()->setFlashdata('error', 'Preview expired. Please upload again.');
            redirect(base_url('wcpx/import')); return;
        }
        if ($intent['status'] !== 'previewed') {
            Services::session()->setFlashdata('error', 'This upload has already been processed.');
            redirect(base_url('wcpx/import')); return;
        }
        $summary = json_decode($intent['preview_json'], true);
        $char = $summary['character'] ?? [];
        $canProceed = !empty($summary['source_trusted']) && empty($summary['already_imported']);
        // Reshape equipment array into slot-indexed map for the armory view.
        $itemsBySlot = [];
        foreach (($summary['equipment'] ?? []) as $e) {
            $itemsBySlot[(int)$e['slot']] = $e;
        }
        $data = [
            'char'             => $char,
            'race_name'        => $this->races[$char['race']  ?? 0] ?? '?',
            'class_name'       => $this->classes[$char['class'] ?? 0] ?? '?',
            'counts'           => $summary['counts'] ?? [],
            'equipment'        => $summary['equipment'] ?? [],
            'items'            => $itemsBySlot,
            'mounts'           => $summary['mounts'] ?? [],
            'icon_base'        => 'https://icons.wowdb.com/wow/icons',
            'warnings'         => $summary['warnings'] ?? [],
            'source_name'      => $summary['source_name'] ?? '',
            'source_core'      => $summary['source_core'] ?? '',
            'source_trusted'   => !empty($summary['source_trusted']),
            'already_imported' => !empty($summary['already_imported']),
            'issued_at'        => $summary['issued_at'] ?? '',
            'can_proceed'      => $canProceed,
            'price_eur'        => (int) $this->config->item('wcpx_import_price_eur', 'wcpx'),
            'url_confirm'      => site_url('wcpx/confirm/' . $token),
            'url_import'       => site_url('wcpx/import'),
        ];
        $this->template->setTitle('WCPX Preview');
        $out = $this->template->loadPage('preview.tpl', $data);
        $this->template->view($out);
    }

    public function confirm($token = null)
    {
        requirePermission('view');
        $intent = $this->wcpx_model->get_intent($token);
        if (!$intent || (int)$intent['account_id'] !== $this->user->getId()) { show_404(); return; }
        if ($intent['status'] !== 'previewed') {
            Services::session()->setFlashdata('error', 'Preview no longer valid.');
            redirect(base_url('wcpx/import')); return;
        }
        $priceEur = (int) $this->config->item('wcpx_import_price_eur', 'wcpx');

        // PayPal appends ?paymentId=&PayerID=&token= to the return URL.
        // We embed our intent token in the return path so /finalize can
        // recover it without leaning on a PayPal query round-trip.
        $res = $this->wcpx_paypal->create_import_payment(
            $token,
            $priceEur,
            site_url('wcpx/finalize/' . $token),
            site_url('wcpx/cancel/' . $token)
        );
        if (empty($res['ok'])) {
            $err = $res['error'] ?? 'Payment provider unavailable.';
            Services::session()->setFlashdata('error', $err);
            redirect(base_url('wcpx/preview/' . $token)); return;
        }
        // Stash the paypal payment_id so we can cross-check on return.
        $this->wcpx_model->mark_pending($token, (string) $res['payment_id']);
        redirect($res['approval_url']);
    }

    public function cancel($token = null)
    {
        requirePermission('view');
        Services::session()->setFlashdata('error', 'Payment cancelled.');
        redirect(base_url('wcpx/preview/' . $token));
    }

    public function finalize($token = null)
    {
        requirePermission('view');
        $token = (string) $token;
        $intent = $this->wcpx_model->get_intent($token);
        if (!$intent || (int)$intent['account_id'] !== $this->user->getId()) { show_404(); return; }

        // Idempotency: if we already ran the import, just show success.
        if ($intent['status'] === 'imported') {
            $summary = json_decode($intent['preview_json'], true) ?: [];
            $out = $this->template->loadPage('success.tpl', [
                'char'          => $summary['character'] ?? [],
                'character_id'  => (int) ($intent['new_character_id'] ?? 0),
                'url_character' => site_url('character/' . (int) $this->config->item('wcpx_display_realm_id', 'wcpx') . '/' . (int) ($intent['new_character_id'] ?? 0)),
                'url_import'    => site_url('wcpx/import'),
            ]);
            $this->template->view($out); return;
        }

        // Expected states here: 'pending' (redirected from confirm, PayPal
        // hasn't returned yet - shouldn't happen since PayPal is redirecting
        // back to us now) or 'paid' (retry after execute already ran).
        if ($intent['status'] !== 'pending' && $intent['status'] !== 'paid') {
            $out = $this->template->loadPage('failed.tpl', [
                'error' => $intent['last_error'] ?? 'Payment not confirmed.',
                'url_import' => site_url('wcpx/import'),
            ]);
            $this->template->view($out); return;
        }

        // If still pending, execute the PayPal payment now (server-to-server).
        if ($intent['status'] === 'pending') {
            $paymentId = (string) ($this->input->get('paymentId') ?? '');
            $payerId   = (string) ($this->input->get('PayerID')   ?? '');
            // Cross-check: PayPal's paymentId must match what we stored in confirm().
            if ($paymentId === '' || $paymentId !== (string) $intent['stripe_session_id']) {
                $this->wcpx_model->mark_failed($token, 'paypal paymentId mismatch');
                $out = $this->template->loadPage('failed.tpl', [
                    'error' => 'Payment reference mismatch. Please try again.',
                    'url_import' => site_url('wcpx/import'),
                ]);
                $this->template->view($out); return;
            }
            $exec = $this->wcpx_paypal->execute_payment($paymentId, $payerId);
            if (empty($exec['ok'])) {
                $this->wcpx_model->mark_failed($token, $exec['error'] ?? 'paypal execute failed');
                $this->wcpx_model->log_event($this->user->getId(), 'paypal', 'fail',
                    ['payment_id' => $paymentId, 'error' => $exec['error'] ?? '']);
                $out = $this->template->loadPage('failed.tpl', [
                    'error' => 'PayPal did not confirm the payment: ' . ($exec['error'] ?? 'unknown'),
                    'url_import' => site_url('wcpx/import'),
                ]);
                $this->template->view($out); return;
            }
            $this->wcpx_model->mark_paid($token, $paymentId);
            $this->wcpx_model->log_event($this->user->getId(), 'paypal', 'ok',
                ['payment_id' => $paymentId, 'sale_id' => $exec['sale_id'] ?? '']);
            // Reload the intent so the status reflects 'paid'.
            $intent = $this->wcpx_model->get_intent($token);
        }

        $passphrase = $this->wcpx_model->decrypt_passphrase($intent);
        if (!$passphrase) {
            $this->wcpx_model->mark_failed($token, 'passphrase decrypt failed');
            $out = $this->template->loadPage('failed.tpl', [
                'error' => 'Internal error retrieving passphrase.',
                'url_import' => site_url('wcpx/import'),
            ]);
            $this->template->view($out); return;
        }

        $res = $this->wcpx_client->import(
            $intent['file_bytes'], $passphrase,
            $intent['account_id'], $intent['stripe_session_id']);

        if (!$res['ok']) {
            $this->wcpx_model->mark_failed($token, $res['error'] ?? 'unknown');
            $this->wcpx_model->log_event($this->user->getId(), 'import', 'fail',
                ['status' => $res['status'], 'error' => $res['error']]);
            $out = $this->template->loadPage('failed.tpl', [
                'error' => $res['error'] ?? 'Import failed post-payment. Contact support with intent ' . $token,
                'url_import' => site_url('wcpx/import'),
            ]);
            $this->template->view($out); return;
        }

        $newCharId = (int) ($res['data']['new_character_id'] ?? 0);
        $this->wcpx_model->mark_imported($token, $newCharId);
        $this->wcpx_model->log_event($this->user->getId(), 'import', 'ok', ['character_id' => $newCharId]);

        $summary = json_decode($intent['preview_json'], true);
        $out = $this->template->loadPage('success.tpl', [
            'char'          => $summary['character'] ?? [],
            'character_id'  => $newCharId,
            'url_character' => site_url('character/' . (int) $this->config->item('wcpx_display_realm_id', 'wcpx') . '/' . $newCharId),
            'url_import'    => site_url('wcpx/import'),
        ]);
        $this->template->view($out);
    }

}
