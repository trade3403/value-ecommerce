<?php
declare(strict_types=1);

namespace app\consumer;

use app\LocalLifePublicRead;
use DomainException;
use InvalidArgumentException;
use think\Request;
use think\Response;

/**
 * Local-life public projection + booking/purchase intent via admin trade_mode.
 */

final class ConsumerLocalLifeController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function gateEnabled(): bool
    {
        $env = getenv('CONSUMER_LOCAL_LIFE_ENABLED');
        if ($env === '0') {
            return false;
        }
        if ($env === '1') {
            return true;
        }
        try {
            require_once dirname(__DIR__).'/LocalLifeOps.php';
            return \app\LocalLifeOps::readConfig(self::db())['enabled'] === true;
        } catch (\Throwable) {
            return false;
        }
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

    private static function mapThrowable(\Throwable $e): Response
    {
        if ($e instanceof InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        }
        if ($e instanceof DomainException) {
            return match ($e->getMessage()) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'LOCAL_LIFE_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        }
        return self::error('SERVICE_UNAVAILABLE', 503);
    }

    public static function categories(Request $request): Response
    {
        if (!self::gateEnabled()) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        try {
            return self::reply(['data' => LocalLifePublicRead::categories(self::db())]);
        } catch (\Throwable $e) {
            return self::mapThrowable($e);
        }
    }

    public static function services(Request $request): Response
    {
        if (!self::gateEnabled()) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $query = $request->get(false);
        if (!is_array($query) || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $allowed = ['page', 'page_size', 'category', 'q'];
        if (array_diff(array_keys($query), $allowed) !== []) {
            return self::error('INVALID_REQUEST', 422);
        }
        $page = $query['page'] ?? '1';
        $size = $query['page_size'] ?? '20';
        $category = isset($query['category']) ? trim((string) $query['category']) : '';
        $keyword = isset($query['q']) ? trim((string) $query['q']) : '';
        try {
            $db = self::db();
            $data = LocalLifePublicRead::list($db, is_numeric($page) ? (int) $page : $page, is_numeric($size) ? (int) $size : $size, $category, $keyword);
            if (!isset($data['truncated'])) {
                $data['truncated'] = ((int) $data['page'] * (int) $data['page_size']) < (int) $data['total'];
            }
            $cats = LocalLifePublicRead::categories($db);
            $data['categories'] = $cats['items'] ?? [];
            return self::reply(['data' => $data]);
        } catch (\Throwable $e) {
            return self::mapThrowable($e);
        }
    }

    public static function serviceDetail(Request $request): Response
    {
        if (!self::gateEnabled()) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $publicId = $request->route('id');
        if (!is_string($publicId) || $publicId === '') {
            return self::error('NOT_FOUND', 404);
        }
        try {
            return self::reply(['data' => LocalLifePublicRead::detail(self::db(), $publicId)]);
        } catch (\Throwable $e) {
            return self::mapThrowable($e);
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
            require_once dirname(__DIR__).'/LocalLifeOps.php';

            $data = \app\LocalLifeOps::listIntents(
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

    public static function book(Request $request): Response
    {
        if (!self::gateEnabled()) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $publicId = $request->route('id');
        if (!is_string($publicId) || $publicId === '') {
            return self::error('NOT_FOUND', 404);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_string($body['idempotency_key'] ?? null)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $note = is_string($body['note'] ?? null) ? $body['note'] : '';
        try {
            require_once dirname(__DIR__).'/LocalLifeOps.php';
            $data = \app\LocalLifeOps::book(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (int)$ctx['session']['user_id'],
                $publicId,
                $body['idempotency_key'],
                $note
            );
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if ($e->getMessage() === 'IDEMPOTENCY_CONFLICT') return self::error('IDEMPOTENCY_CONFLICT', 409);
            return self::mapThrowable($e);
        } catch (\RuntimeException $e) {
            $m = $e->getMessage();
            if ($m === 'NOT_FOUND') {
                return self::error('NOT_FOUND', 404);
            }
            if ($m === 'LOCAL_LIFE_DISABLED' || $m === 'TRADE_DISABLED') {
                return self::error('CAPABILITY_DISABLED', 503);
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        } catch (\Throwable $e) {
            return self::mapThrowable($e);
        }
    }
}
