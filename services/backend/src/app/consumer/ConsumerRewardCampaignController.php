<?php
declare(strict_types=1);

namespace app\consumer;

use think\Request;
use think\Response;

require_once dirname(__DIR__).'/BeijingTime.php';

final class ConsumerRewardCampaignController
{
    private static function reply(
        array $data,int $status=200
    ):Response {
        return json($data,$status)
            ->header(['Cache-Control'=>'no-store']);
    }

    private static function error(
        string $code,int $status
    ):Response {
        return self::reply(
            ['code'=>$code,'message'=>$code],$status
        );
    }

    private static function token(Request $request):?string
    {
        $header=$request->header('authorization','');

        if (
            is_string($header)
            &&preg_match(
                '/^Bearer ([a-f0-9]{64})$/D',$header,$m
            )
        ) {
            return $m[1];
        }

        return null;
    }

    private static function body(
        Request $request,array $required
    ):array {
        $raw=$request->getContent();
        $body=json_decode($raw,true);

        if (!is_array($body)||array_is_list($body)) {
            throw new \InvalidArgumentException();
        }

        foreach ($required as $key) {
            if (!array_key_exists($key,$body)) {
                throw new \InvalidArgumentException();
            }
        }

        return $body;
    }

    private static function map(\Throwable $e):Response
    {
        $code=$e->getMessage();

        if ($e instanceof \InvalidArgumentException) {
            return self::error('INVALID_REQUEST',422);
        }

        $conflict=[
            'CAMPAIGN_NOT_ACTIVE','CAMPAIGN_DELIVERY_DISABLED',
            'FUNDING_SOURCE_UNAVAILABLE','INSUFFICIENT_FUNDS',
            'WATCH_TOO_SHORT','SESSION_EXPIRED','SESSION_CLOSED',
            'DAILY_CLAIM_LIMIT','REPEAT_REWARD_DISABLED',
            'MEDIA_ACCESS_REQUIRED','WATCH_SEQUENCE_REPLAY',
            'WATCH_SEQUENCE_GAP','WATCH_POSITION_INVALID',
            'WATCH_POSITION_REGRESS','WATCH_POSITION_JUMP',
            'WATCH_REQUEST_CLOSED','FUNDING_HOLD_REQUIRED',
            'WATCH_SEQUENCE_CONFLICT','IDEMPOTENCY_CONFLICT',
            'INVALID_KEY','UNAUTHENTICATED',
            'REVIEW_REQUIRED','CAMPAIGN_POLICY_CHANGED',
            'CAMPAIGN_NOT_AUTHORIZED',
            'CAMPAIGN_OUTSIDE_SCHEDULE','MERCHANT_UNAVAILABLE',
            'MEDIA_UNAVAILABLE','MEDIA_INTEGRITY_FAILED',
            'MEDIA_STORAGE_DISABLED'
        ];

        if ($code==='UNAUTHENTICATED') {
            return self::error($code,401);
        }

        if ($code==='FORBIDDEN') {
            return self::error($code,403);
        }

        if ($code==='NOT_FOUND') {
            return self::error($code,404);
        }

        if (in_array($code,$conflict,true)) {
            return self::error($code,409);
        }

        return self::error('SERVICE_UNAVAILABLE',503);
    }

