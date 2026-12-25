<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;
use PDO;

/**
 * Admin-configurable payment channels.
 * Formal WeChat credentials are stored here when operators fill them in;
 * checkout keeps working with local_test until WeChat is ready.
 */
final class PaymentChannelConfig
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureRow(PDO $db): void
    {
        self::q(
            $db,
            'INSERT IGNORE INTO payment_channel_config(id,checkout_enabled,scan_enabled,active_channel)
             VALUES (1,1,1,\'local_test\')'
        );
    }

    public static function read(PDO $db): array
    {
        self::ensureRow($db);
        $row = self::q($db, 'SELECT * FROM payment_channel_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::shape(null);
        }
        return self::shape($row);
    }

    /** Effective runtime flags used by checkout/scan. */
    public static function runtime(PDO $db): array
    {
        $cfg = self::read($db);
        $envOn = getenv('CONSUMER_LOCAL_PAYMENT_ENABLED') === '1'
            || getenv('CONSUMER_PAYMENT_STATUS_ENABLED') === '1';
        $checkout = $envOn || $cfg['checkout_enabled'];
        $scan = $envOn || $cfg['scan_enabled'];
        $wechatReady = $cfg['wechat_ready'];
        $preferred = $cfg['active_channel'];
        if ($preferred === 'wechat' && !$wechatReady) {
            $preferred = 'local_test';
        }
        return [
            'checkout_enabled' => $checkout,
            'scan_enabled' => $scan,
            'preferred_channel' => $preferred,
            'wechat_ready' => $wechatReady,
            'local_test_available' => $checkout,
            'methods' => self::methodsForCheckout($checkout, $wechatReady, $preferred),
            'note' => $wechatReady
                ? '已配置微信商户参数；正式下单通道以后台 active_channel 为准，本地核验仍可用。'
                : '可在后台填写微信商户号等参数；未齐备前使用本地测试支付核验。',
        ];
    }

    public static function save(PDO $db, int $actorId, array $body): array
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        self::ensureRow($db);
        $checkout = self::bool01($body['checkout_enabled'] ?? null);
        $scan = self::bool01($body['scan_enabled'] ?? null);
        $channel = $body['active_channel'] ?? 'local_test';
        if (!in_array($channel, ['local_test', 'wechat'], true)) {
            throw new InvalidArgumentException('INVALID_CHANNEL');
        }
        $mch = self::optStr($body['wechat_mch_id'] ?? null, 32, '/^[0-9A-Za-z]{0,32}$/D');
        $app = self::optStr($body['wechat_app_id'] ?? null, 32, '/^[0-9A-Za-z]{0,32}$/D');
        $serial = self::optStr($body['wechat_serial_no'] ?? null, 64, '/^[0-9A-Za-z]{0,64}$/D');
        $notify = self::optUrl($body['wechat_notify_url'] ?? null);
        $current = self::q($db, 'SELECT wechat_api_v3_key_cipher, wechat_private_key_pem FROM payment_channel_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $keyCipher = $current['wechat_api_v3_key_cipher'] ?? null;
        $pem = $current['wechat_private_key_pem'] ?? null;
        if (array_key_exists('wechat_api_v3_key', $body)) {
            $raw = $body['wechat_api_v3_key'];
            if ($raw === null || $raw === '') {
                $keyCipher = null;
            } elseif (is_string($raw) && preg_match('/^[0-9A-Za-z]{32}$/D', $raw)) {
                $keyCipher = self::seal($raw);
            } elseif ($raw !== '********') {
                throw new InvalidArgumentException('INVALID_API_KEY');
            }
        }
        if (array_key_exists('wechat_private_key_pem', $body)) {
            $rawPem = $body['wechat_private_key_pem'];
            if ($rawPem === null || $rawPem === '') {
                $pem = null;
            } elseif (is_string($rawPem) && str_contains($rawPem, 'BEGIN PRIVATE KEY') && strlen($rawPem) <= 16384) {
                $pem = $rawPem;
            } elseif ($rawPem !== '********') {
                throw new InvalidArgumentException('INVALID_PRIVATE_KEY');
            }
        }
        self::q(
            $db,
            'UPDATE payment_channel_config SET checkout_enabled=?, scan_enabled=?, active_channel=?,
             wechat_mch_id=?, wechat_app_id=?, wechat_serial_no=?, wechat_notify_url=?,
             wechat_api_v3_key_cipher=?, wechat_private_key_pem=?, actor_user_id=?, updated_at=UTC_TIMESTAMP()
             WHERE id=1',
            [$checkout, $scan, $channel, $mch, $app, $serial, $notify, $keyCipher, $pem, $actorId]
        );
        return self::read($db);
    }

    private static function methodsForCheckout(bool $checkout, bool $wechatReady, string $preferred): array
    {
        if (!$checkout) {
            return [];
        }
        $methods = [['id' => 'local_test', 'label' => '本地测试支付', 'channel' => 'local_test']];
        if ($wechatReady) {
            $methods[] = ['id' => 'wechat', 'label' => '微信支付', 'channel' => 'wechat'];
        }
        if ($preferred === 'wechat' && $wechatReady) {
            usort($methods, static fn ($a, $b) => ($a['id'] === 'wechat' ? 0 : 1) <=> ($b['id'] === 'wechat' ? 0 : 1));
        }
        return $methods;
    }

    private static function shape(?array $row): array
    {
        $mch = is_string($row['wechat_mch_id'] ?? null) ? $row['wechat_mch_id'] : null;
        $app = is_string($row['wechat_app_id'] ?? null) ? $row['wechat_app_id'] : null;
        $serial = is_string($row['wechat_serial_no'] ?? null) ? $row['wechat_serial_no'] : null;
        $notify = is_string($row['wechat_notify_url'] ?? null) ? $row['wechat_notify_url'] : null;
        $hasKey = is_string($row['wechat_api_v3_key_cipher'] ?? null) && $row['wechat_api_v3_key_cipher'] !== '';
        $hasPem = is_string($row['wechat_private_key_pem'] ?? null) && $row['wechat_private_key_pem'] !== '';
        $wechatReady = $mch && $app && $serial && $notify && $hasKey && $hasPem;
        return [
            'checkout_enabled' => ((int)($row['checkout_enabled'] ?? 1)) === 1,
            'scan_enabled' => ((int)($row['scan_enabled'] ?? 1)) === 1,
            'active_channel' => in_array(($row['active_channel'] ?? 'local_test'), ['local_test', 'wechat'], true)
                ? $row['active_channel']
                : 'local_test',
            'wechat_mch_id' => $mch,
            'wechat_app_id' => $app,
            'wechat_serial_no' => $serial,
            'wechat_notify_url' => $notify,
            'wechat_api_v3_key_set' => $hasKey,
            'wechat_api_v3_key' => $hasKey ? '********' : '',
            'wechat_private_key_set' => $hasPem,
            'wechat_private_key_pem' => $hasPem ? '********' : '',
            'wechat_ready' => $wechatReady,
            'updated_at' => $row['updated_at'] ?? null,
            'note' => '商户号、证书与回调地址由后台配置；配齐后可切换正式微信通道，未配齐前继续本地核验。',
        ];
    }

    private static function bool01(mixed $v): int
    {
        if ($v === true || $v === 1 || $v === '1' || $v === 'true') {
            return 1;
        }
        if ($v === false || $v === 0 || $v === '0' || $v === 'false') {
            return 0;
        }
        throw new InvalidArgumentException('INVALID_REQUEST');
    }

    private static function optStr(mixed $v, int $max, string $pattern): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || strlen($v) > $max || !preg_match($pattern, $v)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return $v === '' ? null : $v;
    }

    private static function optUrl(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || strlen($v) > 255 || !preg_match('#\Ahttps://[A-Za-z0-9._~:/?#\[\]@!$&\'()*+,;=%-]{8,250}\z#D', $v)) {
            throw new InvalidArgumentException('INVALID_NOTIFY_URL');
        }
        return $v;
    }

    /** Opaque seal; not a substitute for KMS — keeps plaintext out of admin GET. */
    private static function seal(string $plain): string
    {
        $secret = hash('sha256', (string)getenv('VALUE_DB_PASSWORD').'|payment-channel-v1', true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $secret, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new InvalidArgumentException('INVALID_API_KEY');
        }
        return base64_encode($iv.$cipher);
    }
}
