<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__.'/BeijingTime.php';

/**
 * Admin-configurable merchant settlement + provider commission.
 * Rates/cycle live in settlement_ops_config; statements use those values at generation time.
 * payout_mode=local_record confirms locally; no bank transfer I/O.
 */
final class SettlementOps
{
    public const MAX_BPS = 5000;
    public const MAX_DAYS = 365;

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureConfig(PDO $db): void
    {
        self::q(
            $db,
            'INSERT IGNORE INTO settlement_ops_config(
                id,settlement_enabled,commission_enabled,cycle_days,freeze_days,
                service_fee_bps,provider_commission_bps,commission_base,payout_mode
             ) VALUES (1,1,1,7,0,0,0,\'order_paid\',\'local_record\')'
        );
    }

    public static function readConfig(PDO $db): array
    {
        self::ensureConfig($db);
        require_once __DIR__.'/SettlementPayout.php';
        SettlementPayout::ensureColumns($db);
        $row = self::q($db, 'SELECT * FROM settlement_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return self::configShape($row ?: [], $db);
    }

    public static function saveConfig(PDO $db, int $actorId, array $body): array
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        self::ensureConfig($db);
        $settlementEnabled = self::bool01($body['settlement_enabled'] ?? null);
        $commissionEnabled = self::bool01($body['commission_enabled'] ?? null);
        $cycleDays = self::parseDays($body['cycle_days'] ?? null);
        $freezeDays = self::parseDays($body['freeze_days'] ?? null, true);
        $serviceFeeBps = self::parseBps($body['service_fee_bps'] ?? $body['service_fee_percent'] ?? null, isset($body['service_fee_percent']));
        $commissionBps = self::parseBps($body['provider_commission_bps'] ?? $body['provider_commission_percent'] ?? null, isset($body['provider_commission_percent']));
        $base = $body['commission_base'] ?? 'order_paid';
        if (!in_array($base, ['order_paid', 'service_fee'], true)) {
            throw new InvalidArgumentException('INVALID_COMMISSION_BASE');
        }
        $payout = $body['payout_mode'] ?? 'local_record';
        if (!in_array($payout, ['local_record', 'wechat', 'bank', 'disabled'], true)) {
            throw new InvalidArgumentException('INVALID_PAYOUT_MODE');
        }
        self::q(
            $db,
            'UPDATE settlement_ops_config SET settlement_enabled=?, commission_enabled=?, cycle_days=?, freeze_days=?,
             service_fee_bps=?, provider_commission_bps=?, commission_base=?, payout_mode=?,
             actor_user_id=?, updated_at=UTC_TIMESTAMP()
             WHERE id=1',
            [
                $settlementEnabled, $commissionEnabled, $cycleDays, $freezeDays,
                $serviceFeeBps, $commissionBps, $base, $payout, $actorId,
            ]
        );
        require_once __DIR__.'/SettlementPayout.php';
        SettlementPayout::saveCredentials($db, $body);
        return self::readConfig($db);
    }

