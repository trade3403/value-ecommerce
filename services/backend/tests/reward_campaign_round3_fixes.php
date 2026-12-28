<?php
declare(strict_types=1);

require_once __DIR__.'/reward_campaign_round3_bootstrap.php';
ve_require_app();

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
use app\RewardCampaignGates as Gates;
use app\RewardCampaignIsolatedTestFunding as Isolated;

$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');
ve_assert_test_db($testDb,$prodDb);

$admin=ve_admin();
$storage=null;
$count=0;

function check(bool $ok,string $label):void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    $count++;
    echo 'PASS: '.$label.PHP_EOL;
}
function denied(callable $fn,string $expected):void {
    try { $fn(); } catch (Throwable $e) {
        if ($e->getMessage()===$expected) {
            check(true,$expected);
            return;
        }
        throw new RuntimeException(
            'FAIL expected '.$expected.' got '.$e->getMessage()
        );
    }
    throw new RuntimeException('FAIL expected '.$expected);
}

register_shutdown_function(function() use ($admin,$testDb,&$storage) {
    ve_drop_db($admin,$testDb);
    ve_rm_tree($storage);
});

$admin->exec(
    'CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);
$src=ve_pdo($prodDb);
$dst=ve_pdo($testDb);
ve_clone_schema($src,$dst);

$beforeType=ve_column_type($dst,'reward_campaign_watch_sessions','start_request_key');
check($beforeType!=='','cloned latest schema has start_request_key');
ve_apply_069($dst);
ve_apply_069($dst);
check(
    stripos(ve_column_type($dst,'reward_campaign_watch_sessions','start_request_key'),'varchar(80)')!==false,
    '069 request key is varchar(80)'
);
check(
    ve_column_exists($dst,'reward_campaign_watch_sessions','last_request_state'),
    '069 last_request_state exists'
);

$migDb=$testDb.'_mig';
if (preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)) {
    $admin->exec(
        'CREATE DATABASE `'.$testDb.'mig` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    );
}
$migName=$testDb.'mig';
register_shutdown_function(function() use ($admin,$migName) {
    $admin->exec('DROP DATABASE IF EXISTS `'.$migName.'`');
});
$migSrc=ve_pdo($prodDb);
$mig=ve_pdo($migName);
ve_clone_schema($migSrc,$mig);
if (ve_column_exists($mig,'reward_campaign_watch_sessions','last_request_state')) {
    $mig->exec(
        'ALTER TABLE reward_campaign_watch_sessions DROP COLUMN last_request_state'
    );
}
$mig->exec(
    "ALTER TABLE reward_campaign_watch_sessions
     MODIFY COLUMN start_request_key CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL"
);
check(
    !ve_column_exists($mig,'reward_campaign_watch_sessions','last_request_state'),
    'pre-069 fixture dropped last_request_state'
);
ve_apply_069($mig);
check(
    ve_column_exists($mig,'reward_campaign_watch_sessions','last_request_state'),
    'incremental 069 from pre-069 schema'
);

$storage=sys_get_temp_dir().'/ve-reward-r3-'.getmypid();
$media=ve_make_media($storage);
putenv('VALUE_VIDEO_STORAGE_ROOT='.$storage);
putenv('VALUE_VIDEO_FFPROBE_BIN=/usr/bin/ffprobe');

$db=$dst;
$db->exec("INSERT INTO users (id,public_id,status,display_name) VALUES (11,'u_r3_11',1,'三轮用户')");
$db->exec("INSERT INTO merchants (id,public_id,name,status,review_status,approved_at) VALUES (11,'m_r3_11','三轮商家',1,'approved',UTC_TIMESTAMP())");
$db->exec("INSERT INTO contribution_accounts (user_id,balance_units,revision) VALUES (11,0,0)");
$db->exec("INSERT INTO video_content (id,merchant_id,creator_user_id,actor_user_id,content_key,creator_kind,state) VALUES (11,11,11,11,'r3_reward_11','merchant','draft')");
$db->prepare("INSERT INTO video_versions (id,merchant_id,video_id,actor_user_id,version_key,title,content_hash,state,video_purpose) VALUES (11,11,11,11,'v1','激励素材',?,'draft','reward')")->execute([$media['hash']]);
$db->exec("INSERT INTO video_review_requests (id,merchant_id,version_id,actor_user_id,request_key,state) VALUES (11,11,11,11,'rev-11','approved')");
$db->prepare("INSERT INTO video_review_decisions (review_id,reviewer_user_id,decision,reason,content_sha256) VALUES (11,11,'approved','ok',?)")->execute([$media['hash']]);
$db->prepare("INSERT INTO video_draft_assets (merchant_id,version_id,actor_user_id,object_key,content_sha256,mime_type,size_bytes) VALUES (11,11,11,?,?, 'video/mp4',?)")->execute([$media['object_key'],$media['hash'],$media['size']]);

$policy=[
    'enabled'=>true,
    'modes'=>[[
        'funding_party'=>'merchant','budget_unit'=>'reward_units',
        'max_total_budget_units'=>1000,'max_daily_budget_units'=>100
    ]],
    'min_reward_units'=>1,'max_reward_units'=>100,
    'min_watch_seconds'=>1,'max_watch_seconds'=>120,
    'max_daily_claim_limit'=>20,'allow_repeat_reward'=>true
];
$config=[
    'funding_party'=>'merchant','budget_unit'=>'reward_units',
    'total_budget_units'=>40,'daily_budget_units'=>24,
    'reward_units'=>8,'min_watch_seconds'=>1,
    'daily_claim_limit'=>5,'repeat_reward_enabled'=>true,
    'starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),
    'ends_at'=>gmdate('Y-m-d H:i:s',time()+86400)
];
Policy::save($db,'11','11',0,$policy);
$snapshot=Config::snapshot($config);

function setCampaignEndsAt(PDO $db,int $id,string $endsAt):void {
    $row=$db->query("SELECT config_json FROM reward_campaign_config_versions WHERE campaign_id=".$id." ORDER BY revision DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $config=json_decode($row['config_json'], true);
    $config['ends_at']=$endsAt;
    $snapshot=\app\RewardCampaignConfig::snapshot($config);
    $st=$db->prepare("UPDATE reward_campaign_config_versions SET ends_at=?, config_json=?, config_sha256=? WHERE campaign_id=?");
    $st->execute([$endsAt, $snapshot['config_json'], $snapshot['config_sha256'], $id]);
}

function seedCampaign(PDO $db,int $id,array $config,array $snapshot):void {
    $db->prepare("INSERT INTO reward_campaigns (id,merchant_id,version_id,campaign_name,actor_user_id,state) VALUES (?,11,11,?,11,'approved')")->execute([$id,'三轮广告'.$id]);
    $db->prepare("INSERT INTO reward_campaign_config_versions (merchant_id,campaign_id,revision,policy_revision,funding_party,budget_unit,total_budget_units,daily_budget_units,reward_units,min_watch_seconds,daily_claim_limit,repeat_reward_enabled,starts_at,ends_at,config_json,config_sha256,actor_user_id) VALUES (11,?,1,1,?,?,?,?,?,?,?,?,?,?,?,?,11)")->execute([
        $id,$config['funding_party'],$config['budget_unit'],$config['total_budget_units'],
        $config['daily_budget_units'],$config['reward_units'],$config['min_watch_seconds'],
        $config['daily_claim_limit'],1,$config['starts_at'],$config['ends_at'],
        $snapshot['config_json'],$snapshot['config_sha256']
    ]);
    $db->prepare("INSERT INTO reward_campaign_reviews (merchant_id,campaign_id,config_revision,campaign_name_snapshot,applicant_user_id,reviewer_user_id,state,reason,reviewed_at) VALUES (11,?,1,?,11,11,'approved','ok',UTC_TIMESTAMP(3))")->execute([$id,'三轮广告'.$id]);
}
seedCampaign($db,11,$config,$snapshot);
seedCampaign($db,12,$config,$snapshot);
seedCampaign($db,13,$config,$snapshot);
seedCampaign($db,14,$config,$snapshot);
seedCampaign($db,15,$config,$snapshot);
seedCampaign($db,16,$config,$snapshot);
seedCampaign($db,17,$config,$snapshot);
seedCampaign($db,18,$config,$snapshot);

putenv('VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=1');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING');
check(!Gates::deliveryAllowed($db),'flags alone cannot open official delivery');
denied(
    fn()=>Life::change($db,'11','11','11','start','gate-start-11'),
    'FUNDING_SOURCE_UNAVAILABLE'
);

$applied=Credit::apply($db,'11','merchant','11','reward_units','8','payment_proof','pay-r3-1','待核验凭证');
Credit::decide($db,'11',$applied['id'],'approved','资料齐全');
denied(fn()=>Credit::post($db,'11',$applied['id']),'FUNDING_PAYMENT_CHANNEL_UNAVAILABLE');

putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');
check(Isolated::allowed($db),'isolated adapter only on test db');
check(Gates::deliveryAllowed($db),'isolated adapter opens test delivery');
$posted=Credit::post($db,'11',$applied['id']);
check(($posted['state']??'')==='posted','isolated test funding can post');

Tx::run($db,function() use ($db) {
    $account=Funding::open($db,'merchant','11','reward_units');
    $need=8-(int)$db->query('SELECT available_units FROM reward_campaign_funding_accounts WHERE id='.(int)$account['id'])->fetchColumn();
    if ($need>0) {
        $db->prepare('UPDATE reward_campaign_funding_accounts SET funded_units=funded_units+?,available_units=available_units+? WHERE id=?')->execute([$need,$need,$account['id']]);
    }
});

Life::change($db,'11','11','11','start','start-11');
Life::change($db,'11','12','11','start','start-12');
Life::change($db,'11','13','11','start','start-13');
Life::change($db,'11','14','11','start','start-14');
Life::change($db,'11','15','11','start','start-15');
Life::change($db,'11','16','11','start','start-16');
Life::change($db,'11','17','11','start','start-17');
Life::change($db,'11','18','11','start','start-18');

$token=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token);
$key80=str_repeat('a',80);
$watch=Watch::start($db,11,$token,'11','11',$key80);
check(strlen($key80)===80,'80-char request key accepted');
check(($watch['last_sequence']??-1)===0,'new session sequence starts at 0');

denied(
    fn()=>Watch::authorizeMedia($db,bin2hex(random_bytes(32))),
    'UNAUTHENTICATED'
);

$auth=Watch::authorizeMedia($db,$watch['playback_token']);
check(($auth['user_id']??'')==='11','authorized playback binds consumer session');
$accessed=$db->query("SELECT media_accessed_at FROM reward_campaign_watch_sessions WHERE session_key='".$watch['session_key']."'")->fetchColumn();
check($accessed===null,'authorize does not record media access');

Tx::run($db,fn()=>Watch::recordMediaAccess($db,$watch['playback_token']));
$first=Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],0,1,'watching');
$replay=Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],0,1,'watching');
check((int)$replay['valid_watch_ms']===(int)$first['valid_watch_ms'],'same heartbeat is idempotent');
denied(
    fn()=>Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],50,1,'watching'),
    'WATCH_SEQUENCE_CONFLICT'
);

