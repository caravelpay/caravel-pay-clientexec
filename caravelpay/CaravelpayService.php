<?php

require_once __DIR__ . '/lib/caravel-connector/autoload.php';
require_once __DIR__ . '/CaravelpayStore.php';

use CaravelPay\Connector\ConnectInput;
use CaravelPay\Connector\Connection;
use CaravelPay\Connector\SdkApi;
use CaravelPay\Connector\Urls;

/**
 * Shared wiring for the gateway and its callback.
 */
class CaravelpayService
{
    public const VERSION = '1.2.3';

    /** @var CaravelPay\Connector\Api|null tests inject a fake */
    public static $api;
    /** @var callable|null tests inject a clock */
    public static $clock;
    /** @var CaravelpayStore|null tests inject an in-memory store */
    public static $store;

    public static function store(): CaravelpayStore
    {
        return self::$store ?: new CaravelpayStore();
    }

    public static function connection(): Connection
    {
        $api = self::$api ?: new SdkApi(['api_base' => Urls::configuredApiBase(), 'user_agent' => 'CaravelPay-Clientexec/' . self::VERSION]);
        return new Connection(self::store(), $api, new CaravelpayLogger(), self::$clock);
    }

    public static function callbackUrl(string $clientExecUrl): string
    {
        return rtrim($clientExecUrl, '/') . '/plugins/gateways/caravelpay/callback.php';
    }

    /**
     * Connect when there are no credentials, the payout wallet changed, or the Reconnect Code
     * changed (each connect creates a new merchant). Serialized with a named lock.
     *
     * @return array Connection::afterSave() result
     */
    public static function ensureConnected(Connection $connection, string $wallet, string $reconnectCode, string $siteUrl, string $email): array
    {
        $store = self::store();
        if (!$store->lock('connect')) {
            return ['result' => 'failed', 'error' => new CaravelPay\Connector\ApiException(0, 'service_unavailable', 'Another request is connecting to Caravel Pay right now.')];
        }
        try {
            $force = $reconnectCode !== '' && $reconnectCode !== $store->get('reconnect_code', '');
            $result = $connection->afterSave($wallet, $force, new ConnectInput($siteUrl, $email, 'clientexec', self::VERSION));
            if ($force && $result['result'] === 'connected') {
                $store->set('reconnect_code', $reconnectCode);
            }
            return $result;
        } finally {
            $store->unlock('connect');
        }
    }
}

/** Connector log lines through CE_Lib::log (level 1 errors, 4 debug). */
class CaravelpayLogger implements CaravelPay\Connector\Logger
{
    public function info($message)
    {
        CE_Lib::log(4, 'plugin_caravelpay: ' . $message);
    }

    public function warning($message)
    {
        CE_Lib::log(1, 'plugin_caravelpay: ' . $message);
    }

    public function error($message)
    {
        CE_Lib::log(1, 'plugin_caravelpay: ' . $message);
    }
}
