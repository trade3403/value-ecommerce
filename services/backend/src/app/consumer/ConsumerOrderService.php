<?php
declare(strict_types=1);

namespace app\consumer;

use app\BeijingTime;
use app\ConsumerCatalogRead;
use PDO;

require_once dirname(__DIR__).'/BeijingTime.php';
use think\Request;
use think\Response;

final class ConsumerOrderService
{
    private static function response(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::response(['code' => $code, 'message' => $code], $status);
    }

    private static function context(Request $request): array|Response
    {
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        return ConsumerAuthService::consumerContext($request);
    }

    private static function publicId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12})$/Di', $value)
            ? strtolower($value)
            : null;
    }

    public static function listing(Request $request): Response
    {
        $params = $request->get(false);
        if (trim((string) $request->getContent()) !== '' || array_diff(array_keys($params), ['page', 'page_size', 'status', 'date_from', 'date_to', 'sort', 'keyword']) !== []) {
            return self::error('INVALID_REQUEST', 422);
        }
        $page = self::positiveInt($params['page'] ?? '1', 1000000);
        $size = self::positiveInt($params['page_size'] ?? '100', 100);
        if ($page === null || $size === null) {
            return self::error('INVALID_REQUEST', 422);
        }
        $status = $params['status'] ?? null;
        $from = $params['date_from'] ?? null;
        $to = $params['date_to'] ?? null;
        $sort = $params['sort'] ?? 'newest';
        $keyword = $params['keyword'] ?? '';
        if (!is_string($keyword)
            || strlen($keyword) > 400
            || preg_match('//u', $keyword) !== 1
            || preg_match('/[\\x00-\\x1f\\x7f]/', $keyword)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $keyword = trim($keyword);
        if (preg_match('/^.{0,100}$/usD', $keyword) !== 1) {
            return self::error('INVALID_REQUEST', 422);
        }
        if (($status !== null && (!is_string($status) || !preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $status)))
            || ($from !== null && !self::validDate($from))
            || ($to !== null && !self::validDate($to))
            || ($from !== null && $to !== null && $from > $to)
            || !in_array($sort, ['newest', 'oldest'], true)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $context = ConsumerAuthService::consumerContext($request);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $db = $context['db'];
            $userId = $context['session']['user_id'];
            $offset = ($page - 1) * $size;
            $scope = ' FROM orders o JOIN merchants m ON m.id=o.merchant_id JOIN stores st ON st.merchant_id=o.merchant_id AND st.id=o.store_id WHERE o.buyer_id=CAST(? AS UNSIGNED) AND o.archived_at IS NULL';
            $bindings = [$userId];
            if ($status !== null) {
                $bucket = match ($status) {
                    'pending_payment' => ['draft', 'reserved'],
                    'pending_shipment' => ['paid'],
                    'pending_receipt' => ['shipped'],
                    'pending_review' => ['received'],
                    default => [$status],
                };
                $scope .= ' AND o.status IN (' . implode(',', array_fill(0, count($bucket), '?')) . ')';
                foreach ($bucket as $stored) {
                    $bindings[] = $stored;
                }
            }
            if ($from !== null) {
                $scope .= ' AND o.created_at >= ?';
                $bindings[] = BeijingTime::utcStartOfDay($from);
            }
            if ($to !== null) {
                $scope .= ' AND o.created_at < ?';
                $bindings[] = BeijingTime::utcStartOfNextDay($to);
            }
            if ($keyword !== '') {
                $scope .= ' AND (
                    LOCATE(?, CAST(o.public_id AS CHAR)) > 0
                    OR LOCATE(?, st.name) > 0
                    OR LOCATE(?, m.name) > 0
                    OR EXISTS (
                        SELECT 1 FROM order_items search_item
                        WHERE search_item.merchant_id=o.merchant_id
                        AND search_item.order_id=o.id
                        AND (
                            LOCATE(?, search_item.product_name_snapshot) > 0
                            OR LOCATE(?, search_item.sku_name_snapshot) > 0
                        )
                    )
                )';
                for ($i = 0; $i < 5; $i++) {
                    $bindings[] = $keyword;
                }
            }

            $direction = $sort === 'oldest' ? 'ASC' : 'DESC';
            $count = $db->prepare('SELECT COUNT(*)' . $scope);
            $count->execute($bindings);
            $total = (int) $count->fetchColumn();
            $query = $db->prepare('SELECT CAST(o.id AS CHAR) AS id,CAST(o.merchant_id AS CHAR) AS merchant_id,CAST(o.public_id AS CHAR) AS public_id,o.status,CAST(o.total_amount AS CHAR) AS total_amount,o.created_at,m.name AS merchant_name,st.name AS store_name,CAST((SELECT COUNT(*) FROM order_items oi WHERE oi.merchant_id=o.merchant_id AND oi.order_id=o.id) AS CHAR) AS item_count' . $scope . ' ORDER BY o.created_at ' . $direction . ',o.id ' . $direction . ' LIMIT ' . $size . ' OFFSET ' . $offset);
            $query->execute($bindings);
            $rows = $query->fetchAll();
            $db->beginTransaction();
            $covers = [];
            foreach ($rows as &$row) {
                $row['items'] = self::orderItems($db, (string) $row['merchant_id'], (string) $row['id'], 20, 0, $covers);
                unset($row['id'], $row['merchant_id']);
            }
            unset($row);
            $db->commit();
            return self::response(['data' => [
                'items' => $rows,
                'page' => $page,
                'page_size' => $size,
                'total' => $total,
                'truncated' => $total > $offset + $size,
            ]]);
        } catch (\Throwable) {
            if (isset($db) && $db->inTransaction()) { $db->rollBack(); }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function validDate(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function positiveInt(mixed $value, int $max): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $raw = (string) $value;
        if (!preg_match('/^[1-9][0-9]{0,6}$/D', $raw)) {
            return null;
        }
        $number = (int) $raw;
        return $number <= $max ? $number : null;
    }

    public static function detail(Request $request): Response
    {
        $params = $request->get(false);
        if (array_diff(array_keys($params), ['page','page_size']) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $page = self::positiveInt($params['page'] ?? '1', 1000000);
        $size = self::positiveInt($params['page_size'] ?? '100', 100);
        if ($page === null || $size === null) { return self::error('INVALID_REQUEST',422); }
        $context = ConsumerAuthService::consumerContext($request);
        if ($context instanceof Response) {
            return $context;
        }
        $publicId = self::publicId($request->route('id'));
        if ($publicId === null) {
            return self::error('NOT_FOUND', 404);
        }

        try {
            $db = $context['db'];
            $db->beginTransaction();
            $query = $db->prepare(
                'SELECT o.id,o.merchant_id,CAST(o.public_id AS CHAR) AS public_id,o.status,CAST(o.total_amount AS CHAR) AS total_amount,o.created_at,m.name AS merchant_name,st.name AS store_name FROM orders o JOIN merchants m ON m.id=o.merchant_id JOIN stores st ON st.merchant_id=o.merchant_id AND st.id=o.store_id WHERE o.public_id=? AND o.buyer_id=CAST(? AS UNSIGNED) AND o.archived_at IS NULL LIMIT 1'
            );
            $query->execute([$publicId, $context['session']['user_id']]);
            $order = $query->fetch();
            if (!$order) {
                $db->rollBack();
                return self::error('NOT_FOUND', 404);
            }
            $count = $db->prepare('SELECT COUNT(*) FROM order_items WHERE merchant_id=? AND order_id=?');
            $count->execute([$order['merchant_id'], $order['id']]);
            $total = (int) $count->fetchColumn();
            $covers = [];
            $order['items'] = self::orderItems($db, (string) $order['merchant_id'], (string) $order['id'], $size, ($page - 1) * $size, $covers);

            require_once dirname(__DIR__).'/OrderGiftSnapshotRead.php';

            $order['items'] = \app\OrderGiftSnapshotRead::attach(
                $db,
                (string)$order['merchant_id'],
                (string)$order['id'],
                $order['items']
            );
            $order['items_page'] = $page;
            $order['items_page_size'] = $size;
            $order['items_total'] = $total;
            $order['items_truncated'] = $total > ($page - 1) * $size + count($order['items']);
            $pay = $db->prepare("SELECT payment_channel, state FROM order_payment_intents WHERE merchant_id=? AND order_id=? AND payer_user_id=CAST(? AS UNSIGNED) ORDER BY id DESC LIMIT 1");
            $pay->execute([$order['merchant_id'], $order['id'], $context['session']['user_id']]);
            $intent = $pay->fetch(\PDO::FETCH_ASSOC);
            if (is_array($intent) && ($intent['state'] ?? '') === 'verified_paid') {
                $channel = (string) ($intent['payment_channel'] ?? '');
                $order['payment_method'] = $channel === 'local_test' ? '本地测试支付' : ($channel === 'wechat' ? '微信支付' : '已支付');
            } elseif (in_array((string) $order['status'], ['draft', 'reserved'], true)) {
                $order['payment_method'] = '待支付';
            }
            $db->commit();
            unset($order['id'], $order['merchant_id']);
            return self::response(['data' => ['record' => $order]]);
        } catch (\Throwable) {
            if (isset($db) && $db->inTransaction()) { $db->rollBack(); }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    /** @param array<string,string> $covers */
    private static function orderItems(PDO $db, string $merchantId, string $orderId, int $size, int $offset, array &$covers): array
    {
        $items = $db->prepare(
            'SELECT CAST(oi.id AS CHAR) AS id,CAST(oi.id AS CHAR) AS order_item_id,CAST(oi.sku_id AS CHAR) AS sku_id,oi.sku_name_snapshot,oi.product_name_snapshot,oi.spec_label_snapshot,CAST(oi.quantity AS CHAR) AS quantity,CAST(oi.unit_price AS CHAR) AS unit_price,CAST(ps.product_id AS CHAR) AS product_id FROM order_items oi LEFT JOIN product_skus ps ON ps.merchant_id=oi.merchant_id AND ps.id=oi.sku_id WHERE oi.merchant_id=? AND oi.order_id=? ORDER BY oi.id LIMIT ' . $size . ' OFFSET ' . $offset
        );
        $items->execute([$merchantId, $orderId]);
        $rows = [];
        foreach ($items->fetchAll() as $row) {
            $productId = is_string($row['product_id'] ?? null) ? $row['product_id'] : '';
            $name = trim((string) ($row['product_name_snapshot'] ?? ''));
            if ($name === '') {
                $name = (string) ($row['sku_name_snapshot'] ?? '');
            }
            $rows[] = [
                'id' => (string) $row['id'],
                'order_item_id' => (string) $row['order_item_id'],
                'sku_id' => (string) $row['sku_id'],
                'product_id' => $productId,
                'sku_name_snapshot' => (string) ($row['sku_name_snapshot'] ?? ''),
                'name' => $name,
                'spec_label' => trim((string) ($row['spec_label_snapshot'] ?? '')),
                'quantity' => (string) $row['quantity'],
                'unit_price' => (string) $row['unit_price'],
                'cover_url' => self::coverUrl($db, $productId, $covers),
            ];
        }
        return $rows;
    }

    /** @param array<string,string> $covers */
    private static function coverUrl(PDO $db, string $productId, array &$covers): string
    {
        if ($productId === '') {
            return '';
        }
        if (!array_key_exists($productId, $covers)) {
            $covers[$productId] = ConsumerCatalogRead::publicCoverUrl($db, $productId) ?? '';
        }
        return $covers[$productId];
    }
}