usleep(900000);
Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],900,2,'paused');
$pausedMs=(int)$db->query("SELECT valid_watch_ms FROM reward_campaign_watch_sessions WHERE session_key='".$watch['session_key']."'")->fetchColumn();
usleep(900000);
$still=Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],900,3,'paused');
check((int)$still['valid_watch_ms']===$pausedMs,'pause does not accumulate');

Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],900,4,'watching');
usleep(900000);
Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],1800,5,'watching');
usleep(900000);
$ready=Watch::progress($db,11,$token,$watch['session_key'],$watch['playback_token'],2700,6,'ended');
check($ready['state']==='ready','real heartbeats reach ready');

$re=Watch::start($db,11,$token,'11','11',$key80);
check(!empty($re['replayed']),'reissue restores same session');
check((int)$re['last_sequence']===6,'reissue returns last sequence');
check((int)$re['last_position_ms']===2700,'reissue returns last position');
check((int)$re['valid_watch_ms']===(int)$ready['valid_watch_ms'],'reissue returns watched ms');
check(!empty($re['expires_at']),'reissue returns expiry');
check($re['can_claim']===true,'ready session remains claimable after reissue');
check($re['playback_token']!==$watch['playback_token'],'reissue rotates playback token');
denied(
    fn()=>Watch::authorizeMedia($db,$watch['playback_token']),
    'UNAUTHENTICATED'
);
Watch::authorizeMedia($db,$re['playback_token']);
check(true,'rotated token is the only valid playback credential');

