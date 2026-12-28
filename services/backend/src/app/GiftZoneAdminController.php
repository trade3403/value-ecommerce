<?php
declare(strict_types=1);
namespace app;

use PDO;
use think\Request;
use think\Response;

require_once __DIR__.'/GiftZoneCommerce.php';
require_once __DIR__.'/MemberGiftFoundation.php';

final class GiftZoneAdminController
{
    private static function error(string $code, int $status): Response
    {
        return json(['code' => $code, 'message' => $code], $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function ok(array $data): Response
    {
        return json(['data' => $data])->header(['Cache-Control' => 'no-store']);
    }

    private static function db(): PDO
    {
        $host = getenv('VALUE_DB_HOST');
        $name = getenv('VALUE_DB_NAME');
        $user = getenv('VALUE_DB_USER');
        $pass = getenv('VALUE_DB_PASSWORD');
        $port = getenv('VALUE_DB_PORT') ?: '3306';
        if (!$host || !$name || !$user || $pass === false || $pass === '') {
            throw new \RuntimeException('Database unavailable');
        }
        $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private static function session(PDO $db, Request $request): ?array
    {
        $header = $request->header('authorization', '');
        if (!is_string($header) || !preg_match('/^Bearer ([a-f0-9]{64})$/D', $header, $m)) {
            return null;
        }
        $row = $db->prepare('SELECT CAST(s.user_id AS CHAR) AS user_id,s.portal,CAST(s.merchant_id AS CHAR) AS merchant_id FROM auth_sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() AND u.status=1');
        $row->execute([hash('sha256', $m[1])]);
        $session = $row->fetch();
        return $session ?: null;
    }

    private static function guard(Request $request): array|Response
    {
        $db = self::db();
        $session = self::session($db, $request);
        if (!$session) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if (($session['portal'] ?? '') !== 'admin' || ($session['merchant_id'] ?? null) !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $q = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=CAST(? AS UNSIGNED) AND r.scope='platform' AND r.code='platform-admin' LIMIT 1");
        $q->execute([$session['user_id']]);
        if ($q->fetchColumn() === false) {
            return self::error('FORBIDDEN', 403);
        }
        return ['db' => $db, 'session' => $session];
    }

    private static function body(Request $request): array
    {
        $raw = (string)$request->getContent();
        $body = json_decode($raw, true);
        if (!is_array($body) || array_is_list($body)) {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        return $body;
    }

    private static function page(Request $request): array
    {
        $page = (string)$request->get('page', '1');
        $size = (string)$request->get('page_size', '10');
        if (!preg_match('/^[1-9][0-9]{0,4}$/D', $page) || !in_array($size, ['10', '20', '50', '100'], true)) {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        return [(int)$page, (int)$size];
    }

    private static function map(\Throwable $e): Response
    {
        if ($e instanceof \InvalidArgumentException) {
            return self::error($e->getMessage() !== '' && $e->getMessage() !== 'INVALID_REQUEST' ? $e->getMessage() : 'INVALID_REQUEST', 422);
        }
        if ($e instanceof \DomainException) {
            return self::error($e->getMessage(), 422);
        }
        if ($e instanceof \RuntimeException && $e->getMessage() === 'NOT_FOUND') {
            return self::error('NOT_FOUND', 404);
        }
        return self::error('SERVICE_UNAVAILABLE', 503);
    }

    public static function list(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            [$page, $size] = self::page($request);
            $keyword = trim((string)$request->get('keyword', ''));
            $listed = (string)$request->get('listed', '');
            return self::ok(GiftZoneCommerce::listAdmin($ctx['db'], $page, $size, $keyword, $listed));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function catalog(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            [$page, $size] = self::page($request);
            $kind = (string)$request->get('kind', 'product');
            if ($kind === 'sku') {
                return self::ok(GiftZoneCommerce::searchSkus($ctx['db'], trim((string)$request->get('keyword', '')), $page, $size));
            }
            return self::ok(GiftZoneCommerce::searchCatalog($ctx['db'], trim((string)$request->get('keyword', '')), $page, $size));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function detail(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $id = (string)$request->get('product_id', '');
            return self::ok(GiftZoneCommerce::readAdmin($ctx['db'], $id));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function save(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::body($request);
            $rawId = $body['product_id'] ?? null;
            $listed = $body['listed'] ?? 0;
            $sort = $body['sort_order'] ?? 0;

            if ((!is_string($rawId) && !is_int($rawId))
                || !in_array($listed, [0,1,'0','1'], true)
                || (!is_int($sort) && !is_string($sort))
                || !preg_match('/^(0|[1-9][0-9]{0,5})$/D', (string)$sort)
                || (int)$sort > 100000) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }

            $items = null;

            if (array_key_exists('items', $body)) {
                if (!is_array($body['items'])
                    || !array_is_list($body['items'])) {
                    throw new \InvalidArgumentException('INVALID_ITEMS');
                }
                $items = $body['items'];
            }

            $saved = GiftZoneCommerce::saveConfiguration(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (string)$rawId,
                (int)$listed,
                (int)$sort,
                $items
            );
            return self::ok($saved);
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function rewardRead(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            return self::ok(GiftZoneCommerce::rewardConfig($ctx['db']));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function rewardSave(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::body($request);
            $ratio = $body['contribution_ratio_bps'] ?? null;
            
            if ($ratio !== null && $ratio !== ''
                && !is_int($ratio)
                && !(is_string($ratio)
                    && preg_match('/^[0-9]{1,6}$/D', $ratio))) {
                throw new \InvalidArgumentException('INVALID_RATIO');
            }

            $ratioBps = $ratio === null || $ratio === ''
                ? null : (int)$ratio;

            return self::ok(GiftZoneCommerce::saveRewardConfig(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                $ratioBps,
                (string)($body['qualify_on'] ?? 'pending'),
                (string)($body['refund_policy'] ?? 'pending')
            ));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function memberConfigRead(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            return self::ok(MemberGiftFoundation::config($ctx['db']));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function memberConfigSave(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::body($request);
            $units = $body['reward_units'] ?? null;
            $parsed = $units === null || $units === '' ? null : (int)$units;
            return self::ok(MemberGiftFoundation::saveConfig(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (string)($body['reward_kind'] ?? 'contribution'),
                $parsed,
                (string)($body['qualify_on'] ?? 'pending'),
                (string)($body['refund_policy'] ?? 'pending')
            ));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function identityList(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            [$page, $size] = self::page($request);
            return self::ok(MemberGiftFoundation::listIdentity($ctx['db'], $page, $size, (string)$request->get('status', '')));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function identityReview(Request $request): Response
    {
        $ctx = self::guard($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::body($request);
            return self::ok(MemberGiftFoundation::reviewIdentity(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (int)($body['user_id'] ?? 0),
                (string)($body['status'] ?? ''),
                isset($body['review_note']) ? (string)$body['review_note'] : null
            ));
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function createPlatformGift(
        Request $request
    ): Response {
        $ctx=self::guard($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            $body=self::body($request);

            $fields=[
                'merchant_id','draft_id','revision',
                'store_id','request_key','stock',
                'listed','sort_order','items'
            ];

            if (array_diff(array_keys($body),$fields)
                || array_diff($fields,array_keys($body))) {
                throw new \InvalidArgumentException(
                    'INVALID_REQUEST'
                );
            }

            foreach ([
                'merchant_id','draft_id',
                'revision','store_id'
            ] as $field) {
                if (!is_string($body[$field])
                    || !preg_match(
                        '/^[1-9][0-9]{0,19}$/D',
                        $body[$field]
                    )) {
                    throw new \InvalidArgumentException(
                        'INVALID_REQUEST'
                    );
                }
            }

            if (!is_string($body['request_key'])
                || !is_int($body['listed'])
                || !is_int($body['sort_order'])
                || !is_array($body['stock'])
                || !is_array($body['items'])
                || !array_is_list($body['items'])) {
                throw new \InvalidArgumentException(
                    'INVALID_REQUEST'
                );
            }

            $header=$request->header(
                'authorization',''
            );

            if (!is_string($header)
                || !preg_match(
                    '/^Bearer ([a-f0-9]{64})$/D',
                    $header,$matches
                )) {
                return self::error(
                    'UNAUTHENTICATED',401
                );
            }

            foreach ([
                'CatalogImageUpload',
                'CatalogDraftInput',
                'CatalogDraftRead',
                'CatalogProductCreation'
            ] as $class) {
                require_once __DIR__.'/'.$class.'.php';
            }

            $result=CatalogProductCreation::createPlatformGift(
                $ctx['db'],
                $ctx['session']['user_id'],
                hash('sha256',$matches[1]),
                $body['merchant_id'],
                $body['draft_id'],
                $body['revision'],
                $body['store_id'],
                $body['request_key'],
                $body['stock'],
                $body['listed'],
                $body['sort_order'],
                $body['items']
            );

            return self::ok($result);

        } catch (\DomainException $e) {
            if ($e->getMessage()==='UNAUTHENTICATED') {
                return self::error(
                    'UNAUTHENTICATED',401
                );
            }

            if (in_array($e->getMessage(),[
                'FORBIDDEN',
                'GIFT_MERCHANT_NOT_ALLOWED'
            ],true)) {
                return self::error('FORBIDDEN',403);
            }

            return self::map($e);

        } catch (\Throwable $e) {
            return self::map($e);
        }
    }


    public static function createOptions(
        Request $request
    ): Response {
        $ctx=self::guard($request);
        if ($ctx instanceof Response) return $ctx;

        try {
            $merchant=(string)$request->get(
                'merchant_public_id',''
            );

            if ($merchant==='' || strlen($merchant)>36) {
                throw new \InvalidArgumentException(
                    'INVALID_REQUEST'
                );
            }

            $q=$ctx['db']->prepare(
                "SELECT CAST(m.id AS CHAR) AS merchant_id,
                        CAST(s.id AS CHAR) AS store_id,
                        s.name AS store_name
                 FROM merchants m
                 JOIN stores s ON s.merchant_id=m.id
                 WHERE m.public_id=?
                 AND m.status=1
                 AND BINARY m.review_status='approved'
                 AND m.approved_at<=UTC_TIMESTAMP()
                 AND m.closed_at IS NULL
                 AND s.status=1
                 AND s.closed_at IS NULL
                 ORDER BY s.id"
            );

            $q->execute([$merchant]);

            return self::ok([
                'items'=>$q->fetchAll()
            ]);

        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

}
