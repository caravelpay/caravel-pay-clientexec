<?php

require_once 'modules/billing/models/class.gateway.plugin.php';
require_once __DIR__ . '/lib/caravel-connector/autoload.php';

use CaravelPay\Connector\Checkout;
use CaravelPay\Connector\Decision;
use CaravelPay\Connector\InvoiceAdapter;
use CaravelPay\Connector\Messages;

/**
 * Clientexec invoices for the connector, recorded through the Plugin result recorder:
 *
 * | Checkout status   | Clientexec                                                            |
 * |-------------------|-----------------------------------------------------------------------|
 * | paid              | PaymentAccepted(amount), transaction id = checkout id (TransExists first) |
 * | underpaid, review | PaymentPending (one entry per status and amount)                      |
 * | expired           | PaymentRejected without touching the invoice                          |
 *
 * An invoice that isn't in US dollars was sent in its own currency and charged in US dollars. The payment is
 * recorded for the invoice amount in the invoice currency, and only when the invoice is still in the currency the
 * checkout was created with: amounts in different currencies are never compared or recorded.
 */
class CaravelpayInvoices extends InvoiceAdapter
{
    /** @var object Clientexec user (for lang()) */
    private $user;
    /** @var Messages */
    private $messages;

    public function __construct($user, Messages $messages)
    {
        parent::__construct('ce');
        $this->user = $user;
        $this->messages = $messages;
    }

    private function recorder(array $reference)
    {
        return new Plugin((int) substr($reference['base'], 2), 'caravelpay', $this->user);
    }

    protected function invoiceExists(array $reference)
    {
        if (!preg_match('/^ce[0-9]+$/D', $reference['base'])) {
            return false;
        }
        $plugin = $this->recorder($reference);
        return (bool) $plugin->m_Invoice->getId();
    }

    /** True when the invoice is (still) in the currency the checkout was created with. */
    private function sameCurrency($plugin, Checkout $checkout)
    {
        $invoice = strtoupper(trim((string) $plugin->m_Invoice->getCurrency()));
        if ($invoice !== $checkout->currency()) {
            CE_Lib::log(1, 'plugin_caravelpay callback: the invoice is in ' . ($invoice !== '' ? $invoice : 'an unknown currency') . ' but checkout ' . $checkout->id() . ' was created in ' . $checkout->currency() . '; nothing recorded');
            return false;
        }
        return true;
    }

    protected function paid(array $reference, Checkout $checkout, Decision $decision)
    {
        $plugin = $this->recorder($reference);
        if (!$this->sameCurrency($plugin, $checkout)) {
            return true;
        }
        if ($plugin->TransExists($checkout->id())) {
            CE_Lib::log(4, 'plugin_caravelpay callback: checkout ' . $checkout->id() . ' already recorded');
            return true;
        }
        $plugin->setAction('charge');
        $plugin->setAmount($checkout->amount());
        $plugin->setTransactionID($checkout->id());
        $plugin->PaymentAccepted($checkout->amount(), InvoiceAdapter::describe($this->messages, $checkout), $checkout->id());
        return true;
    }

    protected function held(array $reference, Checkout $checkout, Decision $decision)
    {
        $plugin = $this->recorder($reference);
        if (!$this->sameCurrency($plugin, $checkout)) {
            return true;
        }
        $id = $checkout->id() . ':' . $checkout->status() . ':' . $checkout->paidAmount();
        if ($plugin->TransExists($id)) {
            return true;
        }
        $plugin->setAction('charge');
        // What arrived is counted in US dollars. On a US dollar invoice that is the pending amount; on an invoice in
        // another currency no amount is entered (the note has the US dollar figures), so nothing reads as euros.
        $plugin->setAmount($checkout->currency() === 'USD' && $checkout->paidAmount() !== '' ? $checkout->paidAmount() : '0.00');
        $plugin->setTransactionID($id);
        $plugin->PaymentPending($decision->note, $id);
        return true;
    }

    protected function expired(array $reference, Checkout $checkout, Decision $decision)
    {
        $plugin = $this->recorder($reference);
        $id = $checkout->id() . ':expired';
        if ($plugin->TransExists($id)) {
            return true;
        }
        $plugin->setAction('charge');
        $plugin->setAmount($checkout->amount());
        $plugin->setTransactionID($id);
        // false: don't reset the invoice or email a rejection; the client can simply pay again.
        $plugin->PaymentRejected($decision->note, false);
        return true;
    }

    protected function noted(array $reference, Checkout $checkout, Decision $decision)
    {
        CE_Lib::log(4, 'plugin_caravelpay callback: ' . $decision->note);
        return true;
    }
}
