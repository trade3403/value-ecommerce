<?php
declare(strict_types=1);

namespace app\consumer;

use app\FoodBrandOps;
use DomainException;
use InvalidArgumentException;
use think\Request;
use think\Response;

/** 大牌点餐：后台发布的品牌/菜单目录 + 点餐意向。 */
final class ConsumerFoodController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function db(): \PDO
    {
        $host = getenv('VALUE_DB_HOST');
        $name = getenv('VALUE_DB_NAME');
        $user = getenv('VALUE_DB_USER');
        $password = getenv('VALUE_DB_PASSWORD');
        $port = getenv('VALUE_DB_PORT') ?: '3306';
        if (!$host || !$name || !$user || $password === false) {
            throw new \RuntimeException('Database unavailable');
        }
        $db = new \PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $user,
            $password,
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT => 3,
            ]
        );
        $db->exec("SET time_zone='+00:00'");
        return $db;
    }

    public static function categories(Request $request): Response
    {
        require_once dirname(__DIR__).'/FoodBrandOps.php';
        return self::reply(['data' => FoodBrandOps::categories()]);
    }

    public static function stores(Request $request): Response
    {
        $query = $request->get(false);
        $page = isset($query['page']) ? (int) $query['page'] : 1;
        $pageSize = isset($query['page_size']) ? (int) $query['page_size'] : 20;
        if ($page < 1 || $pageSize < 1 || $pageSize > 50) {
            return self::error('VALIDATION_ERROR', 422);
        }
        $allowed = ['page', 'page_size', 'category', 'q'];
        foreach (array_keys($query) as $key) {
            if (!in_array($key, $allowed, true)) {
                return self::error('VALIDATION_ERROR', 422);
            }
        }
        $category = isset($query['category']) ? trim((string) $query['category']) : 'all';
        $keyword = isset($query['q']) ? trim((string) $query['q']) : '';
        try {
            require_once dirname(__DIR__).'/FoodBrandOps.php';
            return self::reply(['data' => FoodBrandOps::listStores(self::db(), $page, $pageSize, $category, $keyword)]);
        } catch (DomainException $e) {
            return self::error($e->getMessage() === 'FOOD_DISABLED' ? 'CAPABILITY_DISABLED' : 'SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function menu(Request $request): Response
    {
        $id = trim((string) $request->param('id', ''));
        try {
            require_once dirname(__DIR__).'/FoodBrandOps.php';
            return self::reply(['data' => FoodBrandOps::menu(self::db(), $id)]);
        } catch (InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return self::error($e->getMessage() === 'NOT_FOUND' ? 'NOT_FOUND' : 'SERVICE_UNAVAILABLE', $e->getMessage() === 'NOT_FOUND' ? 404 : 503);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function brand(Request $request): Response
    {
        $id = trim((string) $request->param('id', ''));
        try {
            require_once dirname(__DIR__).'/FoodBrandOps.php';
            return self::reply(['data' => FoodBrandOps::brandDetail(self::db(), $id)]);
        } catch (InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (DomainException $e) {
            return self::error($e->getMessage() === 'FOOD_DISABLED' ? 'CAPABILITY_DISABLED' : 'SERVICE_UNAVAILABLE', 503);
        } catch (\RuntimeException $e) {
            return self::error($e->getMessage() === 'NOT_FOUND' ? 'NOT_FOUND' : 'SERVICE_UNAVAILABLE', $e->getMessage() === 'NOT_FOUND' ? 404 : 503);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }


    public static function intents(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        $query = $request->get(false);

        if (!is_array($query)
            || array_diff(array_keys($query), ['page','page_size']) !== []
            || trim((string)$request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }

        $page = $query['page'] ?? '1';
        $size = $query['page_size'] ?? '20';

        if ((!is_string($page) && !is_int($page))
            || (!is_string($size) && !is_int($size))
            || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$page)
            || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$size)
            || (int)$page > 10000 || (int)$size > 100) {
            return self::error('INVALID_REQUEST', 422);
        }

        try {
            require_once dirname(__DIR__).'/FoodBrandOps.php';

            $data = \app\FoodBrandOps::listIntents(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (int)$page,
                (int)$size
            );

            return self::reply(['data'=>$data]);
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function order(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $id = trim((string) $request->param('id', ''));
        $body = json_decode((string) $request->getContent(), true);
        if (!is_array($body) || !is_string($body['idempotency_key'] ?? null)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $item = isset($body['item_public_id']) && is_string($body['item_public_id']) ? $body['item_public_id'] : null;
        $qty = $body['quantity'] ?? 1;
        if (!is_int($qty) || $qty < 1 || $qty > 99) return self::error('INVALID_REQUEST', 422);
        $note = isset($body['note']) && is_string($body['note']) ? $body['note'] : '';
        try {
            require_once dirname(__DIR__).'/FoodBrandOps.php';
            $data = FoodBrandOps::order($ctx['db'], (int) $ctx['session']['user_id'], $id, $body['idempotency_key'], $item, $qty, $note);
            return self::reply(['data' => $data]);
        } catch (InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'IDEMPOTENCY_CONFLICT') return self::error('IDEMPOTENCY_CONFLICT', 409);
            return self::error($e->getMessage() === 'FOOD_ORDER_DISABLED' ? 'CAPABILITY_DISABLED' : 'SERVICE_UNAVAILABLE', 503);
        } catch (\RuntimeException $e) {
            return self::error($e->getMessage() === 'NOT_FOUND' ? 'NOT_FOUND' : 'SERVICE_UNAVAILABLE', $e->getMessage() === 'NOT_FOUND' ? 404 : 503);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
