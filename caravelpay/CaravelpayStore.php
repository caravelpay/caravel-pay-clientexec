<?php

require_once __DIR__ . '/lib/caravel-connector/autoload.php';

use CaravelPay\Connector\KeyValue;
use Illuminate\Database\Capsule\Manager as Db;

/**
 * Connector storage in the plugin's own table (created on first use): credentials, merchant status
 * and processed webhook ids. Secrets are encrypted with Clientexec::encryptString().
 */
class CaravelpayStore implements KeyValue
{
    public const TABLE = 'caravelpay_settings';
    private const ENCRYPTED = 'enc:';

    /** @var bool */
    private static $ready = false;

    private function table()
    {
        if (!self::$ready) {
            Db::statement('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (`setting_key` VARCHAR(64) NOT NULL PRIMARY KEY, `value` MEDIUMTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            self::$ready = true;
        }
        return Db::table(self::TABLE);
    }

    public function get($key, $default = '')
    {
        $value = $this->table()->where('setting_key', (string) $key)->value('value');
        if (!is_string($value)) {
            return $default;
        }
        if (strpos($value, self::ENCRYPTED) === 0) {
            $decrypted = Clientexec::decryptString(substr($value, strlen(self::ENCRYPTED)));
            return is_string($decrypted) && $decrypted !== '' ? $decrypted : $default;
        }
        return $value;
    }

    public function set($key, $value, $secret = false)
    {
        $value = $secret ? self::ENCRYPTED . Clientexec::encryptString((string) $value) : (string) $value;
        $this->table()->updateOrInsert(['setting_key' => (string) $key], ['value' => $value]);
    }

    public function delete($key)
    {
        $this->table()->where('setting_key', (string) $key)->delete();
    }

    /** A MySQL named lock (released at the end of the request at the latest). */
    public function lock(string $name, int $seconds = 5): bool
    {
        $row = Db::select('SELECT GET_LOCK(?, ?) AS `locked`', ['caravelpay.' . $name, $seconds]);
        return isset($row[0]) && (int) (is_object($row[0]) ? $row[0]->locked : $row[0]['locked']) === 1;
    }

    public function unlock(string $name): void
    {
        Db::select('SELECT RELEASE_LOCK(?) AS `released`', ['caravelpay.' . $name]);
    }
}
