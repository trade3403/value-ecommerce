<?php
declare(strict_types=1);
namespace app;

use PDO;
use think\Request;
use think\Response;

/** Platform admin gift cover upload and preview. */
final class GiftAdminController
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

    /** @return array{user_id:string,portal:string,merchant_id:?string}|null */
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

    private static function mapError(\Throwable $e): Response
    {
        if ($e instanceof \InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        }
        if ($e instanceof \DomainException) {
            return match ($e->getMessage()) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'MEDIA_QUOTA_EXCEEDED' => self::error('MEDIA_QUOTA_EXCEEDED', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        }
        return self::error('SERVICE_UNAVAILABLE', 503);
    }

    public static function upload(Request $request): Response
    {
        try {
            $ctx = self::guard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            if ($request->get() !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            $mime = strtolower(trim(explode(';', (string)$request->header('content-type', ''), 2)[0]));
            $length = $request->header('content-length', '');
            require_once __DIR__.'/CatalogImageUpload.php';
            if ($length !== '' && (!ctype_digit((string)$length) || (float)$length > CatalogImageUpload::MAX_BYTES)) {
                return self::error('IMAGE_INPUT_SIZE', 422);
            }
            $db = $ctx['db'];
            $db->beginTransaction();
            try {
                $data = CatalogImageUpload::storeGiftImage($db, (string)$ctx['session']['user_id'], $mime, $request->getContent());
                $db->commit();
                return self::ok($data);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            $code = $e->getMessage();
            $allowed = ['IMAGE_INPUT_SIZE', 'IMAGE_UNSUPPORTED_TYPE', 'IMAGE_MIME_MISMATCH', 'IMAGE_DIMENSIONS', 'IMAGE_DECODE_FAILED', 'IMAGE_ENCODE_FAILED'];
            return self::error(in_array($code, $allowed, true) ? $code : 'INVALID_IMAGE', 422);
        } catch (\Throwable $e) {
            return self::mapError($e);
        }
    }

    public static function image(Request $request): Response
    {
        try {
            $ctx = self::guard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $query = $request->get();
            if (!is_array($query) || array_diff(array_keys($query), ['id', 'object_key']) !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            $hasId = array_key_exists('id', $query);
            $hasKey = array_key_exists('object_key', $query);
            if ($hasId === $hasKey) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/CatalogImageUpload.php';
            require_once __DIR__.'/EngagementConfig.php';
            $db = $ctx['db'];
            EngagementConfig::requireGiftCoverSchema($db);
            if ($hasId) {
                $id = $query['id'];
                if (!is_string($id) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $id)) {
                    return self::error('INVALID_REQUEST', 422);
                }
                $stmt = $db->prepare('SELECT cover_object_key FROM gift_packages WHERE id=CAST(? AS UNSIGNED)');
                $stmt->execute([$id]);
                $key = $stmt->fetchColumn();
                if (!is_string($key) || $key === '') {
                    return self::error('NOT_FOUND', 404);
                }
            } else {
                $key = $query['object_key'];
                if (!is_string($key)) {
                    return self::error('INVALID_REQUEST', 422);
                }
            }
            $data = CatalogImageUpload::readGiftAsset($db, $key);
            return Response::create($data['bytes'], 'html', 200)->header([
                'Content-Type' => $data['mime_type'],
                'Content-Length' => (string)strlen($data['bytes']),
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Disposition' => 'inline',
                'Cross-Origin-Resource-Policy' => 'same-origin',
            ]);
        } catch (\Throwable $e) {
            return self::mapError($e);
        }
    }
}
