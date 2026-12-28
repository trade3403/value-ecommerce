<?php
declare(strict_types=1);

$root='/data/value-ecommerce/services/backend/src/app';
foreach ([
    'RewardCampaignAmount.php','RewardCampaignLock.php',
    'RewardCampaignPaymentVerification.php',
    'RewardCampaignConfig.php','RewardCampaignPolicy.php',
    'RewardCampaignDraft.php','RewardCampaignBudget.php',
    'RewardCampaignReservation.php','RewardCampaignFunding.php',
    'RewardCampaignFundingTransaction.php','RewardCampaignFundingCredit.php',
    'RewardCampaignLifecycle.php','RewardCampaignCleanup.php',
    'RewardCampaignWatch.php','RewardCampaignSettlement.php',
    'RewardCampaignStats.php','MerchantRewardMedia.php',
    'ContributionLedger.php'
] as $file) {
    require_once $root.'/'.$file;
}

use app\RewardCampaignAmount as Amount;
use app\RewardCampaignConfig as Config;
use app\RewardCampaignPolicy as Policy;
use app\RewardCampaignFunding as Funding;
use app\RewardCampaignFundingTransaction as Tx;
use app\RewardCampaignFundingCredit as Credit;
use app\RewardCampaignLifecycle as Life;
use app\RewardCampaignWatch as Watch;
use app\RewardCampaignSettlement as Settle;
use app\RewardCampaignCleanup as Cleanup;
use app\RewardCampaignStats as Stats;

$sock=getenv('P').'/run/mysql.sock';
$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');

if (
    !preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)
    ||$testDb===$prodDb
) {
    throw new RuntimeException('UNSAFE_TEST_DB');
}

function pdo(string $db):PDO {
    $pdo=new PDO(
        'mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.$db.';charset=utf8mb4',
        'root',getenv('DB_ROOT_PASSWORD'),
        [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
        ]
    );
    $pdo->exec("SET time_zone='+00:00'");
    return $pdo;
}

