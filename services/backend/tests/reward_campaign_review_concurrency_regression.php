<?php
declare(strict_types=1);

$root='/data/value-ecommerce/services/backend/src/app';
foreach ([
    'RewardCampaignAmount.php','RewardCampaignLock.php',
    'RewardCampaignConfig.php','RewardCampaignPolicy.php',
    'RewardCampaignDraft.php','RewardCampaignBudget.php',
    'RewardCampaignReservation.php','RewardCampaignFunding.php',
    'RewardCampaignFundingTransaction.php','RewardCampaignFundingCredit.php',
    'RewardCampaignLifecycle.php','RewardCampaignCleanup.php',
    'RewardCampaignWatch.php','RewardCampaignSettlement.php',
    'RewardCampaignStats.php','MerchantRewardMedia.php',
    'ContributionLedger.php'
] as $file) require_once $root.'/'.$file;

use app\RewardCampaignConfig as Config;
use app\RewardCampaignPolicy as Policy;
use app\RewardCampaignFunding as Funding;
use app\RewardCampaignFundingTransaction as Tx;
use app\RewardCampaignLifecycle as Life;
use app\RewardCampaignWatch as Watch;
use app\RewardCampaignSettlement as Settle;
use app\RewardCampaignCleanup as Cleanup;

$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');
if (!preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)||$testDb===$prodDb) {
    throw new RuntimeException('UNSAFE_TEST_DB');
}

