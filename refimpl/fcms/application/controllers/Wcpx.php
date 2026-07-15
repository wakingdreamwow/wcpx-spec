<?php defined('BASEPATH') OR exit('No direct script access allowed');

use MX\MX_Controller;
use App\Config\Services;

/**
 * WCPX module controller.
 *
 * Import flow (preview-first):
 *   GET  /wcpx/import                   upload form
 *   POST /wcpx/import/upload            calls /preview → stores intent → redirects
 *   GET  /wcpx/import/preview/<token>   shows preview + Confirm button
 *   POST /wcpx/import/confirm/<token>   creates Stripe session, redirects to Stripe
 *   GET  /wcpx/import/finalize          Stripe redirect target — triggers import
 *   POST /wcpx/webhook                  Stripe webhook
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
        $this->load->library('wcpx_stripe');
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
        $data = [
            'characters'      => $this->user->getCharacters(),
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
        $url = $this->wcpx_stripe->create_import_checkout(
            $token, $priceEur,
            site_url('wcpx/finalize'),
            site_url('wcpx/import/preview/' . $token));
        if (!$url) {
            Services::session()->setFlashdata('error', 'Payment provider unavailable.');
            redirect(base_url('wcpx/preview/' . $token)); return;
        }
        redirect($url);
    }

    public function finalize()
    {
        requirePermission('view');
        $token = (string) $this->input->get('intent');
        $intent = $this->wcpx_model->get_intent($token);
        if (!$intent || (int)$intent['account_id'] !== $this->user->getId()) { show_404(); return; }

        if ($intent['status'] === 'previewed') {
            $out = $this->template->loadPage('waiting.tpl', ['token' => $token]);
            $this->template->view($out); return;
        }
        if ($intent['status'] !== 'paid') {
            $out = $this->template->loadPage('failed.tpl', [
                'error' => $intent['last_error'] ?? 'Payment not confirmed.',
                'url_import' => site_url('wcpx/import'),
            ]);
            $this->template->view($out); return;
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
            'url_character' => site_url('character/' . $newCharId),
            'url_import'    => site_url('wcpx/import'),
        ]);
        $this->template->view($out);
    }

    // ------------------------------------------------------------------
    public function webhook()
    {
        $rawBody = file_get_contents('php://input');
        $sig     = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        $event   = $this->wcpx_stripe->verify_webhook($rawBody, $sig);
        if (!$event) { $this->output->set_status_header(400)->set_output('bad signature'); return; }
        if (($event['type'] ?? '') === 'checkout.session.completed') {
            $sess = $event['data']['object'] ?? [];
            $token = $sess['metadata']['intent'] ?? $sess['client_reference_id'] ?? null;
            if ($token) {
                $this->wcpx_model->mark_paid($token, $sess['id'] ?? '');
                $this->wcpx_model->log_event(0, 'stripe', 'ok', ['session' => $sess['id'] ?? '']);
            }
        }
        $this->output->set_status_header(200)->set_output('ok');
    }
}
