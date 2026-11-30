<?php

require_once 'modules/admin/models/GatewayPlugin.php';
require_once 'modules/billing/models/class.gateway.plugin.php';
require_once __DIR__ . '/CaravelpayService.php';

use CaravelPay\Connector\InvoiceCheckoutStarter;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\Urls;

/**
 * Caravel Pay for Clientexec 7.3+: an offsite gateway. The client pays the invoice on the hosted
 * Caravel Pay checkout (card, Apple Pay or Google Pay); you get USDC on Polygon, minus the 2% Caravel fee.
 * Only the payout wallet is needed: the plugin connects on first use (POST /v1/connect).
 *
 * Invoices go out in the client's currency. Anything but US dollars is converted once, when the checkout is
 * created: the client is charged in US dollars (the checkout shows both prices before they pay) and the payment
 * is recorded for the invoice amount in the invoice currency.
 */
class PluginCaravelpay extends GatewayPlugin
{
    public function getVariables()
    {
        $variables = [
            'Plugin Name' => [
                'type' => 'hidden',
                'description' => lang('How CE sees this plugin (not to be confused with the Signup Name)'),
                'value' => 'Caravel Pay'
            ],
            'Payout Wallet' => [
                'type' => 'text',
                'description' => lang('Your Polygon address, starting with 0x. Every payout is sent here, minus the 2% Caravel fee. The plugin connects to Caravel Pay the first time a client pays; a new wallet connects again (payments already started finish on the old one).'),
                'value' => ''
            ],
            'Reconnect Code' => [
                'type' => 'text',
                'description' => lang('Optional. Change this to any new value to get new Caravel Pay credentials for the same wallet on the next payment.'),
                'value' => ''
            ],
            'Who Pays The Fees' => [
                'type' => 'options',
                'description' => lang('Seller pays everything: your client pays the invoice total, and the card provider\'s fee and the 2% Caravel fee come off what you receive. Split: the card provider\'s fee is added to your client\'s total, and you pay the 2% Caravel fee. Buyer pays everything: the 2% Caravel fee is added to your client\'s total too, so you receive the full invoice total. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules before passing fees on.'),
                'options' => [
                    'seller' => lang('Seller pays everything (default)'),
                    'split' => lang('Split: buyer pays the card fee'),
                    'buyer' => lang('Buyer pays everything'),
                ],
                'value' => 'seller'
            ],
            // 1.2.3: test checkouts in the sandbox (no real payment); only the listed IP addresses see the payment.
            'Test Mode' => [
                'type' => 'yesno',
                'description' => lang('Create test checkouts (no real payment). The payment page shows a test panel instead of payment options, and Clientexec gets the same signed webhooks, marked as test; a test checkout never records a payment. While this is on, only the IP addresses below can pay with Caravel Pay; clients see a note. Turn it off before taking real payments.'),
                'value' => '0'
            ],
            'Test Mode IP Addresses' => [
                'type' => 'text',
                'description' => lang('Comma-separated IP addresses that may pay with Caravel Pay while Test Mode is on (your own). None listed: nobody.'),
                'value' => ''
            ],
            'Signup Name' => [
                'type' => 'text',
                'description' => lang('Name to display in the signup process for this payment type.'),
                'value' => 'Card, Apple Pay or Google Pay'
            ],
            'Invoice After Signup' => [
                'type' => 'yesno',
                'description' => lang('Select YES if you want an invoice sent to the client after signup is complete.'),
                'value' => '1'
            ],
            'Dummy Plugin' => [
                'type' => 'hidden',
                'description' => lang('1 = Only used to specify a billing type for a client. 0 = full fledged plugin requiring complete functions'),
                'value' => '0'
            ],
            'Auto Payment' => [
                'type' => 'hidden',
                'description' => lang('No description'),
                'value' => '0'
            ],
        ];
        return $variables;
    }

    /**
     * Send the client to the hosted checkout for this invoice (created once per invoice and amount).
     * Returns a message (shown as the reason) when the payment can't start; never throws.
     */
    public function singlepayment($params)
    {
        $messages = new Messages();
        try {
            $wallet = trim((string) ($params['plugin_caravelpay_Payout Wallet'] ?? ''));
            if (Urls::address($wallet) === null) {
                CE_Lib::log(1, 'plugin_caravelpay::singlepayment: the Payout Wallet setting is not a Polygon address');
                return $this->user->lang($messages->render('start.misconfigured'));
            }
            $connection = CaravelpayService::connection();
            $connected = CaravelpayService::ensureConnected($connection, $wallet, trim((string) ($params['plugin_caravelpay_Reconnect Code'] ?? '')),
                (string) $params['clientExecURL'], (string) ($params['companyBillingEmail'] ?? ''));
            if ($connected['result'] === 'failed' && !$connection->isConnected()) {
                CE_Lib::log(1, 'plugin_caravelpay::singlepayment: connecting failed: ' . $connected['error']->errorCode());
                return $this->user->lang($messages->render('start.unavailable'));
            }
            $base = rtrim((string) $params['clientExecURL'], '/');
            // Stable per invoice so an unpaid signup invoice paid later from the client portal sends identical URLs (avoids 409 order_id_conflict).
            $returnUrl = trim((string) ($params['invoiceviewURLSuccess'] ?? ''));
            if ($returnUrl === '') {
                $returnUrl = $base . '/order.php?step=complete&pass=1';
            }
            $cancelUrl = trim((string) ($params['invoiceviewURLCancel'] ?? ''));
            if ($cancelUrl === '') {
                $cancelUrl = $base . '/order.php?step=3';
            }
            // Who pays the fees: the saved option (its value or its label); anything else is the default.
            $saved = (string) ($params['plugin_caravelpay_Who Pays The Fees'] ?? '');
            $mode = array_search($saved, \CaravelPay\FeeMode::labels(), true);
            // Test mode (1.2.3): only the listed IP addresses; the webhook endpoint reads the stored flag.
            $test = in_array((string) ($params['plugin_caravelpay_Test Mode'] ?? '0'), ['1', 'yes', 'on'], true);
            CaravelpayService::store()->set('test_mode', $test ? '1' : '0');
            if ($test) {
                $allowed = array_filter(array_map('trim', explode(',', (string) ($params['plugin_caravelpay_Test Mode IP Addresses'] ?? ''))), 'strlen');
                if (!in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $allowed, true)) {
                    return $this->user->lang('This payment method is not available yet.');
                }
            }
            $result = (new InvoiceCheckoutStarter($connection))->withFeeMode($mode !== false ? $mode : $saved)->withTestMode($test)
                ->start('ce' . (int) $params['invoiceNumber'], $params['invoiceTotal'], (string) $params['userCurrency'],
                    $returnUrl, $cancelUrl, CaravelpayService::callbackUrl((string) $params['clientExecURL']));
            if (!$result->ok()) {
                return $this->user->lang($messages->render($result->error));
            }
            $this->redirect($result->redirect);
        } catch (\Throwable $e) {
            CE_Lib::log(1, 'plugin_caravelpay::singlepayment::error for invoice ' . (int) ($params['invoiceNumber'] ?? 0) . ': ' . get_class($e));
            return $this->user->lang($messages->render('start.temporarily'));
        }
        return '';
    }

    /** Overridden in tests. */
    protected function redirect(string $url): void
    {
        header('Location: ' . $url, true, 303);
        exit;
    }

    public function credit($params)
    {
        return $this->user->lang('Caravel Pay payments are refunded from your own wallet; this gateway does not support refunds.');
    }
}
