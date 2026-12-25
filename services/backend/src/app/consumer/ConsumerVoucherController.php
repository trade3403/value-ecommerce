<?php
declare(strict_types=1);
namespace app\consumer;

require_once dirname(__DIR__).'/EngagementCredit.php';

use app\EngagementCredit;
use think\Request;
use think\Response;

/**
 * Own voucher account. Release uses V1.1 day-1 price bootstrap; redeem destroys units.
 * Cash order offset remains closed.
 */
final class ConsumerVoucherController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function number(mixed $v, int $max): ?int
    {
        return (is_string($v) || is_int($v)) && preg_match('/^[1-9][0-9]{0,6}$/D', (string) $v) && (int) $v <= $max
            ? (int) $v
            : null;
    }

    private static function parseBody(Request $request, array $required): array
    {
        if ($request->get(false) !== []) {
            throw new \InvalidArgumentException();
        }
        $type = strtolower(trim(explode(';', (string)$request->header('content-type', ''))[0]));
        $raw = $request->getContent();
        if ($type !== 'application/json' || strlen($raw) > 8192) {
            throw new \InvalidArgumentException();
        }
        $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($body) || array_is_list($body)) {
            throw new \InvalidArgumentException();
        }
        $keys = array_keys($body);
        sort($keys);
        $need = $required;
        sort($need);
        if ($keys !== $need) {
            throw new \InvalidArgumentException();
        }
        return $body;
    }

    public static function handle(Request $request, string $action): Response
    {
        if (getenv('CONSUMER_VOUCHERS_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $p = $request->get(false);
        $allowed = $action === 'intents' ? ['page', 'page_size', 'sort'] : [];
        if (array_diff(array_keys($p), $allowed) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $page = self::number($p['page'] ?? '1', 1000000);
        $size = self::number($p['page_size'] ?? '20', 100);
        $sort = $p['sort'] ?? 'newest';
        if ($page === null || $size === null || !in_array($sort, ['newest', 'oldest'], true)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $db = $ctx['db'];
        $actor = (string) $ctx['session']['user_id'];
        try {
            $db->beginTransaction();
            $q = $db->prepare('SELECT CAST(id AS CHAR) AS id,CAST(balance_units AS CHAR) AS balance_units,created_at FROM voucher_accounts WHERE user_id=CAST(? AS UNSIGNED) AND merchant_id IS NULL FOR UPDATE');
            $q->execute([$actor]);
            $account = $q->fetch(\PDO::FETCH_ASSOC);
            if (!$account) {
                $db->rollBack();
                if ($action === 'account') {
                    return self::reply(['data' => [
                        'balance_units' => '0',
                        'created_at' => null,
                        'redeemable' => false,
                        'cash_offset_enabled' => false,
                    ]]);
                }
                return self::reply(['data' => ['items' => [], 'total' => '0', 'page' => $page, 'page_size' => $size]]);
            }
            if ($action === 'account') {
                $balance = (int)$account['balance_units'];
                unset($account['id']);
                $account['redeemable'] = EngagementCredit::enabled() && $balance > 0;
                $account['cash_offset_enabled'] = false;
                $db->commit();
                return self::reply(['data' => $account]);
            }
            $scope = ' FROM voucher_lifecycle_intents WHERE account_id=CAST(? AS UNSIGNED) AND state IN ("draft","released")';
            $args = [$account['id']];
            $count = $db->prepare('SELECT COUNT(*)' . $scope);
            $count->execute($args);
            $total = (string) $count->fetchColumn();
            $dir = $sort === 'oldest' ? 'ASC' : 'DESC';
            $list = $db->prepare('SELECT CAST(id AS CHAR) AS id,event_kind,CAST(planned_units AS CHAR) AS planned_units,state,created_at' . $scope . ' ORDER BY id ' . $dir . ' LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size));
            $list->execute($args);
            $db->commit();
            return self::reply(['data' => [
                'items' => $list->fetchAll(\PDO::FETCH_ASSOC),
                'total' => $total,
                'page' => $page,
                'page_size' => $size,
            ]]);
        } catch (\Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function release(Request $request): Response
    {
        if (getenv('CONSUMER_VOUCHERS_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::parseBody($request, ['idempotency_key']);
            if (!is_string($body['idempotency_key']) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $body['idempotency_key'])) {
                throw new \InvalidArgumentException();
            }
            $uid = (int)$ctx['session']['user_id'];
            $db = $ctx['db'];
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, (string)$uid)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $db->commit();
            $data = EngagementCredit::releaseVoucher($db, $uid, $uid, $body['idempotency_key']);
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'CREDIT_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                'ACCOUNT_NOT_FOUND', 'NOTHING_TO_RELEASE' => self::error($e->getMessage(), 422),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function redeem(Request $request): Response
    {
        if (getenv('CONSUMER_VOUCHERS_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::parseBody($request, ['idempotency_key', 'units']);
            if (!is_string($body['idempotency_key']) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $body['idempotency_key'])) {
                throw new \InvalidArgumentException();
            }
            if (!(is_int($body['units']) || (is_string($body['units']) && preg_match('/^[1-9][0-9]{0,15}$/D', $body['units'])))) {
                throw new \InvalidArgumentException();
            }
            $uid = (int)$ctx['session']['user_id'];
            $db = $ctx['db'];
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, (string)$uid)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $db->commit();
            $data = EngagementCredit::redeemVoucher($db, $uid, $uid, $body['idempotency_key'], (int)$body['units']);
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'CREDIT_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                'INSUFFICIENT_VOUCHER' => self::error('INSUFFICIENT_VOUCHER', 422),
                'IDEMPOTENCY_CONFLICT' => self::error('IDEMPOTENCY_CONFLICT', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
