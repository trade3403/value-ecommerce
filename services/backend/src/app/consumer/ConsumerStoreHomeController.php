<?php
declare(strict_types=1);

namespace app\consumer;

require_once __DIR__ . '/ConsumerCapability.php';

use app\ConsumerCatalogRead;
use PDO;
use think\Request;
use think\Response;

final class ConsumerStoreHomeController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function database(): PDO
    {
        $host = getenv('VALUE_DB_HOST');
        $name = getenv('VALUE_DB_NAME');
        $user = getenv('VALUE_DB_USER');
        $password = getenv('VALUE_DB_PASSWORD');
        $port = getenv('VALUE_DB_PORT') ?: '3306';
        if (!$host || !$name || !$user || $password === false) {
            throw new \RuntimeException('Database unavailable');
        }
        $db = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $db->exec("SET time_zone='+00:00'");
        return $db;
    }

    private static function coverPath(array &$row): void
    {
        if (($row['cover_url'] ?? null) !== null) {
            $row['cover_url'] = '/api/app/v1/products/' . $row['id'] . '/cover';
        }
    }

    /** @return array{db:PDO,user_id:?string}|Response */
    private static function optionalConsumer(Request $request): array|Response
    {
        $header = $request->header('authorization', '');
        if (!is_string($header) || $header === '') {
            return ['db' => self::database(), 'user_id' => null];
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        return ['db' => $ctx['db'], 'user_id' => (string) $ctx['session']['user_id']];
    }

    public static function show(Request $request): Response
    {
        if (!ConsumerCapability::enabledUnlessOff('CONSUMER_CATALOG_ENABLED')) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $query = $request->get(false);
        if (!is_array($query) || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        if (array_diff(array_keys($query), ['page', 'page_size', 'keyword', 'sort']) !== []) {
            return self::error('INVALID_REQUEST', 422);
        }
        $storeId = $request->route('id');
        if (!is_string($storeId) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $storeId)) {
            return self::error('NOT_FOUND', 404);
        }
        $page = (string) ($query['page'] ?? '1');
        $size = (string) ($query['page_size'] ?? '4');
        $keyword = $query['keyword'] ?? '';
        if (!is_string($keyword)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $auth = self::optionalConsumer($request);
        if ($auth instanceof Response) {
            return $auth;
        }
        $db = $auth['db'];
        $userId = $auth['user_id'];
        try {
            $db->beginTransaction();
            $store = ConsumerCatalogRead::directory($db, ['id' => $storeId], 'store-detail');
            $listQuery = ['page' => $page, 'page_size' => $size, 'store_id' => $storeId];
            if ($keyword !== '') {
                $listQuery['keyword'] = $keyword;
            }
            $products = ConsumerCatalogRead::read($db, $listQuery, false);
            $favorited = false;
            $favoriteSupported = getenv('CONSUMER_STORE_FAVORITES_ENABLED') === '1';
            $merchantId = null;
            $resolved = $db->prepare('SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM stores WHERE id=CAST(? AS UNSIGNED)');
            $resolved->execute([$storeId]);
            $storeRow = $resolved->fetch(PDO::FETCH_ASSOC);
            if (is_array($storeRow)) {
                $merchantId = (string) $storeRow['merchant_id'];
            }
            if ($favoriteSupported && $userId !== null && $merchantId !== null) {
                $fav = $db->prepare('SELECT 1 FROM store_favorites WHERE user_id=CAST(? AS UNSIGNED) AND merchant_id=CAST(? AS UNSIGNED) AND store_id=CAST(? AS UNSIGNED)');
                $fav->execute([$userId, $merchantId, $storeId]);
                $favorited = $fav->fetchColumn() !== false;
            }
            $db->commit();
            $items = [];
            foreach ($products['items'] as $item) {
                self::coverPath($item);
                $price = (string) ($item['min_price'] ?? '');
                $items[] = [
                    'product_id' => (string) $item['id'],
                    'name' => (string) ($item['name'] ?? ''),
                    'cover_url' => $item['cover_url'] ?? '',
                    'display_price' => $price === '' ? '' : ('¥' . $price),
                    'min_price' => $price,
                    'saleable' => true,
                    'detail' => [
                        'available' => true,
                        'path' => '/pages/detail/index?id=' . rawurlencode((string) $item['id']),
                    ],
                ];
            }
            $chatEnabled = getenv('CONSUMER_CHAT_SEND_ENABLED') === '1';
            $total = (int) $products['total'];
            $pageNum = (int) $products['page'];
            $sizeNum = (int) $products['page_size'];
            return self::reply(['data' => [
                'query_ok' => true,
                'store' => [
                    'id' => (string) $store['id'],
                    'store_id' => (string) $store['id'],
                    'name' => (string) ($store['name'] ?? ''),
                    'merchant_public_id' => (string) ($store['merchant_public_id'] ?? ''),
                    'summary' => '在售 ' . (string) ($store['product_count'] ?? '0') . ' 件',
                    'product_count' => (string) ($store['product_count'] ?? '0'),
                    'favorite_supported' => $favoriteSupported,
                    'favorited' => $favorited,
                    'favorited_label' => $favorited ? '已收藏' : '收藏',
                    'favorite_id' => $favorited && $merchantId !== null ? ($merchantId . ':' . $storeId) : null,
                    'contact' => [
                        'available' => $chatEnabled,
                        'label' => '联系店铺',
                        'path' => '',
                        'message' => $chatEnabled ? '' : '联系店铺暂不可用',
                    ],
                    'detail' => [
                        'available' => true,
                        'path' => '/pages/store-info/index?id=' . rawurlencode($storeId),
                    ],
                    'categories_tab' => [
                        'available' => true,
                        'path' => '/pages/store-categories/index?id=' . rawurlencode($storeId),
                    ],
                    'info_tab' => [
                        'available' => true,
                        'path' => '/pages/store-info/index?id=' . rawurlencode($storeId),
                    ],
                ],
                'items' => $items,
                'page' => $pageNum,
                'page_size' => $sizeNum,
                'total' => $total,
                'has_more' => $pageNum * $sizeNum < $total,
            ]]);
        } catch (\InvalidArgumentException) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
