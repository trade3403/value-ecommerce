<?php
declare(strict_types=1);

namespace app\consumer;

require_once dirname(__DIR__).'/LocalCheckoutPayment.php';
require_once dirname(__DIR__).'/VoucherEconomy.php';

use app\LocalCheckoutPayment;
use app\VoucherEconomy;
use think\Request;
use think\Response;

/** Local-test payment + V1.1 voucher offset. WeChat production remains separate. */
final class ConsumerPaymentController
{
    private static function unavailable(): Response
    {
        return json(['code' => 'CAPABILITY_DISABLED', 'message' => 'CAPABILITY_DISABLED'], 503)
            ->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return json(['code' => $code, 'message' => $code], $status)->header(['Cache-Control' => 'no-store']);
    }

    public static function preview(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!LocalCheckoutPayment::enabled($ctx['db'])) {
            return self::unavailable();
        }
        $query = $request->get(false);
        if (!is_array($query) || count($query) !== 1 || !is_string($query['order_public_id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $query['order_public_id'])) {
            return self::error('INVALID_REQUEST', 422);
        }
        $db = $ctx['db'];
        $buyer = (string)$ctx['session']['user_id'];
        try {
            $q = $db->prepare('SELECT CAST(merchant_id AS CHAR) FROM orders WHERE public_id=? AND buyer_id=? AND archived_at IS NULL AND request_hash IS NOT NULL');
            $q->execute([$query['order_public_id'], $buyer]);
            $merchant = $q->fetchColumn();
            if ($merchant === false) {
                return self::error('NOT_FOUND', 404);
            }
            $data = LocalCheckoutPayment::preview($db, (int)$merchant, (int)$buyer, $query['order_public_id']);
            return json(['data' => $data])->header(['Cache-Control' => 'no-store']);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'ORDER_NOT_FOUND' => self::error('NOT_FOUND', 404),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function selectMethod(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!LocalCheckoutPayment::enabled($ctx['db'])) {
            return self::unavailable();
        }
        try {
            $type = strtolower(trim(explode(';', (string)$request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException();
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)
                || array_diff(array_keys($body), ['order_public_id', 'method']) !== []
                || !is_string($body['order_public_id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $body['order_public_id'])
                || !in_array(($body['method'] ?? null), ['local_test', 'wechat'], true)) {
                throw new \InvalidArgumentException();
            }
            $db = $ctx['db'];
            $buyer = (string)$ctx['session']['user_id'];
            $q = $db->prepare('SELECT CAST(merchant_id AS CHAR) FROM orders WHERE public_id=? AND buyer_id=? AND archived_at IS NULL');
            $q->execute([$body['order_public_id'], $buyer]);
            $merchant = $q->fetchColumn();
            if ($merchant === false) {
                return self::error('NOT_FOUND', 404);
            }
            $preview = LocalCheckoutPayment::preview($db, (int)$merchant, (int)$buyer, $body['order_public_id']);
            $allowed = array_column($preview['available_methods'] ?? [], 'id');
            if (!in_array($body['method'], $allowed, true)) {
                return self::error('METHOD_UNAVAILABLE', 422);
            }
            return json(['data' => [
                'order_public_id' => $body['order_public_id'],
                'method' => $body['method'],
                'selected' => true,
                'can_pay' => $preview['can_pay'],
                'payable_amount' => $preview['payable_amount'],
                'note' => $body['method'] === 'wechat'
                    ? '已选择微信；正式预下单在商户参数齐备后由后台通道发起。'
                    : null,
            ]])->header(['Cache-Control' => 'no-store']);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function result(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!LocalCheckoutPayment::enabled($ctx['db'])) {
            return self::unavailable();
        }
        $query = $request->get(false);
        if (!is_array($query) || count($query) !== 1 || !is_string($query['order_public_id'] ?? null)
            || !preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$/D', $query['order_public_id'])) {
            return self::error('INVALID_REQUEST', 422);
        }
        $db = $ctx['db'];
        $buyer = (string)$ctx['session']['user_id'];
        try {
            $q = $db->prepare('SELECT id, merchant_id, status, CAST(total_amount AS CHAR) AS total_amount FROM orders WHERE buyer_id=? AND public_id=? AND archived_at IS NULL LIMIT 1');
            $q->execute([$buyer, $query['order_public_id']]);
            $o = $q->fetch(\PDO::FETCH_ASSOC);
            if (!$o) {
                return self::error('NOT_FOUND', 404);
            }
            $q = $db->prepare("SELECT CAST(id AS CHAR) AS intent_id, state, currency_code, CAST(requested_amount AS CHAR) AS requested_amount, payment_channel
                               FROM order_payment_intents WHERE merchant_id=? AND order_id=? AND payer_user_id=? ORDER BY id DESC LIMIT 1");
            $q->execute([$o['merchant_id'], $o['id'], $buyer]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            $paid = $row && $row['state'] === 'verified_paid';
            return json(['data' => [
                'order_public_id' => $query['order_public_id'],
                'order_status' => $o['status'],
                'payment_state' => $paid ? 'verified_paid' : 'not_confirmed',
                'intent_state' => $row['state'] ?? null,
                'intent_id' => $row['intent_id'] ?? null,
                'currency_code' => $row['currency_code'] ?? 'CNY',
                'payable_amount' => $paid ? ($row['requested_amount'] ?? null) : null,
                'can_pay' => LocalCheckoutPayment::enabled($db) && in_array($o['status'], ['draft', 'reserved'], true),
                'channel' => $row['payment_channel'] ?? null,
            ]])->header(['Cache-Control' => 'no-store']);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function attempt(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!LocalCheckoutPayment::enabled($ctx['db'])) {
            return self::unavailable();
        }
        try {
            $type = strtolower(trim(explode(';', (string)$request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException();
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)
                || array_diff(array_keys($body), ['order_public_id', 'idempotency_key', 'method']) !== []
                || !is_string($body['order_public_id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $body['order_public_id'])
                || !is_string($body['idempotency_key'] ?? null) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $body['idempotency_key'])
                || !in_array(($body['method'] ?? 'local_test'), ['local_test', 'wechat'], true)) {
                throw new \InvalidArgumentException();
            }
            $db = $ctx['db'];
            $buyer = (string)$ctx['session']['user_id'];
            $method = $body['method'] ?? 'local_test';
            if ($method === 'wechat') {
                require_once dirname(__DIR__).'/PaymentChannelConfig.php';
                $runtime = \app\PaymentChannelConfig::runtime($db);
                if (!$runtime['wechat_ready']) {
                    return self::error('WECHAT_CREDENTIALS_INCOMPLETE', 422);
                }
                // Credentials are admin-configured; live prepay/callback wiring is the next step once mch is live.
                return json(['data' => [
                    'order_public_id' => $body['order_public_id'],
                    'payment_state' => 'provider_pending',
                    'channel' => 'wechat',
                    'can_pay' => true,
                    'note' => '微信商户参数已在后台配置；正式统一下单/回调接入后即可收银。当前请用本地测试支付完成联调核验。',
                ]])->header(['Cache-Control' => 'no-store']);
            }
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, $buyer)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $q = $db->prepare('SELECT CAST(merchant_id AS CHAR) FROM orders WHERE public_id=? AND buyer_id=? AND archived_at IS NULL');
            $q->execute([$body['order_public_id'], $buyer]);
            $merchant = $q->fetchColumn();
            if ($merchant === false) {
                $db->rollBack();
                return self::error('NOT_FOUND', 404);
            }
            $db->commit();
            $data = LocalCheckoutPayment::pay($db, (int)$merchant, (int)$buyer, $body['order_public_id'], $body['idempotency_key']);
            return json(['data' => $data])->header(['Cache-Control' => 'no-store']);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'PAYMENT_DISABLED' => self::unavailable(),
                'ORDER_NOT_FOUND' => self::error('NOT_FOUND', 404),
                'INSUFFICIENT_VOUCHER_FOR_CONCESSION' => self::error('INSUFFICIENT_VOUCHER_FOR_CONCESSION', 422),
                'ALREADY_PAID', 'INVALID_STATE', 'INSUFFICIENT_STOCK', 'RESERVATION_INCONSISTENT', 'IDEMPOTENCY_CONFLICT'
                    => self::error($e->getMessage(), 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function dailyPrice(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $data = VoucherEconomy::readDayPrice($ctx['db']);
            return json(['data' => $data])->header(['Cache-Control' => 'no-store']);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
