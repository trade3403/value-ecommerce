<?php
declare(strict_types=1);

namespace app\consumer;

require_once __DIR__ . '/ConsumerCapability.php';
require_once dirname(__DIR__) . '/ConsumerCatalogRead.php';

use app\ConsumerCatalogRead;
use PDO;
use think\Request;
use think\Response;

final class ConsumerStorePagesController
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

    /** @return array<string,mixed> */
    private static function query(Request $request, array $allowed): array
    {
        $query = $request->get(false);
        if (!is_array($query) || trim((string) $request->getContent()) !== '') {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        foreach (['empty', 'query_failed', 'unavailable', 'unauthorized', 'partial'] as $flag) {
            unset($query[$flag]);
        }
        if (array_diff(array_keys($query), $allowed) !== []) {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        return $query;
    }

    private static function storeId(Request $request): string
    {
        $storeId = $request->route('id');
        if (!is_string($storeId) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $storeId)) {
            throw new \DomainException('NOT_FOUND');
        }
        return $storeId;
    }

    /** @return array{id:string,name:string,merchant_id:string,merchant_public_id:string,product_count:string} */
    private static function store(PDO $db, string $storeId): array
    {
        $detail = ConsumerCatalogRead::directory($db, ['id' => $storeId], 'store-detail');
        $row = $db->prepare('SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM stores WHERE id=CAST(? AS UNSIGNED)');
        $row->execute([$storeId]);
        $merchantId = $row->fetchColumn();
        if ($merchantId === false) {
            throw new \DomainException('NOT_FOUND');
        }
        return [
            'id' => (string) $detail['id'],
            'name' => (string) ($detail['name'] ?? ''),
            'merchant_id' => (string) $merchantId,
            'merchant_public_id' => (string) ($detail['merchant_public_id'] ?? ''),
            'product_count' => (string) ($detail['product_count'] ?? '0'),
        ];
    }

    public static function products(Request $request): Response
    {
        if (!ConsumerCapability::enabledUnlessOff('CONSUMER_CATALOG_ENABLED')) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        try {
            $storeId = self::storeId($request);
            $query = self::query($request, ['page', 'page_size', 'keyword', 'category', 'category_id', 'sort', 'price_dir']);
            $page = (string) ($query['page'] ?? '1');
            $size = (string) ($query['page_size'] ?? '6');
            $keyword = isset($query['keyword']) ? (string) $query['keyword'] : '';
            $category = isset($query['category']) ? (string) $query['category'] : 'all';
            $categoryId = isset($query['category_id']) ? (string) $query['category_id'] : '';
            $sort = isset($query['sort']) ? (string) $query['sort'] : 'comprehensive';
            $priceDir = isset($query['price_dir']) ? (string) $query['price_dir'] : 'asc';
            if (!in_array($sort, ['comprehensive', 'new', 'price'], true) || !in_array($priceDir, ['asc', 'desc'], true)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            if ($categoryId !== '' && !preg_match('/\A[1-9][0-9]{0,19}\z/D', $categoryId)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db = self::database();
            $db->beginTransaction();
            $store = self::store($db, $storeId);
            $listQuery = ['page' => '1', 'page_size' => '100', 'store_id' => $storeId];
            if ($keyword !== '') {
                $listQuery['keyword'] = $keyword;
            }
            if ($categoryId !== '') {
                $listQuery['category_id'] = $categoryId;
            }
            $catalog = ConsumerCatalogRead::read($db, $listQuery, false);
            $db->commit();
            $items = [];
            foreach ($catalog['items'] as $item) {
                self::coverPath($item);
                $price = (string) ($item['min_price'] ?? '');
                $items[] = [
                    'product_id' => (string) $item['id'],
                    'name' => (string) ($item['name'] ?? ''),
                    'cover_url' => $item['cover_url'] ?? '',
                    'display_price' => $price === '' ? '' : ('¥' . $price),
                    'price_value' => $price === '' ? 0 : (float) $price,
                    'min_price' => $price,
                    'category_id' => (string) ($item['category_id'] ?? ''),
                    'saleable' => true,
                    'detail' => [
                        'available' => true,
                        'path' => '/pages/detail/index?id=' . rawurlencode((string) $item['id']),
                    ],
                ];
            }
            usort($items, static function (array $a, array $b) use ($sort, $priceDir): int {
                if ($sort === 'price') {
                    $cmp = $a['price_value'] <=> $b['price_value'];
                    return $priceDir === 'desc' ? -$cmp : $cmp;
                }
                return 0;
            });
            $pageNum = max(1, (int) $page);
            $sizeNum = min(50, max(1, (int) $size));
            $total = count($items);
            $slice = array_slice($items, ($pageNum - 1) * $sizeNum, $sizeNum);
            $categories = [['key' => 'all', 'label' => '全部']];
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'items' => $slice,
                'categories' => $categories,
                'sort_options' => [
                    ['key' => 'comprehensive', 'label' => '综合'],
                    ['key' => 'new', 'label' => '新品'],
                    ['key' => 'price', 'label' => '价格', 'toggle' => true],
                ],
                'filter' => [
                    'keyword' => $keyword,
                    'category' => $category === '' ? 'all' : $category,
                    'category_id' => $categoryId,
                    'sort' => $sort,
                    'price_dir' => $priceDir,
                ],
                'page' => $pageNum,
                'page_size' => $sizeNum,
                'total' => $total,
                'has_more' => $pageNum * $sizeNum < $total,
                'empty' => $total === 0 ? [
                    'title' => '暂无符合条件的商品',
                    'description' => '试试其他分类或搜索词',
                    'action_label' => '清除筛选',
                ] : null,
                'more_label' => '上拉加载更多',
                'end_label' => '— 已显示全部商品 —',
                'loading_more_label' => '正在加载更多…',
            ]]);
        } catch (\InvalidArgumentException) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function categories(Request $request): Response
    {
        if (!ConsumerCapability::enabledUnlessOff('CONSUMER_CATALOG_ENABLED')) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        try {
            $storeId = self::storeId($request);
            self::query($request, []);
            $db = self::database();
            $db->beginTransaction();
            $store = self::store($db, $storeId);
            $leafIds = [];
            $page = 1;
            do {
                $catalog = ConsumerCatalogRead::read($db, ['page' => (string) $page, 'page_size' => '100', 'store_id' => $storeId], false);
                foreach ($catalog['items'] as $item) {
                    $leaf = (string) ($item['category_id'] ?? '');
                    if ($leaf !== '') {
                        $leafIds[$leaf] = true;
                    }
                }
                $page++;
            } while ((($page - 1) * 100) < (int) $catalog['total'] && $page <= 100);
            $nodes = [];
            if ($leafIds !== []) {
                $pending = array_keys($leafIds);
                while ($pending !== []) {
                    $placeholders = implode(',', array_fill(0, count($pending), 'CAST(? AS UNSIGNED)'));
                    $q = $db->prepare('SELECT CAST(c.id AS CHAR) AS id, CAST(c.parent_id AS CHAR) AS parent_id, c.category_name AS name, a.object_key AS image_key FROM platform_catalog_categories c LEFT JOIN platform_catalog_image_assets a ON BINARY a.object_key=BINARY c.icon_key WHERE c.id IN (' . $placeholders . ')');
                    $q->execute($pending);
                    $pending = [];
                    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $id = (string) $row['id'];
                        if (isset($nodes[$id])) {
                            continue;
                        }
                        $parentId = $row['parent_id'] !== null && $row['parent_id'] !== '' ? (string) $row['parent_id'] : '';
                        $imageKey = is_string($row['image_key'] ?? null) ? $row['image_key'] : '';
                        $cover = preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D', $imageKey) ? '/api/app/v1/categories/' . $id . '/image' : '';
                        $nodes[$id] = ['id' => $id, 'parent_id' => $parentId, 'name' => (string) $row['name'], 'cover_url' => $cover];
                        if ($parentId !== '' && !isset($nodes[$parentId])) {
                            $pending[] = $parentId;
                        }
                    }
                }
            }
            $byParent = [];
            foreach ($nodes as $node) {
                $byParent[$node['parent_id']][] = $node;
            }
            $build = static function (string $parentId) use (&$build, &$byParent): array {
                $children = [];
                foreach ($byParent[$parentId] ?? [] as $node) {
                    $children[] = [
                        'id' => $node['id'],
                        'name' => $node['name'],
                        'cover_url' => $node['cover_url'] ?? '',
                        'children' => $build($node['id']),
                    ];
                }
                return $children;
            };
            $items = [];
            foreach ($byParent[''] ?? [] as $root) {
                $items[] = [
                    'id' => $root['id'],
                    'name' => $root['name'],
                    'children' => $build($root['id']),
                ];
            }
            $db->commit();
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'items' => $items,
                'all_products' => [
                    'available' => true,
                    'path' => '/pages/store-products/index?id=' . rawurlencode($storeId),
                    'label' => '全部商品',
                    'message' => '',
                ],
                'empty' => $items === [] ? [
                    'title' => '暂无商品分类',
                    'description' => '可前往店铺查看全部商品',
                    'action_label' => '查看全部商品',
                    'action_path' => '/pages/store-products/index?id=' . rawurlencode($storeId),
                ] : null,
                'end_label' => '已显示当前分类',
            ]]);
        } catch (\InvalidArgumentException) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function info(Request $request): Response
    {
        if (!ConsumerCapability::enabledUnlessOff('CONSUMER_CATALOG_ENABLED')) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        try {
            $storeId = self::storeId($request);
            self::query($request, []);
            $db = self::database();
            $db->beginTransaction();
            $store = self::store($db, $storeId);
            $db->commit();
            $chatEnabled = getenv('CONSUMER_CHAT_SEND_ENABLED') === '1';
            return self::reply(['data' => [
                'query_ok' => true,
                'contract_ready' => true,
                'store' => [
                    'store_id' => $store['id'],
                    'name' => $store['name'],
                    'summary' => '在售 ' . $store['product_count'] . ' 件',
                    'logo_url' => '',
                    'logo_fallback' => 'store',
                    'intro' => $store['name'] . '公开资料以平台核验信息为准。',
                    'category_name' => '',
                    'notice' => '资料以平台实际公开信息为准',
                    'contact' => [
                        'available' => $chatEnabled,
                        'label' => '联系店铺',
                        'path' => $chatEnabled ? ('/pages/store/index?id=' . rawurlencode($storeId)) : '',
                        'message' => $chatEnabled ? '' : '联系店铺暂不可用',
                    ],
                    'public_qualifications' => [
                        'available' => false,
                        'items' => [],
                        'empty_label' => '暂无公开资质',
                        'entry_label' => '查看公开资质',
                    ],
                ],
            ]]);
        } catch (\InvalidArgumentException) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
