<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Ordinary-member gift foundations: consumption, identity status, invites. No real grants. */
final class MemberGiftFoundation
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function schemaReady(PDO $db): bool
    {
        $found = (int)self::q(
            $db,
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_name IN ('identity_verifications','invite_codes','referral_bindings','member_gift_configs')"
        )->fetchColumn();
        return $found === 4;
    }

    public static function requireSchema(PDO $db): void
    {
        if (!self::schemaReady($db)) {
            throw new RuntimeException('MEMBER_GIFT_SCHEMA_MISSING');
        }
    }

    public static function config(PDO $db): array
    {
        if (!self::schemaReady($db)) {
            return [
                'reward_kind' => 'contribution',
                'reward_units' => null,
                'enabled' => false,
                'grant_enabled' => false,
                'qualify_on' => 'pending',
                'refund_policy' => 'pending',
                'note' => '普通会员大礼包奖励内容和数量尚未确认，当前不发放。',
            ];
        }
        $row = self::q($db, 'SELECT reward_kind, reward_units, enabled, grant_enabled, qualify_on, refund_policy, updated_at FROM member_gift_configs WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'reward_kind' => (string)($row['reward_kind'] ?? 'contribution'),
            'reward_units' => ($row['reward_units'] ?? null) === null ? null : (string)$row['reward_units'],
            'enabled' => false,
            'grant_enabled' => false,
            'qualify_on' => (string)($row['qualify_on'] ?? 'pending'),
            'refund_policy' => (string)($row['refund_policy'] ?? 'pending'),
            'updated_at' => $row['updated_at'] ?? null,
            'note' => '普通会员大礼包奖励内容和数量尚未确认，当前不发放。',
        ];
    }

    public static function saveConfig(PDO $db, int $actor, string $kind, ?int $units, string $qualifyOn, string $refundPolicy): array
    {
        self::requireSchema($db);
        if (!in_array($kind, ['contribution', 'voucher'], true)) {
            throw new InvalidArgumentException('INVALID_KIND');
        }
        if ($units !== null && ($units < 1 || $units > 1000000000)) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        if (!in_array($qualifyOn, ['pending', 'paid', 'received'], true)) {
            throw new InvalidArgumentException('INVALID_QUALIFY');
        }
        if (!in_array($refundPolicy, ['pending', 'revoke', 'keep'], true)) {
            throw new InvalidArgumentException('INVALID_REFUND_POLICY');
        }
        self::q(
            $db,
            'UPDATE member_gift_configs
             SET reward_kind=?, reward_units=?, enabled=0, grant_enabled=0, qualify_on=?, refund_policy=?, actor_user_id=?
             WHERE id=1',
            [$kind, $units, $qualifyOn, $refundPolicy, $actor]
        );
        return self::config($db);
    }

    public static function realConsumptionCount(PDO $db, int $userId, string $qualifyOn = 'pending'): int
    {
        if ($userId < 1) {
            return 0;
        }
        if ($qualifyOn === 'received') {
            $sql = "SELECT COUNT(*) FROM orders
                    WHERE buyer_id=? AND archived_at IS NULL AND cancelled_at IS NULL
                      AND status='received'";
        } else {
            $sql = "SELECT COUNT(*) FROM orders
                    WHERE buyer_id=? AND archived_at IS NULL AND cancelled_at IS NULL
                      AND status NOT IN ('draft','cancelled','canceled')
                      AND (payment_status='paid' OR status IN ('paid','shipped','received'))";
        }
        return (int)self::q($db, $sql, [$userId])->fetchColumn();
    }

    public static function identityStatus(PDO $db, int $userId): array
    {
        if (!self::schemaReady($db) || $userId < 1) {
            return [
                'status' => 'unverified',
                'verified' => false,
                'collection_enabled' => false,
                'note' => '实名认证采集通道未开放，不收集身份证信息。',
            ];
        }
        $row = self::q($db, 'SELECT status, collection_enabled, submitted_at, reviewed_at, review_note FROM identity_verifications WHERE user_id=?', [$userId])->fetch(PDO::FETCH_ASSOC);
        $status = is_array($row) ? (string)$row['status'] : 'unverified';
        return [
            'status' => $status,
            'verified' => $status === 'verified',
            'collection_enabled' => false,
            'submitted_at' => $row['submitted_at'] ?? null,
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'review_note' => $row['review_note'] ?? null,
            'note' => '实名认证采集通道未开放，不收集身份证信息。',
        ];
    }

    public static function applyIdentity(PDO $db, int $userId): array
    {
        self::requireSchema($db);
        throw new DomainException('IDENTITY_COLLECTION_DISABLED');
    }

    public static function reviewIdentity(PDO $db, int $actor, int $userId, string $status, ?string $note): array
    {
        self::requireSchema($db);
        if ($userId < 1 || !in_array($status, ['verified', 'rejected', 'pending'], true)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $exists = self::q($db, 'SELECT id FROM users WHERE id=?', [$userId])->fetchColumn();
        if ($exists === false) {
            throw new RuntimeException('NOT_FOUND');
        }
        self::q(
            $db,
            'INSERT INTO identity_verifications(user_id, status, collection_enabled, submitted_at, reviewed_at, reviewer_user_id, review_note)
             VALUES (?,?,0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status), reviewed_at=VALUES(reviewed_at), reviewer_user_id=VALUES(reviewer_user_id), review_note=VALUES(review_note)',
            [$userId, $status, $actor, $note]
        );
        return self::identityStatus($db, $userId);
    }

    public static function listIdentity(PDO $db, int $page, int $size, string $status): array
    {
        self::requireSchema($db);
        $where = '';
        $args = [];
        if (in_array($status, ['unverified', 'pending', 'verified', 'rejected'], true)) {
            $where = ' WHERE v.status=?';
            $args[] = $status;
        }
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM identity_verifications v'.$where, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $items = self::q(
            $db,
            'SELECT CAST(v.user_id AS CHAR) AS user_id, v.status, v.submitted_at, v.reviewed_at, v.review_note, u.nickname
             FROM identity_verifications v JOIN users u ON u.id=v.user_id
             '.$where.'
             ORDER BY v.updated_at DESC, v.user_id DESC
             LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $items, 'page' => $page, 'page_size' => $size, 'total' => $total, 'collection_enabled' => false];
    }

    public static function ensureInviteCode(PDO $db, int $userId): string
    {
        self::requireSchema($db);
        $code = self::q($db, 'SELECT code FROM invite_codes WHERE user_id=?', [$userId])->fetchColumn();
        if (is_string($code) && $code !== '') {
            return $code;
        }
        for ($i = 0; $i < 8; $i++) {
            $candidate = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
            try {
                self::q($db, 'INSERT INTO invite_codes(user_id, code) VALUES (?,?)', [$userId, $candidate]);
                return $candidate;
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }

                $existing = self::q(
                    $db,
                    'SELECT code FROM invite_codes
                     WHERE user_id=? FOR UPDATE',
                    [$userId]
                )->fetchColumn();

                if (is_string($existing) && $existing !== '') {
                    return $existing;
                }
            }
        }
        throw new RuntimeException('INVITE_CODE_FAILED');
    }

    public static function inviteProfile(PDO $db, int $userId): array
    {
        $code = self::ensureInviteCode($db, $userId);
        $bound = self::q(
            $db,
            'SELECT CAST(inviter_user_id AS CHAR) AS inviter_user_id, invite_code, created_at FROM referral_bindings WHERE invitee_user_id=?',
            [$userId]
        )->fetch(PDO::FETCH_ASSOC) ?: null;
        return [
            'invite_code' => $code,
            'invite_path' => '/pages/member-gift/index?invite='.$code,
            'bound' => $bound,
        ];
    }

    public static function bindInvite(PDO $db, int $inviteeId, string $code): array
    {
        self::requireSchema($db);

        if ($db->inTransaction()) {
            throw new RuntimeException('TRANSACTION_ALREADY_ACTIVE');
        }

        $db->beginTransaction();

        try {
            // Serialize referral graph changes.
            $lock = self::q(
                $db,
                'SELECT id FROM member_gift_configs
                 WHERE id=1 FOR UPDATE'
            )->fetchColumn();

            if ($lock === false) {
                throw new RuntimeException('MEMBER_GIFT_CONFIG_MISSING');
            }

            $result = self::bindInviteLocked($db, $inviteeId, $code);

            $db->commit();
            return $result;

        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function bindInviteLocked(PDO $db, int $inviteeId, string $code): array
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9]{6,16}$/D', $code)) {
            throw new InvalidArgumentException('INVALID_CODE');
        }
        $inviter = self::q($db, 'SELECT user_id FROM invite_codes WHERE code=?', [$code])->fetchColumn();
        if ($inviter === false) {
            throw new DomainException('INVITE_NOT_FOUND');
        }
        $inviterId = (int)$inviter;
        if ($inviterId === $inviteeId) {
            throw new DomainException('SELF_INVITE');
        }
        $existing = self::q($db, 'SELECT inviter_user_id FROM referral_bindings WHERE invitee_user_id=?', [$inviteeId])->fetchColumn();
        if ($existing !== false) {
            if ((int)$existing === $inviterId) {
                return self::inviteProfile($db, $inviteeId);
            }
            throw new DomainException('ALREADY_BOUND');
        }
        if (self::wouldCycle($db, $inviteeId, $inviterId)) {
            throw new DomainException('INVITE_CYCLE');
        }
        try {
            self::q(
                $db,
                'INSERT INTO referral_bindings(invitee_user_id, inviter_user_id, invite_code) VALUES (?,?,?)',
                [$inviteeId, $inviterId, $code]
            );
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('ALREADY_BOUND');
            }
            throw $e;
        }
        return self::inviteProfile($db, $inviteeId);
    }

    public static function consumingInviteeCount(PDO $db, int $inviterId, string $qualifyOn = 'pending'): array
    {
        if (!self::schemaReady($db) || $inviterId < 1) {
            return ['invitee_count' => 0, 'consuming_invitee_count' => 0, 'invitees' => []];
        }
        $rows = self::q(
            $db,
            'SELECT CAST(invitee_user_id AS CHAR) AS user_id FROM referral_bindings WHERE inviter_user_id=? ORDER BY created_at DESC, invitee_user_id DESC',
            [$inviterId]
        )->fetchAll(PDO::FETCH_ASSOC);
        $consuming = [];
        foreach ($rows as $row) {
            $uid = (int)$row['user_id'];
            if ($uid === $inviterId) {
                continue;
            }
            if (self::realConsumptionCount($db, $uid, $qualifyOn) > 0) {
                $consuming[$uid] = true;
            }
        }
        return [
            'invitee_count' => count($rows),
            'consuming_invitee_count' => count($consuming),
            'invitees' => array_map(static fn ($id) => ['user_id' => (string)$id, 'consumed' => isset($consuming[(int)$id])], array_column($rows, 'user_id')),
        ];
    }

    public static function evaluate(PDO $db, int $userId): array
    {
        $cfg = self::config($db);
        $qualifyOn = $cfg['qualify_on'];
        $orders = self::realConsumptionCount($db, $userId, $qualifyOn === 'received' ? 'received' : 'pending');
        $identity = self::identityStatus($db, $userId);
        $share = self::consumingInviteeCount($db, $userId, $qualifyOn === 'received' ? 'received' : 'pending');
        $consumptionDone = $orders > 0;
        $identityDone = $identity['verified'] === true;
        $shareDone = $share['consuming_invitee_count'] >= 3;
        $conditionsMet = $consumptionDone && $identityDone && $shareDone;
        return [
            'grant_enabled' => false,
            'claim_enabled' => false,
            'config' => $cfg,
            'conditions' => [
                'any_consumption' => [
                    'required' => true,
                    'done' => $consumptionDone,
                    'observed_orders' => $orders,
                    'qualify_on' => $qualifyOn,
                    'rule_confirmed' => $qualifyOn !== 'pending',
                    'note' => '草稿订单不计为真实消费。支付成功或收货完成作为达标时点仍待确认。',
                ],
                'real_name' => [
                    'required' => true,
                    'done' => $identityDone,
                    'status' => $identity['status'],
                    'collection_enabled' => false,
                    'note' => $identity['note'],
                ],
                'share_three_consumers' => [
                    'required' => true,
                    'done' => $shareDone,
                    'invitee_count' => $share['invitee_count'],
                    'consuming_invitee_count' => $share['consuming_invitee_count'],
                    'target' => 3,
                    'note' => '按不同被邀请用户统计真实消费人数。点击分享和仅注册不计。',
                ],
            ],
            'conditions_met' => $conditionsMet,
            'eligible' => false,
            'blocked_reason' => $conditionsMet
                ? '三个条件已观察到，但奖励内容和发放门禁未确认，当前不发放。'
                : '须同时满足任意消费、实名认证和分享 3 人消费。',
        ];
    }

    private static function wouldCycle(PDO $db, int $inviteeId, int $inviterId): bool
    {
        $seen = [];
        $current = $inviterId;
        for ($i = 0; $i < 32; $i++) {
            if ($current === $inviteeId) {
                return true;
            }
            if (isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $next = self::q($db, 'SELECT inviter_user_id FROM referral_bindings WHERE invitee_user_id=?', [$current])->fetchColumn();
            if ($next === false) {
                return false;
            }
            $current = (int)$next;
        }
        return true;
    }
}
