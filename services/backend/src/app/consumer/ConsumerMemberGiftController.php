<?php
declare(strict_types=1);

namespace app\consumer;

use app\MemberGiftFoundation;
use think\Request;
use think\Response;

require_once dirname(__DIR__).'/MemberGiftFoundation.php';

final class ConsumerMemberGiftController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    public static function progress(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            return self::reply(['data' => MemberGiftFoundation::evaluate($ctx['db'], (int)$ctx['session']['user_id'])]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function invite(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            return self::reply(['data' => MemberGiftFoundation::inviteProfile($ctx['db'], (int)$ctx['session']['user_id'])]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function bind(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $raw = (string)$request->getContent();
            $body = json_decode($raw, true);
            if (!is_array($body) || !isset($body['invite_code']) || !is_string($body['invite_code'])) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::reply(['data' => MemberGiftFoundation::bindInvite($ctx['db'], (int)$ctx['session']['user_id'], $body['invite_code'])]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return self::error($e->getMessage(), 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function identity(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            return self::reply(['data' => MemberGiftFoundation::identityStatus($ctx['db'], (int)$ctx['session']['user_id'])]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function applyIdentity(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            MemberGiftFoundation::applyIdentity($ctx['db'], (int)$ctx['session']['user_id']);
            return self::error('IDENTITY_COLLECTION_DISABLED', 422);
        } catch (\DomainException $e) {
            return self::error($e->getMessage(), 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function claim(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        return self::error('RULE_NOT_CONFIGURED', 422);
    }
}
