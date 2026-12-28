<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Consumption gift-zone catalog on top of existing products, SKUs, inventory and orders. */
final class GiftZoneCommerce
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function schemaReady(PDO $db): bool
    {
        $found = (int)self::q(
            $db,
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema=DATABASE() AND table_name IN ('gift_zone_products','gift_pack_items','gift_zone_reward_config')"
        )->fetchColumn();
        return $found === 3;
    }

    public static function requireSchema(PDO $db): void
    {
        if (!self::schemaReady($db)) {
            throw new RuntimeException('GIFT_ZONE_SCHEMA_MISSING');
        }
    }


    public static function rewardConfig(PDO $db): array
    {
        return [
            'policy_version' => 'V1.1',
            'settlement_mode' => 'mall_concession',
            'max_concession_bps' => 5000,
            'consumer_multiplier' => 10,
            'merchant_multiplier' => 2,
            'voucher_burn_bps' => 10000,
            'contribution_ratio_bps' => null,
            'grant_enabled' => false,
            'qualify_on' => 'pending',
            'refund_policy' => 'pending',
            'credit_executable' => false,
            'note' => '依据V1.1技术方案，礼包商品采用商城统一让利结算规则：商家让利最高50%，用户消费值为让利金额的10倍，商家消费值为让利金额的2倍，让利消费券100%销毁。不单独叠加礼包奖励，实际结算以商城已核验能力为准。',
        ];
    }

    public static function saveRewardConfig(
        PDO $db,
        int $actor,
        ?int $ratioBps,
        string $qualifyOn,
        string $refundPolicy
    ): array {
        throw new InvalidArgumentException(
            'GIFT_INDEPENDENT_REWARD_DISABLED'
        );
    }

    public static function listAdmin(PDO $db, int $page, int $size, string $keyword, string $listed): array
    {
        self::requireSchema($db);
        $where = ' WHERE 1=1';
        $args = [];
        if ($keyword !== '') {
            $where .= " AND p.name LIKE ? ESCAPE '!'";
            $args[] = '%'.strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        }
        if ($listed === '1' || $listed === '0') {
            $where .= ' AND g.listed=?';
            $args[] = (int)$listed;
        }
        $total = (int)self::q(
            $db,
            'SELECT COUNT(*) FROM gift_zone_products g JOIN products p ON p.id=g.product_id'.$where,
            $args
        )->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(p.id AS CHAR) AS id, p.name, CAST(p.status AS CHAR) AS status, p.review_status,
                    CAST(g.listed AS CHAR) AS listed, CAST(g.sort_order AS CHAR) AS sort_order,
                    CAST(p.merchant_id AS CHAR) AS merchant_id, m.public_id AS merchant_public_id, m.name AS merchant_name,
                    CAST((SELECT MIN(s.price) FROM product_skus s WHERE s.product_id=p.id AND s.archived_at IS NULL) AS CHAR) AS min_price,
                    CAST((SELECT COUNT(*) FROM gift_pack_items i WHERE i.gift_product_id=p.id) AS CHAR) AS pack_item_count,
                    g.updated_at
             FROM gift_zone_products g
             JOIN products p ON p.id=g.product_id
             JOIN merchants m ON m.id=p.merchant_id
             '.$where.'
             ORDER BY g.updated_at DESC, p.id DESC
             LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        return [
            'items' => $rows,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'reward' => self::rewardConfig($db),
        ];
    }

    public static function readAdmin(PDO $db, string $productId): array
    {
        self::requireSchema($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $productId)) {
            throw new InvalidArgumentException('INVALID_PRODUCT');
        }
        $row = self::q(
            $db,
            'SELECT CAST(p.id AS CHAR) AS id, p.name, CAST(p.status AS CHAR) AS status, p.review_status,
                    CAST(g.listed AS CHAR) AS listed, CAST(g.sort_order AS CHAR) AS sort_order,
                    m.public_id AS merchant_public_id, m.name AS merchant_name, p.shipping_mode, p.free_shipping,
                    p.published_at, g.updated_at
             FROM gift_zone_products g
             JOIN products p ON p.id=g.product_id
             JOIN merchants m ON m.id=p.merchant_id
             WHERE p.id=CAST(? AS UNSIGNED)',
            [$productId]
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('NOT_FOUND');
        }
        $row['items'] = self::packItems($db, $productId);
        $row['reward'] = self::rewardConfig($db);
        return $row;
    }


    public static function saveConfiguration(
        PDO $db,
        int $actor,
        string $productId,
        int $listed,
        int $sortOrder,
        ?array $items
    ): array {
        if ($db->inTransaction()) {
            throw new RuntimeException('TRANSACTION_ALREADY_ACTIVE');
        }

        $db->beginTransaction();

        try {
            self::saveAssociation(
                $db, $actor, $productId, $listed, $sortOrder
            );

            if ($items !== null) {
                self::savePackItems(
                    $db, $actor, $productId, $items
                );
            }

            $saved = self::readAdmin($db, $productId);
            $db->commit();

            return $saved;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }


    private static function requireSellable(
        PDO $db, string $productId
    ): void {
        $row=self::q(
            $db,
            "SELECT p.id
             FROM products p
             JOIN merchants m ON m.id=p.merchant_id
             WHERE p.id=CAST(? AS UNSIGNED)
             AND p.status=1
               AND BINARY p.review_status='approved'
               AND p.published_at IS NOT NULL
               AND p.published_at<=UTC_TIMESTAMP()
               AND p.archived_at IS NULL
               AND p.presale_starts_at IS NULL
               AND p.presale_ends_at IS NULL
               AND m.status=1
               AND BINARY m.review_status='approved'
               AND m.approved_at IS NOT NULL
               AND m.approved_at<=UTC_TIMESTAMP()
               AND m.closed_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM product_skus s
                   JOIN inventory i
                     ON i.merchant_id=s.merchant_id
                    AND i.sku_id=s.id
                   JOIN stores st
                     ON st.merchant_id=i.merchant_id
                    AND st.id=i.store_id
                   WHERE s.merchant_id=p.merchant_id
                     AND s.product_id=p.id
                     AND s.sale_status=1
                     AND s.archived_at IS NULL
                     AND st.status=1
                     AND st.closed_at IS NULL
                     AND i.quantity>i.reserved_quantity
               )
             FOR UPDATE",
            [$productId]
        )->fetchColumn();

        if ($row===false) {
            throw new InvalidArgumentException(
                'GIFT_PRODUCT_NOT_SELLABLE'
            );
        }
    }

    public static function saveAssociation(PDO $db, int $actor, string $productId, int $listed, int $sortOrder): array
    {
        self::requireSchema($db);
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $productId) || ($listed !== 0 && $listed !== 1) || $sortOrder < 0 || $sortOrder > 100000) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        $exists = self::q($db, 'SELECT id FROM products WHERE id=CAST(? AS UNSIGNED)', [$productId])->fetchColumn();
        if ($exists === false) {
            throw new RuntimeException('NOT_FOUND');
        }
        if ($listed===1) {
            self::requireSellable($db,$productId);
        }

        self::q(
            $db,
            'INSERT INTO gift_zone_products(product_id, listed, sort_order, actor_user_id)
             VALUES (CAST(? AS UNSIGNED),?,?,?)
             ON DUPLICATE KEY UPDATE listed=VALUES(listed), sort_order=VALUES(sort_order), actor_user_id=VALUES(actor_user_id)',
            [$productId, $listed, $sortOrder, $actor]
        );
        return self::readAdmin($db, $productId);
    }

    public static function savePackItems(PDO $db, int $actor, string $productId, array $items): array
    {
        self::requireSchema($db);
        self::readAdmin($db, $productId);
        if (!array_is_list($items) || count($items) > 50) {
            throw new InvalidArgumentException('INVALID_ITEMS');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('INVALID_ITEMS');
            }
            $rawSku = $item['sku_id'] ?? null;
            if (!is_string($rawSku) && !is_int($rawSku)) {
                throw new InvalidArgumentException('INVALID_ITEMS');
            }
            $sku = (string)$rawSku;
            $qty = $item['quantity'] ?? null;
            if (!preg_match('/^[1-9][0-9]{0,19}$/D', $sku) || (!is_int($qty) && !is_string($qty)) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string)$qty)) {
                throw new InvalidArgumentException('INVALID_ITEMS');
            }
            if (isset($normalized[$sku])) {
                throw new InvalidArgumentException('DUPLICATE_SKU');
            }
            $normalized[$sku] = (int)$qty;
        }
        $own = !$db->inTransaction();

        if ($own) {
            $db->beginTransaction();
        }

        try {
            $locked = self::q(
                $db,
                'SELECT product_id FROM gift_zone_products
                 WHERE product_id=CAST(? AS UNSIGNED)
                 FOR UPDATE',
                [$productId]
            )->fetchColumn();

            if ($locked === false) {
                throw new RuntimeException('NOT_FOUND');
            }
            self::q($db, 'DELETE FROM gift_pack_items WHERE gift_product_id=CAST(? AS UNSIGNED)', [$productId]);
            foreach ($normalized as $sku => $qty) {
                $ok = self::q($db, 'SELECT id FROM product_skus WHERE id=CAST(? AS UNSIGNED) AND archived_at IS NULL FOR UPDATE', [$sku])->fetchColumn();
                if ($ok === false) {
                    throw new InvalidArgumentException('INVALID_SKU');
                }
                self::q(
                    $db,
                    'INSERT INTO gift_pack_items(gift_product_id, component_sku_id, quantity) VALUES (CAST(? AS UNSIGNED), CAST(? AS UNSIGNED), ?)',
                    [$productId, $sku, $qty]
                );
            }
            self::q($db, 'UPDATE gift_zone_products SET actor_user_id=? WHERE product_id=CAST(? AS UNSIGNED)', [$actor, $productId]);
            $saved = self::readAdmin($db, $productId);
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $saved;
    }

    public static function searchCatalog(PDO $db, string $keyword, int $page, int $size): array
    {
        $where = ' WHERE p.archived_at IS NULL';
        $args = [];
        if ($keyword !== '') {
            $where .= " AND p.name LIKE ? ESCAPE '!'";
            $args[] = '%'.strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        }
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM products p'.$where, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(p.id AS CHAR) AS id, p.name, CAST(p.status AS CHAR) AS status, p.review_status,
                    m.public_id AS merchant_public_id, m.name AS merchant_name
             FROM products p JOIN merchants m ON m.id=p.merchant_id
             '.$where.'
             ORDER BY p.id DESC
             LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'page' => $page, 'page_size' => $size, 'total' => $total];
    }

    public static function listConsumer(PDO $db, int $page, int $size): array
    {
        if (!self::schemaReady($db)) {
            return [
                'query_ok' => true,
                'items' => [],
                'page' => $page,
                'page_size' => $size,
                'total' => 0,
                'note' => '礼包专区商品尚未配置。',
                'reward' => self::rewardConfig($db),
            ];
        }
        require_once __DIR__.'/ConsumerCatalogRead.php';
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
        $total = (int)self::q(
            $db,
            "SELECT COUNT(*) FROM gift_zone_products g
             JOIN products p ON p.id=g.product_id
             JOIN merchants m ON m.id=p.merchant_id
             WHERE g.listed=1 AND p.status=1
               AND BINARY p.review_status='approved'
               AND p.published_at IS NOT NULL
               AND p.published_at<=UTC_TIMESTAMP()
               AND p.archived_at IS NULL
               AND p.presale_starts_at IS NULL
               AND p.presale_ends_at IS NULL
               AND m.status=1
               AND BINARY m.review_status='approved'
               AND m.approved_at IS NOT NULL
               AND m.approved_at<=UTC_TIMESTAMP()
               AND m.closed_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM product_skus s
                   JOIN inventory i
                     ON i.merchant_id=s.merchant_id
                    AND i.sku_id=s.id
                   JOIN stores st
                     ON st.merchant_id=i.merchant_id
                    AND st.id=i.store_id
                   WHERE s.merchant_id=p.merchant_id
                     AND s.product_id=p.id
                     AND s.sale_status=1
                     AND s.archived_at IS NULL
                     AND st.status=1
                     AND st.closed_at IS NULL
                     AND i.quantity>i.reserved_quantity
               )"
        )->fetchColumn();
        $offset = ($page - 1) * $size;
        $ids = self::q(
            $db,
            "SELECT CAST(p.id AS CHAR) AS id
             FROM gift_zone_products g
             JOIN products p ON p.id=g.product_id
             JOIN merchants m ON m.id=p.merchant_id
             WHERE g.listed=1 AND p.status=1
               AND BINARY p.review_status='approved'
               AND p.published_at IS NOT NULL
               AND p.published_at<=UTC_TIMESTAMP()
               AND p.archived_at IS NULL
               AND p.presale_starts_at IS NULL
               AND p.presale_ends_at IS NULL
               AND m.status=1
               AND BINARY m.review_status='approved'
               AND m.approved_at IS NOT NULL
               AND m.approved_at<=UTC_TIMESTAMP()
               AND m.closed_at IS NULL
               AND EXISTS (
                   SELECT 1 FROM product_skus s
                   JOIN inventory i
                     ON i.merchant_id=s.merchant_id
                    AND i.sku_id=s.id
                   JOIN stores st
                     ON st.merchant_id=i.merchant_id
                    AND st.id=i.store_id
                   WHERE s.merchant_id=p.merchant_id
                     AND s.product_id=p.id
                     AND s.sale_status=1
                     AND s.archived_at IS NULL
                     AND st.status=1
                     AND st.closed_at IS NULL
                     AND i.quantity>i.reserved_quantity
               )
             ORDER BY g.sort_order ASC, p.id DESC
             LIMIT ".$size.' OFFSET '.$offset
        )->fetchAll(PDO::FETCH_COLUMN);
        $items = [];
        foreach ($ids as $id) {
            try {
                $detail = ConsumerCatalogRead::read($db, ['id' => (string)$id], true);
            } catch (DomainException) {
                continue;
            }
            $cover = !empty($detail['cover_url']) ? '/api/app/v1/products/'.$detail['id'].'/cover' : null;
            $items[] = [
                'id' => $detail['id'],
                'product_id' => $detail['id'],
                'title' => $detail['name'],
                'subtitle' => $detail['subtitle'] ?: ('¥'.($detail['min_price'] ?? '')),
                'min_price' => $detail['min_price'] ?? null,
                'list_price' => $detail['list_price'] ?? null,
                'cover_url' => $cover,
                'art' => $cover ?: 'static/gifts/gift-red.svg',
                'pack_items' => self::packItems($db, (string)$id),
                'kind' => 'gift_product',
                'claim_enabled' => false,
            ];
        }
        $result = [
            'query_ok' => true,
            'items' => $items,
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'has_more' => ($offset + count($ids)) < $total,
            'note' => '礼包专区展示真实商城商品，采用V1.1商城统一让利结算规则，不额外叠加礼包消费值。',
            'reward' => self::rewardConfig($db),
        ];
        if ($own) {
            $db->commit();
        }
        return $result;
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function consumerDetail(PDO $db, string $productId): ?array
    {
        if (!self::schemaReady($db) || !preg_match('/^[1-9][0-9]{0,19}$/D', $productId)) {
            return null;
        }
        $listed = self::q(
            $db,
            'SELECT listed FROM gift_zone_products WHERE product_id=CAST(? AS UNSIGNED)',
            [$productId]
        )->fetchColumn();
        if ($listed === false || (int)$listed !== 1) {
            return null;
        }
        require_once __DIR__.'/ConsumerCatalogRead.php';
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $detail = ConsumerCatalogRead::read($db, ['id' => $productId], true);
        } catch (DomainException) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            return null;
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $detail['pack_items'] = self::packItems($db, $productId);
        $detail['kind'] = 'gift_product';
        $detail['reward'] = self::rewardConfig($db);
        $detail['claim_enabled'] = false;
        $detail['product_id'] = $detail['id'];
        if (!empty($detail['cover_url'])) {
            $detail['cover_url'] = '/api/app/v1/products/'.$detail['id'].'/cover';
        }
        if ($own) {
            $db->commit();
        }
        return $detail;
    }

    public static function listedProduct(PDO $db, string $productId): bool
    {
        if (!self::schemaReady($db) || !preg_match('/^[1-9][0-9]{0,19}$/D', $productId)) {
            return false;
        }
        $listed = self::q($db, 'SELECT listed FROM gift_zone_products WHERE product_id=CAST(? AS UNSIGNED)', [$productId])->fetchColumn();
        return $listed !== false && (int)$listed === 1;
    }

    public static function attachCatalogDetail(PDO $db, array $detail): array
    {
        $id = (string)($detail['id'] ?? '');
        if ($id === '' || !self::schemaReady($db)) {
            return $detail;
        }
        $listed = self::q($db, 'SELECT listed FROM gift_zone_products WHERE product_id=CAST(? AS UNSIGNED)', [$id])->fetchColumn();
        if ($listed === false) {
            return $detail;
        }
        $detail['pack_items'] = self::packItems($db, $id);
        $detail['gift_zone'] = (int)$listed === 1;
        $detail['reward'] = self::rewardConfig($db);
        return $detail;
    }

    public static function searchSkus(PDO $db, string $keyword, int $page, int $size): array
    {
        $where = ' WHERE s.archived_at IS NULL AND p.archived_at IS NULL';
        $args = [];
        if ($keyword !== '') {
            $where .= " AND (p.name LIKE ? ESCAPE '!' OR s.sku_code LIKE ? ESCAPE '!' OR s.spec_label LIKE ? ESCAPE '!')";
            $like = '%'.strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            array_push($args, $like, $like, $like);
        }
        $total = (int)self::q($db, 'SELECT COUNT(*) FROM product_skus s JOIN products p ON p.id=s.product_id'.$where, $args)->fetchColumn();
        $offset = ($page - 1) * $size;
        $rows = self::q(
            $db,
            'SELECT CAST(s.id AS CHAR) AS id, s.sku_code, s.spec_label, CAST(s.price AS CHAR) AS price,
                    CAST(s.product_id AS CHAR) AS product_id, p.name AS product_name, m.name AS merchant_name
             FROM product_skus s
             JOIN products p ON p.id=s.product_id
             JOIN merchants m ON m.id=p.merchant_id
             '.$where.'
             ORDER BY s.id DESC
             LIMIT '.$size.' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $rows, 'page' => $page, 'page_size' => $size, 'total' => $total];
    }

    public static function packItems(PDO $db, string $productId): array
    {
        if (!self::schemaReady($db)) {
            return [];
        }
        return self::q(
            $db,
            'SELECT CAST(i.component_sku_id AS CHAR) AS sku_id, CAST(i.quantity AS CHAR) AS quantity,
                    s.sku_code, s.spec_label, p.name AS product_name, CAST(s.product_id AS CHAR) AS product_id
             FROM gift_pack_items i
             JOIN product_skus s ON s.id=i.component_sku_id
             JOIN products p ON p.id=s.product_id
             WHERE i.gift_product_id=CAST(? AS UNSIGNED)
             ORDER BY i.id',
            [$productId]
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
