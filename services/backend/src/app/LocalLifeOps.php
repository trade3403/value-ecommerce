<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Admin-configurable local-life trade mode + catalog publish. */
final class LocalLifeOps
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function ensureConfig(PDO $db): void
    {
        self::q(
            $db,
            'INSERT IGNORE INTO local_life_ops_config(id,enabled,trade_mode,location_mode)
             VALUES (1,1,\'purchase\',\'off\')'
        );
    }

    public static function readConfig(PDO $db): array
    {
        self::ensureConfig($db);
        $row = self::q($db, 'SELECT * FROM local_life_ops_config WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        return self::configShape($row);
    }

    public static function saveConfig(PDO $db, int $actorId, array $body): array
    {
        self::ensureConfig($db);
        $enabled = self::bool01($body['enabled'] ?? null);
        $trade = $body['trade_mode'] ?? 'purchase';
        if (!in_array($trade, ['browse_only', 'purchase', 'book'], true)) {
            throw new InvalidArgumentException('INVALID_TRADE_MODE');
        }
        $loc = $body['location_mode'] ?? 'off';
        if (!in_array($loc, ['off', 'optional'], true)) {
            throw new InvalidArgumentException('INVALID_LOCATION_MODE');
        }
        self::q(
            $db,
            'UPDATE local_life_ops_config SET enabled=?, trade_mode=?, location_mode=?, actor_user_id=?, updated_at=UTC_TIMESTAMP() WHERE id=1',
            [$enabled, $trade, $loc, $actorId]
        );
        return self::readConfig($db);
    }

    public static function listCatalog(PDO $db, int $page, int $size): array
    {
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM local_life_services')->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(s.id AS CHAR) AS id, s.public_id, c.category_code, c.label AS category_label,
                    s.title, s.description, s.cover_object_key, CAST(s.price_cents AS CHAR) AS price_cents, s.trade_mode, s.state,
                    CAST(s.merchant_id AS CHAR) AS merchant_id, CAST(s.store_id AS CHAR) AS store_id, s.published_at
             FROM local_life_services s
             JOIN local_life_categories c ON c.id=s.category_id
             ORDER BY s.id DESC LIMIT '.$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_ASSOC);
        $cats = self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id, category_code, label, icon_code, CAST(sort_order AS CHAR) AS sort_order, visibility
             FROM local_life_categories ORDER BY sort_order,id'
        )->fetchAll(PDO::FETCH_ASSOC);
        return [
            'items' => $rows,
            'categories' => $cats,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'config' => self::readConfig($db),
            'note' => '本地生活展示已确认；交易模式（仅浏览/购买/预约）由后台配置。',
        ];
    }

    public static function saveCategory(PDO $db, int $actorId, array $body): array
    {
        $code = $body['category_code'] ?? null;
        $label = $body['label'] ?? null;
        if (!is_string($code) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $code)) {
            throw new InvalidArgumentException('INVALID_CATEGORY');
        }
        if (!is_string($label)) {
            throw new InvalidArgumentException('INVALID_LABEL');
        }
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80) {
            throw new InvalidArgumentException('INVALID_LABEL');
        }
        $icon = $body['icon_code'] ?? 'life';
        if (!is_string($icon) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $icon)) {
            throw new InvalidArgumentException('INVALID_ICON');
        }
        $sort = isset($body['sort_order']) ? (int)$body['sort_order'] : 0;
        $vis = isset($body['visibility']) ? self::bool01($body['visibility']) : 1;
        self::q(
            $db,
            'INSERT INTO local_life_categories(category_code,label,icon_code,sort_order,visibility)
             VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE label=VALUES(label), icon_code=VALUES(icon_code),
               sort_order=VALUES(sort_order), visibility=VALUES(visibility)',
            [$code, $label, $icon, $sort, $vis]
        );
        return self::listCatalog($db, 1, 20);
    }

    public static function saveService(PDO $db, int $actorId, array $body): array
    {
        $title = isset($body['title']) && is_string($body['title']) ? trim($body['title']) : '';
        $desc = isset($body['description']) && is_string($body['description']) ? trim($body['description']) : '';
        $catCode = $body['category_code'] ?? null;
        if ($title === '' || mb_strlen($title) > 160 || $desc === '' || mb_strlen($desc) > 500) {
            throw new InvalidArgumentException('INVALID_SERVICE');
        }
        if (!is_string($catCode) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $catCode)) {
            throw new InvalidArgumentException('INVALID_CATEGORY');
        }
        $catId = self::q($db, 'SELECT id FROM local_life_categories WHERE category_code=?', [$catCode])->fetchColumn();
        if ($catId === false) {
            throw new RuntimeException('NOT_FOUND');
        }
        $price = null;
        if (array_key_exists('price_cents', $body) && $body['price_cents'] !== null && $body['price_cents'] !== '') {
            if (is_int($body['price_cents'])) {
                if ($body['price_cents'] < 0 || $body['price_cents'] > 99999999999) {
                    throw new InvalidArgumentException('INVALID_PRICE');
                }
                $price = $body['price_cents'];
            } elseif (is_string($body['price_cents']) && preg_match('/^(0|[1-9][0-9]{0,10})$/D', $body['price_cents'])) {
                $price = (int)$body['price_cents'];
            } else {
                throw new InvalidArgumentException('INVALID_PRICE');
            }
        }
        $trade = $body['trade_mode'] ?? null;
        if ($trade !== null && $trade !== '') {
            if (!in_array($trade, ['browse_only', 'purchase', 'book'], true)) {
                throw new InvalidArgumentException('INVALID_TRADE_MODE');
            }
        } else {
            $trade = null;
        }
        $state = $body['state'] ?? 'published';
        if (!in_array($state, ['draft', 'published', 'archived'], true)) {
            throw new InvalidArgumentException('INVALID_STATE');
        }
        $merchantId = null;
        $storeId = null;
        $merchantInput = $body['merchant_public_id'] ?? null;
        $storeInput = $body['store_id'] ?? null;
        $hasMerchant = $merchantInput !== null && $merchantInput !== '';
        $hasStore = $storeInput !== null && $storeInput !== '';

        if ($hasMerchant && (!is_string($merchantInput) || trim($merchantInput) === '')) {
            throw new InvalidArgumentException('INVALID_MERCHANT');
        }
        if ($hasStore) {
            if (!$hasMerchant) {
                throw new InvalidArgumentException('MERCHANT_REQUIRED');
            }
            if ((!is_int($storeInput) && !is_string($storeInput))
                || !preg_match('/^[1-9][0-9]{0,18}$/D', (string)$storeInput)
                || (string)(int)$storeInput !== (string)$storeInput) {
                throw new InvalidArgumentException('INVALID_STORE');
            }
        }
        if ($hasMerchant) {
            $merchantId = (int)self::q($db, 'SELECT id FROM merchants WHERE public_id=?', [$body['merchant_public_id']])->fetchColumn();
            if ($merchantId < 1) {
                throw new RuntimeException('NOT_FOUND');
            }
            if ($hasStore) {
                $storeId = (int)$body['store_id'];
                $ok = self::q($db, 'SELECT id FROM stores WHERE merchant_id=? AND id=?', [$merchantId, $storeId])->fetchColumn();
                if ($ok === false) {
                    throw new RuntimeException('NOT_FOUND');
                }
            }
        }
        $coverProvided = array_key_exists('cover_object_key', $body);
        $cover = $coverProvided ? self::normalizeCoverKey($body['cover_object_key']) : null;
        $publicId = $body['public_id'] ?? null;
        if ($publicId === null || $publicId === '') {
            $publicId = bin2hex(random_bytes(12));
            self::q(
                $db,
                'INSERT INTO local_life_services(
                    public_id,category_id,merchant_id,store_id,title,description,cover_object_key,price_cents,trade_mode,state,published_at
                 ) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                [$publicId, (int)$catId, $merchantId, $storeId, $title, $desc, $cover, $price, $trade, $state]
            );
        } else {
            if (!is_string($publicId) || !preg_match('/^[a-zA-Z0-9_-]{8,32}$/D', $publicId)) {
                throw new InvalidArgumentException('INVALID_PUBLIC_ID');
            }
            $exists = self::q($db, 'SELECT id FROM local_life_services WHERE public_id=?', [$publicId])->fetchColumn();
            if ($exists === false) {
                throw new RuntimeException('NOT_FOUND');
            }
            if ($coverProvided) {
                self::q(
                    $db,
                    'UPDATE local_life_services SET category_id=?, merchant_id=?, store_id=?, title=?, description=?,
                        cover_object_key=?, price_cents=?, trade_mode=?, state=?,
                        published_at=CASE WHEN ?=\'published\' THEN COALESCE(published_at,UTC_TIMESTAMP()) ELSE published_at END,
                        updated_at=UTC_TIMESTAMP()
                     WHERE public_id=?',
                    [(int)$catId, $merchantId, $storeId, $title, $desc, $cover, $price, $trade, $state, $state, $publicId]
                );
            } else {
                self::q(
                    $db,
                    'UPDATE local_life_services SET category_id=?, merchant_id=?, store_id=?, title=?, description=?,
                        price_cents=?, trade_mode=?, state=?,
                        published_at=CASE WHEN ?=\'published\' THEN COALESCE(published_at,UTC_TIMESTAMP()) ELSE published_at END,
                        updated_at=UTC_TIMESTAMP()
                     WHERE public_id=?',
                    [(int)$catId, $merchantId, $storeId, $title, $desc, $price, $trade, $state, $state, $publicId]
                );
            }
        }
        return self::listCatalog($db, 1, 20);
    }

    public static function book(PDO $db, int $userId, int $actorId, string $publicId, string $eventKey, string $note = ''): array
    {
        $cfg = self::readConfig($db);
        if (!$cfg['enabled']) {
            throw new RuntimeException('LOCAL_LIFE_DISABLED');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{8,32}$/D', $publicId) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $eventKey)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        if (mb_strlen($note) > 255) {
            throw new InvalidArgumentException('INVALID_NOTE');
        }
        $svc = self::q(
            $db,
            "SELECT s.id, s.title, s.trade_mode FROM local_life_services s
             JOIN local_life_categories c ON c.id=s.category_id
             WHERE s.public_id=? AND s.state='published' AND c.visibility=1 AND s.published_at IS NOT NULL AND s.published_at<=UTC_TIMESTAMP()",
            [$publicId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$svc) {
            throw new RuntimeException('NOT_FOUND');
        }
        $mode = $svc['trade_mode'] ?: $cfg['trade_mode'];
        if ($mode === 'browse_only') {
            throw new RuntimeException('TRADE_DISABLED');
        }
        if ($mode !== 'book' && $mode !== 'purchase') {
            throw new RuntimeException('TRADE_DISABLED');
        }
        $prior = self::q(
            $db,
            'SELECT id, state,service_id,trade_mode,note FROM local_life_booking_intents WHERE user_id=? AND event_key=?',
            [$userId, $eventKey]
        )->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if ((string)$prior['service_id'] !== (string)$svc['id'] || $prior['trade_mode'] !== $mode || (string)($prior['note'] ?? '') !== $note) {
                throw new \DomainException('IDEMPOTENCY_CONFLICT');
            }
            return [
                'booked' => true,
                'replayed' => true,
                'intent_id' => (string)$prior['id'],
                'trade_mode' => $mode,
                'title' => $svc['title'],
                'note' => '预约/下单意向已登记（本地记录，非第三方履约）。',
            ];
        }
        try {
            self::q(
                $db,
                'INSERT INTO local_life_booking_intents(service_id,user_id,actor_user_id,event_key,trade_mode,state,note)
                 VALUES (?,?,?,?,?,?,?)',
                [(int)$svc['id'], $userId, $actorId, $eventKey, $mode, 'submitted', $note !== '' ? $note : null]
            );
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062 || $db->inTransaction()) throw $e;
            if (!self::q($db, 'SELECT id FROM local_life_booking_intents WHERE user_id=? AND event_key=?', [$userId, $eventKey])->fetchColumn()) throw $e;
            return self::book($db, $userId, $actorId, $publicId, $eventKey, $note);
        }
        return [
            'booked' => true,
            'replayed' => false,
            'intent_id' => (string)$db->lastInsertId(),
            'trade_mode' => $mode,
            'title' => $svc['title'],
            'note' => $mode === 'purchase'
                ? '购买意向已登记，尚未生成正式支付订单。'
                : '预约意向已登记，待门店确认。',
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
            'SELECT COUNT(*) FROM local_life_booking_intents'
        )->fetchColumn();

        $offset = ($page - 1) * $size;

        $rows = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS intent_id, CAST(i.user_id AS CHAR) AS user_id, s.public_id AS service_public_id, s.title AS current_title, i.trade_mode,i.state,i.created_at FROM local_life_booking_intents i JOIN local_life_services s ON s.id=i.service_id ORDER BY i.created_at DESC, i.id DESC LIMIT '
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
            'SELECT COUNT(*) FROM local_life_booking_intents WHERE user_id=?',
            [$userId]
        )->fetchColumn();

        $offset = ($page - 1) * $size;

        $rows = self::q(
            $db,
            'SELECT CAST(i.id AS CHAR) AS intent_id, s.public_id AS service_public_id, s.title AS current_title, i.trade_mode,i.state,i.note,i.created_at FROM local_life_booking_intents i JOIN local_life_services s ON s.id=i.service_id WHERE i.user_id=? ORDER BY i.id DESC LIMIT '.$size.' OFFSET '.$offset,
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
        if (preg_match('#\A/?(static/(?:home|local-life)/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp))\z#D', $key, $m)) {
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
        if (preg_match('#\A/?(static/(?:home|local-life)/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp))\z#D', $key, $m)) {
            return $m[1];
        }
        if (preg_match('#\Alocal/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)\z#D', $key)) {
            return $key;
        }
        throw new InvalidArgumentException('INVALID_COVER');
    }

    public static function actionFor(?string $serviceTrade, array $cfg): array
    {
        if (!$cfg['enabled']) {
            return ['available' => false, 'label' => '本地生活未开放', 'blocked_reason' => '本地生活已关闭', 'trade_mode' => 'browse_only'];
        }
        $mode = $serviceTrade ?: $cfg['trade_mode'];
        if ($mode === 'browse_only') {
            return ['available' => false, 'label' => '仅可浏览', 'blocked_reason' => '当前为仅浏览模式', 'trade_mode' => $mode];
        }
        if ($mode === 'purchase') {
            return ['available' => true, 'label' => '下单/购买', 'blocked_reason' => null, 'trade_mode' => $mode];
        }
        return ['available' => true, 'label' => '预约', 'blocked_reason' => null, 'trade_mode' => $mode];
    }

    private static function configShape(array $row): array
    {
        return [
            'enabled' => ((int)($row['enabled'] ?? 1)) === 1,
            'trade_mode' => (string)($row['trade_mode'] ?? 'purchase'),
            'location_mode' => (string)($row['location_mode'] ?? 'off'),
            'updated_at' => $row['updated_at'] ?? null,
            'trade_modes' => [
                ['value' => 'browse_only', 'label' => '仅浏览'],
                ['value' => 'purchase', 'label' => '购买/下单'],
                ['value' => 'book', 'label' => '预约'],
            ],
            'note' => '展示已确认；交易模式后台可配。定位默认关闭，不伪造距离。',
        ];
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
