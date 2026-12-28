<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__.'/EngagementConfig.php';
require_once __DIR__.'/BeijingTime.php';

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

    /** Unconfirmed free-claim gifts must not grant. Historical claims stay replayable. */
    public static function giftGrantEnabled(): bool
    {
        return false;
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
        $day = BeijingTime::today();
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

    private static function customerGiftDescription(mixed $description): ?string
    {
        if (!is_string($description)) {
            return null;
        }
        $text = trim($description);
        if ($text === '') {
            return null;
        }
        if (preg_match('/临时定论|18765|仅数字权益/u', $text) === 1) {
            return '礼包规则待确认。';
        }
        return $text;
    }

    public static function listGifts(PDO $db, int $userId): array
    {
        $rows = self::q(
            $db,
            "SELECT CAST(g.id AS CHAR) AS id, g.gift_key, g.title, g.description, g.cover_object_key,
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
            $grantOpen = self::giftGrantEnabled() && self::enabled();
            $row['claim_enabled'] = !$row['claimed'] && $grantOpen;
            $row['available'] = $row['claim_enabled'];
            $row['title_display'] = $row['title'];
            $row['subtitle'] = '奖励'.$label.' '.$row['reward_units'];
            $row['physical'] = false;
            $contents = [$label.' '.$row['reward_units']];
            $customerDescription = self::customerGiftDescription($row['description'] ?? null);
            $row['description'] = $customerDescription;
            if ($customerDescription !== null) {
                $contents[] = $customerDescription;
            }
            $row['contents'] = $contents;
            $row['eligibility'] = $row['claimed']
                ? '已领取'
                : ($grantOpen
                    ? ($userId > 0 ? '登录用户可领一次' : '登录后可领一次')
                    : '礼包奖励规则待确认，暂不可领取');
            $row['claim_label'] = $row['claimed'] ? '已领取' : ($grantOpen ? '领取' : '领取未开放');
            $row['claim_blocked_reason'] = $row['claimed']
                ? '该礼包已领取'
                : ($grantOpen ? null : '礼包奖励规则待确认，暂不可领取');
            $cover = is_string($row['cover_object_key'] ?? null) ? $row['cover_object_key'] : '';
            $row['cover_url'] = preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $cover) === 1
                ? '/api/app/v1/gifts/'.$row['id'].'/image'
                : null;
            $row['art'] = $row['cover_url'] ?: ($kind === 'voucher' ? 'static/gifts/gift-cream.svg' : 'static/gifts/gift-red.svg');
            unset($row['cover_object_key']);
            $row['category'] = 'all';
            $row['fulfillment_status'] = 'digital_only';
        }
        unset($row);
        return [
            'query_ok' => true,
            'items' => $rows,
            'claim_enabled' => self::giftGrantEnabled() && self::enabled(),
            'note' => '礼包奖励规则尚未确认，当前不开放领取。历史领取记录仍可查询。',
        ];
    }

    public static function giftDetail(PDO $db, int $userId, string $giftId): ?array
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $giftId)) {
            return null;
        }
        $row = self::q(
            $db,
            "SELECT CAST(g.id AS CHAR) AS id, g.gift_key, g.title, g.description, g.cover_object_key,
                    CAST(g.reward_units AS CHAR) AS reward_units, g.reward_kind, g.state,
                    CASE WHEN c.id IS NULL THEN 0 ELSE 1 END AS claimed
             FROM gift_packages g
             LEFT JOIN gift_claims c ON c.gift_id=g.id AND c.user_id=?
             WHERE g.id=CAST(? AS UNSIGNED) AND g.state IN ('published','archived')",
            [$userId, $giftId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $kind = self::giftRewardKind($row);
        $label = self::giftRewardLabel($kind);
        $row['reward_kind'] = $kind;
        $row['reward_kind_label'] = $label;
        $row['claimed'] = ((int)$row['claimed']) === 1;
        $archived = ((string)$row['state']) === 'archived';
        $grantOpen = self::giftGrantEnabled() && self::enabled();
        $row['claim_enabled'] = !$archived && !$row['claimed'] && $grantOpen;
        $row['available'] = $row['claim_enabled'];
        $row['title_display'] = $row['title'];
        $row['subtitle'] = '奖励'.$label.' '.$row['reward_units'];
        $row['physical'] = false;
        $contents = [$label.' '.$row['reward_units']];
        $customerDescription = self::customerGiftDescription($row['description'] ?? null);
        $row['description'] = $customerDescription;
        if ($customerDescription !== null) {
            $contents[] = $customerDescription;
        }
        $row['contents'] = $contents;
        if ($archived) {
            $row['eligibility'] = '已下架';
            $row['claim_label'] = '已下架';
            $row['claim_blocked_reason'] = '该礼包已下架';
        } else {
            $row['eligibility'] = $row['claimed']
                ? '已领取'
                : ($grantOpen
                    ? ($userId > 0 ? '登录用户可领一次' : '登录后可领一次')
                    : '礼包奖励规则待确认，暂不可领取');
            $row['claim_label'] = $row['claimed'] ? '已领取' : ($grantOpen ? '领取' : '领取未开放');
            $row['claim_blocked_reason'] = $row['claimed']
                ? '该礼包已领取'
                : ($grantOpen ? null : '礼包奖励规则待确认，暂不可领取');
        }
        $cover = is_string($row['cover_object_key'] ?? null) ? $row['cover_object_key'] : '';
        $published = ((string)$row['state']) === 'published';
        $row['cover_url'] = $published && preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $cover) === 1
            ? '/api/app/v1/gifts/'.$row['id'].'/image'
            : null;
        $row['art'] = $row['cover_url'] ?: ($kind === 'voucher' ? 'static/gifts/gift-cream.svg' : 'static/gifts/gift-red.svg');
        unset($row['cover_object_key']);
        $row['category'] = 'all';
        $row['fulfillment_status'] = 'digital_only';
        return $row;
    }

    public static function listGiftRecords(PDO $db, int $userId, int $page, int $size, string $status): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('INVALID_USER');
        }
        if ($page < 1) {
            $page = 1;
        }
        if ($size < 1) {
            $size = 10;
        }
        if ($size > 100) {
            $size = 100;
        }
        if ($status !== 'claimed') {
            $status = 'all';
        }
        $total = (int)self::q(
            $db,
            'SELECT COUNT(*) FROM gift_claims WHERE user_id=?',
            [$userId]
        )->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(c.id AS CHAR) AS id, CAST(c.gift_id AS CHAR) AS gift_id,
                    COALESCE(NULLIF(c.title_snapshot, \'\'), g.title) AS title,
                    COALESCE(NULLIF(c.reward_kind, \'\'), g.reward_kind) AS reward_kind,
                    CAST(c.reward_units AS CHAR) AS reward_units, c.created_at
             FROM gift_claims c
             JOIN gift_packages g ON g.id=c.gift_id
             WHERE c.user_id=?
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT '.$size.' OFFSET '.$offset,
            [$userId]
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $kind = ((string)($row['reward_kind'] ?? '')) === 'voucher' ? 'voucher' : 'contribution';
            $label = self::giftRewardLabel($kind);
            $items[] = [
                'id' => $row['id'],
                'gift_id' => $row['gift_id'],
                'title' => $row['title'],
                'reward_kind' => $kind,
                'reward_kind_label' => $label,
                'reward_units' => $row['reward_units'],
                'status_label' => '已领取',
                'status_tone' => 'claimed',
                'created_at' => $row['created_at'],
                'created_at_label' => $row['created_at'],
                'note' => '已发放'.$label.' '.$row['reward_units'],
                'detail' => [
                    'path' => '/pages/gift-detail/index?id='.rawurlencode((string)$row['gift_id']),
                ],
            ];
        }
        return [
            'query_ok' => true,
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'page_size' => $size,
            'has_more' => ($offset + count($items)) < $total,
            'filters' => [
                ['id' => 'all', 'label' => '全部'],
                ['id' => 'claimed', 'label' => '已领取'],
            ],
            'active_filter' => $status,
            'empty' => $total === 0
                ? ['title' => '暂无礼包记录', 'description' => '领取成功后将显示在此']
                : null,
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
                "SELECT id, reward_units, reward_kind, title, description, state
                 FROM gift_packages WHERE id=CAST(? AS UNSIGNED) AND state IN ('published','archived') FOR UPDATE",
                [$giftId]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$gift) {
                throw new DomainException('NOT_FOUND');
            }
            $prior = self::q(
                $db,
                'SELECT id, reward_units, event_key, reward_kind, title_snapshot FROM gift_claims WHERE gift_id=? AND user_id=? FOR UPDATE',
                [$gift['id'], $userId]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                $db->commit();
                $replayGift = $gift;
                if (is_string($prior['title_snapshot'] ?? null) && $prior['title_snapshot'] !== '') {
                    $replayGift['title'] = $prior['title_snapshot'];
                }
                if (in_array((string)($prior['reward_kind'] ?? ''), ['contribution', 'voucher'], true)) {
                    $replayGift['reward_kind'] = $prior['reward_kind'];
                }
                return self::deliverGiftReward(
                    $db,
                    $userId,
                    $actorId,
                    $replayGift,
                    (int)$prior['reward_units'],
                    (string)$prior['event_key'],
                    true,
                    null
                );
            }
            if (((string)($gift['state'] ?? '')) !== 'published') {
                throw new DomainException('NOT_FOUND');
            }
            if (!self::giftGrantEnabled()) {
                throw new DomainException('RULE_NOT_CONFIGURED');
            }
            $units = (int)$gift['reward_units'];
            if ($units < 1) {
                throw new DomainException('RULE_NOT_CONFIGURED');
            }
            $claimKind = self::giftRewardKind($gift);
            self::q(
                $db,
                'INSERT INTO gift_claims(gift_id,user_id,actor_user_id,event_key,reward_units,reward_kind,title_snapshot) VALUES (?,?,?,?,?,?,?)',
                [$gift['id'], $userId, $actorId, $eventKey, $units, $claimKind, (string)$gift['title']]
            );
            $claimId = (int)$db->lastInsertId();
            $giftRow = $gift;
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                $gift = self::q(
                    $db,
                    "SELECT id, reward_units, reward_kind, title, description
                     FROM gift_packages WHERE id=CAST(? AS UNSIGNED) AND state IN ('published','archived')",
                    [$giftId]
                )->fetch(PDO::FETCH_ASSOC);
                $prior = $gift ? self::q(
                    $db,
                    'SELECT id, reward_units, event_key, reward_kind, title_snapshot FROM gift_claims WHERE gift_id=? AND user_id=?',
                    [$gift['id'], $userId]
                )->fetch(PDO::FETCH_ASSOC) : false;
                if ($gift && $prior) {
                    $replayGift = $gift;
                    if (is_string($prior['title_snapshot'] ?? null) && $prior['title_snapshot'] !== '') {
                        $replayGift['title'] = $prior['title_snapshot'];
                    }
                    if (in_array((string)($prior['reward_kind'] ?? ''), ['contribution', 'voucher'], true)) {
                        $replayGift['reward_kind'] = $prior['reward_kind'];
                    }
                    return self::deliverGiftReward(
                        $db,
                        $userId,
                        $actorId,
                        $replayGift,
                        (int)$prior['reward_units'],
                        (string)$prior['event_key'],
                        true,
                        null
                    );
                }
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
        if (!$replayed && !self::giftGrantEnabled()) {
            throw new DomainException('RULE_NOT_CONFIGURED');
        }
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
            'already_claimed' => $replayed,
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