$admin=new PDO(
    'mysql:unix_socket='.$sock.';charset=utf8mb4',
    'root',getenv('DB_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);
register_shutdown_function(function() use ($admin,$testDb) { ve_drop_db($admin,$testDb); });
$admin->exec(
    'CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);

$src=pdo($prodDb);
$dst=pdo($testDb);
$dst->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($src->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $create=$src->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);
    $dst->exec($create[1]);
}

require_once '/data/value-ecommerce/services/backend/tests/reward_campaign_round3_bootstrap.php';
ve_apply_069($dst);

$count=0;
function check(bool $ok,string $label):void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    $count++;
    echo 'PASS: '.$label.PHP_EOL;
}
function denied(callable $fn,string $expected):void {
    $ok=false;
    $got='';
    try { $fn(); } catch (Throwable $e) {
        $got=$e->getMessage();
        $ok=$got===$expected;
        if (!$ok) {
            throw new RuntimeException(
                'FAIL expected '.$expected.' got '.$got
            );
        }
    }
    check($ok,$expected);
}

denied(fn()=>Amount::parse('9223372036854775808'),'INVALID_AMOUNT');
denied(fn()=>Amount::parse('01'),'INVALID_AMOUNT');
check(Amount::parse('8')===8,'safe amount parse');
denied(fn()=>Amount::add(PHP_INT_MAX,1),'FUNDING_INTEGER_OVERFLOW');

$storage=sys_get_temp_dir().'/ve-reward-media-'.getmypid();
@mkdir($storage.'/merchant/11',0777,true);
$mp4=$storage.'/merchant/11/reward.mp4';
$ff=trim(shell_exec(
    'ffmpeg -y -f lavfi -i color=c=black:s=320x240:d=3 '.
    '-pix_fmt yuv420p -an '.escapeshellarg($mp4).' 2>/dev/null; echo $?'
));
if (!is_file($mp4) || filesize($mp4)<32) {
    throw new RuntimeException('MEDIA_FIXTURE_FAILED');
}
$hash=hash_file('sha256',$mp4);
$size=(string)filesize($mp4);
putenv('VALUE_VIDEO_STORAGE_ROOT='.$storage);
putenv('VALUE_VIDEO_FFPROBE_BIN=/usr/bin/ffprobe');

$db=$dst;
$db->exec("INSERT INTO users (id,public_id,status,display_name) VALUES (11,'u_fix_11',1,'修复用户')");
$db->exec("INSERT INTO merchants (id,public_id,name,status,review_status,approved_at) VALUES (11,'m_fix_11','修复商家',1,'approved',UTC_TIMESTAMP())");
$db->exec("INSERT INTO contribution_accounts (user_id,balance_units,revision) VALUES (11,0,0)");
$db->exec("INSERT INTO video_content (id,merchant_id,creator_user_id,actor_user_id,content_key,creator_kind,state) VALUES (11,11,11,11,'fix_reward_11','merchant','draft')");
$db->prepare("INSERT INTO video_versions (id,merchant_id,video_id,actor_user_id,version_key,title,content_hash,state,video_purpose) VALUES (11,11,11,11,'v1','激励素材',?,'draft','reward')")->execute([$hash]);
$db->exec("INSERT INTO video_review_requests (id,merchant_id,version_id,actor_user_id,request_key,state) VALUES (11,11,11,11,'rev-11','approved')");
$db->prepare("INSERT INTO video_review_decisions (review_id,reviewer_user_id,decision,reason,content_sha256) VALUES (11,11,'approved','ok',?)")->execute([$hash]);
$db->prepare("INSERT INTO video_draft_assets (merchant_id,version_id,actor_user_id,object_key,content_sha256,mime_type,size_bytes) VALUES (11,11,11,'merchant/11/reward.mp4',?,'video/mp4',?)")->execute([$hash,$size]);

$policy=[
    'enabled'=>true,
    'modes'=>[[
        'funding_party'=>'merchant','budget_unit'=>'reward_units',
        'max_total_budget_units'=>1000,'max_daily_budget_units'=>100
    ]],
    'min_reward_units'=>1,'max_reward_units'=>100,
    'min_watch_seconds'=>1,'max_watch_seconds'=>120,
    'max_daily_claim_limit'=>20,'allow_repeat_reward'=>false
];
$config=[
    'funding_party'=>'merchant','budget_unit'=>'reward_units',
    'total_budget_units'=>40,'daily_budget_units'=>24,
    'reward_units'=>8,'min_watch_seconds'=>1,
    'daily_claim_limit'=>5,'repeat_reward_enabled'=>false,
    'starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),
    'ends_at'=>gmdate('Y-m-d H:i:s',time()+86400)
];
Policy::save($db,'11','11',0,$policy);
$snapshot=Config::snapshot($config);

function seedCampaign(PDO $db,int $id,array $config,array $snapshot):void {
    $db->prepare("INSERT INTO reward_campaigns (id,merchant_id,version_id,campaign_name,actor_user_id,state) VALUES (?,11,11,?,11,'approved')")->execute([$id,'修复广告'.$id]);
    $db->prepare("INSERT INTO reward_campaign_config_versions (merchant_id,campaign_id,revision,policy_revision,funding_party,budget_unit,total_budget_units,daily_budget_units,reward_units,min_watch_seconds,daily_claim_limit,repeat_reward_enabled,starts_at,ends_at,config_json,config_sha256,actor_user_id) VALUES (11,?,1,1,?,?,?,?,?,?,?,?,?,?,?,?,11)")->execute([
        $id,$config['funding_party'],$config['budget_unit'],$config['total_budget_units'],
        $config['daily_budget_units'],$config['reward_units'],$config['min_watch_seconds'],
        $config['daily_claim_limit'],0,$config['starts_at'],$config['ends_at'],
        $snapshot['config_json'],$snapshot['config_sha256']
    ]);
    $db->prepare("INSERT INTO reward_campaign_reviews (merchant_id,campaign_id,config_revision,campaign_name_snapshot,applicant_user_id,reviewer_user_id,state,reason,reviewed_at) VALUES (11,?,1,?,11,11,'approved','ok',UTC_TIMESTAMP(3))")->execute([$id,'修复广告'.$id]);
}
seedCampaign($db,11,$config,$snapshot);
seedCampaign($db,12,$config,$snapshot);
seedCampaign($db,13,$config,$snapshot);

Tx::run($db,function() use ($db) {
    $account=Funding::open($db,'merchant','11','reward_units');
    $db->prepare('UPDATE reward_campaign_funding_accounts SET funded_units=8,available_units=8 WHERE id=?')->execute([$account['id']]);
    $db->prepare('INSERT INTO reward_campaign_funding_credit_postings (account_id,credit_id,amount,funded_after,available_after) VALUES (?,?,8,8,8)')->execute([$account['id'],$account['id']]);
});

denied(
    fn()=>Credit::apply($db,'11','merchant','11','reward_units',8,'verified_payment','pay-forged-1','伪造来源'),
    'INVALID_CREDIT_APPLICATION'
);
$applied=Credit::apply($db,'11','merchant','11','reward_units','8','payment_proof','pay-dup-1','待核验凭证');
check($applied['source_kind']==='payment_proof','client cannot mark verified_payment');
denied(
    fn()=>Credit::apply($db,'11','merchant','11','reward_units',8,'manual_application','pay-dup-1','重复编号'),
    'CREDIT_SOURCE_DUPLICATE'
);
denied(
    fn()=>Credit::apply($db,'11','merchant','11','reward_units','9223372036854775808','manual_application','pay-huge','超大金额'),
    'INVALID_AMOUNT'
);
denied(
    fn()=>Credit::apply($db,'11','merchant','99','reward_units',8,'manual_application','pay-wrong-owner','错误账户'),
    'NOT_FOUND'
);

Credit::decide($db,'11',$applied['id'],'approved','资料齐全');
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING');
putenv('VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=1');
denied(fn()=>Credit::post($db,'11',$applied['id']),'FUNDING_PAYMENT_CHANNEL_UNAVAILABLE');
$funded=(int)$db->query('SELECT funded_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
check($funded===8,'forged or unverified payment cannot post');

putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');
Life::change($db,'11','11','11','start','start-11');
Life::change($db,'11','12','11','start','start-12');
Life::change($db,'11','13','11','start','start-13');
denied(
    fn()=>Life::change($db,'11','12','11','pause','start-11'),
    'IDEMPOTENCY_CONFLICT'
);
check(true,'lifecycle request key cannot cross campaigns');

$token=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token);
$watch=Watch::start($db,11,$token,'11','11','reqstart01');
$avail=(int)$db->query('SELECT available_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
$reserved=(int)$db->query('SELECT reserved_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
check($avail===0 && $reserved===8,'start freezes last available units');

$again=Watch::start($db,11,$token,'11','11','reqstart01');
check(!empty($again['replayed']) && $again['session_key']===$watch['session_key'],'duplicate start is idempotent');
$holds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'")->fetchColumn();
check($holds===1,'duplicate start does not freeze twice');

denied(
    fn()=>Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],0,1,'watching'),
    'MEDIA_ACCESS_REQUIRED'
);

Tx::run($db,fn()=>Watch::markMedia($db,$again['playback_token'],11));
Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],0,1,'watching');
usleep(900000);
$paused=Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],200,2,'paused');
check($paused['state']==='paused','pause state stored');
$beforePause=(int)$paused['valid_watch_ms'];
usleep(900000);
$still=Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],200,3,'paused');
check((int)$still['valid_watch_ms']===$beforePause,'pause does not accumulate watch time');

Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],200,4,'watching');
usleep(900000);
Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],1100,5,'watching');
usleep(900000);
$ready=Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],2000,6,'ended');
check($ready['state']==='ready','real heartbeats reach ready');
$late=Watch::progress($db,11,$token,$watch['session_key'],$again['playback_token'],2100,7,'watching');
check($late['state']==='ready','late progress cannot downgrade ready');

