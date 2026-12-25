<?php
declare(strict_types=1);

namespace app\consumer;

use think\Request;
use think\Response;

final class ConsumerAccountSecurityController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    public static function changePasswordMeta(Request $request): Response
    {
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        return self::reply(['data' => [
            'query_ok' => true,
            'contract_ready' => true,
            'writes_enabled' => true,
            'write_enabled' => true,
            'lead' => '验证当前密码后设置新密码。修改结果以真实接口为准。',
            'hint' => '密码不会在页面、Toast 或调试日志中明文展示。',
            'note' => '已登录用户可修改密码。',
        ]]);
    }

    public static function forgotPasswordMeta(Request $request): Response
    {
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        return self::reply(['data' => [
            'query_ok' => true,
            'contract_ready' => true,
            'writes_enabled' => false,
            'write_enabled' => false,
            'lead' => '短信验证通道尚未接入。请登录后在账户安全中修改密码。',
            'hint' => '不会发送验证码，也不会重置密码。',
            'note' => '找回密码需短信验证，当前不可提交。已登录请使用修改密码。',
        ]]);
    }

    public static function changePassword(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), ['old_password', 'new_password']) !== [] || array_diff(['old_password', 'new_password'], array_keys($body)) !== []) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $old = $body['old_password'];
            $new = $body['new_password'];
            if (!is_string($old) || !is_string($new) || strlen($new) < 8 || strlen($new) > 72 || str_contains($new, "\0") || $old === $new) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db = $ctx['db'];
            $userId = (string) $ctx['session']['user_id'];
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, $userId)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $q = $db->prepare('SELECT password_hash FROM auth_credentials WHERE user_id=CAST(? AS UNSIGNED) FOR UPDATE');
            $q->execute([$userId]);
            $hash = $q->fetchColumn();
            if (!is_string($hash) || !password_verify($old, $hash)) {
                $db->rollBack();
                return self::error('INVALID_CREDENTIALS', 401);
            }
            $upd = $db->prepare('UPDATE auth_credentials SET password_hash=? WHERE user_id=CAST(? AS UNSIGNED)');
            $upd->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
            $db->commit();
            return self::reply(['data' => ['ok' => true]]);
        } catch (\JsonException|\InvalidArgumentException) {
            if (isset($db) && $db instanceof \PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            if (isset($db) && $db instanceof \PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function sendCode(Request $request): Response
    {
        return self::error('CAPABILITY_DISABLED', 503);
    }

    public static function resetPassword(Request $request): Response
    {
        return self::error('CAPABILITY_DISABLED', 503);
    }
}