    public static function listStatements(PDO $db, int $page, int $size, ?int $merchantId = null): array
    {
        self::ensureConfig($db);
        $where = $merchantId === null ? '' : ' WHERE s.merchant_id=?';
        $args = $merchantId === null ? [] : [$merchantId];
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM settlement_statements s'.$where, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(s.id AS CHAR) AS id, m.public_id AS merchant_public_id, m.name AS merchant_name,
                    s.statement_key, s.period_start, s.period_end, s.currency_code,
                    CAST(s.order_count AS CHAR) AS order_count,
                    CAST(s.gross_cents AS CHAR) AS gross_cents,
                    CAST(s.service_fee_cents AS CHAR) AS service_fee_cents,
                    CAST(s.provider_commission_cents AS CHAR) AS provider_commission_cents,
                    CAST(s.net_merchant_cents AS CHAR) AS net_merchant_cents,
                    s.service_fee_bps, s.provider_commission_bps, s.commission_base,
                    s.state, s.payout_mode, s.confirmed_at, s.created_at,
                    p.state AS payout_state, p.funds_moved AS payout_funds_moved
             FROM settlement_statements s
             JOIN merchants m ON m.id=s.merchant_id
             LEFT JOIN settlement_payouts p ON p.statement_id=s.id'
            .$where.' ORDER BY s.id DESC LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::statementShape($row);
        }
        unset($row);
        $cfg = self::readConfig($db);
        return [
            'items' => $rows,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'config' => $cfg,
            'note' => '结算周期/费率/分佣比例由后台配置生成结算单；确认后按所选打款模式执行。',
        ];
    }

    public static function readStatement(PDO $db, string $statementId): array
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $statementId)) {
            throw new InvalidArgumentException('INVALID_STATEMENT');
        }
        $row = self::q(
            $db,
            'SELECT CAST(s.id AS CHAR) AS id, m.public_id AS merchant_public_id, m.name AS merchant_name,
                    s.statement_key, s.period_start, s.period_end, s.currency_code,
                    CAST(s.order_count AS CHAR) AS order_count,
                    CAST(s.gross_cents AS CHAR) AS gross_cents,
                    CAST(s.service_fee_cents AS CHAR) AS service_fee_cents,
                    CAST(s.provider_commission_cents AS CHAR) AS provider_commission_cents,
                    CAST(s.net_merchant_cents AS CHAR) AS net_merchant_cents,
                    s.service_fee_bps, s.provider_commission_bps, s.commission_base,
                    s.state, s.payout_mode, s.confirmed_at, s.created_at
             FROM settlement_statements s
             JOIN merchants m ON m.id=s.merchant_id
             WHERE s.id=CAST(? AS UNSIGNED)',
            [$statementId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        $orders = self::q(
            $db,
            'SELECT CAST(order_id AS CHAR) AS order_id, CAST(order_amount_cents AS CHAR) AS order_amount_cents, currency_code
             FROM settlement_statement_orders WHERE statement_id=CAST(? AS UNSIGNED) ORDER BY id',
            [$statementId]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orders as &$o) {
            $o['order_amount'] = self::centsToAmount((int)$o['order_amount_cents']);
        }
        unset($o);
        $shape = self::statementShape($row);
        $shape['orders'] = $orders;
        require_once __DIR__.'/SettlementPayout.php';
        $payout = SettlementPayout::readPayout($db, $statementId);
        $shape['payout'] = $payout;
        $shape['funds_moved'] = $payout ? ((int)$payout['funds_moved'] === 1) : false;
        $shape['channel_verified'] = $payout !== null;
        $shape['settlement_ready'] = $shape['state'] === 'draft' || $shape['state'] === 'recorded';
        return $shape;
    }

    /**
     * Build a settlement statement for paid orders in [period_start, period_end] not yet linked.
     */
    public static function generate(PDO $db, int $actorId, string $merchantPublicId, string $periodStart, string $periodEnd, ?string $statementKey = null): array
    {
        $cfg = self::readConfig($db);
        if (!$cfg['settlement_enabled']) {
            throw new DomainException('SETTLEMENT_DISABLED');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $merchantPublicId)) {
            throw new InvalidArgumentException('INVALID_MERCHANT');
        }
        $start = self::parseDateTime($periodStart);
        $end = self::parseDateTime($periodEnd);
        if ($end < $start) {
            throw new InvalidArgumentException('INVALID_PERIOD');
        }
        $key = $statementKey;
        if ($key === null || $key === '') {
            $key = 'stmt_'.gmdate('YmdHis').'_'.bin2hex(random_bytes(3));
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $key)) {
            throw new InvalidArgumentException('INVALID_STATEMENT_KEY');
        }
        $merchantId = (int)self::q($db, 'SELECT id FROM merchants WHERE public_id=?', [$merchantPublicId])->fetchColumn();
        if ($merchantId < 1) {
            throw new RuntimeException('NOT_FOUND');
        }
        $db->beginTransaction();
        try {
            $orders = self::q(
                $db,
                'SELECT o.id, o.total_amount
                 FROM orders o
                 LEFT JOIN settlement_statement_orders sso ON sso.order_id=o.id
                 WHERE o.merchant_id=? AND o.status=\'paid\'
                   AND o.created_at >= ? AND o.created_at <= ?
                   AND sso.id IS NULL
                 ORDER BY o.id
                 FOR UPDATE',
                [$merchantId, $start, $end]
            )->fetchAll(PDO::FETCH_ASSOC);
            if (!$orders) {
                throw new DomainException('NO_ORDERS');
            }
            $gross = 0;
            $orderRows = [];
            foreach ($orders as $o) {
                $cents = self::amountToCents((string)$o['total_amount']);
                $gross += $cents;
                $orderRows[] = [(int)$o['id'], $cents];
            }
            $feeBps = (int)$cfg['service_fee_bps'];
            $commBps = $cfg['commission_enabled'] ? (int)$cfg['provider_commission_bps'] : 0;
            $fee = intdiv($gross * $feeBps, 10000);
            $commBase = $cfg['commission_base'] === 'service_fee' ? $fee : $gross;
            $comm = intdiv($commBase * $commBps, 10000);
            if ($fee + $comm > $gross) {
                $comm = max(0, $gross - $fee);
            }
            $net = $gross - $fee - $comm;
            self::q(
                $db,
                'INSERT INTO settlement_statements(
                    merchant_id,statement_key,period_start,period_end,currency_code,
                    order_count,gross_cents,service_fee_cents,provider_commission_cents,net_merchant_cents,
                    service_fee_bps,provider_commission_bps,commission_base,state,payout_mode,actor_user_id
                 ) VALUES (?,?,?,?,\'CNY\',?,?,?,?,?,?,?,?,\'draft\',?,?)',
                [
                    $merchantId, $key, $start, $end,
                    count($orderRows), $gross, $fee, $comm, $net,
                    $feeBps, $commBps, $cfg['commission_base'], $cfg['payout_mode'], $actorId,
                ]
            );
            $statementId = (int)$db->lastInsertId();
            foreach ($orderRows as [$oid, $cents]) {
                self::q(
                    $db,
                    'INSERT INTO settlement_statement_orders(statement_id,merchant_id,order_id,order_amount_cents,currency_code)
                     VALUES (?,?,?,?,"CNY")',
                    [$statementId, $merchantId, $oid, $cents]
                );
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('DUPLICATE_STATEMENT');
            }
            throw $e;
        }
        return self::readStatement($db, (string)$statementId);
    }

    public static function confirm(PDO $db, int $actorId, string $statementId): array
    {
        $cfg = self::readConfig($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $statementId)) {
            throw new InvalidArgumentException('INVALID_STATEMENT');
        }
        $db->beginTransaction();
        try {
            $row = self::q(
                $db,
                'SELECT id, state, payout_mode FROM settlement_statements WHERE id=CAST(? AS UNSIGNED) FOR UPDATE',
                [$statementId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException('NOT_FOUND');
            }
            if ($row['state'] === 'recorded' || $row['state'] === 'confirmed') {
                $db->commit();
                $out = self::readStatement($db, $statementId);
                require_once __DIR__.'/SettlementPayout.php';
                if (!empty($out['funds_moved']) || ($out['payout_mode'] ?? '') === 'local_record') {
                    return $out;
                }
                try {
                    $pay = SettlementPayout::execute($db, $actorId, $out, (string)$out['payout_mode']);
                } catch (DomainException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    throw new DomainException('PAYOUT_CHANNEL_FAILED');
                }
                return array_merge($out, $pay);
            }
            if ($row['state'] !== 'draft') {
                throw new DomainException('INVALID_STATE');
            }
            $mode = (string)($cfg['payout_mode'] ?: $row['payout_mode']);
            if ($mode === 'disabled' || $cfg['payout_mode'] === 'disabled') {
                throw new DomainException('PAYOUT_DISABLED');
            }
            self::q(
                $db,
                'UPDATE settlement_statements SET state=\'recorded\', payout_mode=?, confirmed_at=UTC_TIMESTAMP(), actor_user_id=?, updated_at=UTC_TIMESTAMP()
                 WHERE id=CAST(? AS UNSIGNED)',
                [$mode, $actorId, $statementId]
            );
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $out = self::readStatement($db, $statementId);
        require_once __DIR__.'/SettlementPayout.php';
        try {
            $pay = SettlementPayout::execute($db, $actorId, $out, (string)$out['payout_mode']);
        } catch (DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DomainException('PAYOUT_CHANNEL_FAILED');
        }
        return array_merge($out, $pay);
    }

    private static function configShape(array $row, ?PDO $db = null): array
    {
        $feeBps = (int)($row['service_fee_bps'] ?? 0);
        $commBps = (int)($row['provider_commission_bps'] ?? 0);
        $shape = [
            'settlement_enabled' => ((int)($row['settlement_enabled'] ?? 1)) === 1,
            'commission_enabled' => ((int)($row['commission_enabled'] ?? 1)) === 1,
            'cycle_days' => (int)($row['cycle_days'] ?? 7),
            'freeze_days' => (int)($row['freeze_days'] ?? 0),
            'service_fee_bps' => $feeBps,
            'service_fee_percent' => self::formatBps($feeBps),
            'provider_commission_bps' => $commBps,
            'provider_commission_percent' => self::formatBps($commBps),
            'commission_base' => (string)($row['commission_base'] ?? 'order_paid'),
            'payout_mode' => (string)($row['payout_mode'] ?? 'local_record'),
            'max_fee_percent' => '50.00',
            'updated_at' => $row['updated_at'] ?? null,
            'note' => '周期、冻结天数、平台服务费与服务商分佣比例均可后台配置；微信/银行打款凭证同样后台填写。',
        ];
        if ($db instanceof PDO) {
            require_once __DIR__.'/SettlementPayout.php';
            $shape = array_merge($shape, SettlementPayout::credentialShape($db, $row));
        }
        return $shape;
    }

    private static function statementShape(array $row): array
    {
        $gross = (int)$row['gross_cents'];
        $fee = (int)$row['service_fee_cents'];
        $comm = (int)$row['provider_commission_cents'];
        $net = (int)$row['net_merchant_cents'];
        return [
            'id' => (string)$row['id'],
            'merchant_public_id' => $row['merchant_public_id'],
            'merchant_name' => $row['merchant_name'],
            'statement_key' => $row['statement_key'],
            'period_start' => $row['period_start'],
            'period_end' => $row['period_end'],
            'currency_code' => $row['currency_code'],
            'order_count' => (string)$row['order_count'],
            'gross_amount' => self::centsToAmount($gross),
            'service_fee_amount' => self::centsToAmount($fee),
            'provider_commission_amount' => self::centsToAmount($comm),
            'net_merchant_amount' => self::centsToAmount($net),
            'gross_cents' => (string)$gross,
            'service_fee_cents' => (string)$fee,
            'provider_commission_cents' => (string)$comm,
            'net_merchant_cents' => (string)$net,
            'service_fee_bps' => (int)$row['service_fee_bps'],
            'provider_commission_bps' => (int)$row['provider_commission_bps'],
            'commission_base' => $row['commission_base'],
            'state' => $row['state'],
            'payout_mode' => $row['payout_mode'],
            'payout_state' => $row['payout_state'] ?? null,
            'confirmed_at' => $row['confirmed_at'],
            'created_at' => $row['created_at'],
            'funds_moved' => ((int)($row['payout_funds_moved'] ?? 0)) === 1,
            'channel_verified' => isset($row['payout_state']),
        ];
    }

    public static function markBankPaid(PDO $db, int $actorId, string $statementId, string $reference): array
    {
        require_once __DIR__.'/SettlementPayout.php';
        SettlementPayout::markBankPaid($db, $actorId, $statementId, $reference);
        return self::readStatement($db, $statementId);
    }

    private static function bool01(mixed $v): int
    {
        if ($v === true || $v === 1 || $v === '1' || $v === 'true') {
            return 1;
        }
        if ($v === false || $v === 0 || $v === '0' || $v === 'false') {
            return 0;
        }
        throw new InvalidArgumentException('INVALID_BOOL');
    }

    private static function parseDays(mixed $v, bool $allowZero = false): int
    {
        if (is_int($v)) {
            $n = $v;
        } elseif (is_string($v) && preg_match('/^(0|[1-9][0-9]{0,2})$/D', $v)) {
            $n = (int)$v;
        } else {
            throw new InvalidArgumentException('INVALID_DAYS');
        }
        if ($n > self::MAX_DAYS || ($n < 1 && !($allowZero && $n === 0))) {
            throw new InvalidArgumentException('INVALID_DAYS');
        }
        return $n;
    }

    private static function parseBps(mixed $v, bool $asPercent): int
    {
        if ($asPercent) {
            if (is_int($v) || is_float($v)) {
                $text = is_int($v) ? (string)$v : rtrim(rtrim(sprintf('%.2F', $v), '0'), '.');
            } elseif (is_string($v)) {
                $text = trim($v);
            } else {
                throw new InvalidArgumentException('INVALID_RATE');
            }
            if (!preg_match('/^(0|[1-9][0-9]?)(?:\.([0-9]{1,2}))?$/D', $text, $m)) {
                throw new InvalidArgumentException('INVALID_RATE');
            }
            $bps = ((int)$m[1]) * 100 + (int)str_pad($m[2] ?? '', 2, '0');
        } else {
            if (is_int($v)) {
                $bps = $v;
            } elseif (is_string($v) && preg_match('/^(0|[1-9][0-9]{0,4})$/D', $v)) {
                $bps = (int)$v;
            } else {
                throw new InvalidArgumentException('INVALID_RATE');
            }
        }
        if ($bps < 0 || $bps > self::MAX_BPS) {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        return $bps;
    }

    private static function formatBps(int $bps): string
    {
        return sprintf('%d.%02d', intdiv($bps, 100), $bps % 100);
    }

    private static function parseDateTime(string $v): string
    {
        $v = trim($v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $v)) {
            throw new InvalidArgumentException('INVALID_PERIOD');
        }
        $v = str_replace('T', ' ', $v);
        try {
            return BeijingTime::beijingToUtc($v);
        } catch (\InvalidArgumentException) {
            throw new InvalidArgumentException('INVALID_PERIOD');
        }
    }

    private static function amountToCents(string $amount): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,10})(?:\.([0-9]{1,2}))?$/', $amount, $m)) {
            throw new InvalidArgumentException('INVALID_AMOUNT');
        }
        $whole = (int)$m[1];
        $frac = str_pad($m[2] ?? '', 2, '0');
        return $whole * 100 + (int)$frac;
    }

    private static function centsToAmount(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
