<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;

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

    public static function listAll(PDO $db): array
    {
        $rows = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, video_key, title, CAST(duration_seconds AS CHAR) AS duration_seconds,
                    mime_type, CAST(byte_size AS CHAR) AS byte_size, state, published_at, created_at
             FROM reward_video_clips ORDER BY id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'total' => count($rows)];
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
