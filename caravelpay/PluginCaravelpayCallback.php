<?php

require_once 'modules/admin/models/PluginCallback.php';
require_once 'modules/billing/models/class.gateway.plugin.php';
require_once __DIR__ . '/CaravelpayService.php';
require_once __DIR__ . '/CaravelpayInvoices.php';

use CaravelPay\Connector\KeyValueEventLog;
use CaravelPay\Connector\Messages;
use CaravelPay\Connector\WebhookProcessor;

/**
 * POST plugins/gateways/caravelpay/callback.php: signed webhooks from Caravel Pay. Verify the
 * signature, re-read the checkout with the signed API, then record the result on the invoice.
 */
class PluginCaravelpayCallback extends PluginCallback
{
    /** @var string|null tests inject the request body */
    public static $rawBody;
    /** @var int HTTP status of the last answer */
    public static $lastStatus = 0;

    public function processCallback()
    {
        if (!parent::processCallback()) {
            // Disabled and unused: don't act on anything (answered 503, so Caravel Pay retries for a day).
            $this->respond(503, ['error' => 'gateway_disabled']);
            return;
        }
        $processor = new WebhookProcessor(
            CaravelpayService::connection(),
            new CaravelpayInvoices($this->user, new Messages()),
            new KeyValueEventLog(CaravelpayService::store()),
            new Messages(),
            [CaravelpayService::callbackUrl((string) CE_Lib::getSoftwareURL())]
        );
        $body = self::$rawBody !== null ? self::$rawBody : (string) file_get_contents('php://input');
        // Test mode (1.2.3): the setting as the payment side last saw it. A test checkout is never recorded as a payment either way.
        $processor->withTestMode('1' === (string) CaravelpayService::store()->get('test_mode'));
        $response = $processor->handle($body, $_SERVER, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->respond($response->status, $response->body);
    }

    private function respond(int $status, array $body): void
    {
        self::$lastStatus = $status;
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    }
}
