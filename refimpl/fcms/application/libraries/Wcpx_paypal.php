<?php defined('BASEPATH') OR exit('No direct script access allowed');

// Reuse PayPal REST SDK already vendored by the `donate` module.
use PayPal\Rest\ApiContext;
use PayPal\Auth\OAuthTokenCredential;
use PayPal\Api\Item;
use PayPal\Api\Payer;
use PayPal\Api\Amount;
use PayPal\Api\Details;
use PayPal\Api\Payment;
use PayPal\Api\ItemList;
use PayPal\Api\Transaction;
use PayPal\Api\RedirectUrls;
use PayPal\Api\PaymentExecution;
use PayPal\Exception\PayPalConnectionException;

/**
 * PayPal integration for the WCPX import fee (€25 default).
 *
 * Reuses credentials + PayPal SDK setup from application/modules/donate.
 * Same OAuth client-id/secret and same paypal_mode (sandbox/live). No
 * separate PayPal account needed.
 *
 * Flow (Payments V1 REST — matches the donate module):
 *   1. create_import_payment() builds a Payment(intent='sale'), calls
 *      PayPal, returns the buyer's approval URL. Caller redirects there.
 *   2. Buyer approves at PayPal. PayPal redirects back to $returnUrl
 *      appending ?paymentId=…&PayerID=…&token=…
 *   3. execute_payment() completes the sale server-side and returns the
 *      raw Payment object on success, null on failure.
 */
class Wcpx_paypal
{
    private $CI;
    private $clientId     = '';
    private $clientSecret = '';
    private $mode         = 'sandbox';
    private $currency     = 'EUR';

    public function __construct()
    {
        $this->CI = &get_instance();
        $this->_loadDonateConfig();
    }

    /**
     * Load PayPal creds from application/modules/donate/config/paypal.php.
     * That file sets $config['paypal_userid'], $config['paypal_secretpass'],
     * $config['paypal_mode'], and $config['donation_currency']. Both wcpx
     * and donate share the same PayPal merchant — no duplication.
     */
    private function _loadDonateConfig()
    {
        $path = APPPATH . 'modules/donate/config/paypal.php';
        if (!is_file($path)) {
            log_message('error', '[WCPX] donate/config/paypal.php not found; PayPal disabled.');
            return;
        }
        $config = [];
        require $path;
        $this->clientId     = $config['paypal_userid']       ?? '';
        $this->clientSecret = $config['paypal_secretpass']   ?? '';
        $this->mode         = $config['paypal_mode']         ?? 'sandbox';
        $this->currency     = $config['donation_currency']   ?? 'EUR';
    }

    public function is_configured()
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    /**
     * Build a configured PayPal ApiContext. Same options as Donate::getApi().
     */
    private function _api()
    {
        $api = new ApiContext(new OAuthTokenCredential($this->clientId, $this->clientSecret));
        $api->setConfig([
            'mode'                   => $this->mode,
            'http.ConnectionTimeOut' => 30,
            'log.LogEnabled'         => false,
            'log.FileName'           => 'paypal_logs',
            'log.LogLevel'           => 'FINE',
            'validation.level'       => 'log',
        ]);
        return $api;
    }

    /**
     * Create a PayPal payment for the €N import fee.
     *
     * @param string $intentToken  wcpx intent token (embedded in return URL)
     * @param int    $priceEur     fee in whole euros (typically 25)
     * @param string $returnUrl    absolute URL. PayPal appends paymentId/PayerID/token
     * @param string $cancelUrl    absolute URL if the buyer cancels
     * @return array{ok:bool, approval_url?:string, payment_id?:string, error?:string}
     */
    public function create_import_payment($intentToken, $priceEur, $returnUrl, $cancelUrl)
    {
        if (!$this->is_configured()) {
            return ['ok' => false, 'error' => 'PayPal not configured on this site.'];
        }

        $priceStr = number_format((float)$priceEur, 2, '.', '');

        $item = new Item();
        $item->setName('WCPX character import')
             ->setCurrency($this->currency)
             ->setQuantity(1)
             ->setPrice($priceStr);

        $itemList = new ItemList();
        $itemList->setItems([$item]);

        $details = new Details();
        $details->setShipping('0.00')->setSubtotal($priceStr);

        $amount = new Amount();
        $amount->setCurrency($this->currency)
               ->setTotal($priceStr)
               ->setDetails($details);

        $transaction = new Transaction();
        $transaction->setAmount($amount)
                    ->setItemList($itemList)
                    ->setDescription('WCPX character import (intent ' . substr($intentToken, 0, 12) . '…)')
                    ->setInvoiceNumber($intentToken);

        $payer = new Payer();
        $payer->setPaymentMethod('paypal');

        $redirectUrls = new RedirectUrls();
        $redirectUrls->setReturnUrl($returnUrl)
                     ->setCancelUrl($cancelUrl);

        $payment = new Payment();
        $payment->setIntent('sale')
                ->setPayer($payer)
                ->setRedirectUrls($redirectUrls)
                ->setTransactions([$transaction]);

        try {
            $payment->create($this->_api());
        } catch (PayPalConnectionException $e) {
            log_message('error', '[WCPX] PayPal create failed: ' . $e->getData());
            return ['ok' => false, 'error' => 'PayPal create failed: ' . $e->getMessage()];
        } catch (\Throwable $e) {
            log_message('error', '[WCPX] PayPal create exception: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $approval = $payment->getApprovalLink();
        if (!$approval) {
            return ['ok' => false, 'error' => 'PayPal returned no approval link.'];
        }
        return [
            'ok'           => true,
            'approval_url' => $approval,
            'payment_id'   => $payment->getId(),
        ];
    }

    /**
     * Execute the payment after the buyer has approved at PayPal.
     * Both paymentId and PayerID come from PayPal's return URL query.
     *
     * @return array{ok:bool, payment_id?:string, sale_id?:string, error?:string, state?:string}
     */
    public function execute_payment($paymentId, $payerId)
    {
        if (!$this->is_configured()) {
            return ['ok' => false, 'error' => 'PayPal not configured on this site.'];
        }
        if (empty($paymentId) || empty($payerId)) {
            return ['ok' => false, 'error' => 'Missing PayPal paymentId or PayerID.'];
        }

        try {
            $api = $this->_api();
            $payment = Payment::get($paymentId, $api);
            $exec = new PaymentExecution();
            $exec->setPayerId($payerId);
            $result = $payment->execute($exec, $api);

            $state = $result->getState();
            if ($state !== 'approved') {
                return ['ok' => false, 'error' => 'PayPal state=' . $state, 'state' => $state];
            }

            $saleId = null;
            try {
                $saleId = $result->transactions[0]->related_resources[0]->sale->id ?? null;
            } catch (\Throwable $e) { /* best-effort */ }

            return [
                'ok'         => true,
                'payment_id' => $result->getId(),
                'sale_id'    => $saleId,
                'state'      => $state,
            ];
        } catch (PayPalConnectionException $e) {
            log_message('error', '[WCPX] PayPal execute failed: ' . $e->getData());
            return ['ok' => false, 'error' => 'PayPal execute failed: ' . $e->getMessage()];
        } catch (\Throwable $e) {
            log_message('error', '[WCPX] PayPal execute exception: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
