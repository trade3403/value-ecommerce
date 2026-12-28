<?php
declare(strict_types=1);

namespace app\consumer;

require_once dirname(__DIR__).'/EngagementCredit.php';
require_once dirname(__DIR__).'/BeijingTime.php';
require_once dirname(__DIR__).'/GiftZoneCommerce.php';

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
        $ctx = ConsumerAuthService::optionalConsumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $pageRaw = $request->get('page', '1');
            $sizeRaw = $request->get('page_size', '10');
            if ((!is_string($pageRaw) && !is_int($pageRaw)) || (!is_string($sizeRaw) && !is_int($sizeRaw))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$pageRaw)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$sizeRaw)
                || (int)$pageRaw > 10000 || (int)$sizeRaw > 100) {
                return self::error('INVALID_REQUEST', 422);
            }
            $data = \app\GiftZoneCommerce::listConsumer($ctx['db'], (int)$pageRaw, (int)$sizeRaw);
            return self::reply(['data' => $data]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function giftDetail(Request $request): Response
    {
        $ctx = ConsumerAuthService::optionalConsumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            $commerce = \app\GiftZoneCommerce::consumerDetail($ctx['db'], $id);
            if ($commerce !== null) {
                return self::reply(['data' => [
                    'query_ok' => true,
                    'item' => $commerce,
                    'preview' => false,
                    'note' => '礼包商品复用商城详情、购物车和订单。奖励比例确认前购买不会额外发放礼包消费值。',
                ]]);
            }
            $userId = (int)($ctx['session']['user_id'] ?? 0);
            $item = EngagementCredit::giftDetail($ctx['db'], $userId, $id);
            if ($item === null) {
                return self::error('NOT_FOUND', 404);
            }
            return self::reply(['data' => [
                'query_ok' => true,
                'item' => $item,
                'preview' => false,
                'note' => '礼包奖励规则尚未确认，当前不开放领取。历史领取记录仍可查询。',
            ]]);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function giftImage(Request $request): Response
    {
        $ctx = ConsumerAuthService::optionalConsumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $id = $request->route('id');
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            require_once dirname(__DIR__).'/CatalogImageUpload.php';
            require_once dirname(__DIR__).'/EngagementConfig.php';
            \app\EngagementConfig::requireGiftCoverSchema($ctx['db']);
            $stmt = $ctx['db']->prepare("SELECT cover_object_key FROM gift_packages WHERE id=CAST(? AS UNSIGNED) AND state='published'");
            $stmt->execute([$id]);
            $key = $stmt->fetchColumn();
            if (!is_string($key) || $key === '') {
                return self::error('NOT_FOUND', 404);
            }
            $data = \app\CatalogImageUpload::readGiftAsset($ctx['db'], $key);
            return Response::create($data['bytes'], 'html', 200)->header([
                'Content-Type' => $data['mime_type'],
                'Content-Length' => (string)strlen($data['bytes']),
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Disposition' => 'inline',
            ]);
        } catch (\Throwable) {
            return self::error('NOT_FOUND', 404);
        }
    }

    public static function giftRecords(Request $request): Response
    {
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        try {
            $pageRaw = $request->get('page', '1');
            $sizeRaw = $request->get('page_size', '10');
            if ((!is_string($pageRaw) && !is_int($pageRaw)) || (!is_string($sizeRaw) && !is_int($sizeRaw))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$pageRaw)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$sizeRaw)
                || (int)$pageRaw > 10000 || (int)$sizeRaw > 100) {
                return self::error('INVALID_REQUEST', 422);
            }
            $status = strtolower(trim((string)$request->get('status', 'all')));
            $data = EngagementCredit::listGiftRecords(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                (int)$pageRaw,
                (int)$sizeRaw,
                $status
            );
            return self::reply(['data' => $data]);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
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
            if (\app\GiftZoneCommerce::listedProduct($db, $id)) {
                return self::error('RULE_NOT_CONFIGURED', 422);
            }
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
            $daily=$ctx['db']->prepare(
                'SELECT COALESCE(SUM(reward_units),0)
                 FROM reward_video_claims
                 WHERE user_id=? AND claim_day=?'
            );
            $daily->execute([
                (int)$ctx['session']['user_id'],
                \app\BeijingTime::today()
            ]);
            $data['daily_used']=(string)$daily->fetchColumn();
            $data['reward_day']=\app\BeijingTime::today();
            $data['reward_timezone']='Asia/Shanghai';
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

            $query=$request->get(false);

            if (!is_array($query)
                || count($query)!==1
                || !is_string($query['playback_token']??null)
                || !preg_match(
                    '/^[a-f0-9]{64}$/D',
                    $query['playback_token']
                )) {
                return self::error('UNAUTHENTICATED',401);
            }

            $playbackToken=$query['playback_token'];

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
            $db->exec("SET time_zone='+00:00'");

            $sess=$db->prepare(
                "SELECT w.clip_sha256
                 FROM reward_video_watch_sessions w
                 JOIN reward_video_clips c ON c.id=w.clip_id
                 JOIN users u ON u.id=w.user_id
                 JOIN auth_sessions a
                   ON a.token_hash=w.auth_token_hash
                  AND a.user_id=w.user_id
                  AND a.portal='consumer'
                  AND a.merchant_id IS NULL
                  AND a.revoked_at IS NULL
                  AND a.expires_at>UTC_TIMESTAMP()
                 WHERE w.playback_token_hash=?
                   AND c.video_key=?
                   AND c.state='published'
                   AND c.content_sha256=w.clip_sha256
                   AND u.status=1
                   AND w.expires_at>UTC_TIMESTAMP(3)
                   AND w.state IN (
                       'created','playing','paused','ready'
                   )
                 LIMIT 1"
            );

            $sess->execute([
                hash('sha256',$playbackToken),$key
            ]);

            $expectedHash=$sess->fetchColumn();

            if ($expectedHash===false) {
                return self::error('UNAUTHENTICATED',401);
            }

            $file = \app\RewardVideoCatalog::openStream($db, $key);
            $path = $file['path'];
            if (!hash_equals(
                (string)$expectedHash,
                (string)hash_file('sha256',$path)
            )) {
                return self::error(
                    'PLAYBACK_UNAVAILABLE',409
                );
            }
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
            if (strlen($body)!==$length) {
                return self::error('PLAYBACK_UNAVAILABLE',409);
            }

            $mark=$db->prepare(
                "UPDATE reward_video_watch_sessions
                 SET media_accessed_at=COALESCE(
                     media_accessed_at,UTC_TIMESTAMP(3)
                 )
                 WHERE playback_token_hash=?
                   AND expires_at>UTC_TIMESTAMP(3)
                   AND state IN (
                       'created','playing','paused','ready'
                   )"
            );

            $mark->execute([
                hash('sha256',$playbackToken)
            ]);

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
            
            require_once dirname(__DIR__).
                '/RewardVideoCatalog.php';

            $pageData=\app\RewardVideoCatalog::consumerRecordsPage(
                $ctx['db'],
                (string)$ctx['session']['user_id'],
                $request->get()
            );

            $raw=$pageData['items'];

            $items = [];
            foreach ($raw as $row) {
                $items[] = [
                    'id' => $row['id'],
                    'title' => '激励视频 · '.$row['video_key'],
                    'status_label' => match($row['verification']) {
                        'verified'=>'已入账',
                        'legacy'=>'历史领取',
                        default=>'待核查'
                    },
                    'status_tone' =>
                        $row['verification']==='verified'
                        ?'verified':'neutral',
                    'verification'=>$row['verification'],
                    'contribution_entry_id'=>
                        $row['contribution_entry_id'],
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
                'total' => $pageData['total'],
                'total_reward_units'=>$pageData['reward_units'],
                'timezone'=>$pageData['timezone'],
                'page' => $pageData['page'],
                'page_size' => $pageData['page_size'],
                'has_more' =>
                    $pageData['page']*$pageData['page_size']
                    <(int)$pageData['total'],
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
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST',422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function claimRewardVideo(Request $request): Response
    {
        return self::rewardWatchAction($request,'claim');
    }


    // VE_REWARD_VIDEO_WATCH_API

    public static function startRewardWatch(
        Request $request
    ): Response {
        return self::rewardWatchAction($request,'start');
    }

    public static function progressRewardWatch(
        Request $request
    ): Response {
        return self::rewardWatchAction($request,'progress');
    }

    private static function rewardWatchAction(
        Request $request,string $action
    ): Response {
        $ctx=ConsumerAuthService::consumerContext($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        $db=$ctx['db'];
        $uid=(int)$ctx['session']['user_id'];

        try {
            require_once dirname(__DIR__).
                '/RewardVideoWatch.php';

            if ($request->get(false)!==[]) {
                throw new \InvalidArgumentException();
            }

            $type=strtolower(trim(explode(
                ';',
                (string)$request->header('content-type','')
            )[0]));

            if ($type!=='application/json'
                || strlen((string)$request->getContent())>4096) {
                throw new \InvalidArgumentException();
            }

            $fields=match ($action) {
                'start'=>['video_key'],
                'progress'=>[
                    'session_key','sequence',
                    'position_ms','action'
                ],
                'claim'=>['session_key'],
                default=>throw new \InvalidArgumentException()
            };

            $body=self::parseBody($request,$fields);

            if (count($body)!==count($fields)) {
                throw new \InvalidArgumentException();
            }

            if ($action==='start') {
                if (!is_string($body['video_key']??null)) {
                    throw new \InvalidArgumentException();
                }
            } else {
                if (!is_string($body['session_key']??null)
                    || !preg_match(
                        '/^[a-f0-9]{64}$/D',
                        $body['session_key']
                    )) {
                    throw new \InvalidArgumentException();
                }
            }

            if ($action==='progress') {
                if (!is_int($body['sequence']??null)
                    || !is_int($body['position_ms']??null)
                    || !is_string($body['action']??null)) {
                    throw new \InvalidArgumentException();
                }
            }

            $db->exec(
                'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
            );

            $db->beginTransaction();

            if (!ConsumerAuthService::recheckConsumerSession(
                $db,$request,(string)$uid
            )) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED',401);
            }

            $auth=(string)$request->header(
                'authorization',''
            );

            if (!preg_match(
                '/^Bearer ([a-f0-9]{64})$/D',
                $auth,$match
            )) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED',401);
            }

            $authHash=hash('sha256',$match[1]);

            if ($action!=='start') {
                $owner=$db->prepare(
                    'SELECT id
                     FROM reward_video_watch_sessions
                     WHERE session_key=?
                       AND user_id=?
                       AND auth_token_hash=?'
                );
                $owner->execute([
                    $body['session_key'],$uid,$authHash
                ]);

                if ($owner->fetchColumn()===false) {
                    $db->rollBack();
                    return self::error('NOT_FOUND',404);
                }
            }

            $data=match ($action) {
                'start'=>\app\RewardVideoWatch::create(
                    $db,$uid,$body['video_key'],$authHash
                ),
                'progress'=>\app\RewardVideoWatch::progress(
                    $db,$uid,$body['session_key'],
                    $body['sequence'],
                    $body['position_ms'],
                    $body['action']
                ),
                'claim'=>\app\RewardVideoWatch::claim(
                    $db,$uid,$body['session_key']
                )
            };

            $db->commit();

            return self::reply(['data'=>$data]);

        } catch (\InvalidArgumentException|\JsonException) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            return match ($e->getMessage()) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'CREDIT_DISABLED'=>self::error(
                    'CAPABILITY_DISABLED',503
                ),
                'RULE_NOT_CONFIGURED',
                'CLIP_TOO_SHORT',
                'WATCH_TOO_SHORT'=>self::error(
                    $e->getMessage(),422
                ),
                'DAILY_CAP',
                'SESSION_EXPIRED',
                'SESSION_UNAVAILABLE',
                'SEQUENCE_CONFLICT',
                'MEDIA_REQUIRED',
                'PLAY_REQUIRED',
                'INVALID_PLAY_POSITION',
                'CLIP_CHANGED',
                'RULE_CHANGED'=>self::error(
                    $e->getMessage(),409
                ),
                default=>self::error(
                    'SERVICE_UNAVAILABLE',503
                )
            };

        } catch (\Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            return self::error(
                'SERVICE_UNAVAILABLE',503
            );
        }
    }



    public static function foodBrand(Request $request): Response
    {
        return json(['code' => 'NOT_FOUND', 'message' => 'NOT_FOUND'], 404)->header(['Cache-Control' => 'no-store']);
    }
}