$claim=Settle::claim($db,11,$token,$watch['session_key'],$re['playback_token']);
check(!empty($claim['credited']),'claim succeeds after reserved watch');

$db->exec("UPDATE reward_campaign_funding_accounts SET available_units=0,funded_units=spent_units+reserved_units WHERE merchant_id=11");
$token2=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token2);
$beforeShort=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='funding_shortfall'")->fetchColumn();
denied(
    fn()=>Watch::start($db,11,$token2,'11','12','shortfund01'),
    'INSUFFICIENT_FUNDS'
);
$afterShort=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='funding_shortfall'")->fetchColumn();
check($afterShort===$beforeShort+1,'funding shortfall recorded after rollback');
$holds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'")->fetchColumn();
$reserved=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_reservations WHERE state='reserved'")->fetchColumn();
check($holds===0 && $reserved===0,'shortfall leaves no reservation or hold');
denied(
    fn()=>Watch::start($db,11,$token2,'11','12','shortfund01'),
    'INSUFFICIENT_FUNDS'
);
$againShort=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='funding_shortfall'")->fetchColumn();
check($againShort===$afterShort,'shortfall event is deduplicated by request key');

Tx::run($db,function() use ($db) {
    $db->exec('UPDATE reward_campaign_funding_accounts SET funded_units=funded_units+24,available_units=available_units+24 WHERE merchant_id=11');
});
$db->exec("INSERT INTO reward_campaign_reservations (merchant_id,campaign_id,config_revision,reservation_key,budget_unit,budget_day,amount,state) VALUES (11,13,1,REPEAT('b',64),'reward_units',UTC_DATE(),24,'consumed')");
$beforeBud=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='budget_shortfall'")->fetchColumn();
denied(
    fn()=>Watch::start($db,11,$token2,'11','13','shortbudg01'),
    'INSUFFICIENT_CAMPAIGN_BUDGET'
);
$afterBud=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_stat_events WHERE event_kind='budget_shortfall'")->fetchColumn();
check($afterBud===$beforeBud+1,'budget shortfall recorded after rollback');

