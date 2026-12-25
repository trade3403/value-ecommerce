<?php
declare(strict_types=1);

namespace app\consumer;

require_once dirname(__DIR__).'/EngagementCredit.php';

use app\EngagementCredit;
use think\Request;
use think\Response;

/** Homepage gifts / reward-video claims. */
final class ConsumerHomeExtrasController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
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

    public static function gifts(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $data = EngagementCredit::listGifts($ctx['db'], (int)$ctx['session']['user_id']);
            return self::reply(['data' => $data]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function giftDetail(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            $items = EngagementCredit::listGifts($ctx['db'], (int)$ctx['session']['user_id'])['items'];
            foreach ($items as $item) {
                if ((string)$item['id'] === $id) {
                    return self::reply(['data' => [
                        'query_ok' => true,
                        'item' => $item,
                        'preview' => false,
                        'note' => EngagementCredit::enabled()
                            ? '领取后按后台发布内容发放消费值或消费券；不做实物发货。'
                            : '数字权益入账已关闭。',
                    ]]);
                }
            }
            return self::error('NOT_FOUND', 404);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function giftRecords(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $q = $ctx['db']->prepare(
                'SELECT CAST(c.id AS CHAR) AS id, CAST(c.gift_id AS CHAR) AS gift_id, g.title, g.reward_kind,
                        CAST(c.reward_units AS CHAR) AS reward_units, c.created_at
                 FROM gift_claims c
                 JOIN gift_packages g ON g.id=c.gift_id
                 WHERE c.user_id=?
                 ORDER BY c.id DESC
                 LIMIT 100'
            );
            $q->execute([(int)$ctx['session']['user_id']]);
            $raw = $q->fetchAll(\PDO::FETCH_ASSOC);
            $items = [];
            foreach ($raw as $row) {
                $kind = ((string)($row['reward_kind'] ?? '')) === 'voucher' ? 'voucher' : 'contribution';
                $label = $kind === 'voucher' ? '消费券' : '消费值';
                $items[] = [
                    'id' => $row['id'],
                    'gift_id' => $row['gift_id'],
                    'title' => $row['title'],
                    'reward_kind' => $kind,
                    'status_label' => '已领取',
                    'status_tone' => 'claimed',
                    'created_at_label' => $row['created_at'],
                    'note' => '已发放'.$label.' '.$row['reward_units'],
                    'detail' => [
                        'path' => '/pages/gift-detail/index?id='.rawurlencode((string)$row['gift_id']),
                    ],
                ];
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'items' => $items,
                'total' => count($items),
                'page' => 1,
                'page_size' => 100,
                'has_more' => false,
                'empty' => count($items) === 0
                    ? ['title' => '暂无礼包记录', 'description' => '领取成功后将显示在此']
                    : null,
            ]]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function claimGift(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
            return self::error('NOT_FOUND', 404);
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
            $data = EngagementCredit::claimGift($db, $uid, $uid, $id, $body['idempotency_key']);
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'CREDIT_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'ALREADY_CLAIMED', 'IDEMPOTENCY_CONFLICT' => self::error($e->getMessage(), 409),
                'RULE_NOT_CONFIGURED' => self::error('RULE_NOT_CONFIGURED', 422),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function rewardCatalog(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            require_once dirname(__DIR__).'/RewardVideoCatalog.php';
            require_once dirname(__DIR__).'/EngagementCredit.php';
            $data = \app\RewardVideoCatalog::listPublished($ctx['db']);
            return self::reply(['data' => $data]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    /** Stream published platform clip. Accepts Bearer header or ?access_token= for <video src>. */
    public static function rewardContent(Request $request): Response
    {
        try {
            require_once dirname(__DIR__).'/RewardVideoCatalog.php';
            $key = $request->route('key');
            if (!is_string($key) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $key)) {
                return self::error('NOT_FOUND', 404);
            }
            $token = null;
            $auth = (string)$request->header('authorization', '');
            if (preg_match('/^Bearer ([a-f0-9]{64})$/D', $auth, $m)) {
                $token = $m[1];
            } else {
                $q = $request->get(false);
                if (is_array($q) && is_string($q['access_token'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $q['access_token'])) {
                    $token = $q['access_token'];
                }
            }
            if ($token === null) {
                return self::error('UNAUTHENTICATED', 401);
            }
            $host = getenv('VALUE_DB_HOST');
            $name = getenv('VALUE_DB_NAME');
            $user = getenv('VALUE_DB_USER');
            $password = getenv('VALUE_DB_PASSWORD');
            $port = getenv('VALUE_DB_PORT') ?: '3306';
            if (!$host || !$name || !$user || $password === false) {
                return self::error('SERVICE_UNAVAILABLE', 503);
            }
            $db = new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $password,
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_TIMEOUT => 3,
                ]
            );
            $sess = $db->prepare(
                'SELECT s.user_id FROM auth_sessions s JOIN users u ON u.id=s.user_id
                 WHERE s.token_hash=? AND s.portal="consumer" AND s.merchant_id IS NULL
                   AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() AND u.status=1 LIMIT 1'
            );
            $sess->execute([hash('sha256', $token)]);
            if ($sess->fetchColumn() === false) {
                return self::error('UNAUTHENTICATED', 401);
            }
            $file = \app\RewardVideoCatalog::openStream($db, $key);
            $path = $file['path'];
            $size = (int)$file['byte_size'];
            $mime = (string)$file['mime_type'];
            $start = 0;
            $end = $size - 1;
            $status = 200;
            $range = $request->header('range', '');
            if (is_string($range) && preg_match('/^bytes=([0-9]+)-([0-9]*)$/D', $range, $rm)) {
                $start = (int)$rm[1];
                if ($rm[2] !== '') {
                    $end = min($end, (int)$rm[2]);
                }
                if ($start > $end || $start >= $size) {
                    return response('', 416)->header([
                        'Content-Range' => 'bytes */'.$size,
                        'Cache-Control' => 'no-store',
                    ]);
                }
                $status = 206;
            }
            $length = $end - $start + 1;
            $fh = fopen($path, 'rb');
            if ($fh === false) {
                return self::error('PLAYBACK_UNAVAILABLE', 409);
            }
            if ($start > 0) {
                fseek($fh, $start);
            }
            $body = fread($fh, $length);
            fclose($fh);
            if ($body === false) {
                return self::error('PLAYBACK_UNAVAILABLE', 409);
            }
            $headers = [
                'Content-Type' => $mime,
                'Content-Length' => (string)strlen($body),
                'Accept-Ranges' => 'bytes',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ];
            if ($status === 206) {
                $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
            }
            return response($body, $status)->header($headers);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'PLAYBACK_UNAVAILABLE' => self::error('PLAYBACK_UNAVAILABLE', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function rewardRecords(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            require_once dirname(__DIR__).'/EngagementConfig.php';
            $rule = \app\EngagementConfig::readRewardVideo($ctx['db']);
            $q = $ctx['db']->prepare(
                'SELECT CAST(id AS CHAR) AS id, video_key, CAST(reward_units AS CHAR) AS reward_units,
                        watch_seconds, claim_day, created_at
                 FROM reward_video_claims
                 WHERE user_id=?
                 ORDER BY id DESC
                 LIMIT 100'
            );
            $q->execute([(int)$ctx['session']['user_id']]);
            $raw = $q->fetchAll(\PDO::FETCH_ASSOC);
            $items = [];
            foreach ($raw as $row) {
                $items[] = [
                    'id' => $row['id'],
                    'title' => '激励视频 · '.$row['video_key'],
                    'status_label' => '已入账',
                    'status_tone' => 'verified',
                    'watched_at_label' => $row['created_at'],
                    'reward_display' => '+'.$row['reward_units'].' 消费值',
                    'note' => '有效观看 '.$row['watch_seconds'].' 秒 · '.$row['claim_day'],
                    'reward_units' => $row['reward_units'],
                    'video_key' => $row['video_key'],
                    'created_at' => $row['created_at'],
                ];
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'items' => $items,
                'total' => count($items),
                'page' => 1,
                'page_size' => 100,
                'has_more' => false,
                'reward_enabled' => EngagementCredit::enabled() && $rule['configured'],
                'credit_executable' => EngagementCredit::enabled(),
                'rule' => $rule,
                'empty' => count($items) === 0
                    ? ['title' => '暂无观看记录', 'description' => '领取成功后将显示在此']
                    : null,
                'note' => EngagementCredit::enabled()
                    ? '有效观看达到阈值后可领取消费值。'
                    : '消费值入账已关闭。',
                'preview' => false,
            ]]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function claimRewardVideo(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $body = self::parseBody($request, ['idempotency_key', 'video_key', 'watch_seconds']);
            if (!is_string($body['idempotency_key']) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $body['idempotency_key'])) {
                throw new \InvalidArgumentException();
            }
            if (!is_string($body['video_key']) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $body['video_key'])) {
                throw new \InvalidArgumentException();
            }
            if (!(is_int($body['watch_seconds']) || (is_string($body['watch_seconds']) && preg_match('/^[1-9][0-9]{0,5}$/D', $body['watch_seconds'])))) {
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
            $data = EngagementCredit::claimRewardVideo(
                $db,
                $uid,
                $uid,
                $body['video_key'],
                $body['idempotency_key'],
                (int)$body['watch_seconds']
            );
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'CREDIT_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                'RULE_NOT_CONFIGURED', 'WATCH_TOO_SHORT' => self::error($e->getMessage(), 422),
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'DAILY_CAP', 'IDEMPOTENCY_CONFLICT' => self::error($e->getMessage(), 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodBrand(Request $request): Response
    {
        return json(['code' => 'NOT_FOUND', 'message' => 'NOT_FOUND'], 404)->header(['Cache-Control' => 'no-store']);
    }
}
