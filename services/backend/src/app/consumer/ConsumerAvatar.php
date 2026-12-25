<?php
declare(strict_types=1);

namespace app\consumer;

use PDO;

final class ConsumerAvatar
{
    public const MAX_BYTES = 2097152;

    public static function ready(PDO $db): bool
    {
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='consumer_avatar_assets'");
        $q->execute();
        return (int) $q->fetchColumn() === 1;
    }

    public static function publicUrl(?string $key): ?string
    {
        if (!is_string($key) || !preg_match('/\Aavatars\/([0-9a-f]{32}\.(?:jpg|png))\z/D', $key, $m)) {
            return null;
        }
        return '/api/app/v1/avatars/'.$m[1];
    }

    public static function store(PDO $db, string $userId, string $mime, string $bytes): array
    {
        if (!$db->inTransaction()) {
            throw new \LogicException('Transaction required');
        }
        if (!self::ready($db)) {
            throw new \RuntimeException('Avatar table unavailable');
        }
        require_once dirname(__DIR__).'/CatalogImageUpload.php';
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));
        if ($mime === '' || $mime === 'application/octet-stream') {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $mime = is_string($detected) ? $detected : '';
        }
        $image = \app\CatalogImageUpload::normalize($bytes, $mime, true);
        $root = self::root();
        $file = bin2hex(random_bytes(16)).($image['mime_type'] === 'image/png' ? '.png' : '.jpg');
        $key = 'avatars/'.$file;
        $path = $root.'/'.$file;
        self::write($path, $image['bytes']);
        try {
            $q = $db->prepare('INSERT INTO consumer_avatar_assets(user_id,object_key,content_sha256,mime_type,width_px,height_px,byte_size) VALUES (?,?,?,?,?,?,?)');
            $q->execute([$userId, $key, $image['content_sha256'], $image['mime_type'], $image['width_px'], $image['height_px'], $image['byte_size']]);
            $q = $db->prepare('UPDATE users SET avatar_key=?,updated_at=UTC_TIMESTAMP() WHERE id=CAST(? AS UNSIGNED) AND status=1');
            $q->execute([$key, $userId]);
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        return ['avatar_url' => self::publicUrl($key)];
    }

    public static function read(PDO $db, string $file): array
    {
        if (!preg_match('/\A[0-9a-f]{32}\.(?:jpg|png)\z/D', $file)) {
            throw new \DomainException('NOT_FOUND');
        }
        if (!self::ready($db)) {
            throw new \RuntimeException('Avatar table unavailable');
        }
        $key = 'avatars/'.$file;
        $q = $db->prepare('SELECT object_key,mime_type,byte_size,content_sha256 FROM consumer_avatar_assets WHERE object_key=?');
        $q->execute([$key]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \DomainException('NOT_FOUND');
        }
        $path = self::root().'/'.$file;
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            throw new \RuntimeException('Avatar unavailable');
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) !== (int) $row['byte_size'] || !hash_equals($row['content_sha256'], hash('sha256', $bytes))) {
            throw new \RuntimeException('Avatar unavailable or corrupt');
        }
        return ['mime_type' => $row['mime_type'], 'bytes' => $bytes];
    }

    private static function root(): string
    {
        $configured = getenv('VALUE_AVATAR_IMAGE_ROOT');
        if (!$configured) {
            $catalog = getenv('VALUE_CATALOG_IMAGE_ROOT');
            if (!$catalog || $catalog[0] !== '/') {
                throw new \RuntimeException('Private avatar root unavailable');
            }
            $configured = dirname($catalog).'/user-avatars';
        }
        if ($configured[0] !== '/' || is_link($configured)) {
            throw new \RuntimeException('Private avatar root unavailable');
        }
        if (!is_dir($configured) && !mkdir($configured, 0700) && !is_dir($configured)) {
            throw new \RuntimeException('Private avatar root unavailable');
        }
        $root = realpath($configured);
        $public = realpath(dirname(__DIR__, 2).'/public');
        if ($root === false || $root === '/' || !is_dir($root) || !is_writable($root) || ((fileperms($root) & 0077) !== 0)) {
            throw new \RuntimeException('Unsafe avatar root');
        }
        if ($public !== false && ($root === $public || str_starts_with($root, $public.'/'))) {
            throw new \RuntimeException('Unsafe avatar root');
        }
        return $root;
    }

    private static function write(string $path, string $bytes): void
    {
        $f = @fopen($path, 'xb');
        if (!$f) {
            throw new \RuntimeException('Avatar create failed');
        }
        $ok = false;
        try {
            if (!chmod($path, 0600)) {
                throw new \RuntimeException('Avatar permission failed');
            }
            $length = strlen($bytes);
            $offset = 0;
            while ($offset < $length) {
                $n = fwrite($f, substr($bytes, $offset));
                if ($n === false || $n === 0) {
                    throw new \RuntimeException('Avatar write failed');
                }
                $offset += $n;
            }
            if (!fflush($f) || !fsync($f)) {
                throw new \RuntimeException('Avatar sync failed');
            }
            $ok = true;
        } finally {
            fclose($f);
            if (!$ok) {
                @unlink($path);
            }
        }
    }
}
