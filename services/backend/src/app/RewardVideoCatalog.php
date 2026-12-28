<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

require_once __DIR__.'/BeijingTime.php';

/** Platform reward clips: admin upload + consumer play. Not a third-party ad SDK. */
final class RewardVideoCatalog
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function storageRoot(): string
    {
        $root = getenv('VALUE_REWARD_VIDEO_ROOT');
        if (is_string($root) && $root !== '') {
            return rtrim($root, '/');
        }
        $fallback = getenv('HOME') ?: '/tmp';
        return $fallback.'/.local/share/value-ecommerce-admin-preview/private/reward-videos';
    }

    public static function ensureStorage(): string
    {
        $root = self::storageRoot();
        if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
            throw new DomainException('STORAGE_UNAVAILABLE');
        }
        return $root;
    }

    public static function absolutePath(string $storageKey): string
    {
        if (!preg_match('/\Areward-videos\/[a-f0-9]{64}\.(mp4|webm)\z/D', $storageKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return self::ensureStorage().'/'.substr($storageKey, strlen('reward-videos/'));
    }

    public static function listPublished(PDO $db): array
    {
        require_once __DIR__.'/EngagementConfig.php';
        require_once __DIR__.'/EngagementCredit.php';
        $rule = EngagementConfig::readRewardVideo($db);
        $rows = self::q(
            $db,
            "SELECT video_key, title, CAST(duration_seconds AS CHAR) AS duration_seconds, mime_type, published_at
             FROM reward_video_clips WHERE state='published' ORDER BY id DESC LIMIT 50"
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'video_key' => $row['video_key'],
                'title' => $row['title'],
                'duration_seconds' => (int)$row['duration_seconds'],
                'duration_text' => self::formatDuration((int)$row['duration_seconds']),
                'mime_type' => $row['mime_type'],
                'published_at' => $row['published_at'],
                'play_path' => '/api/app/v1/reward-videos/'.rawurlencode($row['video_key']).'/content',
            ];
        }
        return [
            'items' => $items,
            'total' => count($items),
            'rule' => $rule,
            'reward_enabled' => EngagementCredit::enabled() && $rule['configured'] && count($items) > 0,
            'source' => 'platform_upload',
            'note' => count($items) > 0
                ? '平台上传片源；达到有效观看时长后可领取消费值。不使用第三方广告 SDK。'
                : '暂无已发布激励视频，请后台上传并发布。',
        ];
    }

    public static function statistics(PDO $db): array
    {
        $sessions=self::q(
            $db,
            "SELECT
                COUNT(*) AS sessions,
                COUNT(DISTINCT CASE
                    WHEN media_accessed_at IS NOT NULL
                    THEN user_id END) AS viewers,
                COALESCE(SUM(CASE
                    WHEN valid_watch_ms>=min_watch_seconds*1000
                    THEN 1 ELSE 0 END),0) AS qualified_sessions,
                COALESCE(SUM(valid_watch_ms),0) AS valid_watch_ms,
                COALESCE(SUM(CASE
                    WHEN state='cancelled'
                    THEN 1 ELSE 0 END),0) AS cancelled_sessions
             FROM reward_video_watch_sessions"
        )->fetch(PDO::FETCH_ASSOC);

        $claims=self::q(
            $db,
            "SELECT COUNT(*) AS claims,
                    COUNT(DISTINCT user_id) AS rewarded_users,
                    COALESCE(SUM(reward_units),0) AS reward_units
             FROM reward_video_claims"
        )->fetch(PDO::FETCH_ASSOC);

        $verified=self::q(
            $db,
            "SELECT COUNT(*) AS claims,
                    COALESCE(SUM(c.reward_units),0) AS reward_units
             FROM reward_video_watch_sessions w
             JOIN reward_video_claims c
               ON c.id=w.claim_id
              AND c.user_id=w.user_id
             JOIN contribution_entries e
               ON e.id=w.contribution_entry_id
              AND e.delta_units=c.reward_units
             JOIN contribution_accounts a
               ON a.id=e.account_id
              AND a.user_id=w.user_id
             WHERE w.state='claimed'"
        )->fetch(PDO::FETCH_ASSOC);

        $today=self::q(
            $db,
            "SELECT COUNT(*) AS claims,
                    COUNT(DISTINCT user_id) AS rewarded_users,
                    COALESCE(SUM(reward_units),0) AS reward_units
             FROM reward_video_claims
             WHERE claim_day=?",
            [BeijingTime::today()]
        )->fetch(PDO::FETCH_ASSOC);

        $records=self::q(
            $db,
            "SELECT CAST(c.id AS CHAR) AS id,
                    CAST(c.user_id AS CHAR) AS user_id,
                    c.video_key,
                    c.watch_seconds,
                    CAST(c.reward_units AS CHAR) AS reward_units,
                    c.created_at,
                    CASE
                      WHEN w.id IS NULL THEN 'legacy'
                      WHEN e.id IS NOT NULL THEN 'verified'
                      ELSE 'unverified'
                    END AS verification,
                    CAST(e.id AS CHAR) AS contribution_entry_id
             FROM reward_video_claims c
             LEFT JOIN reward_video_watch_sessions w
               ON w.claim_id=c.id
             LEFT JOIN contribution_entries e
               ON e.id=w.contribution_entry_id
              AND e.delta_units=c.reward_units
              AND w.user_id=c.user_id
              AND w.state='claimed'
              AND EXISTS (
                SELECT 1 FROM contribution_accounts a
                WHERE a.id=e.account_id
                  AND a.user_id=c.user_id
              )
             ORDER BY c.id DESC LIMIT 20"
        )->fetchAll(PDO::FETCH_ASSOC);

        $clips=self::q(
            $db,
            "SELECT c.video_key,c.title,c.state,
                    CAST(COUNT(w.id) AS CHAR) AS sessions,
                    CAST(COUNT(DISTINCT CASE
                      WHEN w.media_accessed_at IS NOT NULL
                      THEN w.user_id END) AS CHAR) AS viewers,
                    CAST(COALESCE(SUM(CASE
                      WHEN w.valid_watch_ms>=w.min_watch_seconds*1000
                      THEN 1 ELSE 0 END),0) AS CHAR)
                        AS qualified_sessions,
                    CAST(COALESCE(SUM(CASE
                      WHEN e.id IS NOT NULL
                      THEN r.reward_units ELSE 0 END),0) AS CHAR)
                        AS verified_reward_units
             FROM reward_video_clips c
             LEFT JOIN reward_video_watch_sessions w
               ON w.clip_id=c.id
             LEFT JOIN reward_video_claims r
               ON r.id=w.claim_id
              AND r.user_id=w.user_id
             LEFT JOIN contribution_entries e
               ON e.id=w.contribution_entry_id
              AND e.delta_units=r.reward_units
              AND w.state='claimed'
              AND EXISTS (
                SELECT 1 FROM contribution_accounts a
                WHERE a.id=e.account_id
                  AND a.user_id=w.user_id
              )
             GROUP BY c.id,c.video_key,c.title,c.state
             ORDER BY c.id DESC LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'sessions'=>array_map('strval',$sessions),
            'claims'=>array_map('strval',$claims),
            'verified'=>array_map('strval',$verified),
            'today'=>array_map('strval',$today),
            'recent_records'=>$records,
            'clip_statistics'=>$clips,
            'record_limit'=>20,
            'timezone'=>'Asia/Shanghai'
        ];
    }

    public static function consumerRecordsPage(
        PDO $db,string $userId,array $query
    ): array {
        // Consumer identity must come from the
        // authenticated session, never request filters.
        if (array_diff(
            array_keys($query),['page','page_size']
        )) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        if (!preg_match(
            '/^[1-9][0-9]{0,19}$/D',$userId
        )) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $query['user_id']=$userId;

        // Preserve the old client's default page size.
        $query['page']=$query['page']??'1';
        $query['page_size']=$query['page_size']??'100';

        $result=self::recordsPage($db,$query);

        foreach ($result['items'] as &$item) {
            if ($item['user_id']!==$userId) {
                throw new \RuntimeException(
                    'RECORD_SCOPE_MISMATCH'
                );
            }

            unset($item['user_id']);
        }

        unset($item);

        return $result;
    }

    public static function recordsPage(
        PDO $db,array $query
    ): array {
        $allowed=[
            'page','page_size','user_id',
            'video_key','date_from','date_to'
        ];

        if (array_diff(array_keys($query),$allowed)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $page=$query['page']??'1';
        $size=$query['page_size']??'20';

        foreach ([$page,$size] as $value) {
            if (!is_string($value)
                || !preg_match('/^[1-9][0-9]{0,4}$/D',$value)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }
        }

        $page=(int)$page;
        $size=(int)$size;

        if ($page>10000 || $size>100) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $where=['1=1'];
        $args=[];

        if (isset($query['user_id'])) {
            $uid=$query['user_id'];

            if (!is_string($uid)
                || !preg_match('/^[1-9][0-9]{0,19}$/D',$uid)
                || (strlen($uid)===20
                    && strcmp($uid,'18446744073709551615')>0)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }

            $where[]='c.user_id=?';
            $args[]=$uid;
        }

        if (isset($query['video_key'])) {
            $key=$query['video_key'];

            if (!is_string($key)
                || !preg_match('/^[a-z0-9_-]{1,80}$/D',$key)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }

            $where[]='c.video_key=?';
            $args[]=$key;
        }

        foreach (['date_from','date_to'] as $field) {
            if (!isset($query[$field])) continue;

            $date=$query[$field];

            if (!is_string($date)
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
                || !checkdate(
                    (int)substr($date,5,2),
                    (int)substr($date,8,2),
                    (int)substr($date,0,4)
                )) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }

            $where[]=$field==='date_from'
                ?'c.created_at>=?'
                :'c.created_at<?';

            $args[]=$field==='date_from'
                ?BeijingTime::utcStartOfDay($date)
                :BeijingTime::utcStartOfNextDay($date);
        }

        if (isset($query['date_from'],$query['date_to'])
            && $query['date_from']>$query['date_to']) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $filter=' WHERE '.implode(' AND ',$where);

        $summary=self::q(
            $db,
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(c.reward_units),0) AS reward_units
             FROM reward_video_claims c'.$filter,
            $args
        )->fetch(PDO::FETCH_ASSOC);

        $items=self::q(
            $db,
            "SELECT CAST(c.id AS CHAR) AS id,
                    CAST(c.user_id AS CHAR) AS user_id,
                    c.video_key,
                    c.watch_seconds,
                    CAST(c.reward_units AS CHAR) AS reward_units,
                    c.claim_day,
                    c.created_at,
                    CAST(e.id AS CHAR) AS contribution_entry_id,
                    CASE
                      WHEN w.id IS NULL THEN 'legacy'
                      WHEN e.id IS NOT NULL THEN 'verified'
                      ELSE 'unverified'
                    END AS verification
             FROM reward_video_claims c
             LEFT JOIN reward_video_watch_sessions w
               ON w.claim_id=c.id
             LEFT JOIN contribution_entries e
               ON e.id=w.contribution_entry_id
              AND e.delta_units=c.reward_units
              AND w.user_id=c.user_id
              AND w.state='claimed'
              AND EXISTS (
                  SELECT 1 FROM contribution_accounts a
                  WHERE a.id=e.account_id
                    AND a.user_id=c.user_id
              )".
            $filter.
            ' ORDER BY c.id DESC LIMIT '.$size.
            ' OFFSET '.(($page-1)*$size),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'total'=>(string)$summary['total'],
            'reward_units'=>(string)$summary['reward_units'],
            'page'=>$page,
            'page_size'=>$size,
            'timezone'=>'Asia/Shanghai'
        ];
    }

    public static function listAll(PDO $db): array
    {
        $rows = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, video_key, title, CAST(duration_seconds AS CHAR) AS duration_seconds,
                    mime_type, CAST(byte_size AS CHAR) AS byte_size, state, published_at, created_at
             FROM reward_video_clips ORDER BY id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        return [
            'items'=>$rows,
            'total'=>count($rows),
            'statistics'=>self::statistics($db)
        ];
    }

    public static function requirePublished(PDO $db, string $videoKey): array
    {
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $videoKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q(
            $db,
            "SELECT video_key, title, duration_seconds, storage_key, mime_type, byte_size, content_sha256
             FROM reward_video_clips WHERE video_key=? AND state='published'",
            [$videoKey]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        return $row;
    }

    /** @param array{name:string,tmp_name:string,size:int,error:int,type?:string} $file */
    public static function upload(PDO $db, int $actorId, array $file, string $title, string $videoKey, int $durationSeconds): array
    {
        if ($actorId < 1 || $durationSeconds < 1 || $durationSeconds > 3600) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $videoKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 120) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            // allow CLI seed via copy when VALUE_LOCAL_REWARD_SEED=1
            if (getenv('VALUE_LOCAL_REWARD_SEED') === '1' && is_string($file['tmp_name'] ?? null) && is_file($file['tmp_name'])) {
                // ok for seed
            } else {
                throw new InvalidArgumentException('INVALID_UPLOAD');
            }
        }
        $size = (int)($file['size'] ?? filesize($file['tmp_name']));
        if ($size < 1 || $size > 80 * 1024 * 1024) {
            throw new DomainException('FILE_TOO_LARGE');
        }
        $mime = self::detectMime($file['tmp_name']);
        $ext = $mime === 'video/webm' ? 'webm' : 'mp4';
        if ($mime !== 'video/mp4' && $mime !== 'video/webm') {
            throw new DomainException('UNSUPPORTED_MEDIA');
        }
        $hash = hash_file('sha256', $file['tmp_name']);
        if (!is_string($hash) || strlen($hash) !== 64) {
            throw new DomainException('STORAGE_UNAVAILABLE');
        }
        // content_sha256 is 64 hex; object file name uses full digest.
        $storageKey = 'reward-videos/'.$hash.'.'.$ext;
        $dest = self::absolutePath($storageKey);
        if (!is_file($dest)) {
            if (!copy($file['tmp_name'], $dest)) {
                throw new DomainException('STORAGE_UNAVAILABLE');
            }
            @chmod($dest, 0600);
        }
        $exists = self::q($db, 'SELECT id, state FROM reward_video_clips WHERE video_key=? FOR UPDATE', [$videoKey])->fetch(PDO::FETCH_ASSOC);
        if ($exists) {
            self::q(
                $db,
                'UPDATE reward_video_clips SET title=?, duration_seconds=?, storage_key=?, mime_type=?, byte_size=?, content_sha256=?,
                 actor_user_id=?, updated_at=UTC_TIMESTAMP() WHERE video_key=?',
                [$title, $durationSeconds, $storageKey, $mime, $size, $hash, $actorId, $videoKey]
            );
        } else {
            self::q(
                $db,
                "INSERT INTO reward_video_clips(video_key,title,duration_seconds,storage_key,mime_type,byte_size,content_sha256,state,actor_user_id)
                 VALUES (?,?,?,?,?,?,?,'draft',?)",
                [$videoKey, $title, $durationSeconds, $storageKey, $mime, $size, $hash, $actorId]
            );
        }
        return self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, video_key, title, CAST(duration_seconds AS CHAR) AS duration_seconds, state, mime_type
             FROM reward_video_clips WHERE video_key=?',
            [$videoKey]
        )->fetch(PDO::FETCH_ASSOC) ?: throw new DomainException('STORAGE_UNAVAILABLE');
    }

    public static function publish(PDO $db, int $actorId, string $videoKey): array
    {
        if ($actorId < 1 || !preg_match('/^[a-z0-9_-]{1,80}$/D', $videoKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q($db, 'SELECT id, storage_key, state FROM reward_video_clips WHERE video_key=? FOR UPDATE', [$videoKey])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        $path = self::absolutePath($row['storage_key']);
        if (!is_file($path)) {
            throw new DomainException('PLAYBACK_UNAVAILABLE');
        }
        self::q(
            $db,
            "UPDATE reward_video_clips SET state='published', published_at=UTC_TIMESTAMP(), actor_user_id=?, updated_at=UTC_TIMESTAMP() WHERE video_key=?",
            [$actorId, $videoKey]
        );
        return self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, video_key, title, CAST(duration_seconds AS CHAR) AS duration_seconds, state, published_at
             FROM reward_video_clips WHERE video_key=?',
            [$videoKey]
        )->fetch(PDO::FETCH_ASSOC) ?: throw new DomainException('NOT_FOUND');
    }

    public static function openStream(PDO $db, string $videoKey): array
    {
        $row = self::requirePublished($db, $videoKey);
        $path = self::absolutePath($row['storage_key']);
        if (!is_file($path) || !is_readable($path)) {
            throw new DomainException('PLAYBACK_UNAVAILABLE');
        }
        $size = (int)$row['byte_size'];
        if ($size < 1) {
            $size = (int)filesize($path);
        }
        return [
            'path' => $path,
            'mime_type' => $row['mime_type'],
            'byte_size' => $size,
            'title' => $row['title'],
            'video_key' => $row['video_key'],
        ];
    }

    private static function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    private static function formatDuration(int $seconds): string
    {
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        return sprintf('%d:%02d', $m, $s);
    }
}
