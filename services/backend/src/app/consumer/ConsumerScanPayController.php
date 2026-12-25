<?php
declare(strict_types=1);

namespace app\consumer;

require_once dirname(__DIR__).'/ScanPayService.php';
require_once dirname(__DIR__).'/LocalCheckoutPayment.php';

use app\ScanPayService;
use think\Request;
use think\Response;

final class ConsumerScanPayController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    public static function meta(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        require_once dirname(__DIR__).'/PaymentChannelConfig.php';
        $runtime = \app\PaymentChannelConfig::runtime($ctx['db']);
        $on = ScanPayService::enabled($ctx['db']);
        return self::reply(['data' => [
            'enabled' => $on,
            'channel' => $runtime['preferred_channel'] === 'wechat' && $runtime['wechat_ready'] ? 'wechat_scan' : 'local_scan',
            'wechat_ready' => $runtime['wechat_ready'],
            'note' => $on
                ? '扫描商家码，确认金额后完成支付。'
                : '扫码支付暂未开放。',
        ]]);
    }

    public static function records(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $data = ScanPayService::listForBuyer($ctx['db'], (int)$ctx['session']['user_id']);
            return self::reply(['data' => $data]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function pay(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            if ($request->get(false) !== []) {
                throw new \InvalidArgumentException();
            }
            $type = strtolower(trim(explode(';', (string)$request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException();
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)
                || array_diff(array_keys($body), ['merchant_public_id', 'amount', 'idempotency_key']) !== []) {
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
            $data = ScanPayService::pay(
                $db,
                $uid,
                (string)$body['merchant_public_id'],
                (string)$body['amount'],
                (string)$body['idempotency_key']
            );
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'PAYMENT_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'INSUFFICIENT_VOUCHER_FOR_CONCESSION' => self::error('INSUFFICIENT_VOUCHER_FOR_CONCESSION', 422),
                'IDEMPOTENCY_CONFLICT' => self::error('IDEMPOTENCY_CONFLICT', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
