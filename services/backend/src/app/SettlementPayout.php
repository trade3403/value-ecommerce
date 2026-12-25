<?php
declare(strict_types=1);
namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

/**
 * Settlement payout credentials + execution.
 * WeChat transfer is attempted only when credentials and merchant openid exist.
 * Bank payout records a queued instruction; operator marks paid after transfer.
 */
final class SettlementPayout
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureColumns(PDO $db): void
    {
        $cols = self::q($db, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='settlement_ops_config'")->fetchAll(PDO::FETCH_COLUMN);
        $need = [
            'wechat_mch_id' => "ALTER TABLE settlement_ops_config ADD COLUMN wechat_mch_id VARCHAR(32) NULL",
            'wechat_app_id' => "ALTER TABLE settlement_ops_config ADD COLUMN wechat_app_id VARCHAR(32) NULL",
            'wechat_serial_no' => "ALTER TABLE settlement_ops_config ADD COLUMN wechat_serial_no VARCHAR(64) NULL",
            'wechat_api_v3_key_cipher' => "ALTER TABLE settlement_ops_config ADD COLUMN wechat_api_v3_key_cipher VARCHAR(255) NULL",
            'wechat_private_key_pem' => "ALTER TABLE settlement_ops_config ADD COLUMN wechat_private_key_pem TEXT NULL",
            'bank_account_name' => "ALTER TABLE settlement_ops_config ADD COLUMN bank_account_name VARCHAR(120) NULL",
            'bank_account_no' => "ALTER TABLE settlement_ops_config ADD COLUMN bank_account_no VARCHAR(64) NULL",
            'bank_name' => "ALTER TABLE settlement_ops_config ADD COLUMN bank_name VARCHAR(120) NULL",
            'bank_branch' => "ALTER TABLE settlement_ops_config ADD COLUMN bank_branch VARCHAR(120) NULL",
        ];
        foreach ($need as $col => $sql) {
            if (!in_array($col, $cols, true)) {
                $db->exec($sql);
            }
        }
    }

    public static function credentialShape(PDO $db, array $cfgRow): array
    {
        self::ensureColumns($db);
        $row = self::q($db, 'SELECT * FROM settlement_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: $cfgRow;
        $hasKey = is_string($row['wechat_api_v3_key_cipher'] ?? null) && $row['wechat_api_v3_key_cipher'] !== '';
        $hasPem = is_string($row['wechat_private_key_pem'] ?? null) && $row['wechat_private_key_pem'] !== '';
        $wechatReady = !empty($row['wechat_mch_id']) && !empty($row['wechat_app_id']) && !empty($row['wechat_serial_no']) && $hasKey && $hasPem;
        $bankReady = !empty($row['bank_account_name']) && !empty($row['bank_account_no']) && !empty($row['bank_name']);
        return [
            'wechat_mch_id' => $row['wechat_mch_id'] ?? null,
            'wechat_app_id' => $row['wechat_app_id'] ?? null,
            'wechat_serial_no' => $row['wechat_serial_no'] ?? null,
            'wechat_api_v3_key' => $hasKey ? '********' : '',
            'wechat_private_key_pem' => $hasPem ? '********' : '',
            'wechat_ready' => $wechatReady,
            'bank_account_name' => $row['bank_account_name'] ?? null,
            'bank_account_no' => $row['bank_account_no'] ?? null,
            'bank_name' => $row['bank_name'] ?? null,
            'bank_branch' => $row['bank_branch'] ?? null,
            'bank_ready' => $bankReady,
        ];
    }

    public static function saveCredentials(PDO $db, array $body): void
    {
        self::ensureColumns($db);
        $current = self::q($db, 'SELECT * FROM settlement_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $mch = self::optStr($body['wechat_mch_id'] ?? ($current['wechat_mch_id'] ?? null), 32);
        $app = self::optStr($body['wechat_app_id'] ?? ($current['wechat_app_id'] ?? null), 32);
        $serial = self::optStr($body['wechat_serial_no'] ?? ($current['wechat_serial_no'] ?? null), 64);
        $bankName = self::optStr($body['bank_name'] ?? ($current['bank_name'] ?? null), 120);
        $bankAccName = self::optStr($body['bank_account_name'] ?? ($current['bank_account_name'] ?? null), 120);
        $bankAccNo = self::optStr($body['bank_account_no'] ?? ($current['bank_account_no'] ?? null), 64);
        $bankBranch = self::optStr($body['bank_branch'] ?? ($current['bank_branch'] ?? null), 120);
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
            'UPDATE settlement_ops_config SET wechat_mch_id=?, wechat_app_id=?, wechat_serial_no=?,
             wechat_api_v3_key_cipher=?, wechat_private_key_pem=?,
             bank_account_name=?, bank_account_no=?, bank_name=?, bank_branch=?
             WHERE id=1',
            [$mch, $app, $serial, $keyCipher, $pem, $bankAccName, $bankAccNo, $bankName, $bankBranch]
        );
    }

    public static function saveMerchantAccount(PDO $db, int $actorId, array $body): array
    {
        $public = $body['merchant_public_id'] ?? null;
        if (!is_string($public) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $public)) {
            throw new InvalidArgumentException('INVALID_MERCHANT');
        }
        $merchantId = (int)self::q($db, 'SELECT id FROM merchants WHERE public_id=?', [$public])->fetchColumn();
        if ($merchantId < 1) {
            throw new \RuntimeException('NOT_FOUND');
        }
        $openid = self::optStr($body['wechat_openid'] ?? null, 64);
        $accName = self::optStr($body['bank_account_name'] ?? null, 120);
        $accNo = self::optStr($body['bank_account_no'] ?? null, 64);
        $bank = self::optStr($body['bank_name'] ?? null, 120);
        self::q(
            $db,
            'INSERT INTO merchant_payout_accounts(merchant_id,wechat_openid,bank_account_name,bank_account_no,bank_name,actor_user_id)
             VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE wechat_openid=VALUES(wechat_openid), bank_account_name=VALUES(bank_account_name),
               bank_account_no=VALUES(bank_account_no), bank_name=VALUES(bank_name), actor_user_id=VALUES(actor_user_id),
               updated_at=UTC_TIMESTAMP()',
            [$merchantId, $openid, $accName, $accNo, $bank, $actorId]
        );
        return self::readMerchantAccount($db, $public);
    }

    public static function readMerchantAccount(PDO $db, string $merchantPublicId): array
    {
        $row = self::q(
            $db,
            'SELECT m.public_id AS merchant_public_id, a.wechat_openid, a.bank_account_name, a.bank_account_no, a.bank_name
             FROM merchants m LEFT JOIN merchant_payout_accounts a ON a.merchant_id=m.id
             WHERE m.public_id=?',
            [$merchantPublicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \RuntimeException('NOT_FOUND');
        }
        return $row;
    }

    public static function execute(PDO $db, int $actorId, array $statement, string $mode): array
    {
        $statementId = (string)$statement['id'];
        $amountCents = (int)$statement['net_merchant_cents'];
        $merchantPublic = (string)$statement['merchant_public_id'];
        $dest = self::q(
            $db,
            'SELECT a.* FROM merchants m LEFT JOIN merchant_payout_accounts a ON a.merchant_id=m.id WHERE m.public_id=?',
            [$merchantPublic]
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $cfg = self::q($db, 'SELECT * FROM settlement_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $creds = self::credentialShape($db, $cfg);

        if ($mode === 'local_record' || $mode === 'disabled') {
            return [
                'payout_mode' => $mode,
                'funds_moved' => false,
                'channel_verified' => false,
                'confirm_note' => '已本地确认结算单；未发起渠道打款。',
            ];
        }

        if ($mode === 'bank') {
            if (!$creds['bank_ready']) {
                throw new DomainException('PAYOUT_CREDENTIALS_MISSING');
            }
            if (empty($dest['bank_account_no']) || empty($dest['bank_account_name'])) {
                throw new DomainException('PAYOUT_DESTINATION_MISSING');
            }
            $snap = ($dest['bank_name'] ?? '').' '.$dest['bank_account_name'].' '.$dest['bank_account_no'];
            self::upsertPayout($db, $statementId, 'bank', 'queued', $snap, null, $amountCents, null, 0, $actorId);
            return [
                'payout_mode' => 'bank',
                'funds_moved' => false,
                'channel_verified' => true,
                'payout_state' => 'queued',
                'confirm_note' => '已按银行打款凭证生成打款指令，待网银/柜面执行后点「标记已打款」。',
            ];
        }

        if ($mode === 'wechat') {
            if (!$creds['wechat_ready']) {
                throw new DomainException('PAYOUT_CREDENTIALS_MISSING');
            }
            if (empty($dest['wechat_openid'])) {
                throw new DomainException('PAYOUT_DESTINATION_MISSING');
            }
            $result = self::attemptWechatTransfer($db, $cfg, (string)$dest['wechat_openid'], $amountCents, $statement['statement_key']);
            $moved = $result['ok'] ? 1 : 0;
            self::upsertPayout(
                $db,
                $statementId,
                'wechat',
                $result['ok'] ? 'paid' : 'failed',
                'openid:'.$dest['wechat_openid'],
                $result['reference'],
                $amountCents,
                $result['error'],
                $moved,
                $actorId
            );
            if (!$result['ok']) {
                throw new DomainException('PAYOUT_CHANNEL_FAILED');
            }
            return [
                'payout_mode' => 'wechat',
                'funds_moved' => true,
                'channel_verified' => true,
                'payout_state' => 'paid',
                'provider_reference' => $result['reference'],
                'confirm_note' => '微信打款已提交并返回成功。',
            ];
        }

        throw new InvalidArgumentException('INVALID_PAYOUT_MODE');
    }

    public static function markBankPaid(PDO $db, int $actorId, string $statementId, string $reference): array
    {
        $payout = self::q($db, 'SELECT * FROM settlement_payouts WHERE statement_id=CAST(? AS UNSIGNED)', [$statementId])->fetch(PDO::FETCH_ASSOC);
        if (!$payout || $payout['payout_mode'] !== 'bank') {
            throw new DomainException('INVALID_STATE');
        }
        if ($payout['state'] === 'paid') {
            return $payout;
        }
        if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/D', $reference)) {
            throw new InvalidArgumentException('INVALID_REFERENCE');
        }
        self::q(
            $db,
            'UPDATE settlement_payouts SET state=\'paid\', funds_moved=1, provider_reference=?, actor_user_id=?, updated_at=UTC_TIMESTAMP()
             WHERE statement_id=CAST(? AS UNSIGNED)',
            [$reference, $actorId, $statementId]
        );
        return self::q($db, 'SELECT * FROM settlement_payouts WHERE statement_id=CAST(? AS UNSIGNED)', [$statementId])->fetch(PDO::FETCH_ASSOC);
    }

    public static function readPayout(PDO $db, string $statementId): ?array
    {
        $row = self::q($db, 'SELECT payout_mode, state, destination_snapshot, provider_reference, error_note, funds_moved FROM settlement_payouts WHERE statement_id=CAST(? AS UNSIGNED)', [$statementId])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function upsertPayout(PDO $db, string $statementId, string $mode, string $state, ?string $snap, ?string $ref, int $cents, ?string $err, int $moved, int $actorId): void
    {
        self::q(
            $db,
            'INSERT INTO settlement_payouts(statement_id,payout_mode,state,destination_snapshot,provider_reference,amount_cents,error_note,funds_moved,actor_user_id)
             VALUES (CAST(? AS UNSIGNED),?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE payout_mode=VALUES(payout_mode), state=VALUES(state), destination_snapshot=VALUES(destination_snapshot),
               provider_reference=VALUES(provider_reference), amount_cents=VALUES(amount_cents), error_note=VALUES(error_note),
               funds_moved=VALUES(funds_moved), actor_user_id=VALUES(actor_user_id), updated_at=UTC_TIMESTAMP()',
            [$statementId, $mode, $state, $snap, $ref, $cents, $err, $moved, $actorId]
        );
    }

    /** @return array{ok:bool,reference:?string,error:?string} */
    private static function attemptWechatTransfer(PDO $db, array $cfg, string $openid, int $amountCents, string $statementKey): array
    {
        require_once __DIR__.'/WechatPaymentRequestSigner.php';
        $pem = (string)($cfg['wechat_private_key_pem'] ?? '');
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            return ['ok' => false, 'reference' => null, 'error' => 'INVALID_PRIVATE_KEY'];
        }
        $mch = (string)$cfg['wechat_mch_id'];
        $serial = (string)$cfg['wechat_serial_no'];
        $batch = 'po'.substr(hash('sha256', $statementKey), 0, 30);
        $bodyArr = [
            'appid' => (string)$cfg['wechat_app_id'],
            'out_batch_no' => $batch,
            'batch_name' => '商家结算',
            'batch_remark' => '结算单打款',
            'total_amount' => $amountCents,
            'total_num' => 1,
            'transfer_detail_list' => [[
                'out_detail_no' => $batch.'01',
                'transfer_amount' => $amountCents,
                'transfer_remark' => '商家结算',
                'openid' => $openid,
            ]],
        ];
        $body = json_encode($bodyArr, JSON_UNESCAPED_UNICODE);
        $target = '/v3/transfer/batches';
        try {
            $auth = WechatPaymentRequestSigner::sign('POST', $target, $body, time(), bin2hex(random_bytes(8)), $mch, $serial, $key);
        } catch (\Throwable) {
            return ['ok' => false, 'reference' => null, 'error' => 'SIGNING_FAILED'];
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: {$auth}\r\nUser-Agent: value-ecommerce-settlement\r\n",
                'content' => $body,
                'timeout' => 12,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $raw = @file_get_contents('https://api.mch.weixin.qq.com'.$target, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        if (!is_string($raw) || $code < 200 || $code >= 300) {
            $err = is_string($raw) ? substr($raw, 0, 180) : 'WECHAT_HTTP_'.$code;
            return ['ok' => false, 'reference' => $batch, 'error' => $err];
        }
        $decoded = json_decode($raw, true);
        $ref = is_array($decoded) ? (string)($decoded['batch_id'] ?? $batch) : $batch;
        return ['ok' => true, 'reference' => $ref, 'error' => null];
    }

    private static function optStr(mixed $v, int $max): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (mb_strlen($v) > $max) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return $v;
    }

    private static function seal(string $plain): string
    {
        $secret = hash('sha256', (string)getenv('VALUE_DB_PASSWORD').'|settlement-payout-v1', true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $secret, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new InvalidArgumentException('INVALID_API_KEY');
        }
        return base64_encode($iv.$cipher);
    }
}
