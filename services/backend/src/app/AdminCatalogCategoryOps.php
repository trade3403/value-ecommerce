<?php
declare(strict_types=1);

namespace app;

use PDO;
use InvalidArgumentException;
use DomainException;

/** Platform admin maintains shop categories and the platform taxonomy. Merchants only select. */
final class AdminCatalogCategoryOps
{
    private static function q(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $s = $db->prepare($sql);
        $s->execute($args);
        return $s;
    }

    private static function id(mixed $v): string
    {
        if (!is_string($v) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $v) || (strlen($v) === 20 && strcmp($v, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('id');
        }
        return $v;
    }

    private static function name(mixed $v): string
    {
        if (!is_string($v)) throw new InvalidArgumentException('name');
        $name = trim($v);
        if ($name === '' || preg_match('/\A[^\p{C}<>]{1,120}\z/uD', $name) !== 1 || preg_match('/\S/u', $name) !== 1) {
            throw new InvalidArgumentException('name');
        }
        return $name;
    }

    private static function sort(mixed $v): ?int
    {
        if ($v === null || $v === '') return null;
        if (is_int($v) && $v >= 0 && $v <= 999999) return $v;
        if (is_string($v) && preg_match('/\A[0-9]{1,6}\z/D', $v)) return (int) $v;
        throw new InvalidArgumentException('sort');
    }

    private static function imageKey(mixed $v): ?string
    {
        if ($v === null || $v === '') return null;
        if (!is_string($v) || !preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $v)) {
            throw new InvalidArgumentException('image_key');
        }
        return $v;
    }

    private static function requireImage(PDO $db, ?string $key): void
    {
        if ($key === null) return;
        require_once __DIR__ . '/CatalogImageUpload.php';
        CatalogImageUpload::registeredPlatform($db, $key, true);
    }

    private static function body(string $json, array $allowed): \stdClass
    {
        if (strlen($json) > 4096) throw new InvalidArgumentException('body');
        try {
            $body = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('body');
        }
        if (!$body instanceof \stdClass) throw new InvalidArgumentException('body');
        if (array_diff(array_keys(get_object_vars($body)), $allowed) !== []) throw new InvalidArgumentException('body');
        return $body;
    }

    private static function merchantId(PDO $db, mixed $public): string
    {
        if (!is_string($public) || !preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D', $public)) {
            throw new InvalidArgumentException('merchant');
        }
        $id = self::q($db, 'SELECT CAST(id AS CHAR) FROM merchants WHERE public_id=? AND status=1', [$public])->fetchColumn();
        if ($id === false) throw new DomainException('NOT_FOUND');
        return (string) $id;
    }

    private static function payloadUses(PDO $db, string $sql, string $id): bool
    {
        return self::q($db, $sql, [$id, $id])->fetchColumn() !== false;
    }

    private static function shopInUse(PDO $db, string $merchant, string $id): bool
    {
        if (self::q($db, 'SELECT id FROM products WHERE merchant_id=? AND category_id=? LIMIT 1', [$merchant, $id])->fetchColumn() !== false) {
            return true;
        }
        $draft = "SELECT d.id FROM %s d JOIN %s r ON r.merchant_id=d.merchant_id AND r.draft_id=d.id AND r.revision=d.revision WHERE d.merchant_id=? AND (JSON_UNQUOTE(JSON_EXTRACT(r.payload,'$.category_id'))=? OR CAST(JSON_EXTRACT(r.payload,'$.category_id') AS CHAR)=?) LIMIT 1";
        if (self::q($db, sprintf($draft, 'merchant_catalog_drafts', 'merchant_catalog_draft_revisions'), [$merchant, $id, $id])->fetchColumn() !== false) {
            return true;
        }
        if (self::q($db, sprintf($draft, 'catalog_product_drafts', 'catalog_product_draft_revisions'), [$merchant, $id, $id])->fetchColumn() !== false) {
            return true;
        }
        return false;
    }

    private static function platformInUse(PDO $db, string $id): bool
    {
        if (self::q($db, 'SELECT product_id FROM product_catalog_links WHERE platform_category_id=? LIMIT 1', [$id])->fetchColumn() !== false) {
            return true;
        }
        $draft = "SELECT d.id FROM %s d JOIN %s r ON r.merchant_id=d.merchant_id AND r.draft_id=d.id AND r.revision=d.revision WHERE (JSON_UNQUOTE(JSON_EXTRACT(r.payload,'$.platform_category_id'))=? OR CAST(JSON_EXTRACT(r.payload,'$.platform_category_id') AS CHAR)=?) LIMIT 1";
        if (self::payloadUses($db, sprintf($draft, 'merchant_catalog_drafts', 'merchant_catalog_draft_revisions'), $id)) {
            return true;
        }
        if (self::payloadUses($db, sprintf($draft, 'catalog_product_drafts', 'catalog_product_draft_revisions'), $id)) {
            return true;
        }
        return false;
    }

