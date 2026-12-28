<?php
declare(strict_types=1);
namespace app\consumer;

use app\BeijingTime;
use think\Request;
use think\Response;

require_once dirname(__DIR__).'/BeijingTime.php';

final class ConsumerContributionController
{
    private static function reply(array $data,int $status=200): Response
    {
        return json($data,$status)->header(['Cache-Control'=>'no-store']);
    }
    private static function error(string $code,int $status): Response
    {
        return self::reply(['code'=>$code,'message'=>$code],$status);
    }
    private static function number(mixed $v,int $max): ?int
    {
        return (is_string($v)||is_int($v))&&preg_match('/^[1-9][0-9]{0,6}$/D',(string)$v)&&(int)$v<=$max?(int)$v:null;
    }
    private static function date(mixed $v): bool
    {
        return is_string($v)&&preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D',$v,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
    }
    public static function handle(Request $request,string $action): Response
    {
        $ctx=ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) return $ctx;
        if ($action==='rules') {
            return self::reply(['data'=>[
                'hero'=>[
                    'title'=>'关于消费值',
                    'subtitle'=>'按 V1.1 已确认规则展示；支付与下单抵现仍未开放。',
                ],
                'sections'=>[
                    [
                        'id'=>'earn',
                        'icon'=>'layers',
                        'title'=>'如何获得',
                        'description'=>'任务奖励、激励视频、礼包领取，以及商家让利入账（用户侧按 1:10）。',
                    ],
                    [
                        'id'=>'concession',
                        'icon'=>'record',
                        'title'=>'让利换算',
                        'description'=>'让利比例由商家配置，最高 50%。用户消费值=让利金额×10；商家消费值=让利金额×2。',
                    ],
                    [
                        'id'=>'voucher',
                        'icon'=>'shield',
                        'title'=>'消费券',
                        'description'=>'首日价格按 1.00：消费券=消费值×0.15%÷价格。可释放与核销；下单让利按当日价销毁券抵现。',
                    ],
                    [
                        'id'=>'limits',
                        'icon'=>'info',
                        'title'=>'当前边界',
                        'description'=>'本地测试支付/扫码已开放；结算与分佣参数由后台配置并可生成结算单（本地确认）。正式微信收款与银行打款仍待渠道凭证。本页不构成收益承诺。',
                    ],
                ],
                'notice'=>[
                    'id'=>'live',
                    'icon'=>'info',
                    'title'=>'已开放能力',
                    'bullets'=>[
                        '后台可配置让利比例、任务奖励与激励视频参数，并真实入账',
                        '礼包领取、激励视频领取、任务提交奖励可增加消费值',
                        '本地支付与扫码可核验；让利券销毁抵现、日价格、退款审核通过冲正、会员累计等级已接通',
                    ],
                ],
                'preview'=>false,
                'credit_executable'=>getenv('CONSUMER_ENGAGEMENT_CREDIT_ENABLED')!=='0',
            ]]);
        }
        $p=$request->get(false);
        $allowed=$action==='entries'?['page','page_size','sort','date_from','date_to']:[];
        if (array_diff(array_keys($p),$allowed)!==[]||trim((string)$request->getContent())!=='') return self::error('INVALID_REQUEST',422);
        $page=self::number($p['page']??'1',1000000);
        $size=self::number($p['page_size']??'20',100);
        $sort=$p['sort']??'newest';$from=$p['date_from']??null;$to=$p['date_to']??null;
        if ($page===null||$size===null||!in_array($sort,['newest','oldest'],true)||($from!==null&&!self::date($from))||($to!==null&&!self::date($to))||($from!==null&&$to!==null&&$from>$to)) return self::error('INVALID_REQUEST',422);
        $db=$ctx['db'];$actor=(string)$ctx['session']['user_id'];
        try {
            require_once dirname(__DIR__).'/EngagementCredit.php';
            if ($action==='account') {
                \app\EngagementCredit::ensureUserAccount($db,(int)$actor);
            }
            $db->beginTransaction();
            $q=$db->prepare('SELECT CAST(id AS CHAR) AS id,CAST(balance_units AS CHAR) AS balance_units,CAST(revision AS CHAR) AS revision,created_at FROM contribution_accounts WHERE user_id=? AND merchant_id IS NULL');
            $q->execute([$actor]);$account=$q->fetch(\PDO::FETCH_ASSOC);
            if (!$account) {
                $db->rollBack();
                if ($action==='account') {
                    return self::reply(['data'=>['balance_units'=>'0','revision'=>'0','created_at'=>null]]);
                }
                return self::error('NOT_FOUND',404);
            }
            if ($action==='account') {
                unset($account['id']);$db->commit();return self::reply(['data'=>$account]);
            }
            $scope=' FROM contribution_entries WHERE account_id=?';$args=[$account['id']];
            if ($from!==null) {$scope.=' AND created_at>=?';$args[]=BeijingTime::utcStartOfDay($from);}
            if ($to!==null) {$scope.=' AND created_at<?';$args[]=BeijingTime::utcStartOfNextDay($to);}
            $q=$db->prepare('SELECT COUNT(*)'.$scope);$q->execute($args);$total=(string)$q->fetchColumn();
            $dir=$sort==='oldest'?'ASC':'DESC';
            $q=$db->prepare('SELECT CAST(revision AS CHAR) AS revision,CAST(delta_units AS CHAR) AS delta_units,CAST(before_units AS CHAR) AS before_units,CAST(after_units AS CHAR) AS after_units,created_at'.$scope.' ORDER BY revision '.$dir.' LIMIT '.$size.' OFFSET '.(($page-1)*$size));
            $q->execute($args);$items=$q->fetchAll(\PDO::FETCH_ASSOC);
            $db->commit();
            return self::reply(['data'=>['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>$size]]);
        } catch (\Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }
}
