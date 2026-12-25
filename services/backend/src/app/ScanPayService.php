<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

require_once __DIR__.'/LocalCheckoutPayment.php';

/** V1.1 扫码支付：商家码 + 金额 → 本地核验 → 让利入账. */
final class ScanPayService
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function enabled(?PDO $db = null): bool
    {
        if (LocalCheckoutPayment::enabled($db)) {
            if ($db instanceof PDO) {
                require_once __DIR__.'/PaymentChannelConfig.php';
                return PaymentChannelConfig::runtime($db)['scan_enabled'] === true;
            }
            return true;
        }
        return false;
    }

    public static function pay(PDO $db, int $buyerId, string $merchantPublicId, string $amount, string $eventKey): array
    {
        if (!self::enabled($db)) {
            throw new DomainException('PAYMENT_DISABLED');
        }
        require_once __DIR__.'/EngagementCredit.php';
        require_once __DIR__.'/VoucherEconomy.php';
        require_once __DIR__.'/MembershipProgress.php';
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $merchantPublicId)
            || !preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)
            || !preg_match('/^([1-9][0-9]{0,11}|0)\.[0-9]{2}$/D', $amount)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $merchant = self::q($db, 'SELECT id, public_id, name FROM merchants WHERE public_id=? AND status=1', [$merchantPublicId])->fetch(PDO::FETCH_ASSOC);
        if (!$merchant) {
            throw new DomainException('NOT_FOUND');
        }
        $merchantId = (int)$merchant['id'];
        $publicId = bin2hex(random_bytes(16));
        $applyConcession = false;
        $destroyed = 0;
        $concessionCents = 0;
        $id = 0;
        $db->beginTransaction();
        try {
            $prior = self::q($db, 'SELECT * FROM scan_payment_intents WHERE buyer_id=? AND event_key=? FOR UPDATE', [$buyerId, $eventKey])->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ($prior['amount'] !== $amount || (int)$prior['merchant_id'] !== $merchantId) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                $db->commit();
                return self::shape($prior, $merchant, true);
            }
            $rate = self::q($db, 'SELECT rate_bps FROM merchant_concession_rates WHERE merchant_id=?', [$merchantId])->fetchColumn();
            $rateBps = $rate === false ? 0 : (int)$rate;
            $concessionCents = $rateBps > 0 ? EngagementCredit::concessionCents($amount, $rateBps) : 0;
            if ($concessionCents > 0) {
                $price = VoucherEconomy::ensureDayPrice($db, $buyerId);
                $need = VoucherEconomy::unitsForConcession($concessionCents, $price['price_bps']);
                $bal = (int)self::q(
                    $db,
                    'SELECT COALESCE(balance_units,0) FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                    [$buyerId]
                )->fetchColumn();
                if ($bal >= $need) {
                    $v = VoucherEconomy::destroyForConcession($db, $buyerId, $buyerId, 'scan_v_'.$eventKey, $concessionCents);
                    $destroyed = (int)$v['destroyed_units'];
                    $applyConcession = true;
                } else {
                    $concessionCents = 0;
                }
            }
            $ref = 'scan_'.substr(hash('sha256', $eventKey.'|'.$publicId), 0, 24);
            self::q(
                $db,
                "INSERT INTO scan_payment_intents(public_id,merchant_id,buyer_id,actor_user_id,event_key,amount,currency_code,state,voucher_units_destroyed,concession_cents,provider_reference,verified_at)
                 VALUES (?,?,?,?,?,?,'CNY','verified_paid',?,?,?,UTC_TIMESTAMP())",
                [$publicId, $merchantId, $buyerId, $buyerId, $eventKey, $amount, $destroyed, $concessionCents, $ref]
            );
            $id = (int)$db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $credit = null;
        if (!empty($applyConcession)) {
            try {
                // event key must stay within contribution_entries.event_key length; use scan intent public_id.
                $credit = EngagementCredit::creditConcessionForOrder($db, $merchantId, $buyerId, $buyerId, $publicId, $amount);
            } catch (\Throwable) {
                $credit = ['credited' => false];
            }
        } else {
            $credit = ['credited' => false, 'reason' => 'NO_CONCESSION_OR_INSUFFICIENT_VOUCHER'];
        }
        try {
            MembershipProgress::refreshAfterPaidOrder($db, $buyerId, $buyerId, $amount);
        } catch (\Throwable) {
        }
        $row = self::q($db, 'SELECT * FROM scan_payment_intents WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        return self::shape($row, $merchant, false) + ['concession_credit' => $credit];
    }

    public static function listForBuyer(PDO $db, int $buyerId): array
    {
        $rows = self::q(
            $db,
            'SELECT s.public_id, s.amount, s.state, s.voucher_units_destroyed, s.concession_cents, s.verified_at, s.created_at,
                    m.public_id AS merchant_public_id, m.name AS merchant_name
             FROM scan_payment_intents s
             JOIN merchants m ON m.id=s.merchant_id
             WHERE s.buyer_id=?
             ORDER BY s.id DESC LIMIT 100',
            [$buyerId]
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'total' => count($rows)];
    }

    private static function shape(array $row, array $merchant, bool $replayed): array
    {
        return [
            'public_id' => $row['public_id'],
            'merchant_public_id' => $merchant['public_id'],
            'merchant_name' => $merchant['name'],
            'amount' => $row['amount'],
            'state' => $row['state'],
            'voucher_units_destroyed' => (string)$row['voucher_units_destroyed'],
            'concession_cents' => (int)$row['concession_cents'],
            'verified_at' => $row['verified_at'],
            'channel' => 'local_scan',
            'replayed' => $replayed,
            'note' => '支付已提交，请以页面结果为准。',
        ];
    }
}