function pdo(string $db):PDO {
    $pdo=new PDO(
        'mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.$db.';charset=utf8mb4',
        'root',getenv('DB_ROOT_PASSWORD'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone='+00:00'");
    return $pdo;
}

$admin=new PDO('mysql:unix_socket='.getenv('P').'/run/mysql.sock;charset=utf8mb4','root',getenv('DB_ROOT_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$src=pdo($prodDb); $dst=pdo($testDb);
$dst->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($src->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $create=$src->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);
    $dst->exec($create[1]);
}
require_once '/data/value-ecommerce/services/backend/tests/reward_campaign_round3_bootstrap.php';
register_shutdown_function(function() use ($admin,$testDb) { ve_drop_db($admin,$testDb); });
ve_apply_069($dst);

$count=0;
function check(bool $ok,string $label):void { global $count; if(!$ok) throw new RuntimeException('FAIL: '.$label); $count++; echo "PASS: $label\n"; }

$storage=sys_get_temp_dir().'/ve-reward-media-c-'.getmypid();
@mkdir($storage.'/merchant/11',0777,true);
$mp4=$storage.'/merchant/11/reward.mp4';
exec('ffmpeg -y -f lavfi -i color=c=black:s=320x240:d=3 -pix_fmt yuv420p -an '.escapeshellarg($mp4).' 2>/dev/null');
$hash=hash_file('sha256',$mp4); $size=(string)filesize($mp4);
putenv('VALUE_VIDEO_STORAGE_ROOT='.$storage);
putenv('VALUE_VIDEO_FFPROBE_BIN=/usr/bin/ffprobe');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
putenv('VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=1');
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');

$db=$dst;
$db->exec("INSERT INTO users (id,public_id,status,display_name) VALUES (11,'u_cc_11',1,'并发用户')");
$db->exec("INSERT INTO merchants (id,public_id,name,status,review_status,approved_at) VALUES (11,'m_cc_11','并发商家',1,'approved',UTC_TIMESTAMP())");
$db->exec("INSERT INTO contribution_accounts (user_id,balance_units,revision) VALUES (11,0,0)");
$db->exec("INSERT INTO video_content (id,merchant_id,creator_user_id,actor_user_id,content_key,creator_kind,state) VALUES (11,11,11,11,'cc_reward_11','merchant','draft')");
$db->prepare("INSERT INTO video_versions (id,merchant_id,video_id,actor_user_id,version_key,title,content_hash,state,video_purpose) VALUES (11,11,11,11,'v1','激励素材',?,'draft','reward')")->execute([$hash]);
$db->exec("INSERT INTO video_review_requests (id,merchant_id,version_id,actor_user_id,request_key,state) VALUES (11,11,11,11,'rev-11','approved')");
$db->prepare("INSERT INTO video_review_decisions (review_id,reviewer_user_id,decision,reason,content_sha256) VALUES (11,11,'approved','ok',?)")->execute([$hash]);
$db->prepare("INSERT INTO video_draft_assets (merchant_id,version_id,actor_user_id,object_key,content_sha256,mime_type,size_bytes) VALUES (11,11,11,'merchant/11/reward.mp4',?,'video/mp4',?)")->execute([$hash,$size]);

$policy=['enabled'=>true,'modes'=>[['funding_party'=>'merchant','budget_unit'=>'reward_units','max_total_budget_units'=>1000,'max_daily_budget_units'=>100]],'min_reward_units'=>1,'max_reward_units'=>100,'min_watch_seconds'=>1,'max_watch_seconds'=>120,'max_daily_claim_limit'=>20,'allow_repeat_reward'=>true];
$config=['funding_party'=>'merchant','budget_unit'=>'reward_units','total_budget_units'=>80,'daily_budget_units'=>80,'reward_units'=>8,'min_watch_seconds'=>1,'daily_claim_limit'=>10,'repeat_reward_enabled'=>true,'starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),'ends_at'=>gmdate('Y-m-d H:i:s',time()+86400)];
Policy::save($db,'11','11',0,$policy);
$snapshot=Config::snapshot($config);
foreach ([11,12,13,14] as $id) {
    $db->prepare("INSERT INTO reward_campaigns (id,merchant_id,version_id,campaign_name,actor_user_id,state) VALUES (?,11,11,?,11,'approved')")->execute([$id,'并发广告'.$id]);
    $db->prepare("INSERT INTO reward_campaign_config_versions (merchant_id,campaign_id,revision,policy_revision,funding_party,budget_unit,total_budget_units,daily_budget_units,reward_units,min_watch_seconds,daily_claim_limit,repeat_reward_enabled,starts_at,ends_at,config_json,config_sha256,actor_user_id) VALUES (11,?,1,1,?,?,?,?,?,?,?,?,?,?,?,?,11)")->execute([$id,$config['funding_party'],$config['budget_unit'],$config['total_budget_units'],$config['daily_budget_units'],$config['reward_units'],$config['min_watch_seconds'],$config['daily_claim_limit'],1,$config['starts_at'],$config['ends_at'],$snapshot['config_json'],$snapshot['config_sha256']]);
    $db->prepare("INSERT INTO reward_campaign_reviews (merchant_id,campaign_id,config_revision,campaign_name_snapshot,applicant_user_id,reviewer_user_id,state,reason,reviewed_at) VALUES (11,?,1,?,11,11,'approved','ok',UTC_TIMESTAMP(3))")->execute([$id,'并发广告'.$id]);
}
Tx::run($db,function() use ($db){
    $a=Funding::open($db,'merchant','11','reward_units');
    $db->prepare('UPDATE reward_campaign_funding_accounts SET funded_units=80,available_units=80 WHERE id=?')->execute([$a['id']]);
    $db->prepare('INSERT INTO reward_campaign_funding_credit_postings (account_id,credit_id,amount,funded_after,available_after) VALUES (?,?,80,80,80)')->execute([$a['id'],$a['id']]);
});
foreach ([11,12,13,14] as $id) {
    Life::change($db,'11',(string)$id,'11','start','start-'.$id);
}

function readyWatch(PDO $db,string $campaign,string $req):array {
    $token=bin2hex(random_bytes(32));
    ve_seed_auth($db,11,$token);
    $w=Watch::start($db,11,$token,'11',$campaign,$req);
    Tx::run($db,fn()=>Watch::markMedia($db,$w['playback_token'],11));
    Watch::progress($db,11,$token,$w['session_key'],$w['playback_token'],0,1,'watching');
    usleep(900000);
    Watch::progress($db,11,$token,$w['session_key'],$w['playback_token'],1000,2,'watching');
    usleep(900000);
    $ready=Watch::progress($db,11,$token,$w['session_key'],$w['playback_token'],2000,3,'ended');
    if ($ready['state']!=='ready') throw new RuntimeException('NOT_READY');
    return [$token,$w];
}

$startWorker=<<<'PHP'
<?php
require_once '/data/value-ecommerce/services/backend/src/app/RewardCampaignWatch.php';
$db=new PDO('mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.getenv('TEST_DB').';charset=utf8mb4','root',getenv('DB_ROOT_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try {
    $r=app\RewardCampaignWatch::start($db,11,$argv[1],'11','11',$argv[2]);
    echo 'OK:'.$r['session_key']."\n";
} catch(Throwable $e){ echo $e->getMessage(),"\n"; }
PHP;
file_put_contents('/tmp/ve-start-worker.php',$startWorker);
$token=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token);
$procs=[];
for($i=0;$i<8;$i++){
    $pipes=null;
    $p=proc_open([getenv('PHP_BIN'),'-c',getenv('P').'/run/php.ini','/tmp/ve-start-worker.php',$token,'dupstart0'.$i],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $procs[]=[$p,$pipes];
}
$keys=[];
foreach($procs as [$p,$pipes]){ $line=trim(stream_get_contents($pipes[1])); fclose($pipes[1]); fclose($pipes[2]); proc_close($p); if(str_starts_with($line,'OK:')) $keys[]=substr($line,3); }
$holds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'")->fetchColumn();
check(count($keys)===8 && $holds===1,'8 connection duplicate start freezes once');
$open=$db->query("SELECT session_key,playback_token_hash FROM reward_campaign_watch_sessions WHERE user_id=11 AND campaign_id=11 AND state IN ('created','watching','paused','ready')")->fetch();
Watch::cancel($db,11,$token,$open['session_key']);

[$token,$w]=readyWatch($db,'12','readyclaim12');
$claimWorker=<<<'PHP'
<?php
require_once '/data/value-ecommerce/services/backend/src/app/RewardCampaignSettlement.php';
require_once '/data/value-ecommerce/services/backend/src/app/RewardCampaignLifecycle.php';
require_once '/data/value-ecommerce/services/backend/src/app/RewardCampaignCleanup.php';
$db=new PDO('mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.getenv('TEST_DB').';charset=utf8mb4','root',getenv('DB_ROOT_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$op=$argv[1];
try{
  if($op==='claim'){
    $r=app\RewardCampaignSettlement::claim($db,11,$argv[2],$argv[3],$argv[4]);
    echo 'CLAIM:'.$r['claim_id']."\n";
  } elseif($op==='pause'){
    $r=app\RewardCampaignLifecycle::change($db,'11',$argv[2],'11','pause',$argv[3]);
    echo 'PAUSE:'.$r['state']."\n";
  } elseif($op==='stop'){
    $r=app\RewardCampaignLifecycle::change($db,'11',$argv[2],'11','stop',$argv[3]);
    echo 'STOP:'.$r['state']."\n";
  } else {
    $r=app\RewardCampaignCleanup::runDue($db);
    echo 'CLEAN:'.$r['sessions_timed_out']."\n";
  }
}catch(Throwable $e){ echo $e->getMessage(),"\n"; }
PHP;
file_put_contents('/tmp/ve-race-worker.php',$claimWorker);

function race(string $op,string $campaign,array $w,string $token,string $key):array {
    $pipes1=$pipes2=null;
    $p1=proc_open([getenv('PHP_BIN'),'-c',getenv('P').'/run/php.ini','/tmp/ve-race-worker.php','claim',$token,$w['session_key'],$w['playback_token']],[1=>['pipe','w'],2=>['pipe','w']],$pipes1);
    if($op==='cleanup'){
        $p2=proc_open([getenv('PHP_BIN'),'-c',getenv('P').'/run/php.ini','/tmp/ve-race-worker.php','cleanup'],[1=>['pipe','w'],2=>['pipe','w']],$pipes2);
    } else {
        $p2=proc_open([getenv('PHP_BIN'),'-c',getenv('P').'/run/php.ini','/tmp/ve-race-worker.php',$op,$campaign,$key],[1=>['pipe','w'],2=>['pipe','w']],$pipes2);
    }
    $a=trim(stream_get_contents($pipes1[1])); $b=trim(stream_get_contents($pipes2[1]));
    fclose($pipes1[1]); fclose($pipes1[2]); fclose($pipes2[1]); fclose($pipes2[2]);
    proc_close($p1); proc_close($p2);
    return [$a,$b];
}

[$a,$b]=race('pause','12',$w,$token,'pause-race-12');
echo "RACE pause: $a | $b\n";
$claims=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_claims WHERE campaign_id=12")->fetchColumn();
$acct=$db->query('SELECT available_units,reserved_units,spent_units,funded_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetch();
check($claims<=1,'claim vs pause produces at most one claim');
check((int)$acct['available_units']+(int)$acct['reserved_units']+(int)$acct['spent_units']===(int)$acct['funded_units'],'claim vs pause keeps funding identity');

if ($db->query("SELECT state FROM reward_campaigns WHERE id=12")->fetchColumn()!=='active') {
    Life::change($db,'11','12','11','resume','resume-12');
}

[$token,$w]=readyWatch($db,'13','readyclaim13');
[$a,$b]=race('stop','13',$w,$token,'stop-race-13');
echo "RACE stop: $a | $b\n";
$claims=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_claims WHERE campaign_id=13")->fetchColumn();
$acct=$db->query('SELECT available_units,reserved_units,spent_units,funded_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetch();
check($claims<=1,'claim vs stop produces at most one claim');
check((int)$acct['available_units']+(int)$acct['reserved_units']+(int)$acct['spent_units']===(int)$acct['funded_units'],'claim vs stop keeps funding identity');

[$token,$w]=readyWatch($db,'14','readyclaim14');
$db->exec("UPDATE reward_campaign_watch_sessions SET expires_at=DATE_SUB(UTC_TIMESTAMP(3),INTERVAL 1 SECOND) WHERE session_key='".$w['session_key']."'");
[$a,$b]=race('cleanup','14',$w,$token,'clean-race-14');
echo "RACE cleanup: $a | $b\n";
$claims=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_claims WHERE campaign_id=14")->fetchColumn();
$acct=$db->query('SELECT available_units,reserved_units,spent_units,funded_units FROM reward_campaign_funding_accounts WHERE merchant_id=11')->fetch();
check($claims<=1,'claim vs cleanup produces at most one claim');
check((int)$acct['available_units']+(int)$acct['reserved_units']+(int)$acct['spent_units']===(int)$acct['funded_units'],'claim vs cleanup keeps funding identity');
$open=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_reservations WHERE state='reserved'")->fetchColumn();
check($open===0,'no leftover reservation after claim/cleanup race');

echo "TOTAL $count\n";
ve_drop_db($admin,$testDb);
ve_rm_tree($storage);