    public static function catalog(Request $request):Response
    {
        $ctx=ConsumerAuthService::consumerContext($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            require_once dirname(__DIR__)
                .'/RewardCampaignWatch.php';
            require_once dirname(__DIR__)
                .'/RewardCampaignStats.php';

            $data=\app\RewardCampaignWatch::catalog(
                $ctx['db']
            );

            foreach ($data['items'] as $item) {
                \app\RewardCampaignStats::recordWithin(
                    $ctx['db'],
                    $item['merchant_id'],
                    $item['campaign_id'],
                    (string)$ctx['session']['user_id'],
                    null,'impression',
                    'imp:'.$item['campaign_id'].':'
                        .$ctx['session']['user_id'].':'
                        .str_replace('-','',\app\BeijingTime::today())
                );
            }

            return self::reply(['data'=>$data]);
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function start(Request $request):Response
    {
        return self::mutate(
            $request,
            ['merchant_id','campaign_id','request_key'],
            function($db,$uid,$token,$body) {
                $started=\app\RewardCampaignWatch::start(
                    $db,$uid,$token,
                    (string)$body['merchant_id'],
                    (string)$body['campaign_id'],
                    (string)$body['request_key']
                );
                $started['play_path']=
                    '/api/app/v1/reward-campaigns/content?playback_token='
                    .$started['playback_token'];
                return $started;
            }
        );
    }

    public static function progress(Request $request):Response
    {
        return self::mutate(
            $request,
            [
                'session_key','playback_token',
                'position_ms','sequence','state'
            ],
            function($db,$uid,$token,$body) {
                return \app\RewardCampaignWatch::progress(
                    $db,$uid,$token,
                    (string)$body['session_key'],
                    (string)$body['playback_token'],
                    self::intField($body['position_ms']),
                    self::intField($body['sequence']),
                    (string)$body['state']
                );
            }
        );
    }

    public static function cancel(Request $request):Response
    {
        return self::mutate(
            $request,['session_key'],
            function($db,$uid,$token,$body) {
                return \app\RewardCampaignWatch::cancel(
                    $db,$uid,$token,
                    (string)$body['session_key']
                );
            }
        );
    }

    public static function claim(Request $request):Response
    {
        return self::mutate(
            $request,
            ['session_key','playback_token'],
            function($db,$uid,$token,$body) {
                return \app\RewardCampaignSettlement::claim(
                    $db,$uid,$token,
                    (string)$body['session_key'],
                    (string)$body['playback_token']
                );
            }
        );
    }

    public static function records(Request $request):Response
    {
        $ctx=ConsumerAuthService::consumerContext($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        try {
            $page=$request->get('page','1');
            $size=$request->get('page_size','20');

            if (
                !is_string($page)
                ||!preg_match('/\A[1-9][0-9]{0,4}\z/D',$page)
                ||!is_string($size)
                ||!preg_match('/\A[1-9][0-9]{0,2}\z/D',$size)
                ||(int)$size>100
            ) {
                return self::error('INVALID_REQUEST',422);
            }

            $uid=(int)$ctx['session']['user_id'];
            $offset=((int)$page-1)*(int)$size;
            $db=$ctx['db'];

            $count=$db->prepare(
                'SELECT COUNT(*)
                 FROM reward_campaign_claims
                 WHERE user_id=?'
            );
            $count->execute([$uid]);
            $total=(int)$count->fetchColumn();

            $st=$db->prepare(
                "SELECT
                    CAST(c.id AS CHAR) AS claim_id,
                    CAST(c.campaign_id AS CHAR)
                        AS campaign_id,
                    CAST(c.reward_units AS CHAR)
                        AS reward_units,
                    CAST(c.contribution_entry_id AS CHAR)
                        AS contribution_entry_id,
                    rc.campaign_name,
                    c.created_at,
                    'merchant_campaign' AS source
                 FROM reward_campaign_claims c
                 JOIN reward_campaigns rc
                   ON rc.merchant_id=c.merchant_id
                  AND rc.id=c.campaign_id
                 WHERE c.user_id=?
                 ORDER BY c.id DESC
                 LIMIT ".(int)$size." OFFSET ".$offset
            );
            $st->execute([$uid]);

            return self::reply([
                'data'=>[
                    'items'=>$st->fetchAll(),
                    'page'=>(int)$page,
                    'page_size'=>(int)$size,
                    'total'=>$total
                ]
            ]);
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }

    public static function content(Request $request):Response
    {
        try {
            $query=$request->get(false);

            if (
                !is_array($query)
                ||count($query)!==1
                ||!is_string($query['playback_token']??null)
                ||!preg_match(
                    '/^[a-f0-9]{64}$/D',
                    $query['playback_token']
                )
            ) {
                return self::error('UNAUTHENTICATED',401);
            }

            $host=getenv('VALUE_DB_HOST');
            $name=getenv('VALUE_DB_NAME');
            $user=getenv('VALUE_DB_USER');
            $password=getenv('VALUE_DB_PASSWORD');
            $port=getenv('VALUE_DB_PORT')?:'3306';

            $db=new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,$password,
                [
                    \PDO::ATTR_ERRMODE=>
                        \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_EMULATE_PREPARES=>false,
                    \PDO::ATTR_DEFAULT_FETCH_MODE=>
                        \PDO::FETCH_ASSOC
                ]
            );
            $db->exec("SET time_zone='+00:00'");

            require_once dirname(__DIR__)
                .'/RewardCampaignWatch.php';
            require_once dirname(__DIR__)
                .'/MerchantRewardMedia.php';
            require_once dirname(__DIR__)
                .'/VideoPrivateStorage.php';
            require_once dirname(__DIR__)
                .'/VideoStreamResponse.php';
            require_once dirname(__DIR__)
                .'/RewardCampaignFundingTransaction.php';

            $session=\app\RewardCampaignWatch::authorizeMedia(
                $db,$query['playback_token']
            );

            $media=\app\MerchantRewardMedia::resolve(
                $db,$session['merchant_id'],
                $session['version_id']
            );

            $file=\app\VideoPrivateStorage::open($media);
            $handle=$file['handle'];
            $size=(int)$file['size'];

            if ((string)$size!==(string)$media['size_bytes']) {
                fclose($handle);
                return self::error('MEDIA_INTEGRITY_FAILED',409);
            }

            try {
                $range=\app\VideoPrivateStorage::range(
                    $size,
                    is_string($request->header('range',''))
                        ?(string)$request->header('range','')
                        :''
                );
            } catch (\DomainException $e) {
                fclose($handle);

                if ($e->getMessage()!=='RANGE_NOT_SATISFIABLE') {
                    throw $e;
                }

                return response('',416)->header([
                    'Content-Range'=>'bytes */'.$size,
                    'Cache-Control'=>'private, no-store',
                    'Accept-Ranges'=>'bytes'
                ]);
            }

            if (
                fseek($handle,(int)$range['start'])!==0
            ) {
                fclose($handle);
                return self::error('MEDIA_UNAVAILABLE',409);
            }

            $probe=fread($handle,1);

            if ($probe===false||$probe==='') {
                fclose($handle);
                return self::error('MEDIA_UNAVAILABLE',409);
            }

            if (fseek($handle,(int)$range['start'])!==0) {
                fclose($handle);
                return self::error('MEDIA_UNAVAILABLE',409);
            }

            \app\RewardCampaignFundingTransaction::run(
                $db,
                fn()=>\app\RewardCampaignWatch::recordMediaAccess(
                    $db,$query['playback_token']
                )
            );

            $headers=[
                'Content-Type'=>$file['mime_type'],
                'Content-Length'=>(string)$range['length'],
                'Accept-Ranges'=>'bytes',
                'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff'
            ];

            if ($range['status']===206) {
                $headers['Content-Range']=
                    'bytes '.$range['start'].'-'.
                    $range['end'].'/'.$size;
            }

            $response=new \app\VideoStreamResponse(
                $handle,
                $range['status'],
                $range['start'],
                $range['length'],
                $headers
            );
            $handle=null;

            return $response;
        } catch (\Throwable $e) {
            if (isset($handle)&&is_resource($handle)) {
                fclose($handle);
            }

            return self::map($e);
        }
    }

    private static function intField(mixed $value):int
    {
        if (is_int($value)) {
            return $value;
        }

        if (
            is_string($value)
            &&preg_match('/\A[0-9]{1,10}\z/D',$value)
        ) {
            return (int)$value;
        }

        throw new \InvalidArgumentException();
    }

    private static function mutate(
        Request $request,array $required,callable $fn
    ):Response {
        $ctx=ConsumerAuthService::consumerContext($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        $token=self::token($request);

        if ($token===null) {
            return self::error('UNAUTHENTICATED',401);
        }

        try {
            require_once dirname(__DIR__)
                .'/RewardCampaignWatch.php';
            require_once dirname(__DIR__)
                .'/RewardCampaignSettlement.php';

            $body=self::body($request,$required);

            return self::reply([
                'data'=>$fn(
                    $ctx['db'],
                    (int)$ctx['session']['user_id'],
                    $token,$body
                )
            ]);
        } catch (\Throwable $e) {
            return self::map($e);
        }
    }
}
