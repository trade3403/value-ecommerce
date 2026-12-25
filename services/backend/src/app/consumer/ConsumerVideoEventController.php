<?php
declare(strict_types=1);

namespace app\consumer;

use app\VideoPlaybackService;
use app\ConsumerVideoRead;
use PDO;
use DomainException;
use think\Request;
use think\Response;

require_once __DIR__.'/ConsumerAuthService.php';
require_once __DIR__.'/ConsumerAuthRateLimiter.php';
require_once dirname(__DIR__).'/VideoPlaybackService.php';
require_once dirname(__DIR__).'/ConsumerVideoRead.php';

final class ConsumerVideoEventController
{
    private static function error(
        string $code,int $status
    ): Response {
        return json([
            'code'=>$code,
            'message'=>$code
        ],$status)->header([
            'Cache-Control'=>'no-store'
        ]);
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id)
            && preg_match('/\A[1-9][0-9]{0,19}\z/D',$id)
            && (strlen($id)<20
                || strcmp($id,'18446744073709551615')<=0);
    }

    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    public static function record(
        Request $request
    ): Response {
        if (getenv('CONSUMER_VIDEO_ENABLED')!=='1'
            || getenv('CONSUMER_VIDEO_PLAYBACK_ENABLED')!=='1') {
            return self::error(
                'CAPABILITY_DISABLED',503
            );
        }

        $ctx=ConsumerAuthService::consumerContext(
            $request
        );

        if ($ctx instanceof Response) {
            return $ctx;
        }

        $db=$ctx['db'];
        $actor=(string)$ctx['session']['user_id'];

        try {
            $videoId=$request->route('id');

            if (!self::validId($videoId)
                || $request->get(false)!==[]) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            $type=strtolower(trim(explode(
                ';',
                (string)$request->header('content-type','')
            )[0]));

            $raw=$request->getContent();

            if ($type!=='application/json'
                || !is_string($raw)
                || strlen($raw)>2048) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            try {
                $body=json_decode(
                    $raw,true,16,JSON_THROW_ON_ERROR
                );
            } catch (\JsonException $e) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            if (!is_array($body)
                || array_is_list($body)) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            $keys=array_keys($body);
            sort($keys);

            $event=$body['event_type']??null;
            $key=$body['event_key']??null;
            $version=$body['version_id']??null;
            $product=$body['product_id']??null;

            if (!is_string($key)
                || !preg_match('/\A[a-f0-9]{32}\z/D',$key)
                || !self::validId($version)) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            if ($event==='play_start') {
                if ($keys!==[
                    'event_key','event_type','version_id'
                ]) {
                    return self::error(
                        'INVALID_REQUEST',422
                    );
                }
            } elseif ($event==='product_click') {
                if ($keys!==[
                    'event_key','event_type',
                    'product_id','version_id'
                ] || !self::validId($product)) {
                    return self::error(
                        'INVALID_REQUEST',422
                    );
                }
            } else {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            if (!ConsumerAuthRateLimiter::allow(
                'video-events:'.$actor,60,60
            )) {
                return self::error(
                    'RATE_LIMITED',429
                );
            }

            $db->exec(
                'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
            );

            $db->beginTransaction();

            if (!ConsumerAuthService::recheckConsumerSession(
                $db,$request,$actor
            )) {
                throw new DomainException(
                    'UNAUTHENTICATED'
                );
            }

            // Lock the content before resolving the
            // current approved and published version.
            $content=self::q(
                $db,
                "SELECT CAST(merchant_id AS CHAR)
                 FROM video_content
                 WHERE id=?
                   AND BINARY state='published'
                 FOR UPDATE",
                [$videoId]
            )->fetchColumn();

            if ($content===false) {
                throw new DomainException('NOT_FOUND');
            }

            $merchant=(string)$content;

            $asset=VideoPlaybackService::resolve(
                $db,$videoId
            );

            if ($asset['version_id']!==$version) {
                throw new DomainException(
                    'VERSION_CHANGED'
                );
            }

            if ($event==='product_click') {
                $linked=ConsumerVideoRead::read(
                    $db,'products',['id'=>$videoId]
                );

                $allowed=false;

                foreach ($linked['items'] as $item) {
                    if ((string)$item['id']===$product) {
                        $allowed=true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new DomainException(
                        'PRODUCT_NOT_FOUND'
                    );
                }
            }

            self::q(
                $db,
                "INSERT INTO video_engagement_events
                 (merchant_id,video_id,version_id,
                  user_id,event_key,event_type,
                  product_id,created_at)
                 VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE id=id",
                [
                    $merchant,$videoId,$version,
                    $actor,$key,$event,$product
                ]
            );

            $saved=self::q(
                $db,
                "SELECT CAST(merchant_id AS CHAR) AS merchant_id,
                        CAST(video_id AS CHAR) AS video_id,
                        CAST(version_id AS CHAR) AS version_id,
                        event_type,
                        CAST(product_id AS CHAR) AS product_id
                 FROM video_engagement_events
                 WHERE user_id=? AND event_key=?
                 FOR UPDATE",
                [$actor,$key]
            )->fetch(PDO::FETCH_ASSOC);

            if (!$saved
                || $saved['merchant_id']!==$merchant
                || $saved['video_id']!==$videoId
                || $saved['version_id']!==$version
                || $saved['event_type']!==$event
                || $saved['product_id']!==$product) {
                throw new DomainException(
                    'IDEMPOTENCY_CONFLICT'
                );
            }

            $db->commit();

            return json([
                'data'=>[
                    'recorded'=>true,
                    'event_key'=>$key,
                    'event_type'=>$event,
                    'reward_eligible'=>false
                ]
            ])->header([
                'Cache-Control'=>'no-store'
            ]);

        } catch (DomainException $e) {
            return match($e->getMessage()) {
                'UNAUTHENTICATED'=>
                    self::error('UNAUTHENTICATED',401),

                'NOT_FOUND','PRODUCT_NOT_FOUND'=>
                    self::error('NOT_FOUND',404),

                'VERSION_CHANGED',
                'PLAYBACK_UNAVAILABLE',
                'IDEMPOTENCY_CONFLICT'=>
                    self::error($e->getMessage(),409),

                default=>
                    self::error('SERVICE_UNAVAILABLE',503)
            };

        } catch (\Throwable $e) {
            return self::error(
                'SERVICE_UNAVAILABLE',503
            );

        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
    }
}