$claim=Settle::claim($db,11,$token,$watch['session_key'],$again['playback_token']);
check(!empty($claim['credited']),'last reserved funds can be claimed');
$row=$db->query('SELECT available_units,reserved_units,spent_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetch();
check((int)$row['available_units']===0 && (int)$row['reserved_units']===0 && (int)$row['spent_units']===8,'claim consumes reserved funds');
$ledger=(int)$db->query('SELECT balance_units FROM contribution_accounts WHERE user_id=11')->fetchColumn();
check($ledger===8,'ledger credited once');

$worker=<<<'PHP'
<?php
$root='/data/value-ecommerce/services/backend/src/app';
require_once $root.'/RewardCampaignSettlement.php';
$db=new PDO(
    'mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.getenv('TEST_DB').';charset=utf8mb4',
    'root',getenv('DB_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);
try {
    $result=app\RewardCampaignSettlement::claim(
        $db,(int)$argv[1],$argv[2],$argv[3],$argv[4]
    );
    echo 'OK:'.$result['claim_id']."\n";
} catch (Throwable $e) {
    echo $e->getMessage(),"\n";
}
PHP;
file_put_contents('/tmp/ve-reward-fix-claim-worker.php',$worker);
$procs=[];
for ($i=0;$i<8;$i++) {
    $pipes=null;
    $proc=proc_open(
        [getenv('PHP_BIN'),'-c',getenv('P').'/run/php.ini','/tmp/ve-reward-fix-claim-worker.php','11',$token,$watch['session_key'],$again['playback_token']],
        [1=>['pipe','w'],2=>['pipe','w']],
        $pipes
    );
    $procs[]=[$proc,$pipes];
}
$ids=[];
foreach ($procs as [$proc,$pipes]) {
    $line=trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
    if (str_starts_with($line,'OK:')) $ids[]=$line;
}
check(count($ids)===8 && count(array_unique($ids))===1,'8 connection reclaim returns same record');

Tx::run($db,function() use ($db) {
    $db->exec('UPDATE reward_campaign_funding_accounts SET funded_units=16,available_units=8 WHERE merchant_id=11');
    $db->exec("INSERT INTO reward_campaign_funding_credit_postings (account_id,credit_id,amount,funded_after,available_after) SELECT id,id+1000,8,16,8 FROM reward_campaign_funding_accounts WHERE merchant_id=11");
});

denied(
    fn()=>Watch::start($db,11,bin2hex(random_bytes(32)),'11','11','reqstart02'),
    'REPEAT_REWARD_DISABLED'
);

$token2=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token2);
$w2=Watch::start($db,11,$token2,'11','12','reqstart02b');
$open=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_watch_sessions WHERE user_id=11 AND state IN ('created','watching','paused','ready')")->fetchColumn();
check($open===1,'only one open session remains');
$sw=Watch::start($db,11,$token2,'11','13','reqstart03');
check($sw['campaign_id']==='13','switching campaign starts the new ad');
$old=$db->query("SELECT state FROM reward_campaign_watch_sessions WHERE session_key='".$w2['session_key']."'")->fetchColumn();
check($old==='cancelled','switching campaign cancels previous session');
$reserved=(int)$db->query('SELECT reserved_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
check($reserved===8,'switch keeps a single freeze');

Watch::cancel($db,11,$token2,$sw['session_key']);
$afterCancel=(int)$db->query('SELECT reserved_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
check($afterCancel===0,'cancel releases freeze');

$token3=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token3);
$w3=Watch::start($db,11,$token3,'11','12','reqstart04');
Tx::run($db,fn()=>Watch::markMedia($db,$w3['playback_token'],11));
Watch::progress($db,11,$token3,$w3['session_key'],$w3['playback_token'],0,1,'watching');
usleep(900000);
Watch::progress($db,11,$token3,$w3['session_key'],$w3['playback_token'],1000,2,'watching');
usleep(900000);
$ready3=Watch::progress($db,11,$token3,$w3['session_key'],$w3['playback_token'],2000,3,'ended');
check($ready3['state']==='ready','second real watch ready');

$db->exec('DELETE FROM contribution_accounts WHERE user_id=11');
denied(
    fn()=>Settle::claim($db,11,$token3,$w3['session_key'],$w3['playback_token']),
    'ACCOUNT_NOT_FOUND'
);
$stillReserved=(int)$db->query('SELECT reserved_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetchColumn();
$claims=(int)$db->query('SELECT COUNT(*) FROM reward_campaign_claims WHERE user_id=11')->fetchColumn();
check($stillReserved===8 && $claims===1,'ledger failure rolls back funding consume');
$db->exec("INSERT INTO contribution_accounts (user_id,balance_units,revision) VALUES (11,8,1)");

$db->exec("UPDATE reward_campaign_reservations SET budget_day=DATE_SUB(UTC_DATE(),INTERVAL 1 DAY) WHERE state='reserved'");
$due=Cleanup::runDue($db);
check($due['cross_day_released']>=1,'cross day cleanup released budget');
$state=$db->query("SELECT state FROM reward_campaign_watch_sessions WHERE session_key='".$w3['session_key']."'")->fetchColumn();
check($state==='expired','cross day cleanup expires watch session');
denied(
    fn()=>Settle::claim($db,11,$token3,$w3['session_key'],$w3['playback_token']),
    'SESSION_EXPIRED'
);

$summary=Stats::summary($db,'11',null,'2000-01-01 00:00:00',gmdate('Y-m-d H:i:s',time()+60),1,20);
check($summary['total']>=2,'stats include campaigns without requiring events');
$zero=false;
foreach ($summary['items'] as $item) {
    if ($item['campaign_id']==='12') {
        $zero=isset($item['paid_reward_units'],$item['remaining_budget'],$item['funding_spent']);
    }
}
check($zero,'stats expose budget and funding totals');

$events=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='media_access'")->fetchColumn();
Tx::run($db,function(){});
check($events>=1,'media access events persisted');

echo 'SCOPE: settlement replay used completed real watch, not a forged ready row'.PHP_EOL;
echo 'TOTAL '.$count.PHP_EOL;

ve_drop_db($admin,$testDb);
ve_rm_tree($storage);