$db->exec("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=11");
$token3=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token3);
$w3=Watch::start($db,11,$token3,'11','14','revokeplay01');
Watch::authorizeMedia($db,$w3['playback_token']);
$db->exec("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash='".hash('sha256',$token3)."'");
denied(
    fn()=>Watch::authorizeMedia($db,$w3['playback_token']),
    'UNAUTHENTICATED'
);
Watch::cancel($db,11,$token3,$w3['session_key']);

Tx::run($db,function() use ($db) {
    $db->exec('UPDATE reward_campaign_funding_accounts SET funded_units=funded_units+64,available_units=available_units+64 WHERE merchant_id=11');
});

$token4=bin2hex(random_bytes(32));
ve_seed_auth($db,11,$token4);
$held=Watch::start($db,11,$token4,'11','15','holdresume01');
Tx::run($db,fn()=>Watch::recordMediaAccess($db,$held['playback_token']));
Watch::progress($db,11,$token4,$held['session_key'],$held['playback_token'],0,1,'watching');
$drain=(int)$db->query("SELECT available_units FROM reward_campaign_funding_accounts WHERE merchant_id=11")->fetchColumn();
if ($drain>0) {
    $db->exec("UPDATE reward_campaign_funding_accounts SET funded_units=funded_units-available_units,available_units=0 WHERE merchant_id=11");
}
check(
    (int)$db->query("SELECT available_units FROM reward_campaign_funding_accounts WHERE merchant_id=11")->fetchColumn()===0,
    'available balance drained while hold remains'
);
$heldRe=Watch::start($db,11,$token4,'11','15','holdresume01');
check(!empty($heldRe['replayed']),'existing session restore ignores available balance');
Watch::authorizeMedia($db,$heldRe['playback_token']);
check(true,'existing session media uses reserved hold');
usleep(900000);
Watch::progress($db,11,$token4,$heldRe['session_key'],$heldRe['playback_token'],900,2,'watching');
check(true,'existing session progress uses reserved hold');
Watch::cancel($db,11,$token4,$held['session_key']);
Tx::run($db,function() use ($db, $drain) {
    $need=32+$drain;
    $db->exec('UPDATE reward_campaign_funding_accounts SET funded_units=funded_units+'.$need.',available_units=available_units+'.$need.' WHERE merchant_id=11');
});

