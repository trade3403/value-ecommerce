<?php
declare(strict_types=1);
namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Admin-configurable consumer homepage carousel. */
final class HomeBannerOps
{
    private const MAX_BANNERS = 12;
    private const TITLE_MAX = 80;

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    public static function available(PDO $db): bool
    {
        return (int)self::q($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('home_banners','home_banner_image_assets')")->fetchColumn() === 2;
    }

    private static function seedDir(): ?string
    {
        $configured = getenv('VALUE_HOME_BANNER_SEED_DIR');
        $candidates = [];
        if (is_string($configured) && $configured !== '') {
            $candidates[] = $configured;
        }
        $candidates[] = dirname(__DIR__, 2).'/database/home-banner-seeds';
        $candidates[] = dirname(__DIR__).'/../database/home-banner-seeds';
        $candidates[] = dirname(__DIR__).'/database/home-banner-seeds';
        foreach ($candidates as $dir) {
            $real = realpath($dir);
            if (is_string($real) && $real !== '' && $real[0] === '/' && is_dir($real) && !is_link($real)) {
                return $real;
            }
        }
        return null;
    }

    private static function seedActor(PDO $db): string
    {
        $id = self::q($db, "SELECT CAST(u.id AS CHAR) FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE r.scope='platform' AND r.code='platform-admin' AND u.status=1 ORDER BY u.id ASC LIMIT 1")->fetchColumn();
        if (!is_string($id) || $id === '') {
            throw new DomainException('HOME_BANNERS_DISABLED');
        }
        return $id;
    }

    public static function ensureSeeded(PDO $db): void
    {
        if (!self::available($db)) {
            throw new DomainException('HOME_BANNERS_DISABLED');
        }
        if ((int)self::q($db, 'SELECT COUNT(*) FROM home_banners')->fetchColumn() > 0) {
            return;
        }
        $dir = self::seedDir();
        if ($dir === null) {
            return;
        }
        $seeds = [
            ['title' => '价值消费 让生活更有价值', 'file' => '01-hero.webp', 'sort_order' => 10],
            ['title' => '发现生活好物', 'file' => '02-gift.webp', 'sort_order' => 20],
            ['title' => '探索本地生活', 'file' => '03-food-brands.webp', 'sort_order' => 30],
        ];
        $actor = self::seedActor($db);
        $started = false;
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $started = true;
        }
        try {
            if ((int)self::q($db, 'SELECT COUNT(*) FROM home_banners FOR UPDATE')->fetchColumn() > 0) {
                if ($started) {
                    $db->commit();
                }
                return;
            }
            require_once __DIR__.'/CatalogImageUpload.php';
            foreach ($seeds as $seed) {
                $path = $dir.'/'.$seed['file'];
                if (!is_file($path) || is_link($path)) {
                    throw new DomainException('HOME_BANNERS_DISABLED');
                }
                $bytes = file_get_contents($path);
                if (!is_string($bytes) || $bytes === '') {
                    throw new DomainException('HOME_BANNERS_DISABLED');
                }
                $stored = CatalogImageUpload::storeHomeBanner($db, $actor, 'image/webp', $bytes);
                self::q(
                    $db,
                    'INSERT INTO home_banners(title,image_key,sort_order,published,actor_user_id) VALUES (?,?,?,1,?)',
                    [$seed['title'], $stored['object_key'], $seed['sort_order'], $actor]
                );
            }
            if ($started) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function publicList(PDO $db): array
    {
        self::ensureSeeded($db);
        require_once __DIR__.'/CatalogImageUpload.php';
        $rows = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, title, image_key, sort_order FROM home_banners WHERE published=1 ORDER BY sort_order ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            if (!CatalogImageUpload::validObjectKey($row['image_key'] ?? null)) {
                continue;
            }
            $items[] = [
                'id' => $row['id'],
                'title' => (string)$row['title'],
                'image_url' => '/api/app/v1/home-banners/'.$row['id'].'/image',
                'sort_order' => (int)$row['sort_order'],
            ];
        }
        return ['query_ok' => true, 'items' => $items];
    }

    public static function publicImage(PDO $db, string $id): array
    {
        self::assertId($id);
        self::ensureSeeded($db);
        require_once __DIR__.'/CatalogImageUpload.php';
        $key = self::q($db, 'SELECT image_key FROM home_banners WHERE id=CAST(? AS UNSIGNED) AND published=1', [$id])->fetchColumn();
        if (!is_string($key) || !CatalogImageUpload::validObjectKey($key)) {
            throw new DomainException('NOT_FOUND');
        }
        return CatalogImageUpload::readHomeBannerAsset($db, $key);
    }

    public static function adminList(PDO $db, int $page, int $size): array
    {
        self::ensureSeeded($db);
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM home_banners')->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, title, image_key, sort_order, published, updated_at FROM home_banners ORDER BY updated_at DESC, id DESC LIMIT '.$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::adminRow($row);
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'size' => $size];
    }