    private static function platformLevel(PDO $db, string $id): int
    {
        $level = 0;
        $current = $id;
        while ($current !== null && $current !== '') {
            $level++;
            if ($level > 3) throw new DomainException('CATEGORY_DEPTH');
            $parent = self::q($db, 'SELECT CAST(parent_id AS CHAR) FROM platform_catalog_categories WHERE id=?', [$current])->fetchColumn();
            if ($parent === false) throw new DomainException('NOT_FOUND');
            $current = $parent === null || $parent === '' ? null : (string) $parent;
        }
        return $level;
    }

    public static function listPlatform(PDO $db): array
    {
        $rows = self::q($db, 'SELECT CAST(c.id AS CHAR) AS id, CAST(c.parent_id AS CHAR) AS parent_id, c.category_name AS name, CAST(c.sort_order AS CHAR) AS sort_order, c.status, c.icon_key, a.object_key AS image_key FROM platform_catalog_categories c LEFT JOIN platform_catalog_image_assets a ON BINARY a.object_key=BINARY c.icon_key ORDER BY c.sort_order, c.id')->fetchAll();
        $byId = [];
        foreach ($rows as $row) $byId[$row['id']] = $row;
        $items = [];
        foreach ($rows as $row) {
            $level = 1;
            $path = [$row['name']];
            $parent = $row['parent_id'];
            while ($parent !== null && $parent !== '' && isset($byId[$parent])) {
                $level++;
                array_unshift($path, $byId[$parent]['name']);
                $parent = $byId[$parent]['parent_id'];
            }
            $hasChildren = false;
            foreach ($rows as $child) {
                if ($child['parent_id'] === $row['id']) { $hasChildren = true; break; }
            }
            $inUse = self::platformInUse($db, $row['id']);
            $imageKey = is_string($row['image_key'] ?? null) ? $row['image_key'] : '';
            $items[] = [
                'id' => $row['id'],
                'parent_id' => $row['parent_id'],
                'name' => $row['name'],
                'level' => (string) $level,
                'path' => implode(' / ', $path),
                'sort_order' => $row['sort_order'],
                'status' => $row['status'],
                'image_key' => $imageKey,
                'has_image' => $imageKey !== '',
                'has_children' => $hasChildren,
                'in_use' => $inUse,
                'can_add_child' => $level < 3 && !($inUse && !$hasChildren),
                'can_delete' => !$hasChildren && !$inUse,
            ];
        }
        return ['items' => $items, 'total' => count($items)];
    }

    public static function detailPlatform(PDO $db, mixed $id): array
    {
        $wanted = self::id(is_int($id) ? (string) $id : $id);
        foreach (self::listPlatform($db)['items'] as $item) {
            if ($item['id'] === $wanted) return ['record' => $item];
        }
        throw new DomainException('NOT_FOUND');
    }

