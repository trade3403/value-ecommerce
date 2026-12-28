<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

require_once __DIR__.'/BeijingTime.php';
require_once __DIR__.'/ContributionLedger.php';
require_once __DIR__.'/EngagementCredit.php';
require_once __DIR__.'/EngagementConfig.php';

/**
 * Server-verified daily completion for browse / video / follow tasks.
 * Check-in stays on DailySignin. Evidence-hash paste is not a completion path.
 */
final class DailyTaskCompletion
{
    public const KINDS = ['browse', 'video', 'follow'];
    public const MAX_TARGET = 100;

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function schemaReady(PDO $db): bool
    {
        foreach (['task_completion_rules', 'task_daily_completions'] as $table) {
            $found = self::q(
                $db,
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
                [$table]
            )->fetchColumn();
            if ((int)$found !== 1) {
                return false;
            }
        }
        return true;
    }

    public static function isActionKind(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    public static function parseTarget(mixed $value): int
    {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_string($value) && preg_match('/^[1-9][0-9]{0,2}$/D', $value)) {
            $n = (int)$value;
        } else {
            throw new InvalidArgumentException('INVALID_TARGET');
        }
        if ($n < 1 || $n > self::MAX_TARGET) {
            throw new InvalidArgumentException('INVALID_TARGET');
        }
        return $n;
    }