    public static function adminDetail(PDO $db, string $id): array
    {
        self::assertId($id);
        self::ensureSeeded($db);
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, title, image_key, sort_order, published, updated_at FROM home_banners WHERE id=CAST(? AS UNSIGNED)',
            [$id]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        return self::adminRow($row);
    }

    public static function adminSave(PDO $db, string $actor, array $body): array
    {
        if (!self::available($db)) {
            throw new DomainException('HOME_BANNERS_DISABLED');
        }
        $id = $body['id'] ?? null;
        $title = isset($body['title']) && is_string($body['title']) ? trim($body['title']) : '';
        $imageKey = $body['image_key'] ?? null;
        $sort = $body['sort_order'] ?? 0;
        $published = $body['published'] ?? false;
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (!is_int($sort) && !(is_string($sort) && preg_match('/\A[0-9]{1,6}\z/D', $sort))) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $sort = (int)$sort;
        if ($sort < 0 || $sort > 999999) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (!is_bool($published) && $published !== 0 && $published !== 1 && $published !== '0' && $published !== '1') {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $published = $published === true || $published === 1 || $published === '1';
        require_once __DIR__.'/CatalogImageUpload.php';
        if (!is_string($imageKey) || !CatalogImageUpload::validObjectKey($imageKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        CatalogImageUpload::registeredHomeBanner($db, $imageKey, true);
        if ($id === null || $id === '') {
            if ((int)self::q($db, 'SELECT COUNT(*) FROM home_banners')->fetchColumn() >= self::MAX_BANNERS) {
                throw new DomainException('HOME_BANNER_LIMIT');
            }
            self::q(
                $db,
                'INSERT INTO home_banners(title,image_key,sort_order,published,actor_user_id) VALUES (?,?,?,?,?)',
                [$title, $imageKey, $sort, $published ? 1 : 0, $actor]
            );
            return self::adminDetail($db, (string)$db->lastInsertId());
        }
        if (!is_string($id) && !is_int($id)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $id = (string)$id;
        self::assertId($id);
        $exists = self::q($db, 'SELECT id FROM home_banners WHERE id=CAST(? AS UNSIGNED) FOR UPDATE', [$id])->fetchColumn();
        if ($exists === false) {
            throw new DomainException('NOT_FOUND');
        }
        self::q(
            $db,
            'UPDATE home_banners SET title=?, image_key=?, sort_order=?, published=?, actor_user_id=? WHERE id=CAST(? AS UNSIGNED)',
            [$title, $imageKey, $sort, $published ? 1 : 0, $actor, $id]
        );
        return self::adminDetail($db, $id);
    }

    public static function adminDelete(PDO $db, string $id): array
    {
        self::assertId($id);
        if (!self::available($db)) {
            throw new DomainException('HOME_BANNERS_DISABLED');
        }
        $deleted = self::q($db, 'DELETE FROM home_banners WHERE id=CAST(? AS UNSIGNED)', [$id])->rowCount();
        if ($deleted < 1) {
            throw new DomainException('NOT_FOUND');
        }
        return ['deleted' => true, 'id' => $id];
    }

    public static function adminImage(PDO $db, array $query): array
    {
        require_once __DIR__.'/CatalogImageUpload.php';
        if (array_diff(array_keys($query), ['id', 'object_key']) !== []) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $hasId = array_key_exists('id', $query);
        $hasKey = array_key_exists('object_key', $query);
        if ($hasId === $hasKey) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if ($hasId) {
            $id = $query['id'];
            if (!is_string($id)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }
            self::assertId($id);
            $key = self::q($db, 'SELECT image_key FROM home_banners WHERE id=CAST(? AS UNSIGNED)', [$id])->fetchColumn();
            if (!is_string($key) || !CatalogImageUpload::validObjectKey($key)) {
                throw new DomainException('NOT_FOUND');
            }
        } else {
            $key = $query['object_key'];
            if (!is_string($key)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }
        }
        return CatalogImageUpload::readHomeBannerAsset($db, $key);
    }

    private static function adminRow(array $row): array
    {
        require_once __DIR__.'/CatalogImageUpload.php';
        // Keep list/detail image flags independent of seed-time class loading.
        $hasImage = CatalogImageUpload::validObjectKey($row['image_key'] ?? null);
        return [
            'id' => (string)$row['id'],
            'title' => (string)$row['title'],
            'image_key' => $hasImage ? (string)$row['image_key'] : '',
            'has_image' => $hasImage,
            'sort_order' => (int)$row['sort_order'],
            'published' => (int)$row['published'] === 1,
            'updated_at' => (string)$row['updated_at'],
        ];
    }

    private static function assertId(string $id): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) || (strlen($id) === 20 && strcmp($id, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
    }
}