    public static function savePlatform(PDO $db, string $json): array
    {
        $body = self::body($json, ['name', 'parent_id', 'sort_order', 'image_key']);
        $name = self::name($body->name ?? null);
        $wantedSort = self::sort($body->sort_order ?? null);
        $imageKey = property_exists($body, 'image_key') ? self::imageKey($body->image_key) : null;
        self::requireImage($db, $imageKey);
        $parent = null;
        if (property_exists($body, 'parent_id') && $body->parent_id !== null && $body->parent_id !== '') {
            $parent = self::id(is_int($body->parent_id) ? (string) $body->parent_id : $body->parent_id);
            $exists = self::q($db, 'SELECT CAST(id AS CHAR) FROM platform_catalog_categories WHERE id=? FOR UPDATE', [$parent])->fetchColumn();
            if ($exists === false) throw new DomainException('NOT_FOUND');
            $level = self::platformLevel($db, $parent);
            if ($level >= 3) throw new DomainException('CATEGORY_DEPTH');
            $leafUsed = self::q($db, 'SELECT id FROM platform_catalog_categories WHERE parent_id=? LIMIT 1', [$parent])->fetchColumn() === false
                && self::platformInUse($db, $parent);
            if ($leafUsed) throw new DomainException('CATEGORY_IN_USE');
        }
        $dup = self::q($db, 'SELECT id FROM platform_catalog_categories WHERE category_name=? AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id=?') . ' LIMIT 1', $parent === null ? [$name] : [$name, $parent])->fetchColumn();
        if ($dup !== false) throw new DomainException('CATEGORY_NAME_CONFLICT');
        $count = (int) self::q($db, 'SELECT COUNT(*) FROM platform_catalog_categories')->fetchColumn();
        if ($count >= 500) throw new DomainException('CATEGORY_LIMIT');
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code = 'pc' . bin2hex(random_bytes(8));
            if (self::q($db, 'SELECT id FROM platform_catalog_categories WHERE category_code=?', [$code])->fetchColumn() === false) break;
            $code = '';
        }
        if ($code === '') throw new DomainException('CATEGORY_LIMIT');
        $sort = $wantedSort ?? (int) self::q($db, 'SELECT COALESCE(MAX(sort_order),0)+1 FROM platform_catalog_categories WHERE ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id=?'), $parent === null ? [] : [$parent])->fetchColumn();
        self::q($db, 'INSERT INTO platform_catalog_categories(parent_id,category_code,category_name,icon_key,sort_order,status,created_at,updated_at) VALUES (?,?,?,?,?,\'draft\',UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$parent, $code, $name, $imageKey, $sort]);
        $id = (string) $db->lastInsertId();
        $listed = self::listPlatform($db);
        foreach ($listed['items'] as $item) {
            if ($item['id'] === $id) return ['record' => $item];
        }
        throw new DomainException('NOT_FOUND');
    }

    public static function deletePlatform(PDO $db, string $json): array
    {
        $body = self::body($json, ['id']);
        $id = self::id(is_int($body->id ?? null) ? (string) $body->id : ($body->id ?? null));
        $exists = self::q($db, 'SELECT CAST(id AS CHAR) FROM platform_catalog_categories WHERE id=? FOR UPDATE', [$id])->fetchColumn();
        if ($exists === false) throw new DomainException('NOT_FOUND');
        if (self::q($db, 'SELECT id FROM platform_catalog_categories WHERE parent_id=? LIMIT 1 FOR UPDATE', [$id])->fetchColumn() !== false) {
            throw new DomainException('CATEGORY_HAS_CHILDREN');
        }
        if (self::platformInUse($db, $id)) throw new DomainException('CATEGORY_IN_USE');
        try {
            self::q($db, 'DELETE FROM platform_catalog_categories WHERE id=?', [$id]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') throw new DomainException('CATEGORY_IN_USE');
            throw $e;
        }
        return ['deleted' => $id];
    }

    public static function updatePlatform(PDO $db, string $json): array
    {
        $body = self::body($json, ['id', 'name', 'sort_order', 'image_key']);
        $id = self::id(is_int($body->id ?? null) ? (string) $body->id : ($body->id ?? null));
        $name = self::name($body->name ?? null);
        $sort = self::sort($body->sort_order ?? null);
        $row = self::q($db, 'SELECT CAST(id AS CHAR) AS id, CAST(parent_id AS CHAR) AS parent_id, CAST(sort_order AS CHAR) AS sort_order, icon_key FROM platform_catalog_categories WHERE id=? FOR UPDATE', [$id])->fetch();
        if (!$row) throw new DomainException('NOT_FOUND');
        $parent = $row['parent_id'];
        $dup = self::q($db, 'SELECT id FROM platform_catalog_categories WHERE category_name=? AND id<>? AND ' . ($parent === null || $parent === '' ? 'parent_id IS NULL' : 'parent_id=?') . ' LIMIT 1', $parent === null || $parent === '' ? [$name, $id] : [$name, $id, $parent])->fetchColumn();
        if ($dup !== false) throw new DomainException('CATEGORY_NAME_CONFLICT');
        $imageKey = $row['icon_key'] === null || $row['icon_key'] === '' ? null : (string) $row['icon_key'];
        if (property_exists($body, 'image_key')) {
            $imageKey = self::imageKey($body->image_key);
            self::requireImage($db, $imageKey);
        }
        // Detach the category key only. Shared files stay if another category or product still references them.
        self::q($db, 'UPDATE platform_catalog_categories SET category_name=?, sort_order=?, icon_key=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$name, $sort ?? (int) $row['sort_order'], $imageKey, $id]);
        $listed = self::listPlatform($db);
        foreach ($listed['items'] as $item) {
            if ($item['id'] === $id) return ['record' => $item];
        }
        throw new DomainException('NOT_FOUND');
    }

    public static function listMerchants(PDO $db): array
    {
        $rows = self::q($db, 'SELECT public_id, name FROM merchants WHERE status=1 ORDER BY id')->fetchAll();
        return ['items' => $rows, 'total' => count($rows)];
    }

    public static function listShop(PDO $db, mixed $public): array
    {
        $merchant = self::merchantId($db, $public);
        $rows = self::q($db, 'SELECT CAST(id AS CHAR) AS id, name, CAST(parent_id AS CHAR) AS parent_id, CAST(sort_order AS CHAR) AS sort_order, CAST(visibility AS CHAR) AS visibility FROM product_categories WHERE merchant_id=? ORDER BY sort_order IS NULL, sort_order, id', [$merchant])->fetchAll();
        $items = [];
        foreach ($rows as $row) {
            $inUse = self::shopInUse($db, $merchant, $row['id']);
            $items[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'parent_id' => $row['parent_id'],
                'sort_order' => $row['sort_order'],
                'visibility' => $row['visibility'],
                'in_use' => $inUse,
                'can_delete' => !$inUse,
            ];
        }
        return ['items' => $items, 'total' => count($items), 'merchant_public_id' => $public];
    }

    public static function saveShop(PDO $db, string $json): array
    {
        $body = self::body($json, ['merchant_public_id', 'name', 'sort_order']);
        $merchant = self::merchantId($db, $body->merchant_public_id ?? null);
        $name = self::name($body->name ?? null);
        $wantedSort = self::sort($body->sort_order ?? null);
        $dup = self::q($db, 'SELECT id FROM product_categories WHERE merchant_id=? AND name=? LIMIT 1', [$merchant, $name])->fetchColumn();
        if ($dup !== false) throw new DomainException('CATEGORY_NAME_CONFLICT');
        $count = (int) self::q($db, 'SELECT COUNT(*) FROM product_categories WHERE merchant_id=?', [$merchant])->fetchColumn();
        if ($count >= 200) throw new DomainException('CATEGORY_LIMIT');
        $sort = $wantedSort ?? (int) self::q($db, 'SELECT COALESCE(MAX(sort_order),0)+1 FROM product_categories WHERE merchant_id=?', [$merchant])->fetchColumn();
        self::q($db, 'INSERT INTO product_categories(merchant_id,parent_id,name,visibility,sort_order,created_at,updated_at) VALUES (?,NULL,?,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$merchant, $name, $sort]);
        $id = (string) $db->lastInsertId();
        $row = self::q($db, 'SELECT CAST(id AS CHAR) AS id, name, CAST(parent_id AS CHAR) AS parent_id, CAST(sort_order AS CHAR) AS sort_order, CAST(visibility AS CHAR) AS visibility FROM product_categories WHERE merchant_id=? AND id=?', [$merchant, $id])->fetch();
        $row['in_use'] = false;
        $row['can_delete'] = true;
        return ['record' => $row];
    }

    public static function updateShop(PDO $db, string $json): array
    {
        $body = self::body($json, ['merchant_public_id', 'id', 'name', 'sort_order']);
        $merchant = self::merchantId($db, $body->merchant_public_id ?? null);
        $id = self::id(is_int($body->id ?? null) ? (string) $body->id : ($body->id ?? null));
        $name = self::name($body->name ?? null);
        $sort = self::sort($body->sort_order ?? null);
        $row = self::q($db, 'SELECT CAST(id AS CHAR) AS id, CAST(sort_order AS CHAR) AS sort_order FROM product_categories WHERE merchant_id=? AND id=? FOR UPDATE', [$merchant, $id])->fetch();
        if (!$row) throw new DomainException('NOT_FOUND');
        $dup = self::q($db, 'SELECT id FROM product_categories WHERE merchant_id=? AND name=? AND id<>? LIMIT 1', [$merchant, $name, $id])->fetchColumn();
        if ($dup !== false) throw new DomainException('CATEGORY_NAME_CONFLICT');
        self::q($db, 'UPDATE product_categories SET name=?, sort_order=?, updated_at=UTC_TIMESTAMP() WHERE merchant_id=? AND id=?', [$name, $sort ?? (int) ($row['sort_order'] ?: 0), $merchant, $id]);
        $saved = self::q($db, 'SELECT CAST(id AS CHAR) AS id, name, CAST(parent_id AS CHAR) AS parent_id, CAST(sort_order AS CHAR) AS sort_order, CAST(visibility AS CHAR) AS visibility FROM product_categories WHERE merchant_id=? AND id=?', [$merchant, $id])->fetch();
        $saved['in_use'] = self::shopInUse($db, $merchant, $id);
        $saved['can_delete'] = !$saved['in_use'];
        return ['record' => $saved];
    }

    public static function deleteShop(PDO $db, string $json): array
    {
        $body = self::body($json, ['merchant_public_id', 'id']);
        $merchant = self::merchantId($db, $body->merchant_public_id ?? null);
        $id = self::id(is_int($body->id ?? null) ? (string) $body->id : ($body->id ?? null));
        $exists = self::q($db, 'SELECT id FROM product_categories WHERE merchant_id=? AND id=? FOR UPDATE', [$merchant, $id])->fetchColumn();
        if ($exists === false) throw new DomainException('NOT_FOUND');
        if (self::shopInUse($db, $merchant, $id)) throw new DomainException('CATEGORY_IN_USE');
        try {
            self::q($db, 'DELETE FROM product_categories WHERE merchant_id=? AND id=?', [$merchant, $id]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') throw new DomainException('CATEGORY_IN_USE');
            throw $e;
        }
        return ['deleted' => $id];
    }
}
