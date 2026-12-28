<?php
declare(strict_types=1);
namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

/**
 * Local-life public projection.
 * Trade mode comes from admin config; distance stays null when location_mode=off.
 */
final class LocalLifePublicRead
{
    private static function cfg(PDO $db): array
    {
        require_once __DIR__.'/LocalLifeOps.php';
        return LocalLifeOps::readConfig($db);
    }

    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    public static function available(PDO $db): bool
    {
        $tables = ['local_life_categories', 'local_life_services'];
        foreach ($tables as $table) {
            if ((int)self::q($db, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?", [$table])->fetchColumn() !== 1) {
                return false;
            }
        }
        return true;
    }

    private static function pageSize(mixed $page, mixed $size): array
    {
        if (!is_int($page) && !(is_string($page) && preg_match('/\A[1-9][0-9]{0,6}\z/D', $page))) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (!is_int($size) && !(is_string($size) && preg_match('/\A[1-9][0-9]{0,2}\z/D', $size))) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $p = (int)$page;
        $s = (int)$size;
        if ($p < 1 || $p > 10000 || $s < 1 || $s > 50) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return [$p, $s];
    }

    public static function categories(PDO $db): array
    {
        if (!self::available($db)) {
            throw new DomainException('LOCAL_LIFE_DISABLED');
        }
        $items = self::q(
            $db,
            "SELECT category_code AS id,label,icon_code AS icon,sort_order
             FROM local_life_categories WHERE visibility=1 ORDER BY sort_order ASC,id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $cfg = self::cfg($db);
        return [
            'items' => $items,
            'distance_policy_confirmed' => $cfg['location_mode'] === 'optional',
            'trade_mode' => $cfg['trade_mode'],
            'enabled' => $cfg['enabled'],
            'source' => 'local_life_public',
        ];
    }

    public static function list(PDO $db, int $page, int $size, string $category = '', string $keyword = ''): array
    {
        if (!self::available($db)) {
            throw new DomainException('LOCAL_LIFE_DISABLED');
        }
        [$page, $size] = self::pageSize($page, $size);
        if (strlen($category) > 64 || strlen($keyword) > 80 || preg_match('/[\x00-\x1f\x7f]/', $category.$keyword)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if ($category === 'play' || $category === 'leisure') {
            $category = 'entertainment';
        }
        $from = ' FROM local_life_services s
             JOIN local_life_categories c ON c.id=s.category_id
             LEFT JOIN stores st ON st.merchant_id=s.merchant_id AND st.id=s.store_id
             LEFT JOIN merchants m ON m.id=s.merchant_id';
        $where = " WHERE BINARY s.state='published' AND c.visibility=1 AND s.published_at IS NOT NULL AND s.published_at<=UTC_TIMESTAMP()";
        $args = [];
        if ($category !== '') {
            $where .= ' AND c.category_code=?';
            $args[] = $category;
        }
        if ($keyword !== '') {
            $where .= ' AND (s.title LIKE ? OR s.description LIKE ? OR m.name LIKE ? OR st.name LIKE ?)';
            $like = '%'.addcslashes($keyword, '%_\\').'%';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }
        $total = (int)self::q(
            $db,
            'SELECT COUNT(*)'.$from.$where,
            $args
        )->fetchColumn();
        $offset = ($page - 1) * $size;
        $items = self::q(
            $db,
            'SELECT s.public_id,c.category_code AS category_id,s.title,s.description,s.cover_object_key,
                    CAST(s.price_cents AS CHAR) AS price_cents, s.trade_mode AS service_trade_mode,
                    CAST(s.merchant_id AS CHAR) AS merchant_id,CAST(s.store_id AS CHAR) AS store_id,
                    m.name AS merchant_name,st.name AS store_name,
                    st.latitude,st.longitude,s.published_at'
            .$from.$where.' ORDER BY s.published_at DESC,s.id DESC LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        $cfg = self::cfg($db);
        $projected = [];
        foreach ($items as $row) {
            $projected[] = self::project($row, $cfg);
        }
        $locOn = $cfg['location_mode'] === 'optional';
        return [
            'items' => $projected,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'category' => $category,
            'keyword' => $keyword,
            'trade_mode' => $cfg['trade_mode'],
            'enabled' => $cfg['enabled'],
            'location' => [
                'authorized' => false,
                'distance_policy_confirmed' => $locOn,
                'note' => $locOn
                    ? '定位可选：未取得授权前不计算距离。'
                    : '定位关闭：列表不展示距离。',
            ],
            'distance_policy_confirmed' => $locOn,
            'source' => 'local_life_public',
        ];
    }

    public static function detail(PDO $db, string $publicId): array
    {
        if (!self::available($db)) {
            throw new DomainException('LOCAL_LIFE_DISABLED');
        }
        if (!preg_match('/\A[a-zA-Z0-9_-]{8,32}\z/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q(
            $db,
            "SELECT s.public_id,c.category_code AS category_id,s.title,s.description,s.cover_object_key,
                    CAST(s.price_cents AS CHAR) AS price_cents, s.trade_mode AS service_trade_mode,
                    CAST(s.merchant_id AS CHAR) AS merchant_id,CAST(s.store_id AS CHAR) AS store_id,
                    m.name AS merchant_name,st.name AS store_name,
                    st.latitude,st.longitude,s.published_at
             FROM local_life_services s
             JOIN local_life_categories c ON c.id=s.category_id
             LEFT JOIN stores st ON st.merchant_id=s.merchant_id AND st.id=s.store_id
             LEFT JOIN merchants m ON m.id=s.merchant_id
             WHERE s.public_id=? AND BINARY s.state='published' AND c.visibility=1 AND s.published_at IS NOT NULL AND s.published_at<=UTC_TIMESTAMP()",
            [$publicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }
        $cfg = self::cfg($db);
        $out = self::project($row, $cfg);
        $out['distance_policy_confirmed'] = $cfg['location_mode'] === 'optional';
        $out['trade_mode'] = $cfg['trade_mode'];
        $out['enabled'] = $cfg['enabled'];
        $out['source'] = 'local_life_public';
        return $out;
    }

    private static function project(array $row, array $cfg): array
    {
        require_once __DIR__.'/LocalLifeOps.php';
        $priceCents = $row['price_cents'] ?? null;
        $priceDisplay = null;
        if ($priceCents !== null && $priceCents !== '') {
            $c = (int)$priceCents;
            $priceDisplay = sprintf('%d.%02d', intdiv($c, 100), $c % 100);
        }
        $action = LocalLifeOps::actionFor(
            isset($row['service_trade_mode']) && is_string($row['service_trade_mode']) ? $row['service_trade_mode'] : null,
            $cfg
        );
        return [
            'public_id' => $row['public_id'],
            'category_id' => $row['category_id'],
            'title' => $row['title'],
            'description' => $row['description'],
            'cover_object_key' => $row['cover_object_key'],
            'cover_url' => LocalLifeOps::publicCoverUrl($row['cover_object_key'] ?? null),
            'price_cents' => $priceCents !== null && $priceCents !== '' ? (string)(int)$priceCents : null,
            'price_display' => $priceDisplay,
            'merchant_id' => $row['merchant_id'],
            'store_id' => $row['store_id'],
            'merchant_name' => isset($row['merchant_name']) && is_string($row['merchant_name']) && $row['merchant_name'] !== ''
                ? $row['merchant_name'] : null,
            'store_name' => isset($row['store_name']) && is_string($row['store_name']) && $row['store_name'] !== ''
                ? $row['store_name'] : null,
            'published_at' => $row['published_at'],
            'has_coordinates' => $row['latitude'] !== null && $row['longitude'] !== null,
            'distance_m' => null,
            'action' => $action,
        ];
    }
}
