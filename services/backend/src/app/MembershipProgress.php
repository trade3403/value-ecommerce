<?php
declare(strict_types=1);

namespace app;

use PDO;

/** V1.1 会员消费等级：按累计实付 GMV 刷新. */
final class MembershipProgress
{
    private const TIERS = [
        ['code' => 'normal', 'name' => '普通会员', 'threshold_cents' => 0, 'sort' => 1],
        ['code' => 'xi1', 'name' => '禧1会员', 'threshold_cents' => 100000, 'sort' => 2],
        ['code' => 'xi2', 'name' => '禧2会员', 'threshold_cents' => 500000, 'sort' => 3],
        ['code' => 'xi3', 'name' => '禧3会员', 'threshold_cents' => 500000, 'sort' => 4],
        ['code' => 'xi4', 'name' => '禧4会员', 'threshold_cents' => 500000, 'sort' => 5],
    ];

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureTiers(PDO $db, int $actor): void
    {
        foreach (self::TIERS as $tier) {
            $exists = self::q($db, 'SELECT id FROM membership_tiers WHERE tier_code=?', [$tier['code']])->fetchColumn();
            if ($exists !== false) {
                continue;
            }
            self::q(
                $db,
                "INSERT INTO membership_tiers(tier_code,tier_name,description,sort_order,status,actor_user_id)
                 VALUES (?,?,?,?, 'active',?)",
                [$tier['code'], $tier['name'], 'V1.1 cumulative GMV tier', $tier['sort'], $actor]
            );
        }
    }

    public static function refreshAfterPaidOrder(PDO $db, int $userId, int $actorId, string $orderAmount): array
    {
        $db->beginTransaction();
        try {
            self::ensureTiers($db, $actorId);
            $gmv = (int)self::q(
                $db,
                "SELECT COALESCE(SUM(CAST(REPLACE(total_amount,'.','') AS UNSIGNED)),0)
                 FROM orders WHERE buyer_id=? AND status IN ('paid','shipped','received')",
                [$userId]
            )->fetchColumn();
            $tier = self::TIERS[0];
            foreach (self::TIERS as $candidate) {
                if ($gmv >= $candidate['threshold_cents']) {
                    $tier = $candidate;
                }
            }
            $tierId = (int)self::q($db, 'SELECT id FROM membership_tiers WHERE tier_code=?', [$tier['code']])->fetchColumn();
            $key = 'paid_gmv_'.$userId;
            $existing = self::q($db, 'SELECT id FROM membership_records WHERE user_id=? AND record_key=? FOR UPDATE', [$userId, $key])->fetchColumn();
            if ($existing === false) {
                self::q(
                    $db,
                    "INSERT INTO membership_records(user_id,tier_id,record_key,source_kind,status,actor_user_id)
                     VALUES (?,?,?,'paid_gmv','active',?)",
                    [$userId, $tierId, $key, $actorId]
                );
            } else {
                self::q($db, "UPDATE membership_records SET tier_id=?, status='active', updated_at=UTC_TIMESTAMP() WHERE id=?", [$tierId, $existing]);
            }
            $db->commit();
            return [
                'tier_code' => $tier['code'],
                'tier_name' => $tier['name'],
                'cumulative_gmv_cents' => $gmv,
                'last_order_amount' => $orderAmount,
                'record_written' => true,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
