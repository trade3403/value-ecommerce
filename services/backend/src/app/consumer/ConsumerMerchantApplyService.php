<?php
declare(strict_types=1);

namespace app\consumer;

use PDO;
use think\Request;
use think\Response;

/** Logged-in consumer submits a merchant onboarding application. No settlement. */
final class ConsumerMerchantApplyService
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\p{Cc}\p{Cf}]/u', $value)) {
            return null;
        }
        return $value;
    }

    private static function publicId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    public static function apply(Request $request): Response
    {
        if ($request->get(false) !== [] || strlen((string) $request->getContent()) > 4096) {
            return self::error('INVALID_REQUEST', 422);
        }
        try {
            $body = json_decode((string) $request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return self::error('INVALID_REQUEST', 422);
        }
        if (!is_array($body) || array_diff(array_keys($body), ['shop_name', 'legal_name', 'merchant_kind', 'contact_name', 'contact_phone', 'business_address']) !== []) {
            return self::error('INVALID_REQUEST', 422);
        }
        $shop = self::text($body['shop_name'] ?? null, 160);
        $legal = self::text($body['legal_name'] ?? null, 200);
        $kind = self::text($body['merchant_kind'] ?? 'enterprise', 32);
        $contact = self::text($body['contact_name'] ?? null, 100);
        $phone = self::text($body['contact_phone'] ?? null, 32);
        $address = self::text($body['business_address'] ?? null, 500);
        if ($shop === null || $legal === null || $kind === null || $contact === null || $phone === null || $address === null) {
            return self::error('INVALID_REQUEST', 422);
        }
        if (!preg_match('/^[0-9+\- ]{6,32}$/D', $phone)) {
            return self::error('INVALID_REQUEST', 422);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $db = $ctx['db'];
        $userId = (string) $ctx['session']['user_id'];
        try {
            $db->beginTransaction();
            $open = $db->prepare("SELECT CAST(r.id AS CHAR) FROM merchant_onboarding_requests r WHERE r.applicant_user_id=CAST(? AS UNSIGNED) AND r.review_status IN ('draft','submitted','approved') ORDER BY r.id DESC LIMIT 1 FOR UPDATE");
            $open->execute([$userId]);
            if ($open->fetchColumn() !== false) {
                $db->rollBack();
                return self::error('ALREADY_APPLIED', 409);
            }
            $public = self::publicId();
            $insertMerchant = $db->prepare('INSERT INTO merchants(public_id,name,status,legal_name,merchant_kind,contact_name,contact_phone,business_address,review_status,created_at,updated_at) VALUES (?,?,0,?,?,?,?,?,\'submitted\',UTC_TIMESTAMP(),UTC_TIMESTAMP())');
            $insertMerchant->execute([$public, $shop, $legal, $kind, $contact, $phone, $address]);
            $merchantId = $db->lastInsertId();
            $key = 'apply-'.$userId.'-'.bin2hex(random_bytes(8));
            $insertRequest = $db->prepare("INSERT INTO merchant_onboarding_requests(merchant_id,applicant_user_id,request_key,legal_name,merchant_kind,contact_name,contact_phone,business_address,review_status,submitted_at,created_at) VALUES (?,?,?,?,?,?,?,?,'submitted',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
            $insertRequest->execute([$merchantId, $userId, $key, $legal, $kind, $contact, $phone, $address]);
            $requestId = $db->lastInsertId();
            $db->commit();
            return self::reply(['data' => [
                'request_id' => (string) $requestId,
                'merchant_public_id' => $public,
                'review_status' => 'submitted',
                'settlement_ready' => false,
            ]], 201);
        } catch (\Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
