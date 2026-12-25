<?php
declare(strict_types=1);

namespace app;

use PDO;
use InvalidArgumentException;
use DomainException;

/** Merchant-owned shop categories. Does not publish products or change platform taxonomy. */
final class MerchantCategoryOps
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

    public static function list(PDO $db, string $merchant): array
    {
        $rows = self::q($db, 'SELECT CAST(id AS CHAR) AS id, name, CAST(parent_id AS CHAR) AS parent_id, CAST(visibility AS CHAR) AS visibility, CAST(sort_order AS CHAR) AS sort_order FROM product_categories WHERE merchant_id=? ORDER BY sort_order IS NULL, sort_order, id', [$merchant])->fetchAll();
        return ['items' => $rows, 'total' => count($rows)];
    }

    public static function save(PDO $db, string $merchant, string $json): array
    {
        if (strlen($json) > 4096) throw new InvalidArgumentException('body');
        try {
            $body = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('body');
        }
        if (!$body instanceof \stdClass) throw new InvalidArgumentException('body');
        $allowed = ['id', 'name'];
        if (array_diff(array_keys(get_object_vars($body)), $allowed) !== []) throw new InvalidArgumentException('body');
        $name = self::name($body->name ?? null);
        $id = property_exists($body, 'id') ? self::id($body->id) : null;
        $dup = self::q($db, 'SELECT CAST(id AS CHAR) FROM product_categories WHERE merchant_id=? AND name=?' . ($id ? ' AND id<>?' : ''), $id ? [$merchant, $name, $id] : [$merchant, $name])->fetchColumn();
        if ($dup !== false) throw new DomainException('CATEGORY_NAME_CONFLICT');
        if ($id === null) {
            $count = (int) self::q($db, 'SELECT COUNT(*) FROM product_categories WHERE merchant_id=?', [$merchant])->fetchColumn();
            if ($count >= 200) throw new DomainException('CATEGORY_LIMIT');
            $sort = (int) self::q($db, 'SELECT COALESCE(MAX(sort_order),0)+1 FROM product_categories WHERE merchant_id=?', [$merchant])->fetchColumn();
            self::q($db, 'INSERT INTO product_categories(merchant_id,parent_id,name,visibility,sort_order,created_at,updated_at) VALUES (?,NULL,?,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$merchant, $name, $sort]);
            $id = (string) $db->lastInsertId();
        } else {
            $exists = self::q($db, 'SELECT id FROM product_categories WHERE merchant_id=? AND id=? FOR UPDATE', [$merchant, $id])->fetchColumn();
            if ($exists === false) throw new DomainException('NOT_FOUND');
            self::q($db, 'UPDATE product_categories SET name=?,updated_at=UTC_TIMESTAMP() WHERE merchant_id=? AND id=?', [$name, $merchant, $id]);
        }
        $row = self::q($db, 'SELECT CAST(id AS CHAR) AS id, name, CAST(parent_id AS CHAR) AS parent_id, CAST(visibility AS CHAR) AS visibility, CAST(sort_order AS CHAR) AS sort_order FROM product_categories WHERE merchant_id=? AND id=?', [$merchant, $id])->fetch();
        return ['record' => $row];
    }
}