    public static function parseVideoId(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            $value = (string)$value;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,19}$/D', $value)) {
            throw new InvalidArgumentException('INVALID_VIDEO');
        }
        return $value;
    }

    public static function parseState(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, ['draft', 'published'], true)) {
            throw new InvalidArgumentException('INVALID_STATE');
        }
        return $value;
    }

    public static function defaultCopy(string $kind): array
    {
        return match ($kind) {
            'video' => [
                'title' => '观看短视频',
                'description' => '观看已发布短视频',
                'action_path' => '/pages/video/index',
                'action_tab' => true,
            ],
            'browse' => [
                'title' => '浏览商品',
                'description' => '浏览推荐商品页面',
                'action_path' => '/pages/mall/index',
                'action_tab' => true,
            ],
            'follow' => [
                'title' => '关注店铺',
                'description' => '关注感兴趣的店铺',
                'action_path' => '/pages/mall/index',
                'action_tab' => true,
            ],
            'checkin' => [
                'title' => '每日签到',
                'description' => '登录完成每日签到',
                'action_path' => '',
                'action_tab' => false,
            ],
            default => [
                'title' => '任务',
                'description' => '完成任务获得消费值',
                'action_path' => '',
                'action_tab' => false,
            ],
        };
    }

    public static function rule(PDO $db, string $taskId): array
    {
        $target = 1;
        $videoId = null;
        if (self::schemaReady($db)) {
            $row = self::q(
                $db,
                'SELECT target_count, CAST(specified_video_id AS CHAR) AS specified_video_id
                 FROM task_completion_rules WHERE task_id=CAST(? AS UNSIGNED)',
                [$taskId]
            )->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $target = max(1, (int)$row['target_count']);
                $videoId = $row['specified_video_id'] !== null && $row['specified_video_id'] !== ''
                    ? (string)$row['specified_video_id']
                    : null;
            }
        }
        return ['target_count' => $target, 'specified_video_id' => $videoId];
    }

    public static function saveRule(
        PDO $db,
        int $actor,
        string $taskId,
        int $targetCount,
        ?string $videoId
    ): void {
        if (!self::schemaReady($db)) {
            throw new RuntimeException('CONFIG_SCHEMA_MISSING');
        }
        if ($videoId !== null && $targetCount !== 1) {
            throw new InvalidArgumentException('INVALID_TARGET');
        }
        if ($videoId !== null) {
            $ok = self::q(
                $db,
                "SELECT 1 FROM video_content c
                 JOIN video_versions v ON v.video_id=c.id AND v.merchant_id=c.merchant_id
                 WHERE c.id=CAST(? AS UNSIGNED)
                   AND BINARY c.state='published'
                   AND BINARY v.state='published'
                 LIMIT 1",
                [$videoId]
            )->fetchColumn();
            if ($ok === false) {
                throw new InvalidArgumentException('INVALID_VIDEO');
            }
        }
        self::q(
            $db,
            'INSERT INTO task_completion_rules(task_id,target_count,specified_video_id,actor_user_id)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE target_count=VALUES(target_count),
               specified_video_id=VALUES(specified_video_id),
               actor_user_id=VALUES(actor_user_id)',
            [$taskId, $targetCount, $videoId, $actor]
        );
    }

    public static function progress(PDO $db, int $userId, string $kind, array $rule, ?string $businessDate = null): array
    {
        $day = $businessDate ?? BeijingTime::today();
        $from = BeijingTime::utcStartOfDay($day);
        $until = BeijingTime::utcStartOfNextDay($day);
        $target = (int)$rule['target_count'];
        $current = 0;
        if ($kind === 'browse') {
            $current = (int)self::q(
                $db,
                'SELECT COUNT(*) FROM browsing_history
                 WHERE user_id=? AND viewed_at>=? AND viewed_at<?',
                [$userId, $from, $until]
            )->fetchColumn();
        } elseif ($kind === 'follow') {
            $current = (int)self::q(
                $db,
                'SELECT COUNT(*) FROM store_favorites
                 WHERE user_id=? AND created_at>=? AND created_at<?',
                [$userId, $from, $until]
            )->fetchColumn();
        } elseif ($kind === 'video') {
            $videoId = $rule['specified_video_id'];
            if ($videoId !== null) {
                $current = (int)self::q(
                    $db,
                    "SELECT COUNT(DISTINCT e.video_id) FROM video_engagement_events e
                     JOIN video_content c ON c.id=e.video_id AND c.merchant_id=e.merchant_id
                     JOIN video_versions v ON v.id=e.version_id AND v.video_id=c.id AND v.merchant_id=c.merchant_id
                     WHERE e.user_id=? AND e.event_type='play_start'
                       AND e.video_id=CAST(? AS UNSIGNED)
                       AND BINARY c.state='published' AND BINARY v.state='published'
                       AND e.created_at>=? AND e.created_at<?",
                    [$userId, $videoId, $from, $until]
                )->fetchColumn();
            } else {
                $current = (int)self::q(
                    $db,
                    "SELECT COUNT(DISTINCT e.video_id) FROM video_engagement_events e
                     JOIN video_content c ON c.id=e.video_id AND c.merchant_id=e.merchant_id
                     JOIN video_versions v ON v.id=e.version_id AND v.video_id=c.id AND v.merchant_id=c.merchant_id
                     WHERE e.user_id=? AND e.event_type='play_start'
                       AND BINARY c.state='published' AND BINARY v.state='published'
                       AND e.created_at>=? AND e.created_at<?",
                    [$userId, $from, $until]
                )->fetchColumn();
            }
        }
        return [
            'business_date' => $day,
            'timezone' => 'Asia/Shanghai',
            'current_count' => $current,
            'target_count' => $target,
            'ready' => $current >= $target,
        ];
    }

    public static function record(PDO $db, int $userId, string $taskId, string $date, bool $lock = false): ?array
    {
        if (!self::schemaReady($db)) {
            return null;
        }
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, CAST(task_id AS CHAR) AS task_id, business_date,
                    CAST(reward_units AS CHAR) AS reward_units,
                    CAST(contribution_entry_id AS CHAR) AS contribution_entry_id, created_at
             FROM task_daily_completions
             WHERE user_id=? AND task_id=CAST(? AS UNSIGNED) AND business_date=?'.($lock ? ' FOR UPDATE' : ''),
            [$userId, $taskId, $date]
        )->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function status(PDO $db, int $userId, string $taskId): array
    {
        $task = self::task($db, $taskId);
        $rule = self::rule($db, $taskId);
        $progress = self::progress($db, $userId, $task['kind'], $rule);
        $done = self::record($db, $userId, $taskId, $progress['business_date']);
        $copy = self::defaultCopy($task['kind']);
        if ($task['kind'] === 'video' && $rule['specified_video_id'] !== null) {
            $copy['description'] = '观看指定视频内容';
        }
        $actionPath = $copy['action_path'];
        if ($task['kind'] === 'video' && $rule['specified_video_id'] !== null) {
            $actionPath = '/pages/video-detail/index?id='.$rule['specified_video_id'];
        }
        $enabled = $task['state'] === 'published'
            && EngagementCredit::enabled()
            && $task['reward_units'] !== null
            && (int)$task['reward_units'] > 0
            && getenv('CONSUMER_TASK_SUBMIT_ENABLED') === '1'
            && self::schemaReady($db);
        return [
            'kind' => $task['kind'],
            'title' => $task['title'],
            'description' => $copy['description'],
            'reward_units' => $done !== null ? $done['reward_units'] : $task['reward_units'],
            'completed_today' => $done !== null,
            'can_complete' => $enabled && $done === null && $progress['ready'],
            'can_participate' => $task['state'] === 'published' && $done === null,
            'progress' => $progress,
            'specified_video_id' => $rule['specified_video_id'],
            'action_path' => $actionPath,
            'action_tab' => $copy['action_tab'] && !($task['kind'] === 'video' && $rule['specified_video_id'] !== null),
            'today_record' => $done,
            'enabled' => $enabled,
        ];
    }

    public static function complete(PDO $db, int $userId, string $taskId): array
    {
        if (!$db->inTransaction()) {
            throw new \LogicException('Transaction required');
        }
        if (!self::schemaReady($db)) {
            throw new DomainException('CAPABILITY_DISABLED');
        }
        $active = self::q($db, 'SELECT id FROM users WHERE id=? AND status=1 FOR UPDATE', [$userId])->fetchColumn();
        if (!$active) {
            throw new DomainException('FORBIDDEN');
        }
        $task = self::task($db, $taskId, true);
        if (!self::isActionKind($task['kind'])) {
            throw new DomainException('USE_SIGNIN_ENDPOINT');
        }
        $day = BeijingTime::today();
        $prior = self::record($db, $userId, $taskId, $day, true);
        if ($prior !== null) {
            return ['record' => $prior, 'credited' => true, 'replayed' => true];
        }
        if ($task['state'] !== 'published') {
            throw new DomainException('NOT_FOUND');
        }
        if (!EngagementCredit::enabled() || getenv('CONSUMER_TASK_SUBMIT_ENABLED') !== '1') {
            throw new DomainException('CAPABILITY_DISABLED');
        }
        $reward = $task['reward_units'];
        if ($reward === null || (int)$reward < 1) {
            throw new DomainException('REWARD_NOT_CONFIGURED');
        }
        $rule = self::rule($db, $taskId);
        $progress = self::progress($db, $userId, $task['kind'], $rule, $day);
        if (!$progress['ready']) {
            throw new DomainException('TASK_NOT_READY');
        }
        $units = (int)$reward;
        EngagementCredit::ensureUserAccount($db, $userId);
        $event = 'taskday_'.$taskId.'_'.str_replace('-', '', $day);
        $entry = ContributionLedger::postWithinTransaction($db, 'user', $userId, $userId, $event, $units);
        if ($entry['replayed']) {
            throw new DomainException('TASK_INCONSISTENT');
        }
        $entryId = self::q(
            $db,
            'SELECT CAST(e.id AS CHAR)
             FROM contribution_entries e
             JOIN contribution_accounts a ON a.id=e.account_id
             WHERE a.user_id=? AND a.merchant_id IS NULL
               AND e.event_key=? AND e.revision=? AND e.delta_units=?',
            [$userId, $event, $entry['revision'], $units]
        )->fetchColumn();
        if (!$entryId) {
            throw new DomainException('TASK_INCONSISTENT');
        }
        self::q(
            $db,
            'INSERT INTO task_daily_completions
             (user_id,task_id,business_date,reward_units,contribution_entry_id,created_at)
             VALUES (?,?,?,?,?,UTC_TIMESTAMP())',
            [$userId, $taskId, $day, $units, $entryId]
        );
        $record = self::record($db, $userId, $taskId, $day);
        if (!$record) {
            throw new DomainException('TASK_INCONSISTENT');
        }
        return [
            'record' => $record,
            'credited' => true,
            'replayed' => false,
            'balance_units' => $entry['after_units'],
        ];
    }

    public static function listRecords(PDO $db, int $userId, int $page, int $size): array
    {
        $signinCount = (int)self::q(
            $db,
            'SELECT COUNT(*) FROM daily_signin_records WHERE user_id=?',
            [$userId]
        )->fetchColumn();
        $dailyCount = 0;
        $dailySql = '';
        $args = [$userId];
        if (self::schemaReady($db)) {
            $dailyCount = (int)self::q(
                $db,
                'SELECT COUNT(*) FROM task_daily_completions WHERE user_id=?',
                [$userId]
            )->fetchColumn();
            $dailySql = " UNION ALL
                SELECT CONCAT('daily-', CAST(r.id AS CHAR)) AS id,
                       CAST(r.task_id AS CHAR) AS task_id,
                       t.kind, t.title, 'verified' AS state,
                       CAST(r.reward_units AS CHAR) AS reward_units,
                       r.created_at, r.business_date
                FROM task_daily_completions r
                JOIN task_definitions t ON t.id=r.task_id
                WHERE r.user_id=?";
            $args[] = $userId;
        }
        $offset = ($page - 1) * $size;
        $items = self::q(
            $db,
            "SELECT * FROM (
                SELECT CONCAT('signin-', CAST(r.id AS CHAR)) AS id,
                       CAST(r.task_id AS CHAR) AS task_id,
                       t.kind, t.title, 'verified' AS state,
                       CAST(r.reward_units AS CHAR) AS reward_units,
                       r.created_at, r.signin_date AS business_date
                FROM daily_signin_records r
                JOIN task_definitions t ON t.id=r.task_id
                WHERE r.user_id=?
                {$dailySql}
             ) records
             ORDER BY created_at DESC, id DESC
             LIMIT {$size} OFFSET {$offset}",
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        return [
            'items' => $items,
            'total' => $signinCount + $dailyCount,
            'page' => $page,
            'page_size' => $size,
        ];
    }

    private static function task(PDO $db, string $taskId, bool $lock = false): array
    {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $taskId)) {
            throw new InvalidArgumentException('INVALID_TASK');
        }
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, kind, title, state
             FROM task_definitions WHERE id=CAST(? AS UNSIGNED)'.($lock ? ' FOR UPDATE' : ''),
            [$taskId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        $reward = self::q(
            $db,
            'SELECT reward_units FROM task_reward_configs WHERE task_id=CAST(? AS UNSIGNED)'.($lock ? ' FOR UPDATE' : ''),
            [$taskId]
        )->fetchColumn();
        $row['reward_units'] = $reward === false ? null : (string)$reward;
        return $row;
    }
}
