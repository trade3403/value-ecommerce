<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

require_once __DIR__.'/BeijingTime.php';

/** V1.1 消费券日价格与让利抵现销毁。 */
final class VoucherEconomy
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function today(): string
    {
        return BeijingTime::today();
    }

    /** Price as decimal string, e.g. 1.00 */
    public static function formatPrice(int $priceBps): string
    {
        return sprintf('%d.%02d', intdiv($priceBps, 10000), intdiv($priceBps % 10000, 100));
    }

    public static function ensureDayPrice(PDO $db, ?int $actor = null): array
    {
        $day = self::today();
        $row = self::q($db, 'SELECT day_key, price_bps, network_gmv_cents, voucher_units_issued FROM voucher_daily_prices WHERE day_key=? FOR UPDATE', [$day])->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return [
                'day' => $row['day_key'],
                'price' => self::formatPrice((int)$row['price_bps']),
                'price_bps' => (int)$row['price_bps'],
                'network_gmv_cents' => (int)$row['network_gmv_cents'],
                'voucher_units_issued' => (int)$row['voucher_units_issued'],
            ];
        }
        $prev = self::q($db, 'SELECT price_bps FROM voucher_daily_prices ORDER BY day_key DESC LIMIT 1')->fetchColumn();
        $priceBps = $prev === false ? 10000 : (int)$prev;
        // 公式二：价格 = 全网消费 × 0.3% ÷ 当天消费券数量；首日无量时沿用 1.00 / 昨日价
        $dayStart = BeijingTime::utcStartOfDay($day);
        $dayEnd = BeijingTime::utcStartOfNextDay($day);
        $gmv = (int)self::q(
            $db,
            "SELECT COALESCE(SUM(CAST(REPLACE(total_amount,'.','') AS UNSIGNED)),0)
             FROM orders
             WHERE status IN ('paid','shipped','received')
               AND created_at>=?
               AND created_at<?",
            [$dayStart, $dayEnd]
        )->fetchColumn();
        $issued = (int)self::q(
            $db,
            "SELECT COALESCE(SUM(planned_units),0) FROM voucher_lifecycle_intents
             WHERE state='released'
               AND created_at>=?
               AND created_at<?",
            [$dayStart, $dayEnd]
        )->fetchColumn();
        if ($issued > 0 && $gmv > 0) {
            // gmv is in cents already via REPLACE of decimal; 0.3% of yuan = gmv * 3 / 1000
            $priceBps = max(1, intdiv($gmv * 3 * 100, $issued)); // keep as bps of yuan*10000 approx
            // Clarified: price (yuan) = (gmv_yuan * 0.003) / units = (gmv_cents/100 * 0.003) / units
            // price_bps = price * 10000 = gmv_cents * 0.03 / units * 10000 / 100 wait:
            // price = gmv_cents * 3 / (1000 * 100 * units) = gmv_cents * 3 / (100000 * units)
            // price_bps = price * 10000 = gmv_cents * 3 / (10 * units)
            $priceBps = max(1, intdiv($gmv * 3, 10 * $issued));
        }
        self::q(
            $db,
            'INSERT INTO voucher_daily_prices(day_key,price_bps,network_gmv_cents,voucher_units_issued,actor_user_id)
             VALUES (?,?,?,?,?)',
            [$day, $priceBps, $gmv, $issued, $actor]
        );
        return [
            'day' => $day,
            'price' => self::formatPrice($priceBps),
            'price_bps' => $priceBps,
            'network_gmv_cents' => $gmv,
            'voucher_units_issued' => $issued,
        ];
    }

    public static function readDayPrice(PDO $db, ?string $day = null): array
    {
        $day = $day ?? self::today();
        $row = self::q($db, 'SELECT day_key, price_bps, network_gmv_cents, voucher_units_issued FROM voucher_daily_prices WHERE day_key=?', [$day])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $db->beginTransaction();
            try {
                $out = self::ensureDayPrice($db);
                $db->commit();
                return $out;
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }
        return [
            'day' => $row['day_key'],
            'price' => self::formatPrice((int)$row['price_bps']),
            'price_bps' => (int)$row['price_bps'],
            'network_gmv_cents' => (int)$row['network_gmv_cents'],
            'voucher_units_issued' => (int)$row['voucher_units_issued'],
        ];
    }

    /** Units needed to cover concessionCents at current daily price. */
    public static function unitsForConcession(int $concessionCents, int $priceBps): int
    {
        if ($concessionCents < 1) {
            return 0;
        }
        if ($priceBps < 1) {
            throw new InvalidArgumentException('INVALID_PRICE');
        }
        // value_cents of 1 unit = price_bps / 100  (price 1.00 => 100 cents)
        $unitCents = intdiv($priceBps, 100);
        if ($unitCents < 1) {
            $unitCents = 1;
        }
        return intdiv($concessionCents + $unitCents - 1, $unitCents);
    }

    /**
     * Destroy vouchers to cover 让利 (V1.1: 让利必须用消费券且 100% 销毁).
     * Returns destroyed units and cash offset cents.
     */
    public static function destroyForConcession(PDO $db, int $userId, int $actorId, string $eventKey, int $concessionCents): array
    {
        require_once __DIR__.'/EngagementCredit.php';
        if ($concessionCents < 1) {
            return ['destroyed_units' => 0, 'offset_cents' => 0, 'price' => null];
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        EngagementCredit::ensureVoucherAccount($db, $userId);
        $price = self::ensureDayPrice($db, $actorId);
        $need = self::unitsForConcession($concessionCents, $price['price_bps']);
        $voucher = self::q(
            $db,
            'SELECT id, balance_units FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC);
        $before = (int)$voucher['balance_units'];
        if ($before < $need) {
            throw new DomainException('INSUFFICIENT_VOUCHER_FOR_CONCESSION');
        }
        $after = $before - $need;
        self::q($db, 'UPDATE voucher_accounts SET balance_units=? WHERE id=?', [$after, $voucher['id']]);
        self::q(
            $db,
            'INSERT INTO voucher_redeem_events(account_id,actor_user_id,event_key,units,before_units,after_units)
             VALUES (?,?,?,?,?,?)',
            [$voucher['id'], $actorId, $eventKey, $need, $before, $after]
        );
        return [
            'destroyed_units' => $need,
            'offset_cents' => $concessionCents,
            'price' => $price['price'],
            'voucher_balance_units' => (string)$after,
        ];
    }
}
