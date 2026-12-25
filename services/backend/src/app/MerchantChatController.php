<?php
declare(strict_types=1);

namespace app;

use PDO;
use think\Request;
use think\Response;

final class MerchantChatController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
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
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    /** @return array{user_id:string,merchant_id:int}|Response */
    private static function merchant(Request $request): array|Response
    {
        if (getenv('CONSUMER_CHAT_SEND_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $header = $request->header('authorization', '');
        if (!is_string($header) || !preg_match('/^Bearer ([a-f0-9]{64})$/D', $header, $m)) {
            return self::error('UNAUTHENTICATED', 401);
        }
        $db = self::db();
        $row = $db->prepare('SELECT s.user_id,s.portal,s.merchant_id FROM auth_sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() AND u.status=1');
        $row->execute([hash('sha256', $m[1])]);
        $session = $row->fetch(PDO::FETCH_ASSOC);
        if (!$session) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if (($session['portal'] ?? '') !== 'merchant' || $session['merchant_id'] === null) {
            return self::error('FORBIDDEN', 403);
        }
        $merchant = (int) $session['merchant_id'];
        $userId = (string) $session['user_id'];
        $role = $db->prepare("SELECT r.code FROM merchant_members mm JOIN roles r ON r.id=mm.role_id JOIN merchants m ON m.id=mm.merchant_id WHERE mm.user_id=? AND mm.merchant_id=? AND m.status=1 AND r.scope='merchant' AND r.code='merchant-owner'");
        $role->execute([$userId, $merchant]);
        if ($role->fetchColumn() === false) {
            return self::error('FORBIDDEN', 403);
        }
        return ['user_id' => $userId, 'merchant_id' => $merchant, 'db' => $db];
    }

    public static function sessions(Request $request): Response
    {
        $auth = self::merchant($request);
        if ($auth instanceof Response) {
            return $auth;
        }
        $query = $request->get(false);
        if (!is_array($query) || array_diff(array_keys($query), ['page', 'page_size']) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $page = max(1, (int) ($query['page'] ?? 1));
        $size = min(50, max(1, (int) ($query['page_size'] ?? 20)));
        try {
            $db = $auth['db'];
            $db->beginTransaction();
            $data = AppMessagingService::conversations($db, $auth['user_id'], $page, $size);
            $db->commit();
            return self::reply(['data' => $data]);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function history(Request $request): Response
    {
        $auth = self::merchant($request);
        if ($auth instanceof Response) {
            return $auth;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D', $id)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            $db = $auth['db'];
            $db->beginTransaction();
            $data = AppMessagingService::history($db, $auth['user_id'], $id, null, 50);
            $db->commit();
            return self::reply(['data' => $data]);
        } catch (\DomainException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('FORBIDDEN', 403);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function send(Request $request): Response
    {
        $auth = self::merchant($request);
        if ($auth instanceof Response) {
            return $auth;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D', $id)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), ['idempotency_key', 'body_text']) !== [] || array_diff(['idempotency_key', 'body_text'], array_keys($body)) !== []) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db = $auth['db'];
            $actor = $auth['user_id'];
            $db->beginTransaction();
            $policy = static function (string $action, string $policyActor, array $targets) use ($actor, $id): bool {
                return $action === 'send' && $policyActor === $actor && $targets === [$id];
            };
            $row = AppMessagingWrite::send($db, $actor, $id, (string) $body['idempotency_key'], (string) $body['body_text'], $policy);
            $db->commit();
            return self::reply(['data' => $row]);
        } catch (\JsonException|\InvalidArgumentException) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            $code = $e->getMessage();
            return match ($code) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'FORBIDDEN' => self::error('FORBIDDEN', 403),
                'IDEMPOTENCY_CONFLICT' => self::error('IDEMPOTENCY_CONFLICT', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
