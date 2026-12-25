<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

/**
 * 8181/local payment path for V1.1.
 * Channel local_test verifies without WeChat; production WeChat remains separate.
 */
final class LocalCheckoutPayment
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function enabled(?PDO $db = null): bool
    {
        if (getenv('CONSUMER_LOCAL_PAYMENT_ENABLED') === '1'
            || getenv('CONSUMER_PAYMENT_STATUS_ENABLED') === '1') {
            return true;
        }
        if ($db instanceof PDO) {
            require_once __DIR__.'/PaymentChannelConfig.php';
            return PaymentChannelConfig::runtime($db)['checkout_enabled'] === true;
        }
        return false;
    }

    public static function preview(PDO $db, int $merchantId, int $buyerId, string $orderPublicId): array
    {
        require_once __DIR__.'/EngagementCredit.php';
        require_once __DIR__.'/VoucherEconomy.php';
        require_once __DIR__.'/PaymentChannelConfig.php';
        $runtime = PaymentChannelConfig::runtime($db);
        $o = self::q(
            $db,
            'SELECT id, status, total_amount FROM orders WHERE merchant_id=? AND buyer_id=? AND public_id=? AND request_hash IS NOT NULL',
            [$merchantId, $buyerId, $orderPublicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$o) {
            throw new DomainException('ORDER_NOT_FOUND');
        }
        $amount = (string)$o['total_amount'];
        $rate = self::q($db, 'SELECT rate_bps FROM merchant_concession_rates WHERE merchant_id=?', [$merchantId])->fetchColumn();
        $rateBps = $rate === false ? 0 : (int)$rate;
        $concessionCents = $rateBps > 0 ? EngagementCredit::concessionCents($amount, $rateBps) : 0;
        $price = VoucherEconomy::readDayPrice($db);
        $needUnits = VoucherEconomy::unitsForConcession($concessionCents, $price['price_bps']);
        $voucherBal = (int)self::q(
            $db,
            'SELECT COALESCE(balance_units,0) FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL',
            [$buyerId]
        )->fetchColumn();
        $offsetCents = ($concessionCents > 0 && $voucherBal >= $needUnits) ? $concessionCents : 0;
        $payableCents = self::amountToCents($amount) - $offsetCents;
        if ($payableCents < 0) {
            $payableCents = 0;
        }
        $canPay = $runtime['checkout_enabled'] && in_array($o['status'], ['draft', 'reserved'], true);
        return [
            'order_public_id' => $orderPublicId,
            'order_status' => $o['status'],
            'merchandise_subtotal' => $amount,
            'shipping_amount' => '0.00',
            'discount_amount' => '0.00',
            'voucher_amount' => self::centsToAmount($offsetCents),
            'voucher_units_required' => (string)$needUnits,
            'voucher_balance_units' => (string)$voucherBal,
            'concession_cents' => $concessionCents,
            'daily_voucher_price' => $price['price'],
            'payable_amount' => self::centsToAmount($payableCents),
            'available_methods' => $canPay ? $runtime['methods'] : [],
            'preferred_channel' => $runtime['preferred_channel'],
            'wechat_ready' => $runtime['wechat_ready'],
            'can_pay' => $canPay,
            'note' => $runtime['note'].' 让利部分按 V1.1 用消费券销毁。',
        ];
    }

    public static function pay(PDO $db, int $merchantId, int $buyerId, string $orderPublicId, string $idempotencyKey): array
    {
        require_once __DIR__.'/PaymentChannelConfig.php';
        if (!self::enabled($db)) {
            throw new DomainException('PAYMENT_DISABLED');
        }
        require_once __DIR__.'/OrderStockService.php';
        require_once __DIR__.'/EngagementCredit.php';
        require_once __DIR__.'/VoucherEconomy.php';
        require_once __DIR__.'/ContributionLedger.php';
        require_once __DIR__.'/MembershipProgress.php';
        if (!preg_match('/^[a-f0-9]{32}$/D', $orderPublicId) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $idempotencyKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        // Reserve stock if still draft.
        $status = self::q($db, 'SELECT status FROM orders WHERE merchant_id=? AND buyer_id=? AND public_id=?', [$merchantId, $buyerId, $orderPublicId])->fetchColumn();
        if ($status === false) {
            throw new DomainException('ORDER_NOT_FOUND');
        }
        if ($status === 'draft') {
            $expires = time() + 1800;
            $reserveKey = 'rsv_'.substr(hash('sha256', $idempotencyKey), 0, 60);
            OrderStockService::transition(
                $db,
                $merchantId,
                $buyerId,
                $orderPublicId,
                'reserve',
                $reserveKey,
                $expires,
                null,
                static fn () => true
            );
        }

        $applyConcession = false;
        $concessionCents = 0;
        $voucher = ['destroyed_units' => 0, 'offset_cents' => 0, 'price' => null];
        $payable = '0.00';
        $intentId = 0;
        $ref = '';
        $amount = '0.00';
        $db->beginTransaction();
        try {
            $o = self::q(
                $db,
                'SELECT id, status, total_amount, request_hash FROM orders WHERE merchant_id=? AND buyer_id=? AND public_id=? FOR UPDATE',
                [$merchantId, $buyerId, $orderPublicId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$o) {
                throw new DomainException('ORDER_NOT_FOUND');
            }
            $oid = (int)$o['id'];
            $amount = (string)$o['total_amount'];
            $prior = self::q(
                $db,
                'SELECT id, state, provider_reference, requested_amount FROM order_payment_intents
                 WHERE merchant_id=? AND order_id=? AND payer_user_id=? AND intent_key=? FOR UPDATE',
                [$merchantId, $oid, $buyerId, $idempotencyKey]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior && $prior['state'] === 'verified_paid') {
                $db->commit();
                return [
                    'order_public_id' => $orderPublicId,
                    'intent_id' => (string)$prior['id'],
                    'payment_state' => 'verified_paid',
                    'order_status' => 'paid',
                    'payable_amount' => $prior['requested_amount'],
                    'replayed' => true,
                    'channel' => 'local_test',
                ];
            }
            if ($o['status'] === 'paid') {
                throw new DomainException('ALREADY_PAID');
            }
            if ($o['status'] !== 'reserved' || !is_string($o['request_hash'])) {
                throw new DomainException('INVALID_STATE');
            }

            $rate = self::q($db, 'SELECT rate_bps FROM merchant_concession_rates WHERE merchant_id=?', [$merchantId])->fetchColumn();
            $rateBps = $rate === false ? 0 : (int)$rate;
            $concessionCents = $rateBps > 0 ? EngagementCredit::concessionCents($amount, $rateBps) : 0;
            if ($concessionCents > 0) {
                $price = VoucherEconomy::ensureDayPrice($db, $buyerId);
                $needUnits = VoucherEconomy::unitsForConcession($concessionCents, $price['price_bps']);
                $bal = (int)self::q(
                    $db,
                    'SELECT COALESCE(balance_units,0) FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                    [$buyerId]
                )->fetchColumn();
                if ($bal >= $needUnits) {
                    $voucher = VoucherEconomy::destroyForConcession(
                        $db,
                        $buyerId,
                        $buyerId,
                        'pay_v_'.$idempotencyKey,
                        $concessionCents
                    );
                    $applyConcession = true;
                }
            }
            $payableCents = self::amountToCents($amount) - (int)$voucher['offset_cents'];
            if ($payableCents < 0) {
                $payableCents = 0;
            }
            $payable = self::centsToAmount($payableCents);
            $ref = 'local_'.substr(hash('sha256', $orderPublicId.'|'.$idempotencyKey), 0, 24);

            if ($prior) {
                $intentId = (int)$prior['id'];
                self::q(
                    $db,
                    "UPDATE order_payment_intents SET state='verified_paid', payment_channel='local_test',
                     requested_amount=?, provider_reference=?, verified_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP()
                     WHERE id=?",
                    [$payable, $ref, $intentId]
                );
            } else {
                self::q(
                    $db,
                    "INSERT INTO order_payment_intents(merchant_id,order_id,payer_user_id,intent_key,payment_channel,requested_amount,currency_code,state,provider_reference,verified_at,actor_user_id)
                     VALUES (?,?,?,?,'local_test',?,'CNY','verified_paid',?,UTC_TIMESTAMP(),?)",
                    [$merchantId, $oid, $buyerId, $idempotencyKey, $payable, $ref, $buyerId]
                );
                $intentId = (int)$db->lastInsertId();
            }

            // Consume reservation like WeChat apply path.
            $reservations = self::q(
                $db,
                'SELECT store_id, sku_id, quantity FROM order_stock_reservations WHERE merchant_id=? AND order_id=? AND released_at IS NULL ORDER BY sku_id FOR UPDATE',
                [$merchantId, $oid]
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($reservations as $r) {
                $qty = (int)$r['quantity'];
                $st = self::q(
                    $db,
                    'UPDATE inventory SET quantity=quantity-?, reserved_quantity=reserved_quantity-?
                     WHERE merchant_id=? AND store_id=? AND sku_id=? AND quantity>=reserved_quantity AND reserved_quantity>=?',
                    [$qty, $qty, $merchantId, $r['store_id'], $r['sku_id'], $qty]
                );
                if ($st->rowCount() !== 1) {
                    throw new DomainException('RESERVATION_INCONSISTENT');
                }
                self::q(
                    $db,
                    'UPDATE order_stock_reservations SET released_at=UTC_TIMESTAMP() WHERE merchant_id=? AND order_id=? AND sku_id=?',
                    [$merchantId, $oid, $r['sku_id']]
                );
            }

            self::q($db, "UPDATE orders SET status='paid' WHERE merchant_id=? AND id=?", [$merchantId, $oid]);
            self::q(
                $db,
                "INSERT INTO order_status_events(merchant_id,order_id,actor_user_id,event_key,from_status,to_status)
                 VALUES (?,?,?,'payment-local-verified','reserved','paid')",
                [$merchantId, $oid, $buyerId]
            );
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // Credits after commit only when 让利券已按 V1.1 销毁；券不足则全额现金、不发让利。
        $credit = null;
        if ($applyConcession) {
            try {
                $credit = EngagementCredit::creditConcessionForOrder($db, $merchantId, $buyerId, $buyerId, $orderPublicId, $amount);
            } catch (\Throwable) {
                $credit = ['credited' => false, 'reason' => 'CREDIT_FAILED'];
            }
        } else {
            $credit = ['credited' => false, 'reason' => $concessionCents > 0 ? 'INSUFFICIENT_VOUCHER_FOR_CONCESSION' : 'NO_CONCESSION'];
        }
        $membership = null;
        try {
            $membership = MembershipProgress::refreshAfterPaidOrder($db, $buyerId, $buyerId, $amount);
        } catch (\Throwable) {
            $membership = null;
        }
        try {
            $db->beginTransaction();
            VoucherEconomy::ensureDayPrice($db, $buyerId);
            $db->commit();
        } catch (\Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }

        return [
            'order_public_id' => $orderPublicId,
            'intent_id' => (string)$intentId,
            'payment_state' => 'verified_paid',
            'order_status' => 'paid',
            'merchandise_subtotal' => $amount,
            'voucher_amount' => self::centsToAmount((int)($voucher['offset_cents'] ?? 0)),
            'voucher_units_destroyed' => (string)($voucher['destroyed_units'] ?? 0),
            'payable_amount' => $payable,
            'channel' => 'local_test',
            'provider_reference' => $ref,
            'concession_credit' => $credit,
            'membership' => $membership,
            'can_pay' => false,
            'replayed' => false,
        ];
    }

    public static function reversePaidOrderCredits(PDO $db, int $merchantId, int $buyerId, int $actorId, string $orderPublicId, string $reason): array
    {
        require_once __DIR__.'/ContributionLedger.php';
        require_once __DIR__.'/EngagementCredit.php';
        $suffix = substr(hash('sha256', $orderPublicId), 0, 24);
        $userKey = 'conc_u_'.$suffix;
        $merchantKey = 'conc_m_'.$suffix;
        $out = ['user' => null, 'merchant' => null];
        $userEntry = self::q(
            $db,
            "SELECT e.delta_units FROM contribution_entries e
             JOIN contribution_accounts a ON a.id=e.account_id
             WHERE a.user_id=? AND a.merchant_id IS NULL AND e.event_key=?",
            [$buyerId, $userKey]
        )->fetchColumn();
        if ($userEntry !== false && (int)$userEntry > 0) {
            $revKey = 'rev_u_'.$suffix;
            $exists = self::q($db, 'SELECT id FROM engagement_reversal_events WHERE owner_type=? AND owner_id=? AND event_key=?', ['user', $buyerId, $revKey])->fetchColumn();
            if ($exists === false) {
                EngagementCredit::ensureUserAccount($db, $buyerId);
                $out['user'] = ContributionLedger::post($db, 'user', $buyerId, $actorId, $revKey, -((int)$userEntry));
                self::q(
                    $db,
                    'INSERT INTO engagement_reversal_events(owner_type,owner_id,actor_user_id,event_key,source_kind,source_ref,units)
                     VALUES (\'user\',?,?,?,?,?,?)',
                    [$buyerId, $actorId, $revKey, $reason, $orderPublicId, (int)$userEntry]
                );
            }
        }
        $merchantEntry = self::q(
            $db,
            "SELECT e.delta_units FROM contribution_entries e
             JOIN contribution_accounts a ON a.id=e.account_id
             WHERE a.merchant_id=? AND a.user_id IS NULL AND e.event_key=?",
            [$merchantId, $merchantKey]
        )->fetchColumn();
        if ($merchantEntry !== false && (int)$merchantEntry > 0) {
            $revKey = 'rev_m_'.$suffix;
            $exists = self::q($db, 'SELECT id FROM engagement_reversal_events WHERE owner_type=? AND owner_id=? AND event_key=?', ['merchant', $merchantId, $revKey])->fetchColumn();
            if ($exists === false) {
                EngagementCredit::ensureMerchantAccount($db, $merchantId);
                $out['merchant'] = ContributionLedger::post($db, 'merchant', $merchantId, $actorId, $revKey, -((int)$merchantEntry));
                self::q(
                    $db,
                    'INSERT INTO engagement_reversal_events(owner_type,owner_id,actor_user_id,event_key,source_kind,source_ref,units)
                     VALUES (\'merchant\',?,?,?,?,?,?)',
                    [$merchantId, $actorId, $revKey, $reason, $orderPublicId, (int)$merchantEntry]
                );
            }
        }
        return $out + ['reversed' => ($out['user'] !== null || $out['merchant'] !== null)];
    }

    private static function amountToCents(string $amount): int
    {
        if (!preg_match('/^([0-9]{1,12})\.([0-9]{2})$/D', $amount, $m)) {
            throw new InvalidArgumentException('INVALID_AMOUNT');
        }
        return ((int)$m[1] * 100) + (int)$m[2];
    }

    private static function centsToAmount(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
