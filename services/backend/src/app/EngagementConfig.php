<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Persist concession, task and reward-video parameters. Ledger posting is EngagementCredit. */
final class EngagementConfig
{
    public const MAX_RATE_BPS = 5000;
    public const MAX_UNITS = 1000000000;
    public const MAX_WATCH_SECONDS = 86400;

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function creditExecutable(): bool
    {
        return getenv('CONSUMER_ENGAGEMENT_CREDIT_ENABLED') !== '0';
    }

    public static function requireSchema(PDO $db): void
    {
        foreach (['merchant_concession_rates', 'task_reward_configs', 'reward_video_rules'] as $table) {
            $found = self::q(
                $db,
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
                [$table]
            )->fetchColumn();
            if ((int)$found !== 1) {
                throw new RuntimeException('CONFIG_SCHEMA_MISSING');
            }
        }
    }

    public static function parseRateBps(mixed $value): int
    {
        if (is_int($value)) {
            $text = (string)$value;
        } elseif (is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
        } elseif (is_string($value)) {
            $text = trim($value);
        } else {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        if (!preg_match('/^(0|[1-9][0-9]?)(?:\.([0-9]{1,2}))?$/D', $text, $m)) {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        $whole = (int)$m[1];
        $frac = $m[2] ?? '';
        $bps = $whole * 100 + (int)str_pad($frac, 2, '0');
        if ($bps < 0 || $bps > self::MAX_RATE_BPS) {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        return $bps;
    }

    public static function formatRate(int $bps): string
    {
        return sprintf('%d.%02d', intdiv($bps, 100), $bps % 100);
    }

    public static function parseUnits(mixed $value, int $max = self::MAX_UNITS): int
    {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value)) {
            $n = (int)$value;
        } else {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        if ($n < 0 || $n > $max) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        return $n;
    }

    public static function parseWatchSeconds(mixed $value): int
    {
        $n = self::parseUnits($value, self::MAX_WATCH_SECONDS);
        if ($n < 1) {
            throw new InvalidArgumentException('INVALID_WATCH');
        }
        return $n;
    }

    public static function merchantIdByPublicId(PDO $db, string $publicId): int
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_MERCHANT');
        }
        $id = self::q($db, 'SELECT id FROM merchants WHERE public_id=?', [$publicId])->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('NOT_FOUND');
        }
        return (int)$id;
    }

    public static function listConcession(PDO $db, ?int $merchantId, int $page, int $size): array
    {
        self::requireSchema($db);
        $where = $merchantId === null ? '' : ' WHERE m.id=?';
        $args = $merchantId === null ? [] : [$merchantId];
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM merchants m'.$where, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT m.public_id AS merchant_public_id, m.name AS merchant_name, m.status,
                    r.rate_bps, r.updated_at
             FROM merchants m
             LEFT JOIN merchant_concession_rates r ON r.merchant_id=m.id'
            .$where.' ORDER BY m.id LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll();
        foreach ($rows as &$row) {
            $configured = $row['rate_bps'] !== null;
            $row['configured'] = $configured;
            $row['rate_percent'] = $configured ? self::formatRate((int)$row['rate_bps']) : null;
            $row['max_rate_percent'] = '50.00';
            $row['credit_executable'] = self::creditExecutable();
            unset($row['rate_bps']);
        }
        unset($row);
        return [
            'items' => $rows,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'credit_executable' => self::creditExecutable(),
        ];
    }

    public static function readConcession(PDO $db, int $merchantId): array
    {
        self::requireSchema($db);
        $row = self::q(
            $db,
            'SELECT m.public_id AS merchant_public_id, m.name AS merchant_name, m.status,
                    r.rate_bps, r.updated_at
             FROM merchants m
             LEFT JOIN merchant_concession_rates r ON r.merchant_id=m.id
             WHERE m.id=?',
            [$merchantId]
        )->fetch();
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        $configured = $row['rate_bps'] !== null;
        return [
            'merchant_public_id' => $row['merchant_public_id'],
            'merchant_name' => $row['merchant_name'],
            'status' => $row['status'],
            'configured' => $configured,
            'rate_percent' => $configured ? self::formatRate((int)$row['rate_bps']) : null,
            'max_rate_percent' => '50.00',
            'updated_at' => $row['updated_at'],
            'credit_executable' => self::creditExecutable(),
        ];
    }

    public static function saveConcession(PDO $db, int $actor, int $merchantId, int $rateBps): array
    {
        self::requireSchema($db);
        if ($rateBps < 0 || $rateBps > self::MAX_RATE_BPS) {
            throw new InvalidArgumentException('INVALID_RATE');
        }
        $db->beginTransaction();
        try {
            $exists = self::q($db, 'SELECT id FROM merchants WHERE id=? FOR UPDATE', [$merchantId])->fetchColumn();
            if ($exists === false) {
                throw new RuntimeException('NOT_FOUND');
            }
            self::q(
                $db,
                'INSERT INTO merchant_concession_rates(merchant_id,rate_bps,actor_user_id)
                 VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE rate_bps=VALUES(rate_bps), actor_user_id=VALUES(actor_user_id)',
                [$merchantId, $rateBps, $actor]
            );
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return self::readConcession($db, $merchantId);
    }

    public static function listTasks(PDO $db, int $page, int $size): array
    {
        self::requireSchema($db);
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM task_definitions')->fetchColumn();
        $offset = ($page - 1) * $size;
        require_once __DIR__.'/DailyTaskCompletion.php';
        $hasRules = DailyTaskCompletion::schemaReady($db);
        $ruleJoin = $hasRules
            ? ' LEFT JOIN task_completion_rules r ON r.task_id=t.id'
            : '';
        $ruleFields = $hasRules
            ? ', r.target_count, CAST(r.specified_video_id AS CHAR) AS specified_video_id'
            : ', NULL AS target_count, NULL AS specified_video_id';
        $rows = self::q(
            $db,
            'SELECT CAST(t.id AS CHAR) AS id, t.task_key, t.kind, t.title, t.state,
                    c.reward_units, c.updated_at'.$ruleFields.'
             FROM task_definitions t
             LEFT JOIN task_reward_configs c ON c.task_id=t.id'.$ruleJoin.'
             ORDER BY t.id LIMIT '.$size.' OFFSET '.$offset
        )->fetchAll();
        foreach ($rows as &$row) {
            $configured = $row['reward_units'] !== null;
            $row['configured'] = $configured;
            $row['reward_units'] = $configured ? (string)$row['reward_units'] : null;
            $row['target_count'] = $row['target_count'] !== null ? (string)$row['target_count'] : '1';
            $row['specified_video_id'] = $row['specified_video_id'] !== null && $row['specified_video_id'] !== ''
                ? (string)$row['specified_video_id'] : null;
            $row['credit_executable'] = self::creditExecutable();
        }
        unset($row);
        return [
            'items' => $rows,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'credit_executable' => self::creditExecutable(),
        ];
    }

    public static function readTask(PDO $db, string $taskId): array
    {
        self::requireSchema($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $taskId)) {
            throw new InvalidArgumentException('INVALID_TASK');
        }
        require_once __DIR__.'/DailyTaskCompletion.php';
        $hasRules = DailyTaskCompletion::schemaReady($db);
        $ruleJoin = $hasRules
            ? ' LEFT JOIN task_completion_rules r ON r.task_id=t.id'
            : '';
        $ruleFields = $hasRules
            ? ', r.target_count, CAST(r.specified_video_id AS CHAR) AS specified_video_id'
            : ', NULL AS target_count, NULL AS specified_video_id';
        $row = self::q(
            $db,
            'SELECT CAST(t.id AS CHAR) AS id, t.task_key, t.kind, t.title, t.state,
                    c.reward_units, c.updated_at'.$ruleFields.'
             FROM task_definitions t
             LEFT JOIN task_reward_configs c ON c.task_id=t.id'.$ruleJoin.'
             WHERE t.id=?',
            [$taskId]
        )->fetch();
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        $configured = $row['reward_units'] !== null;
        $row['configured'] = $configured;
        $row['reward_units'] = $configured ? (string)$row['reward_units'] : null;
        $row['target_count'] = $row['target_count'] !== null ? (string)$row['target_count'] : '1';
        $row['specified_video_id'] = $row['specified_video_id'] !== null && $row['specified_video_id'] !== ''
            ? (string)$row['specified_video_id'] : null;
        $row['credit_executable'] = self::creditExecutable();
        return $row;
    }

    public static function saveTask(
        PDO $db,
        int $actor,
        string $taskId,
        int $rewardUnits,
        ?int $targetCount = null,
        ?string $specifiedVideoId = null,
        bool $updateVideo = false,
        ?string $state = null
    ): array {
        self::requireSchema($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $taskId)) {
            throw new InvalidArgumentException('INVALID_TASK');
        }
        if ($rewardUnits < 0 || $rewardUnits > self::MAX_UNITS) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        require_once __DIR__.'/DailyTaskCompletion.php';
        $db->beginTransaction();
        try {
            $task = self::q($db, 'SELECT id, kind FROM task_definitions WHERE id=? FOR UPDATE', [$taskId])->fetch(PDO::FETCH_ASSOC);
            if ($task === false) {
                throw new RuntimeException('NOT_FOUND');
            }
            self::q(
                $db,
                'INSERT INTO task_reward_configs(task_id,reward_units,actor_user_id)
                 VALUES (?,?,?)
                 ON DUPLICATE KEY UPDATE reward_units=VALUES(reward_units), actor_user_id=VALUES(actor_user_id)',
                [$taskId, $rewardUnits, $actor]
            );
            if ($state !== null) {
                $state = DailyTaskCompletion::parseState($state);
                self::q($db, 'UPDATE task_definitions SET state=? WHERE id=?', [$state, $taskId]);
            }
            if (DailyTaskCompletion::isActionKind((string)$task['kind']) && DailyTaskCompletion::schemaReady($db)) {
                $current = DailyTaskCompletion::rule($db, $taskId);
                $target = $targetCount ?? (int)$current['target_count'];
                $video = $updateVideo ? $specifiedVideoId : $current['specified_video_id'];
                if ((string)$task['kind'] !== 'video') {
                    $video = null;
                }
                DailyTaskCompletion::saveRule($db, $actor, $taskId, $target, $video);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return self::readTask($db, $taskId);
    }

    public static function readRewardVideo(PDO $db): array
    {
        self::requireSchema($db);
        $row = self::q(
            $db,
            'SELECT min_watch_seconds, reward_units, daily_cap_units, updated_at
             FROM reward_video_rules WHERE id=1'
        )->fetch();
        if (!$row) {
            return [
                'configured' => false,
                'min_watch_seconds' => null,
                'reward_units' => null,
                'daily_cap_units' => null,
                'updated_at' => null,
                'credit_executable' => self::creditExecutable(),
            ];
        }
        return [
            'configured' => true,
            'min_watch_seconds' => (int)$row['min_watch_seconds'],
            'reward_units' => (string)$row['reward_units'],
            'daily_cap_units' => (string)$row['daily_cap_units'],
            'updated_at' => $row['updated_at'],
            'credit_executable' => self::creditExecutable(),
        ];
    }

    public static function saveRewardVideo(PDO $db, int $actor, int $seconds, int $reward, int $dailyCap): array
    {
        self::requireSchema($db);
        if ($seconds < 1 || $seconds > self::MAX_WATCH_SECONDS) {
            throw new InvalidArgumentException('INVALID_WATCH');
        }
        if ($reward < 0 || $reward > self::MAX_UNITS || $dailyCap < 0 || $dailyCap > self::MAX_UNITS) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        if ($dailyCap < $reward) {
            throw new InvalidArgumentException('INVALID_CAP');
        }
        $db->beginTransaction();
        try {
            self::q(
                $db,
                'INSERT INTO reward_video_rules(id,min_watch_seconds,reward_units,daily_cap_units,actor_user_id)
                 VALUES (1,?,?,?,?)
                 ON DUPLICATE KEY UPDATE min_watch_seconds=VALUES(min_watch_seconds),
                   reward_units=VALUES(reward_units), daily_cap_units=VALUES(daily_cap_units),
                   actor_user_id=VALUES(actor_user_id)',
                [$seconds, $reward, $dailyCap, $actor]
            );
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return self::readRewardVideo($db);
    }

    /** Digital gifts only: contribution (消费值) or voucher (消费券). No physical SKU. */
    public static function parseGiftRewardKind(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, ['contribution', 'voucher'], true)) {
            throw new InvalidArgumentException('INVALID_REWARD_KIND');
        }
        return $value;
    }

    public static function parseGiftState(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, ['draft', 'published', 'archived'], true)) {
            throw new InvalidArgumentException('INVALID_STATE');
        }
        return $value;
    }

    public static function parseGiftKey(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $value)) {
            throw new InvalidArgumentException('INVALID_GIFT_KEY');
        }
        return $value;
    }

    public static function parseGiftTitle(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('INVALID_TITLE');
        }
        $title = trim($value);
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('INVALID_TITLE');
        }
        return $title;
    }

    public static function parseGiftDescription(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('INVALID_DESCRIPTION');
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 1000) {
            throw new InvalidArgumentException('INVALID_DESCRIPTION');
        }
        return $text;
    }

    public static function parseGiftCover(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('INVALID_COVER');
        }
        require_once __DIR__.'/CatalogImageUpload.php';
        if (!CatalogImageUpload::validObjectKey($value)) {
            throw new InvalidArgumentException('INVALID_COVER');
        }
        return $value;
    }

    public static function newGiftKey(): string
    {
        return 'g'.bin2hex(random_bytes(8));
    }

    public static function requireGiftCoverSchema(PDO $db): void
    {
        self::requireGiftSchema($db);
    }

    private static function requireGiftSchema(PDO $db): void
    {
        $found = self::q(
            $db,
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name='gift_packages' AND column_name IN ('reward_kind','cover_object_key')"
        )->fetchColumn();
        $table = self::q(
            $db,
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_name='gift_image_assets'"
        )->fetchColumn();
        if ((int)$found !== 2 || (int)$table !== 1) {
            throw new RuntimeException('CONFIG_SCHEMA_MISSING');
        }
    }

    private static function giftRowShape(array $row): array
    {
        $kind = (string)($row['reward_kind'] ?? 'contribution');
        if (!in_array($kind, ['contribution', 'voucher'], true)) {
            $kind = 'contribution';
        }
        $label = $kind === 'voucher' ? '消费券' : '消费值';
        return [
            'id' => (string)$row['id'],
            'gift_key' => $row['gift_key'],
            'title' => $row['title'],
            'description' => $row['description'],
            'cover_object_key' => is_string($row['cover_object_key'] ?? null) && $row['cover_object_key'] !== ''
                ? $row['cover_object_key']
                : null,
            'reward_kind' => $kind,
            'reward_kind_label' => $label,
            'reward_units' => (string)$row['reward_units'],
            'state' => $row['state'],
            'physical' => false,
            'updated_at' => $row['updated_at'],
            'credit_executable' => false,
            'note' => '免费数字礼包规则已废弃。奖励内容、数量和发放条件确认前，不能发布或入账。',
        ];
    }

    public static function listGifts(PDO $db, int $page, int $size): array
    {
        self::requireGiftSchema($db);
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM gift_packages')->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, gift_key, title, description, cover_object_key, reward_kind,
                    CAST(reward_units AS CHAR) AS reward_units, state, updated_at
             FROM gift_packages
             ORDER BY id DESC
             LIMIT '.$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::giftRowShape($row);
        }
        return [
            'items' => $items,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'credit_executable' => false,
            'reward_kinds' => [
                ['value' => 'contribution', 'label' => '消费值'],
                ['value' => 'voucher', 'label' => '消费券'],
            ],
            'note' => '免费数字礼包规则已废弃。奖励内容、数量和发放条件确认前，不能发布或入账。',
        ];
    }

    public static function readGift(PDO $db, string $giftId): array
    {
        self::requireGiftSchema($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $giftId)) {
            throw new InvalidArgumentException('INVALID_GIFT');
        }
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, gift_key, title, description, cover_object_key, reward_kind,
                    CAST(reward_units AS CHAR) AS reward_units, state, updated_at
             FROM gift_packages WHERE id=CAST(? AS UNSIGNED)',
            [$giftId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        return self::giftRowShape($row);
    }

    public static function saveGift(
        PDO $db,
        int $actor,
        ?string $giftId,
        string $giftKey,
        string $title,
        ?string $description,
        string $rewardKind,
        int $rewardUnits,
        string $state,
        ?string $coverObjectKey = null
    ): array {
        self::requireGiftSchema($db);
        if ($state === 'published') {
            throw new InvalidArgumentException('GIFT_PUBLISH_BLOCKED');
        }
        if ($rewardUnits < 1 || $rewardUnits > self::MAX_UNITS) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }
        require_once __DIR__.'/CatalogImageUpload.php';
        $db->beginTransaction();
        try {
            if ($coverObjectKey !== null) {
                CatalogImageUpload::registeredGift($db, $coverObjectKey, true);
            }
            if ($giftId === null || $giftId === '') {
                self::q(
                    $db,
                    'INSERT INTO gift_packages(
                        gift_key, title, description, cover_object_key, reward_units, reward_kind, state,
                        product_sku_id, fulfillment_note, actor_user_id
                     ) VALUES (?,?,?,?,?,?,?,NULL,NULL,?)',
                    [$giftKey, $title, $description, $coverObjectKey, $rewardUnits, $rewardKind, $state, $actor]
                );
                $giftId = (string)(int)$db->lastInsertId();
            } else {
                if (!preg_match('/^[1-9][0-9]{0,19}$/D', $giftId)) {
                    throw new InvalidArgumentException('INVALID_GIFT');
                }
                $exists = self::q(
                    $db,
                    'SELECT id FROM gift_packages WHERE id=CAST(? AS UNSIGNED) FOR UPDATE',
                    [$giftId]
                )->fetchColumn();
                if ($exists === false) {
                    throw new RuntimeException('NOT_FOUND');
                }
                self::q(
                    $db,
                    'UPDATE gift_packages
                     SET gift_key=?, title=?, description=?, cover_object_key=?, reward_units=?, reward_kind=?, state=?,
                         product_sku_id=NULL, fulfillment_note=NULL, actor_user_id=?
                     WHERE id=CAST(? AS UNSIGNED)',
                    [$giftKey, $title, $description, $coverObjectKey, $rewardUnits, $rewardKind, $state, $actor, $giftId]
                );
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('DUPLICATE_GIFT_KEY');
            }
            throw $e;
        }
        return self::readGift($db, (string)$giftId);
    }
}
