<?php
declare(strict_types=1);
namespace app;

use PDO;
use think\Request;
use think\Response;

/** Platform list, detail and moderation of buyer product reviews. */
final class ProductReviewAdminController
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

    private static function platformAdmin(PDO $db, array $session): bool
    {
        if (($session['portal'] ?? '') !== 'admin' || ($session['merchant_id'] ?? null) !== null) {
            return false;
        }
        $q = $db->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=CAST(? AS UNSIGNED) AND r.scope='platform' AND r.code='platform-admin' LIMIT 1");
        $q->execute([$session['user_id']]);
        return $q->fetchColumn() !== false;
    }

    private static function positive(mixed $value, int $max): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $raw = (string) $value;
        return preg_match('/^[1-9][0-9]{0,6}$/D', $raw) && (int) $raw <= $max ? (int) $raw : null;
    }

    private static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1;
    }

    public static function listing(Request $request): Response
    {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if ($session === null) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if (!self::platformAdmin($db, $session)) {
                return self::error('FORBIDDEN', 403);
            }
            $params = $request->get(false);
            if (!is_array($params) || array_diff(array_keys($params), ['page', 'page_size', 'state']) !== [] || trim((string) $request->getContent()) !== '') {
                return self::error('INVALID_REQUEST', 422);
            }
            $page = self::positive($params['page'] ?? '1', 10000);
            $size = self::positive($params['page_size'] ?? '10', 100);
            $state = $params['state'] ?? null;
            if ($page === null || $size === null || ($state !== null && (!is_string($state) || !in_array($state, ['pending', 'approved', 'rejected'], true)))) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__ . '/ProductReviewModerationService.php';
            if (!ProductReviewModerationService::available($db)) {
                return self::error('SERVICE_UNAVAILABLE', 503);
            }
            $scope = ' FROM product_reviews r JOIN merchants m ON m.id=r.merchant_id JOIN products p ON p.merchant_id=r.merchant_id AND p.id=r.product_id WHERE r.archived_at IS NULL';
            $args = [];
            if ($state !== null) {
                $scope .= ' AND BINARY r.moderation_status=?';
                $args[] = $state;
            }
            $count = $db->prepare('SELECT COUNT(*)' . $scope);
            $count->execute($args);
            $total = (int) $count->fetchColumn();
            $list = $db->prepare(
                'SELECT CAST(r.id AS CHAR) AS id,CAST(r.merchant_id AS CHAR) AS merchant_id,m.public_id AS merchant_public_id,m.name AS merchant_name,
                        CAST(r.product_id AS CHAR) AS product_id,p.name AS product_name,CAST(r.product_rating AS CHAR) AS product_rating,
                        r.review_text,r.moderation_status,r.created_at,r.published_at' . $scope .
                ' ORDER BY r.created_at DESC,r.id DESC LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size)
            );
            $list->execute($args);
            return self::ok(['items' => $list->fetchAll(), 'page' => $page, 'page_size' => $size, 'total' => $total]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function detail(Request $request): Response
    {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if ($session === null) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if (!self::platformAdmin($db, $session)) {
                return self::error('FORBIDDEN', 403);
            }
            $params = $request->get(false);
            if (!is_array($params) || array_diff(array_keys($params), ['id']) !== [] || trim((string) $request->getContent()) !== '') {
                return self::error('INVALID_REQUEST', 422);
            }
            $id = $params['id'] ?? null;
            if (!self::validId(is_int($id) ? (string) $id : $id)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $q = $db->prepare(
                'SELECT CAST(r.id AS CHAR) AS id,CAST(r.merchant_id AS CHAR) AS merchant_id,m.public_id AS merchant_public_id,m.name AS merchant_name,
                        CAST(r.product_id AS CHAR) AS product_id,p.name AS product_name,CAST(r.sku_id AS CHAR) AS sku_id,
                        CAST(r.product_rating AS CHAR) AS product_rating,CAST(r.service_rating AS CHAR) AS service_rating,
                        r.review_text,CAST(r.anonymous_flag AS CHAR) AS anonymous_flag,r.moderation_status,r.created_at,r.updated_at,r.published_at
                 FROM product_reviews r JOIN merchants m ON m.id=r.merchant_id JOIN products p ON p.merchant_id=r.merchant_id AND p.id=r.product_id
                 WHERE r.id=CAST(? AS UNSIGNED) AND r.archived_at IS NULL LIMIT 1'
            );
            $q->execute([(string) $id]);
            $row = $q->fetch();
            if ($row === false) {
                return self::error('NOT_FOUND', 404);
            }
            return self::ok(['item' => $row]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function decide(Request $request): Response
    {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if ($session === null) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if (!self::platformAdmin($db, $session)) {
                return self::error('FORBIDDEN', 403);
            }
            if ($request->get(false) !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($type !== 'application/json' || !is_string($raw) || strlen($raw) > 8192) {
                return self::error('INVALID_REQUEST', 422);
            }
            $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $keys = array_keys($body);
            sort($keys);
            if ($keys !== ['decision', 'reason', 'review_id'] && $keys !== ['decision', 'review_id']) {
                return self::error('INVALID_REQUEST', 422);
            }
            $reviewId = $body['review_id'];
            $decision = $body['decision'];
            $reason = array_key_exists('reason', $body) ? $body['reason'] : '';
            if (!is_string($reviewId) || !self::validId($reviewId) || !is_string($decision) || !in_array($decision, ['approved', 'rejected'], true)
                || !is_string($reason) || mb_strlen(trim($reason), 'UTF-8') > 64
                || ($decision === 'rejected' && trim($reason) === '')) {
                return self::error('INVALID_REQUEST', 422);
            }
            $reasonCode = strtolower(trim($reason));
            if ($reasonCode === '' || !preg_match('/\A[a-z0-9_-]{1,64}\z/D', $reasonCode)) {
                $reasonCode = $decision === 'approved' ? 'manual_approved' : 'manual_rejected';
            }
            require_once __DIR__ . '/ProductReviewModerationService.php';
            $lookup = $db->prepare('SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM product_reviews WHERE id=CAST(? AS UNSIGNED) AND archived_at IS NULL LIMIT 1');
            $lookup->execute([$reviewId]);
            $merchantId = $lookup->fetchColumn();
            if (!is_string($merchantId) || $merchantId === '') {
                return self::error('NOT_FOUND', 404);
            }
            $actor = (int) $session['user_id'];
            $result = ProductReviewModerationService::moderate(
                $db,
                $actor,
                $merchantId,
                $reviewId,
                'review-mod-' . $reviewId . '-' . $decision,
                $decision,
                $reasonCode,
                static fn (PDO $d): string => (string) $actor,
                static fn (array $scope): bool => true
            );
            return self::ok($result);
        } catch (\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'FORBIDDEN' => self::error('FORBIDDEN', 403),
                'INVALID_REQUEST' => self::error('INVALID_REQUEST', 422),
                'INVALID_STATE', 'IDEMPOTENCY_CONFLICT' => self::error($e->getMessage(), 409),
                'REVIEW_MODERATION_DISABLED' => self::error('SERVICE_UNAVAILABLE', 503),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
