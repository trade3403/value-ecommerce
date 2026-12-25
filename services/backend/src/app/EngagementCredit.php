<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__.'/EngagementConfig.php';

/**
 * Applies V1.1 消费值 grants from saved configs.
 * Concession: 让利金额 × 用户1:10 / 商家1:2. Task/video/gift use configured units.
 */
final class EngagementCredit
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function enabled(): bool
    {
        return getenv('CONSUMER_ENGAGEMENT_CREDIT_ENABLED') !== '0';
    }

    public static function ensureUserAccount(PDO $db, int $userId): void
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('INVALID_USER');
        }
        self::q(
            $db,
            'INSERT INTO contribution_accounts(user_id,merchant_id,balance_units,revision)
             SELECT ?, NULL, 0, 0 FROM DUAL
             WHERE NOT EXISTS (
               SELECT 1 FROM contribution_accounts WHERE user_id=? AND merchant_id IS NULL
             )',
            [$userId, $userId]
        );
    }

    public static function ensureMerchantAccount(PDO $db, int $merchantId): void
    {
        if ($merchantId < 1) {
            throw new InvalidArgumentException('INVALID_MERCHANT');
        }
        self::q(
            $db,
            'INSERT INTO contribution_accounts(user_id,merchant_id,balance_units,revision)
             SELECT NULL, ?, 0, 0 FROM DUAL
             WHERE NOT EXISTS (
               SELECT 1 FROM contribution_accounts WHERE merchant_id=? AND user_id IS NULL
             )',
            [$merchantId, $merchantId]
        );
    }

    public static function ensureVoucherAccount(PDO $db, int $userId): void
    {
        self::q(
            $db,
            'INSERT INTO voucher_accounts(user_id,merchant_id,balance_units)
             SELECT ?, NULL, 0 FROM DUAL
             WHERE NOT EXISTS (
               SELECT 1 FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL
             )',
            [$userId, $userId]
        );
    }

    /** Money "1000.00" + rate_bps 1000 (10%) => concession cents 10000 (=100.00). */
    public static function concessionCents(string $amount, int $rateBps): int
    {
        if (!preg_match('/^([0-9]{1,12})\.([0-9]{2})$/D', $amount, $m)) {
            throw new InvalidArgumentException('INVALID_AMOUNT');
        }
        if ($rateBps < 1 || $rateBps > EngagementConfig::MAX_RATE_BPS) {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        $orderCents = ((int)$m[1] * 100) + (int)$m[2];
        return intdiv($orderCents * $rateBps, 10000);
    }

    /** V1.1 example: 让利 100 元 => 用户 1000、商家 200 消费值；1 元让利 = 10/2 消费值单位。 */
    public static function unitsFromConcessionCents(int $concessionCents, int $multiplier): int
    {
        if ($concessionCents < 1 || $multiplier < 1) {
            return 0;
        }
        return intdiv($concessionCents * $multiplier, 100);
    }

    public static function creditConcessionForOrder(PDO $db, int $merchantId, int $buyerId, int $actorId, string $orderPublicId, string $amount): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        require_once __DIR__.'/EngagementConfig.php';
        require_once __DIR__.'/ContributionLedger.php';
        $rate = self::q($db, 'SELECT rate_bps FROM merchant_concession_rates WHERE merchant_id=?', [$merchantId])->fetchColumn();
        if ($rate === false) {
            return ['credited' => false, 'reason' => 'RATE_NOT_CONFIGURED'];
        }
        $rateBps = (int)$rate;
        $concessionCents = self::concessionCents($amount, $rateBps);
        if ($concessionCents < 1) {
            return ['credited' => false, 'reason' => 'CONCESSION_TOO_SMALL'];
        }
        $userUnits = self::unitsFromConcessionCents($concessionCents, 10);
        $merchantUnits = self::unitsFromConcessionCents($concessionCents, 2);
        if ($userUnits < 1 && $merchantUnits < 1) {
            return ['credited' => false, 'reason' => 'UNITS_TOO_SMALL'];
        }
        $suffix = substr(hash('sha256', $orderPublicId), 0, 24);
        self::ensureUserAccount($db, $buyerId);
        self::ensureMerchantAccount($db, $merchantId);
        $user = $userUnits > 0
            ? ContributionLedger::post($db, 'user', $buyerId, $actorId, 'conc_u_'.$suffix, $userUnits)
            : null;
        $merchant = $merchantUnits > 0
            ? ContributionLedger::post($db, 'merchant', $merchantId, $actorId, 'conc_m_'.$suffix, $merchantUnits)
            : null;
        return [
            'credited' => true,
            'rate_bps' => $rateBps,
            'concession_cents' => $concessionCents,
            'user_units' => (string)$userUnits,
            'merchant_units' => (string)$merchantUnits,
            'user' => $user,
            'merchant' => $merchant,
            'credit_executable' => true,
        ];
    }

    public static function creditTaskReward(PDO $db, int $userId, int $actorId, string $taskId, string $submissionId): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        require_once __DIR__.'/ContributionLedger.php';
        $reward = self::q($db, 'SELECT reward_units FROM task_reward_configs WHERE task_id=CAST(? AS UNSIGNED)', [$taskId])->fetchColumn();
        if ($reward === false || (int)$reward < 1) {
            return ['credited' => false, 'reason' => 'REWARD_NOT_CONFIGURED'];
        }
        $units = (int)$reward;
        self::ensureUserAccount($db, $userId);
        $result = ContributionLedger::post(
            $db,
            'user',
            $userId,
            $actorId,
            self::ledgerEvent('task_', $submissionId),
            $units
        );
        return ['credited' => true, 'reward_units' => (string)$units, 'entry' => $result, 'credit_executable' => true];
    }

    private static function ledgerEvent(string $prefix, string $key): string
    {
        $event = $prefix.$key;
        return strlen($event) <= 80 ? $event : $prefix.substr(hash('sha256', $key), 0, 60);
    }

    public static function claimRewardVideo(PDO $db, int $userId, int $actorId, string $videoKey, string $eventKey, int $watchSeconds): array
    {
        if (!self::enabled()) {
            throw new DomainException('CREDIT_DISABLED');
        }
        require_once __DIR__.'/EngagementConfig.php';
        require_once __DIR__.'/ContributionLedger.php';
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $videoKey) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if ($watchSeconds < 1 || $watchSeconds > EngagementConfig::MAX_WATCH_SECONDS) {
            throw new InvalidArgumentException('INVALID_WATCH');
        }
        $rule = EngagementConfig::readRewardVideo($db);
        if (!$rule['configured']) {
            throw new DomainException('RULE_NOT_CONFIGURED');
        }
        if ($watchSeconds < (int)$rule['min_watch_seconds']) {
            throw new DomainException('WATCH_TOO_SHORT');
        }
        require_once __DIR__.'/RewardVideoCatalog.php';
        // Platform-uploaded published clip required; no third-party ad SDK callback.
        RewardVideoCatalog::requirePublished($db, $videoKey);
        $reward = (int)$rule['reward_units'];
        $cap = (int)$rule['daily_cap_units'];
        if ($reward < 1) {
            throw new DomainException('RULE_NOT_CONFIGURED');
        }
        $day = gmdate('Y-m-d');
        $claimId = null;
        $used = 0;
        $db->beginTransaction();
        try {
            RewardVideoCatalog::requirePublished($db, $videoKey);
            $used = (int)self::q(
                $db,
                'SELECT COALESCE(SUM(reward_units),0) FROM reward_video_claims WHERE user_id=? AND claim_day=? FOR UPDATE',
                [$userId, $day]
            )->fetchColumn();
            if ($used + $reward > $cap) {
                throw new DomainException('DAILY_CAP');
            }
            $prior = self::q(
                $db,
                'SELECT id, reward_units FROM reward_video_claims WHERE user_id=? AND event_key=? FOR UPDATE',
                [$userId, $eventKey]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                $db->commit();
                self::ensureUserAccount($db, $userId);
                $entry = ContributionLedger::post(
                    $db,
                    'user',
                    $userId,
                    $actorId,
                    self::ledgerEvent('rv_', $eventKey),
                    (int)$prior['reward_units']
                );
                return [
                    'credited' => true,
                    'reward_units' => (string)$prior['reward_units'],
                    'daily_used' => (string)$used,
                    'daily_cap_units' => (string)$cap,
                    'entry' => $entry,
                    'credit_executable' => true,
                    'replayed' => true,
                ];
            }
            self::q(
                $db,
                'INSERT INTO reward_video_claims(user_id,actor_user_id,video_key,event_key,watch_seconds,reward_units,claim_day)
                 VALUES (?,?,?,?,?,?,?)',
                [$userId, $actorId, $videoKey, $eventKey, $watchSeconds, $reward, $day]
            );
            $claimId = (int)$db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            throw $e;
        }
        self::ensureUserAccount($db, $userId);
        try {
            $entry = ContributionLedger::post($db, 'user', $userId, $actorId, self::ledgerEvent('rv_', $eventKey), $reward);
        } catch (\Throwable $e) {
            if ($claimId !== null) {
                self::q($db, 'DELETE FROM reward_video_claims WHERE id=?', [$claimId]);
            }
            throw $e;
        }
        return [
            'credited' => true,
            'reward_units' => (string)$reward,
            'daily_used' => (string)($used + $reward),
            'daily_cap_units' => (string)$cap,
            'entry' => $entry,
            'credit_executable' => true,
            'replayed' => false,
        ];
    }

    private static function giftRewardKind(array $gift): string
    {
        $kind = (string)($gift['reward_kind'] ?? 'contribution');
        return $kind === 'voucher' ? 'voucher' : 'contribution';
    }

    private static function giftRewardLabel(string $kind): string
    {
        return $kind === 'voucher' ? '消费券' : '消费值';
    }

    public static function listGifts(PDO $db, int $userId): array
    {
        $rows = self::q(
            $db,
            "SELECT CAST(g.id AS CHAR) AS id, g.gift_key, g.title, g.description,
                    CAST(g.reward_units AS CHAR) AS reward_units, g.reward_kind, g.state,
                    CASE WHEN c.id IS NULL THEN 0 ELSE 1 END AS claimed
             FROM gift_packages g
             LEFT JOIN gift_claims c ON c.gift_id=g.id AND c.user_id=?
             WHERE g.state='published'
             ORDER BY g.id"
            , [$userId]
        )->fetchAll();
        foreach ($rows as &$row) {
            $kind = self::giftRewardKind($row);
            $label = self::giftRewardLabel($kind);
            $row['reward_kind'] = $kind;
            $row['reward_kind_label'] = $label;
            $row['claimed'] = ((int)$row['claimed']) === 1;
            $row['claim_enabled'] = !$row['claimed'] && self::enabled();
            $row['available'] = $row['claim_enabled'];
            $row['title_display'] = $row['title'];
            $row['subtitle'] = '奖励'.$label.' '.$row['reward_units'];
            $row['physical'] = false;
            $contents = [$label.' '.$row['reward_units']];
            if (is_string($row['description'] ?? null) && $row['description'] !== '') {
                $contents[] = (string)$row['description'];
            }
            $row['contents'] = $contents;
            $row['eligibility'] = $row['claimed'] ? '已领取' : '登录用户可领一次';
            $row['claim_label'] = $row['claimed'] ? '已领取' : (self::enabled() ? '领取' : '领取未开放');
            $row['claim_blocked_reason'] = $row['claimed']
                ? '该礼包已领取'
                : (self::enabled() ? null : '数字权益入账已关闭');
            $row['art'] = 'static/gifts/gift-red.svg';
            $row['category'] = 'all';
            $row['fulfillment_status'] = 'digital_only';
        }
        unset($row);
        return [
            'query_ok' => true,
            'items' => $rows,
            'claim_enabled' => self::enabled(),
            'note' => self::enabled()
                ? '礼包领取后发放消费值或消费券。'
                : '礼包领取暂未开放。',
        ];
    }

    public static function claimGift(PDO $db, int $userId, int $actorId, string $giftId, string $eventKey): array
    {
        if (!self::enabled()) {
            throw new DomainException('CREDIT_DISABLED');
        }
        require_once __DIR__.'/ContributionLedger.php';
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $giftId) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $claimId = null;
        $units = 0;
        $giftRow = null;
        $db->beginTransaction();
        try {
            $gift = self::q(
                $db,
                "SELECT id, reward_units, reward_kind, title, description
                 FROM gift_packages WHERE id=CAST(? AS UNSIGNED) AND state='published' FOR UPDATE",
                [$giftId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$gift) {
                throw new DomainException('NOT_FOUND');
            }
            $prior = self::q(
                $db,
                'SELECT id, reward_units, event_key FROM gift_claims WHERE gift_id=? AND user_id=? FOR UPDATE',
                [$gift['id'], $userId]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                $db->commit();
                return self::deliverGiftReward(
                    $db,
                    $userId,
                    $actorId,
                    $gift,
                    (int)$prior['reward_units'],
                    (string)$prior['event_key'],
                    true,
                    null
                );
            }
            $units = (int)$gift['reward_units'];
            if ($units < 1) {
                throw new DomainException('RULE_NOT_CONFIGURED');
            }
            self::q(
                $db,
                'INSERT INTO gift_claims(gift_id,user_id,actor_user_id,event_key,reward_units) VALUES (?,?,?,?,?)',
                [$gift['id'], $userId, $actorId, $eventKey, $units]
            );
            $claimId = (int)$db->lastInsertId();
            $giftRow = $gift;
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            throw $e;
        }
        try {
            return self::deliverGiftReward($db, $userId, $actorId, $giftRow, $units, $eventKey, false, $claimId);
        } catch (\Throwable $e) {
            if ($claimId !== null) {
                self::q($db, 'DELETE FROM gift_claims WHERE id=?', [$claimId]);
            }
            throw $e;
        }
    }

    private static function deliverGiftReward(
        PDO $db,
        int $userId,
        int $actorId,
        array $gift,
        int $units,
        string $eventKey,
        bool $replayed,
        ?int $claimId
    ): array {
        $kind = self::giftRewardKind($gift);
        if ($kind === 'voucher') {
            $entry = self::creditGiftVoucher($db, $userId, $actorId, $eventKey, $units);
            return self::giftClaimShape($gift, $units, $kind, $entry, $replayed);
        }
        self::ensureUserAccount($db, $userId);
        try {
            $entry = ContributionLedger::post(
                $db,
                'user',
                $userId,
                $actorId,
                self::ledgerEvent('gift_', $eventKey),
                $units
            );
        } catch (\Throwable $e) {
            if ($claimId !== null) {
                self::q($db, 'DELETE FROM gift_claims WHERE id=?', [$claimId]);
            }
            throw $e;
        }
        return self::giftClaimShape($gift, $units, $kind, $entry, $replayed);
    }

    /** Direct voucher grant for digital gifts (admin-published units). */
    private static function creditGiftVoucher(PDO $db, int $userId, int $actorId, string $eventKey, int $units): array
    {
        self::ensureVoucherAccount($db, $userId);
        $ledgerKey = self::ledgerEvent('gift_v_', $eventKey);
        $db->beginTransaction();
        try {
            $voucher = self::q(
                $db,
                'SELECT id, balance_units FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$voucher) {
                throw new DomainException('ACCOUNT_NOT_FOUND');
            }
            $prior = self::q(
                $db,
                'SELECT planned_units, state FROM voucher_lifecycle_intents
                 WHERE account_id=? AND event_key=? FOR UPDATE',
                [$voucher['id'], $ledgerKey]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ((int)$prior['planned_units'] !== $units) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                $db->commit();
                return [
                    'kind' => 'voucher',
                    'units' => (string)$prior['planned_units'],
                    'voucher_balance_units' => (string)$voucher['balance_units'],
                    'replayed' => true,
                ];
            }
            $before = (int)$voucher['balance_units'];
            $after = $before + $units;
            self::q($db, 'UPDATE voucher_accounts SET balance_units=? WHERE id=?', [$after, $voucher['id']]);
            self::q(
                $db,
                'INSERT INTO voucher_lifecycle_intents(account_id,batch_id,event_key,actor_user_id,event_kind,planned_units,state)
                 VALUES (?,NULL,?,?,?,?,"released")',
                [$voucher['id'], $ledgerKey, $actorId, 'gift_grant', $units]
            );
            $db->commit();
            return [
                'kind' => 'voucher',
                'units' => (string)$units,
                'voucher_balance_units' => (string)$after,
                'replayed' => false,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function giftClaimShape(array $gift, int $units, string $kind, array $entry, bool $replayed): array
    {
        $label = self::giftRewardLabel($kind);
        return [
            'credited' => true,
            'gift_id' => (string)$gift['id'],
            'title' => $gift['title'],
            'reward_kind' => $kind,
            'reward_kind_label' => $label,
            'reward_units' => (string)$units,
            'entry' => $entry,
            'credit_executable' => true,
            'replayed' => $replayed,
            'physical' => false,
            'product_sku_id' => null,
            'fulfillment_note' => null,
            'fulfillment_status' => 'digital_only',
            'fulfillment_message' => '已发放'.$label.' '.$units.'；礼包为数字权益，无实物发货。',
        ];
    }

    /**
     * V1.1 公式一 bootstrap：首日消费券价格按 1.00；消费券=消费值×0.15%÷价格。
     * Releases into voucher_accounts; does not offset cash orders.
     */
    public static function releaseVoucher(PDO $db, int $userId, int $actorId, string $eventKey): array
    {
        if (!self::enabled()) {
            throw new DomainException('CREDIT_DISABLED');
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        self::ensureUserAccount($db, $userId);
        self::ensureVoucherAccount($db, $userId);
        $db->beginTransaction();
        try {
            $prior = self::q(
                $db,
                'SELECT i.planned_units, a.balance_units
                 FROM voucher_lifecycle_intents i
                 JOIN voucher_accounts a ON a.id=i.account_id
                 WHERE a.user_id=? AND a.merchant_id IS NULL AND i.event_key=? FOR UPDATE',
                [$userId, $eventKey]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                $db->commit();
                return [
                    'released' => true,
                    'units' => (string)$prior['planned_units'],
                    'voucher_balance_units' => (string)$prior['balance_units'],
                    'price_bootstrap' => '1.00',
                    'formula' => 'voucher = contribution * 0.15% / 1.00',
                    'cash_offset_enabled' => false,
                    'redeemable' => (int)$prior['balance_units'] > 0,
                    'replayed' => true,
                ];
            }
            $contrib = self::q(
                $db,
                'SELECT id, balance_units FROM contribution_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$contrib) {
                throw new DomainException('ACCOUNT_NOT_FOUND');
            }
            $balance = (int)$contrib['balance_units'];
            // V1.1 公式一：首日价格 1.00；消费券 = 消费值 × 0.15% ÷ 价格
            $units = intdiv($balance * 15, 10000);
            if ($units < 1) {
                throw new DomainException('NOTHING_TO_RELEASE');
            }
            $voucher = self::q(
                $db,
                'SELECT id, balance_units FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            $before = (int)$voucher['balance_units'];
            $after = $before + $units;
            self::q($db, 'UPDATE voucher_accounts SET balance_units=? WHERE id=?', [$after, $voucher['id']]);
            self::q(
                $db,
                'INSERT INTO voucher_lifecycle_intents(account_id,batch_id,event_key,actor_user_id,event_kind,planned_units,state)
                 VALUES (?,NULL,?,?,?,?,"released")',
                [$voucher['id'], $eventKey, $actorId, 'release', $units]
            );
            $db->commit();
            return [
                'released' => true,
                'units' => (string)$units,
                'voucher_balance_units' => (string)$after,
                'price_bootstrap' => '1.00',
                'formula' => 'voucher = contribution * 0.15% / 1.00',
                'cash_offset_enabled' => false,
                'redeemable' => $after > 0,
                'replayed' => false,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** 核销/销毁消费券单位；不抵现金订单。 */
    public static function redeemVoucher(PDO $db, int $userId, int $actorId, string $eventKey, int $units): array
    {
        if (!self::enabled()) {
            throw new DomainException('CREDIT_DISABLED');
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey) || $units < 1) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        self::ensureVoucherAccount($db, $userId);
        $db->beginTransaction();
        try {
            $prior = self::q(
                $db,
                'SELECT units, before_units, after_units FROM voucher_redeem_events
                 WHERE account_id=(SELECT id FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL)
                   AND event_key=? FOR UPDATE',
                [$userId, $eventKey]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ((int)$prior['units'] !== $units) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                $db->commit();
                return [
                    'redeemed' => true,
                    'units' => (string)$prior['units'],
                    'before_units' => (string)$prior['before_units'],
                    'after_units' => (string)$prior['after_units'],
                    'cash_offset_enabled' => false,
                    'note' => '消费券已核销销毁；下单抵现金尚未开放。',
                    'replayed' => true,
                ];
            }
            $voucher = self::q(
                $db,
                'SELECT id, balance_units FROM voucher_accounts WHERE user_id=? AND merchant_id IS NULL FOR UPDATE',
                [$userId]
            )->fetch(PDO::FETCH_ASSOC);
            $before = (int)$voucher['balance_units'];
            if ($before < $units) {
                throw new DomainException('INSUFFICIENT_VOUCHER');
            }
            $after = $before - $units;
            self::q($db, 'UPDATE voucher_accounts SET balance_units=? WHERE id=?', [$after, $voucher['id']]);
            self::q(
                $db,
                'INSERT INTO voucher_redeem_events(account_id,actor_user_id,event_key,units,before_units,after_units)
                 VALUES (?,?,?,?,?,?)',
                [$voucher['id'], $actorId, $eventKey, $units, $before, $after]
            );
            $db->commit();
            return [
                'redeemed' => true,
                'units' => (string)$units,
                'before_units' => (string)$before,
                'after_units' => (string)$after,
                'cash_offset_enabled' => false,
                'note' => '消费券已核销销毁；下单抵现金尚未开放。',
                'replayed' => false,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            throw $e;
        }
    }
}
