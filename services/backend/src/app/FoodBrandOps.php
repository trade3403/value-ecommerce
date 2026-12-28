<?php
declare(strict_types=1);
namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Admin-published food brand/menu catalog; consumer order intents. */
final class FoodBrandOps
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureConfig(PDO $db): void
    {
        self::q($db, 'INSERT IGNORE INTO food_ops_config(id,enabled,trade_mode) VALUES (1,1,\'order\')');
    }

    public static function readConfig(PDO $db): array
    {
        self::ensureConfig($db);
        $row = self::q($db, 'SELECT * FROM food_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'enabled' => ((int)($row['enabled'] ?? 1)) === 1,
            'trade_mode' => in_array(($row['trade_mode'] ?? 'order'), ['browse_only', 'order'], true) ? $row['trade_mode'] : 'order',
            'updated_at' => $row['updated_at'] ?? null,
            'note' => '大牌点餐目录由后台发布；默认开放点餐下单意向。',
        ];
    }

    public static function saveConfig(PDO $db, int $actorId, array $body): array
    {
        self::ensureConfig($db);
        $enabled = self::bool01($body['enabled'] ?? null);
        $trade = $body['trade_mode'] ?? 'order';
        if (!in_array($trade, ['browse_only', 'order'], true)) {
            throw new InvalidArgumentException('INVALID_TRADE_MODE');
        }
        self::q(
            $db,
            'UPDATE food_ops_config SET enabled=?, trade_mode=?, actor_user_id=?, updated_at=UTC_TIMESTAMP() WHERE id=1',
            [$enabled, $trade, $actorId]
        );
        return self::readConfig($db);
    }

    public static function categories(): array
    {
        return [
            'items' => [
                ['id' => 'all', 'label' => '全部', 'icon' => 'cutlery'],
                ['id' => 'burger', 'label' => '汉堡', 'icon' => 'burger'],
                ['id' => 'coffee', 'label' => '咖啡', 'icon' => 'coffee'],
                ['id' => 'salad', 'label' => '轻食', 'icon' => 'salad'],
                ['id' => 'noodles', 'label' => '面食', 'icon' => 'cutlery'],
            ],
            'source' => 'food_catalog',
            'preview' => false,
        ];
    }

    public static function listStores(PDO $db, int $page, int $size, string $category, string $keyword): array
    {
        $cfg = self::readConfig($db);
        if (!$cfg['enabled']) {
            throw new DomainException('FOOD_DISABLED');
        }
        $where = ['b.state=\'published\''];
        $args = [];
        if ($category !== '' && $category !== 'all') {
            $where[] = 'b.category_code=?';
            $args[] = $category;
        }
        if ($keyword !== '') {
            $where[] = '(b.title LIKE ? OR b.description LIKE ? OR EXISTS (
                SELECT 1 FROM food_menu_items m
                WHERE m.brand_id=b.id AND m.state=\'published\' AND m.title LIKE ?
            ))';
            $like = '%'.$keyword.'%';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM food_brands b WHERE '.$sqlWhere, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT b.public_id, b.category_code AS category_id, b.title, b.description, b.cover_object_key,
                    (SELECT MIN(m.price_cents) FROM food_menu_items m WHERE m.brand_id=b.id AND m.state=\'published\') AS min_price_cents
             FROM food_brands b WHERE '.$sqlWhere.' ORDER BY b.published_at DESC, b.id DESC LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $coverKey = is_string($row['cover_object_key'] ?? null) ? $row['cover_object_key'] : '';
            $minCents = $row['min_price_cents'];
            $priceNote = '价格以页面为准';
            $priceDisplay = null;
            if ($minCents !== null && $minCents !== '') {
                $priceDisplay = sprintf('%d.%02d', intdiv((int)$minCents, 100), ((int)$minCents) % 100);
                $priceNote = '¥'.$priceDisplay.' 起';
            }
            $items[] = [
                'public_id' => $row['public_id'],
                'category_id' => $row['category_id'],
                'title' => $row['title'],
                'description' => $row['description'] ?? '',
                'distance_label' => '',
                'distance_authorized' => false,
                'price_note' => $priceNote,
                'price_display' => $priceDisplay,
                'cover_object_key' => $coverKey,
                'cover_url' => self::publicCoverUrl($coverKey) ?: '',
                'menu' => ['available' => $cfg['trade_mode'] === 'order', 'blocked_reason' => $cfg['trade_mode'] === 'order' ? null : '当前为仅浏览', 'path' => ''],
                'brand' => ['available' => true, 'path' => ''],
                'preview' => false,
            ];
        }
        return [
            'items' => $items,
            'categories' => self::categories()['items'],
            'banner' => [
                'title' => '精选餐厅美食',
                'subtitle' => '多样选择 · 轻松点餐',
                'image_url' => '/static/home/food.webp',
                'preview' => false,
            ],
            'category' => $category === '' ? 'all' : $category,
            'keyword' => $keyword,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'truncated' => ($page * $size) < $total,
            'location' => ['authorized' => false, 'label' => '定位关闭', 'note' => '定位关闭时不展示距离。'],
            'source' => 'food_catalog',
            'preview' => false,
            'trade_mode' => $cfg['trade_mode'],
            'note' => '大牌点餐目录由后台发布。',
        ];
    }

    public static function brandDetail(PDO $db, string $publicId): array
    {
        $cfg = self::readConfig($db);
        if (!$cfg['enabled']) {
            throw new DomainException('FOOD_DISABLED');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,32}$/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $row = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, public_id, category_code, title, description, cover_object_key FROM food_brands WHERE public_id=? AND state=\'published\'',
            [$publicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        $menu = self::q(
            $db,
            'SELECT public_id, title, CAST(price_cents AS CHAR) AS price_cents FROM food_menu_items WHERE brand_id=CAST(? AS UNSIGNED) AND state=\'published\' ORDER BY id',
            [$row['id']]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($menu as &$item) {
            $item['price_display'] = sprintf('%d.%02d', intdiv((int)$item['price_cents'], 100), ((int)$item['price_cents']) % 100);
        }
        unset($item);
        $canOrder = $cfg['trade_mode'] === 'order';
        $coverKey = is_string($row['cover_object_key'] ?? null) ? $row['cover_object_key'] : '';
        return [
            'query_ok' => true,
            'preview' => false,
            'item' => [
                'id' => $row['public_id'],
                'name' => $row['title'],
                'name_display' => $row['title'],
                'intro' => $row['description'] ?? '',
                'intro_note' => $row['description'] ?: '已发布的餐饮品牌',
                'missing_note' => '',
                'cover_object_key' => $coverKey,
                'cover_url' => self::publicCoverUrl($coverKey) ?: '',
                'channel_label' => '点餐',
                'channel_value' => $canOrder ? '可提交点餐意向' : '仅浏览',
                'channel_hint' => '提交后仅登记意向，不会直接扣款。',
                'menu' => $menu,
                'order_enabled' => $canOrder,
                'order_label' => $canOrder ? '提交点餐' : '仅浏览',
                'order_blocked_reason' => $canOrder ? '' : '当前为仅浏览',
            ],
        ];
    }

    public static function menu(PDO $db, string $publicId): array
    {
        $detail = self::brandDetail($db, $publicId);
        return [
            'store_id' => $publicId,
            'available' => !empty($detail['item']['order_enabled']),
            'items' => $detail['item']['menu'],
            'blocked_reason' => $detail['item']['order_blocked_reason'] ?: null,
            'source' => 'food_catalog',
            'preview' => false,
        ];
    }

    public static function listCatalog(PDO $db): array
    {
        $brands = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, public_id, category_code, title, description, cover_object_key, state, published_at FROM food_brands ORDER BY id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = self::q(
            $db,
            'SELECT CAST(m.id AS CHAR) AS id, m.public_id, CAST(m.brand_id AS CHAR) AS brand_id, b.title AS brand_title, m.title, CAST(m.price_cents AS CHAR) AS price_cents, m.state
             FROM food_menu_items m JOIN food_brands b ON b.id=m.brand_id ORDER BY m.id DESC LIMIT 200'
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['brands' => $brands, 'menu_items' => $items, 'config' => self::readConfig($db)];
    }

    public static function saveBrand(PDO $db, int $actorId, array $body): array
    {
        $title = isset($body['title']) && is_string($body['title']) ? trim($body['title']) : '';
        if (isset($body['description']) && !is_string($body['description'])) {
            throw new InvalidArgumentException('INVALID_BRAND');
        }
        $desc = isset($body['description']) ? trim($body['description']) : '';
        if (mb_strlen($desc) > 500) {
            throw new InvalidArgumentException('INVALID_BRAND');
        }
        $cat = $body['category_code'] ?? 'burger';
        $cover = array_key_exists('cover_object_key', $body) ? self::normalizeCoverKey($body['cover_object_key']) : null;
        if ($title === '' || mb_strlen($title) > 160 || !is_string($cat) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $cat)) {
            throw new InvalidArgumentException('INVALID_BRAND');
        }
        if (isset($body['public_id']) && !is_string($body['public_id'])) {
            throw new InvalidArgumentException('INVALID_PUBLIC_ID');
        }
        $publicId = isset($body['public_id']) && is_string($body['public_id']) && $body['public_id'] !== ''
            ? $body['public_id']
            : bin2hex(random_bytes(12));
        if (!preg_match('/^[A-Za-z0-9_-]{8,32}$/D', $publicId)) {
            throw new InvalidArgumentException('INVALID_PUBLIC_ID');
        }
        $exists = self::q($db, 'SELECT id FROM food_brands WHERE public_id=?', [$publicId])->fetchColumn();
        if ($exists === false) {
            self::q(
                $db,
                'INSERT INTO food_brands(public_id,category_code,title,description,cover_object_key,state,published_at) VALUES (?,?,?,?,?,\'published\',UTC_TIMESTAMP())',
                [$publicId, $cat, $title, $desc === '' ? null : $desc, $cover]
            );
        } else {
            if (array_key_exists('cover_object_key', $body)) {
                self::q(
                    $db,
                    'UPDATE food_brands SET category_code=?, title=?, description=?, cover_object_key=?, state=\'published\', published_at=COALESCE(published_at,UTC_TIMESTAMP()), updated_at=UTC_TIMESTAMP() WHERE public_id=?',
                    [$cat, $title, $desc === '' ? null : $desc, $cover, $publicId]
                );
            } else {
                self::q(
                    $db,
                    'UPDATE food_brands SET category_code=?, title=?, description=?, state=\'published\', published_at=COALESCE(published_at,UTC_TIMESTAMP()), updated_at=UTC_TIMESTAMP() WHERE public_id=?',
                    [$cat, $title, $desc === '' ? null : $desc, $publicId]
                );
            }
        }
        return self::listCatalog($db);
    }

    public static function saveMenuItem(PDO $db, array $body): array
    {
        $brandPublic = $body['brand_public_id'] ?? null;
        $title = isset($body['title']) && is_string($body['title']) ? trim($body['title']) : '';
        $price = $body['price_cents'] ?? null;
        if (!is_string($brandPublic) || $title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('INVALID_MENU');
        }
        if (is_string($price) && preg_match('/^(0|[1-9][0-9]{0,10})$/D', $price)) {
            $cents = (int)$price;
        } elseif (is_int($price)) {
            if ($price < 0 || $price > 99999999999) {
                throw new InvalidArgumentException('INVALID_PRICE');
            }
            $cents = $price;
        } else {
            throw new InvalidArgumentException('INVALID_PRICE');
        }
        $brandId = self::q($db, 'SELECT id FROM food_brands WHERE public_id=?', [$brandPublic])->fetchColumn();
        if ($brandId === false) {
            throw new RuntimeException('NOT_FOUND');
        }
        $publicId = bin2hex(random_bytes(12));
        self::q(
            $db,
            'INSERT INTO food_menu_items(brand_id,public_id,title,price_cents,state) VALUES (?,?,?,?,\'published\')',
            [(int)$brandId, $publicId, $title, $cents]
        );
        return self::listCatalog($db);
    }

    public static function order(PDO $db, int $userId, string $brandPublicId, string $eventKey, ?string $itemPublicId, int $qty, string $note): array
    {
        $cfg = self::readConfig($db);
        if (!$cfg['enabled'] || $cfg['trade_mode'] !== 'order') {
            throw new DomainException('FOOD_ORDER_DISABLED');
        }
        if ($itemPublicId === '') $itemPublicId = null;
        if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey) || $qty < 1 || $qty > 99 || mb_strlen($note) > 255) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $brand = self::q($db, 'SELECT id, title FROM food_brands WHERE public_id=? AND state=\'published\'', [$brandPublicId])->fetch(PDO::FETCH_ASSOC);
        if (!$brand) {
            throw new RuntimeException('NOT_FOUND');
        }
        if (is_string($itemPublicId) && $itemPublicId !== '') {
            $menuHit = self::q(
                $db,
                'SELECT id FROM food_menu_items WHERE public_id=? AND brand_id=? AND state=\'published\'',
                [$itemPublicId, (int)$brand['id']]
            )->fetchColumn();
            if ($menuHit === false) {
                throw new RuntimeException('NOT_FOUND');
            }
        }
        $prior = self::q($db, 'SELECT id, state,brand_id,item_public_id,quantity,note FROM food_order_intents WHERE user_id=? AND event_key=?', [$userId, $eventKey])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if ((string)$prior['brand_id'] !== (string)$brand['id'] || ($prior['item_public_id'] ?? null) !== $itemPublicId || (int)$prior['quantity'] !== $qty || (string)($prior['note'] ?? '') !== $note) {
                throw new \DomainException('IDEMPOTENCY_CONFLICT');
            }
            return ['ordered' => true, 'replayed' => true, 'intent_id' => (string)$prior['id'], 'title' => $brand['title'], 'note' => '点餐意向已登记'];
        }
        try {
            self::q(
                $db,
                'INSERT INTO food_order_intents(brand_id,user_id,event_key,item_public_id,quantity,state,note) VALUES (?,?,?,?,?,\'submitted\',?)',
                [(int)$brand['id'], $userId, $eventKey, $itemPublicId, $qty, $note === '' ? null : $note]
            );
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062 || $db->inTransaction()) throw $e;
            if (!self::q($db, 'SELECT id FROM food_order_intents WHERE user_id=? AND event_key=?', [$userId, $eventKey])->fetchColumn()) throw $e;
            return self::order($db, $userId, $brandPublicId, $eventKey, $itemPublicId, $qty, $note);
        }
        return [
            'ordered' => true,
            'replayed' => false,
            'intent_id' => (string)$db->lastInsertId(),
            'title' => $brand['title'],
            'note' => '点餐意向已登记，待门店确认。',
        ];
    }



    public static function listAdminIntents(
        PDO $db, int $page, int $size
    ): array {
        if ($page < 1 || $page > 10000
            || $size < 1 || $size > 100) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $total = (int)self::q(
            $db,
            'SELECT COUNT(*) FROM food_order_intents'
        )->fetchColumn();

        $offset = ($page - 1) * $size;

        $rows = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS intent_id, CAST(i.user_id AS CHAR) AS user_id, b.public_id AS brand_public_id, b.title AS current_title, i.item_public_id,i.quantity, i.state,i.created_at FROM food_order_intents i JOIN food_brands b ON b.id=i.brand_id ORDER BY i.created_at DESC, i.id DESC LIMIT '
                .$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$rows,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total,
            'has_more'=>($page*$size)<$total
        ];
    }

    public static function listIntents(
        PDO $db, int $userId, int $page, int $size
    ): array {
        if ($userId < 1 || $page < 1 || $page > 10000
            || $size < 1 || $size > 100) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $total = (int)self::q(
            $db,
            'SELECT COUNT(*) FROM food_order_intents WHERE user_id=?',
            [$userId]
        )->fetchColumn();

        $offset = ($page - 1) * $size;

        $rows = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS intent_id, b.public_id AS brand_public_id, b.title AS current_title, i.item_public_id,i.quantity, i.state,i.note,i.created_at FROM food_order_intents i JOIN food_brands b ON b.id=i.brand_id WHERE i.user_id=? ORDER BY i.id DESC LIMIT '.$size.' OFFSET '.$offset,
            [$userId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$rows,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total,
            'has_more'=>($page*$size)<$total
        ];
    }

    public static function publicCoverUrl(mixed $key): ?string
    {
        if (!is_string($key)) {
            return null;
        }
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (preg_match('#\A/?(static/(?:home|food)/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp))\z#D', $key, $m)) {
            return '/'.$m[1];
        }
        return null;
    }

    public static function normalizeCoverKey(mixed $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }
        if (!is_string($key)) {
            throw new InvalidArgumentException('INVALID_COVER');
        }
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (preg_match('#\A/?(static/(?:home|food)/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp))\z#D', $key, $m)) {
            return $m[1];
        }
        throw new InvalidArgumentException('INVALID_COVER');
    }

    private static function bool01(mixed $v): int
    {
        if ($v === true || $v === 1 || $v === '1' || $v === 'true') {
            return 1;
        }
        if ($v === false || $v === 0 || $v === '0' || $v === 'false') {
            return 0;
        }
        throw new InvalidArgumentException('INVALID_BOOL');
    }
}
