<?php
declare(strict_types=1);

namespace app;

use PDO;
use think\Request;
use think\Response;
use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/BeijingTime.php';

final class RewardCampaignOpsApi
{
    private static function db():PDO
    {
        $host=getenv('VALUE_DB_HOST');
        $name=getenv('VALUE_DB_NAME');
        $user=getenv('VALUE_DB_USER');
        $pass=getenv('VALUE_DB_PASSWORD');
        $port=getenv('VALUE_DB_PORT')?:'3306';

        if (
            !$host||!$name||!$user
            ||$pass===false||$pass===''
        ) {
            throw new \RuntimeException(
                'Database unavailable'
            );
        }

        $pdo=new PDO(
            "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
            $user,$pass,
            [
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES=>false,
                PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT=>3
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private static function error(
        string $code,int $status
    ):Response {
        return json(
            ['code'=>$code,'message'=>$code],
            $status
        )->header(['Cache-Control'=>'no-store']);
    }

    private static function ok(array $data):Response
    {
        return json(['data'=>$data])
            ->header(['Cache-Control'=>'no-store']);
    }

    private static function session(
        PDO $db,Request $request
    ):?array {
        $header=$request->header('authorization','');

        if (
            !is_string($header)
            ||!preg_match(
                '/^Bearer ([a-f0-9]{64})$/D',$header,$m
            )
        ) {
            return null;
        }

        $st=$db->prepare(
            'SELECT s.user_id,s.portal,s.merchant_id
             FROM auth_sessions s
             JOIN users u ON u.id=s.user_id
             WHERE s.token_hash=?
               AND s.revoked_at IS NULL
               AND s.expires_at>UTC_TIMESTAMP()
               AND u.status=1'
        );
        $st->execute([hash('sha256',$m[1])]);
        $row=$st->fetch();
        return $row?:null;
    }

    private static function permitted(
        PDO $db,array $session,string $portal
    ):bool {
        $actor=(int)$session['user_id'];

        if (
            $portal==='admin'
            &&$session['portal']==='admin'
            &&$session['merchant_id']===null
        ) {
            $st=$db->prepare(
                "SELECT 1 FROM user_roles ur
                 JOIN roles r ON r.id=ur.role_id
                 WHERE ur.user_id=?
                   AND r.scope='platform'
                   AND r.code='platform-admin'"
            );
            $st->execute([$actor]);
            return $st->fetchColumn()!==false;
        }

        if (
            $portal==='merchant'
            &&$session['portal']==='merchant'
            &&$session['merchant_id']!==null
        ) {
            $st=$db->prepare(
                "SELECT r.code
                 FROM merchant_members mm
                 JOIN roles r ON r.id=mm.role_id
                 JOIN merchants m ON m.id=mm.merchant_id
                 WHERE mm.user_id=? AND mm.merchant_id=?
                   AND m.status=1
                   AND r.scope='merchant'
                   AND r.code='merchant-owner'"
            );
            $st->execute([
                $actor,(int)$session['merchant_id']
            ]);
            return $st->fetchColumn()!==false;
        }

        return false;
    }

    private static function body(Request $request):array
    {
        $raw=$request->getContent();
        $body=json_decode($raw,true);

        if (!is_array($body)||array_is_list($body)) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        return $body;
    }

    private static function page(array $query):array
    {
        $page=$query['page']??'1';
        $size=$query['page_size']??'20';

        if (
            !is_string($page)
            ||!preg_match('/\A[1-9][0-9]{0,4}\z/D',$page)
            ||(int)$page>10000
            ||!is_string($size)
            ||!preg_match('/\A[1-9][0-9]{0,2}\z/D',$size)
            ||(int)$size>100
        ) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        return [(int)$page,(int)$size];
    }

    private static function validId(mixed $id):bool
    {
        return is_string($id)
            &&preg_match('/\A[1-9][0-9]{0,19}\z/D',$id)===1;
    }

    private static function mapError(\Throwable $e):Response
    {
        $code=$e->getMessage();

        if ($e instanceof InvalidArgumentException) {
            return self::error(
                $code!==''?$code:'INVALID_REQUEST',422
            );
        }

        $map=[
            'UNAUTHENTICATED'=>401,
            'FORBIDDEN'=>403,
            'NOT_FOUND'=>404,
            'CAMPAIGN_DELIVERY_DISABLED'=>409,
            'FUNDING_SOURCE_UNAVAILABLE'=>409,
            'FUNDING_POSTING_DISABLED'=>409,
            'FUNDING_SOURCE_UNVERIFIED'=>409,
            'FUNDING_PAYMENT_CHANNEL_UNAVAILABLE'=>409,
            'FUNDING_PAYMENT_NOT_PAID'=>409,
            'FUNDING_PAYMENT_MISMATCH'=>409,
            'FUNDING_HOLD_REQUIRED'=>409,
            'WATCH_REQUEST_CLOSED'=>409,
            'WATCH_SEQUENCE_GAP'=>409,
            'WATCH_SEQUENCE_CONFLICT'=>409,
            'WATCH_SEQUENCE_REPLAY'=>409,
            'WATCH_POSITION_INVALID'=>409,
            'WATCH_POSITION_REGRESS'=>409,
            'WATCH_POSITION_JUMP'=>409,
            'INSUFFICIENT_FUNDS'=>409,
            'INVALID_CAMPAIGN_STATE'=>409,
            'REVIEW_REQUIRED'=>409,
            'CAMPAIGN_POLICY_CHANGED'=>409,
            'CAMPAIGN_NOT_AUTHORIZED'=>409,
            'MERCHANT_UNAVAILABLE'=>409,
            'CAMPAIGN_OUTSIDE_SCHEDULE'=>409,
            'CAMPAIGN_NOT_ACTIVE'=>409,
            'CREDIT_SOURCE_DUPLICATE'=>409,
            'CREDIT_NOT_APPROVED'=>409,
            'REVIEW_ALREADY_DECIDED'=>409,
            'IDEMPOTENCY_CONFLICT'=>409,
            'CAMPAIGN_NOT_EDITABLE'=>409,
            'CAMPAIGN_HAS_BUDGET_ACTIVITY'=>409,
            'WATCH_TOO_SHORT'=>409,
            'SESSION_EXPIRED'=>409,
            'SESSION_CLOSED'=>409,
            'DAILY_CLAIM_LIMIT'=>409,
            'REPEAT_REWARD_DISABLED'=>409,
            'MEDIA_ACCESS_REQUIRED'=>409
        ];

        if (isset($map[$code])) {
            return self::error($code,$map[$code]);
        }

        return self::error('SERVICE_UNAVAILABLE',503);
    }

    public static function handle(
        Request $request,string $portal,string $action
    ):Response {
        try {
            $db=self::db();
            $session=self::session($db,$request);

            if (!$session) {
                return self::error('UNAUTHENTICATED',401);
            }

            if (!self::permitted($db,$session,$portal)) {
                return self::error('FORBIDDEN',403);
            }

            require_once __DIR__.'/RewardCampaignFundingRead.php';
            require_once __DIR__.'/RewardCampaignFundingCredit.php';
            require_once __DIR__.'/RewardCampaignLifecycle.php';
            require_once __DIR__.'/RewardCampaignStats.php';
            require_once __DIR__.'/RewardCampaignCleanup.php';
            require_once __DIR__.'/RewardCampaignFundingTransaction.php';
            require_once __DIR__.'/RewardCampaignDraft.php';
            require_once __DIR__.'/RewardCampaignFunding.php';

            $merchant=$portal==='merchant'
                ?(string)$session['merchant_id']:null;
            $actor=(string)$session['user_id'];
            $query=$request->get();

            if (!is_array($query)) {
                return self::error('INVALID_REQUEST',422);
            }

            if ($action==='accounts') {
                [$page,$size]=self::page($query);
                $filter=$merchant;

                if (
                    $portal==='admin'
                    &&isset($query['merchant_id'])
                ) {
                    if (!self::validId($query['merchant_id'])) {
                        return self::error(
                            'INVALID_REQUEST',422
                        );
                    }

                    $filter=$query['merchant_id'];
                }

                $data=RewardCampaignFundingRead::accounts(
                    $db,$filter,$page,$size
                );
                $data['delivery_enabled']=
                    RewardCampaignLifecycle::deliveryAllowed($db);
                $data['targeting_enabled']=false;
                return self::ok($data);
            }

            if ($action==='entries') {
                if (!self::validId($query['account_id']??null)) {
                    return self::error('INVALID_REQUEST',422);
                }

                [$page,$size]=self::page([
                    'page'=>$query['page']??'1',
                    'page_size'=>$query['page_size']??'20'
                ]);

                return self::ok(
                    RewardCampaignFundingRead::entries(
                        $db,$query['account_id'],
                        $merchant,$page,$size
                    )
                );
            }

            if ($action==='credits') {
                [$page,$size]=self::page($query);
                return self::ok(
                    RewardCampaignFundingRead::credits(
                        $db,$merchant,$page,$size
                    )
                );
            }

            if ($action==='holds') {
                [$page,$size]=self::page($query);
                return self::ok(
                    RewardCampaignFundingRead::holds(
                        $db,$merchant,$page,$size
                    )
                );
            }

            if ($action==='stats') {
                $from=$query['from']??BeijingTime::utcStartOfDay(
                    (new \DateTimeImmutable(
                        BeijingTime::today(),
                        BeijingTime::zone()
                    ))->modify('-6 day')->format('Y-m-d')
                );
                $to=$query['to']??BeijingTime::utcStartOfNextDay(
                    BeijingTime::today()
                );
                if (is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)) {
                    $from=BeijingTime::utcStartOfDay($from);
                }
                if (is_string($to) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to)) {
                    $to=BeijingTime::utcStartOfNextDay($to);
                }
                [$page,$size]=self::page([
                    'page'=>$query['page']??'1',
                    'page_size'=>$query['page_size']??'20'
                ]);
                $campaign=null;

                if (isset($query['campaign_id'])) {
                    if (!self::validId($query['campaign_id'])) {
                        return self::error(
                            'INVALID_REQUEST',422
                        );
                    }
                    $campaign=$query['campaign_id'];
                }

                $filter=$merchant;

                if (
                    $portal==='admin'
                    &&isset($query['merchant_id'])
                ) {
                    if (!self::validId($query['merchant_id'])) {
                        return self::error(
                            'INVALID_REQUEST',422
                        );
                    }
                    $filter=$query['merchant_id'];
                }

                return self::ok(
                    RewardCampaignStats::summary(
                        $db,$filter,$campaign,
                        $from,$to,$page,$size
                    )
                );
            }

            if ($action==='credit-apply') {
                $body=self::body($request);
                $party=$body['funding_party']??'';
                $unit=$body['budget_unit']??'';
                $amount=$body['amount']??0;
                $sourceKind=(string)($body['source_kind']
                    ??'manual_application');
                $sourceRef=$body['source_ref']??'';
                $note=$body['evidence_note']??'';

                if ($portal==='merchant') {
                    $party='merchant';
                }

                if ($sourceKind==='verified_payment') {
                    return self::error('INVALID_REQUEST',422);
                }

                require_once __DIR__.'/RewardCampaignAmount.php';

                try {
                    $parsed=RewardCampaignAmount::parse($amount);
                } catch (InvalidArgumentException $e) {
                    return self::error('INVALID_AMOUNT',422);
                }

                $ownerMerchant=$party==='merchant'
                    ?($merchant??($body['merchant_id']??null))
                    :null;

                if (
                    $party==='merchant'
                    &&!self::validId($ownerMerchant)
                ) {
                    return self::error('INVALID_REQUEST',422);
                }

                return self::ok(
                    RewardCampaignFundingCredit::apply(
                        $db,$actor,$party,$ownerMerchant,
                        (string)$unit,$parsed,
                        (string)$sourceKind,
                        (string)$sourceRef,
                        (string)$note
                    )
                );
            }

            if ($action==='credit-decide') {
                if ($portal!=='admin') {
                    return self::error('FORBIDDEN',403);
                }

                $body=self::body($request);

                if (!self::validId($body['credit_id']??null)) {
                    return self::error('INVALID_REQUEST',422);
                }

                return self::ok(
                    RewardCampaignFundingCredit::decide(
                        $db,$actor,$body['credit_id'],
                        (string)($body['decision']??''),
                        (string)($body['reason']??'')
                    )
                );
            }

            if ($action==='credit-post') {
                if ($portal!=='admin') {
                    return self::error('FORBIDDEN',403);
                }

                $body=self::body($request);

                if (!self::validId($body['credit_id']??null)) {
                    return self::error('INVALID_REQUEST',422);
                }

                return self::ok(
                    RewardCampaignFundingCredit::post(
                        $db,$actor,$body['credit_id']
                    )
                );
            }

            if ($action==='lifecycle') {
                $body=self::body($request);
                $campaign=$body['campaign_id']??null;
                $owner=$portal==='merchant'
                    ?$merchant
                    :($body['merchant_id']??null);

                if (
                    !self::validId($campaign)
                    ||!self::validId($owner)
                ) {
                    return self::error('INVALID_REQUEST',422);
                }

                if (
                    $portal==='merchant'
                    &&$owner!==$merchant
                ) {
                    return self::error('FORBIDDEN',403);
                }

                $op=(string)($body['action']??'');

                if ($op==='reopen') {
                    return self::ok(
                        RewardCampaignDraft::reopen(
                            $db,$owner,$campaign
                        )
                    );
                }

                return self::ok(
                    RewardCampaignLifecycle::change(
                        $db,$owner,$campaign,$actor,$op,
                        (string)($body['request_key']??''),
                        isset($body['reason'])
                            ?(string)$body['reason']:null
                    )
                );
            }

            if ($action==='reconcile') {
                if ($portal!=='admin') {
                    return self::error('FORBIDDEN',403);
                }

                if (!self::validId($query['account_id']??null)) {
                    return self::error('INVALID_REQUEST',422);
                }

                return self::ok(
                    RewardCampaignFundingTransaction::reconcile(
                        $db,$query['account_id']
                    )
                );
            }

            if ($action==='cleanup') {
                if ($portal!=='admin') {
                    return self::error('FORBIDDEN',403);
                }

                return self::ok(
                    RewardCampaignCleanup::runDue($db)
                );
            }

            if ($action==='exceptions') {
                if ($portal!=='admin') {
                    return self::error('FORBIDDEN',403);
                }

                [$page,$size]=self::page($query);
                $total=(int)$db->query(
                    'SELECT COUNT(*)
                     FROM reward_campaign_ops_exceptions
                     WHERE resolved_at IS NULL'
                )->fetchColumn();
                $st=$db->prepare(
                    "SELECT
                        CAST(id AS CHAR) AS id,
                        CAST(merchant_id AS CHAR)
                            AS merchant_id,
                        CAST(campaign_id AS CHAR)
                            AS campaign_id,
                        exception_code,detail,
                        created_at
                     FROM reward_campaign_ops_exceptions
                     WHERE resolved_at IS NULL
                     ORDER BY id DESC
                     LIMIT $size OFFSET ".(($page-1)*$size)
                );
                $st->execute();

                return self::ok([
                    'items'=>$st->fetchAll(),
                    'page'=>$page,
                    'page_size'=>$size,
                    'total'=>$total
                ]);
            }

            return self::error('FORBIDDEN',403);
        } catch (\Throwable $e) {
            return self::mapError($e);
        }
    }
}