$expired=Watch::start($db,11,$token4,'11','16','expiremedia01');
Watch::authorizeMedia($db,$expired['playback_token']);
setCampaignEndsAt($db,16,gmdate('Y-m-d H:i:s', time()-3600));
denied(
    fn()=>Watch::authorizeMedia($db,$expired['playback_token']),
    'CAMPAIGN_OUTSIDE_SCHEDULE'
);
denied(
    fn()=>Watch::progress($db,11,$token4,$expired['session_key'],$expired['playback_token'],0,1,'watching'),
    'CAMPAIGN_OUTSIDE_SCHEDULE'
);
$expiredCancel=Watch::cancel($db,11,$token4,$expired['session_key']);
check(($expiredCancel['state']??'')==='cancelled','expired campaign still allows cancel');
$expiredHolds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds h JOIN reward_campaign_reservations r ON r.id=h.reservation_id WHERE r.campaign_id=16 AND h.state='reserved'")->fetchColumn();
check($expiredHolds===0,'expired campaign cancel releases hold');
setCampaignEndsAt($db,16,gmdate('Y-m-d H:i:s', time()+86400));

$closed=Watch::start($db,11,$token4,'11','17','closedeliv01');
Watch::authorizeMedia($db,$closed['playback_token']);
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=0');
denied(
    fn()=>Watch::start($db,11,$token4,'11','17','closedeliv01'),
    'CAMPAIGN_DELIVERY_DISABLED'
);
$closedState=$db->query("SELECT state FROM reward_campaign_watch_sessions WHERE session_key='".$closed['session_key']."'")->fetchColumn();
check($closedState==='cancelled','delivery close restore cancels existing session');
$closedHolds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds h JOIN reward_campaign_reservations r ON r.id=h.reservation_id WHERE r.campaign_id=17 AND h.state='reserved'")->fetchColumn();
check($closedHolds===0,'delivery close restore releases hold');

putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
$closed2=Watch::start($db,11,$token4,'11','17','closedeliv02');
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=0');
denied(
    fn()=>Watch::authorizeMedia($db,$closed2['playback_token']),
    'CAMPAIGN_DELIVERY_DISABLED'
);
$closedCancel=Watch::cancel($db,11,$token4,$closed2['session_key']);
check(($closedCancel['state']??'')==='cancelled','delivery close still allows cancel');

putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
$timeout=Watch::start($db,11,$token4,'11','17','closedeliv03');
$db->exec("UPDATE reward_campaign_watch_sessions SET expires_at=DATE_SUB(UTC_TIMESTAMP(3), INTERVAL 1 MINUTE) WHERE session_key='".$timeout['session_key']."'");
putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=0');
$cleaned=Cleanup::runDue($db);
check(($cleaned['errors']??1)===0,'cleanup runs while delivery closed');
$timeoutState=$db->query("SELECT state FROM reward_campaign_watch_sessions WHERE session_key='".$timeout['session_key']."'")->fetchColumn();
check($timeoutState==='expired','delivery close still times out sessions');
$timeoutHolds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds h JOIN reward_campaign_reservations r ON r.id=h.reservation_id WHERE r.campaign_id=17 AND h.state='reserved'")->fetchColumn();
check($timeoutHolds===0,'delivery close timeout releases hold');

putenv('VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1');
putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1');
$revoked=Watch::start($db,11,$token4,'11','18','policyrev01');
Watch::authorizeMedia($db,$revoked['playback_token']);
$disabled=$policy;
$disabled['enabled']=false;
Policy::save($db,'11','11',1,$disabled);
denied(
    fn()=>Watch::start($db,11,$token4,'11','18','policyrev01'),
    'CAMPAIGN_NOT_AUTHORIZED'
);
$revokedState=$db->query("SELECT state FROM reward_campaign_watch_sessions WHERE session_key='".$revoked['session_key']."'")->fetchColumn();
check($revokedState==='cancelled','policy revoke restore cancels existing session');
denied(
    fn()=>Watch::authorizeMedia($db,$revoked['playback_token']),
    'SESSION_CLOSED'
);
$revokedCancel=Watch::cancel($db,11,$token4,$revoked['session_key']);
check(($revokedCancel['replayed']??false)===true,'policy revoke still allows cancel replay');
$revokedHolds=(int)$db->query("SELECT COUNT(*) FROM reward_campaign_funding_holds h JOIN reward_campaign_reservations r ON r.id=h.reservation_id WHERE r.campaign_id=18 AND h.state='reserved'")->fetchColumn();
check($revokedHolds===0,'policy revoke restore releases hold');

echo 'TOTAL '.$count.PHP_EOL;
