<?php
declare(strict_types=1);

$root='/data/value-ecommerce/services/backend/src/app';
foreach ([
    'RewardCampaignConfig.php',
    'RewardCampaignPolicy.php',
    'RewardCampaignDraft.php',
    'RewardCampaignBudget.php',
    'RewardCampaignReservation.php',
    'RewardCampaignFunding.php',
    'RewardCampaignFundingTransaction.php',
    'RewardCampaignFundingCredit.php',
    'RewardCampaignLifecycle.php',
    'RewardCampaignCleanup.php',
    'RewardCampaignWatch.php',
    'RewardCampaignSettlement.php',
    'RewardCampaignStats.php'
] as $file) {
    require_once $root.'/'.$file;
}

use app\RewardCampaignConfig as Config;
use app\RewardCampaignPolicy as Policy;
use app\RewardCampaignReservation as Reserve;
use app\RewardCampaignFunding as Funding;
use app\RewardCampaignFundingTransaction as Tx;
use app\RewardCampaignFundingCredit as Credit;
use app\RewardCampaignLifecycle as Life;
use app\RewardCampaignCleanup as Cleanup;

$sock=getenv('P').'/run/mysql.sock';
$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');

function pdo(string $db):PDO {
    global $sock;
    $pdo=new PDO(
        'mysql:unix_socket='.$sock.';dbname='.$db.';charset=utf8mb4',
        'root',
        getenv('DB_ROOT_PASSWORD'),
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
    'root',
    getenv('DB_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

if (
    !preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)
    ||$testDb===$prodDb
) {
    throw new RuntimeException('UNSAFE_TEST_DB');
}

$admin->exec(
    'CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);

$src=pdo($prodDb);
$dst=pdo($testDb);
$dst->exec('SET FOREIGN_KEY_CHECKS=0');

$tables=$src->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $create=$src->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);
    $dst->exec($create[1]);
}

require_once '/data/value-ecommerce/services/backend/tests/reward_campaign_round3_bootstrap.php';
register_shutdown_function(function() use ($admin,$testDb) { ve_drop_db($admin,$testDb); });
ve_apply_069($dst);

$count=0;
function check(bool $ok,string $label):void {
    global $count;
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }
    $count++;
    echo 'PASS: '.$label.PHP_EOL;
}

function denied(callable $fn,string $expected):void {
    $ok=false;
    try {
        $fn();
    } catch (Throwable $e) {
        $ok=$e->getMessage()===$expected;
        if (!$ok) {
            throw $e;
        }
    }
    check($ok,$expected);
}

$db=$dst;
$db->exec('SET FOREIGN_KEY_CHECKS=0');

$db->exec(
    "INSERT INTO users (id,public_id,status,display_name)
     VALUES (1,'u_test_1',1,'测试用户')"
);
$db->exec(
    "INSERT INTO merchants
     (id,public_id,name,status,review_status,approved_at)
     VALUES
     (1,'m_test_1','测试商家甲',1,'approved',UTC_TIMESTAMP()),
     (2,'m_test_2','测试商家乙',1,'approved',UTC_TIMESTAMP())"
);

$policy=[
    'enabled'=>true,
    'modes'=>[[
        'funding_party'=>'merchant',
        'budget_unit'=>'reward_units',
        'max_total_budget_units'=>1000,
        'max_daily_budget_units'=>24
    ],[
        'funding_party'=>'platform',
        'budget_unit'=>'reward_units',
        'max_total_budget_units'=>1000,
        'max_daily_budget_units'=>24
    ]],
    'min_reward_units'=>1,
    'max_reward_units'=>100,
    'min_watch_seconds'=>1,
    'max_watch_seconds'=>120,
    'max_daily_claim_limit'=>20,
    'allow_repeat_reward'=>false
];

$config=[
    'funding_party'=>'merchant',
    'budget_unit'=>'reward_units',
    'total_budget_units'=>40,
    'daily_budget_units'=>24,
    'reward_units'=>8,
    'min_watch_seconds'=>15,
    'daily_claim_limit'=>5,
    'repeat_reward_enabled'=>false,
    'starts_at'=>gmdate('Y-m-d H:i:s',time()-86400),
    'ends_at'=>gmdate('Y-m-d H:i:s',time()+86400)
];

Policy::save($db,'1','1',0,$policy);
Policy::save($db,'2','1',0,$policy);

function seedCampaign(
    PDO $db,int $id,int $merchant,array $config
):void {
    $db->prepare(
        "INSERT INTO reward_campaigns
         (id,merchant_id,version_id,campaign_name,actor_user_id,state)
         VALUES (?,?,?,?,1,'active')"
    )->execute([$id,$merchant,1000+$id,'隔离广告'.$id]);

    $snapshot=Config::snapshot($config);
    $st=$db->prepare(
        "INSERT INTO reward_campaign_config_versions
         (
            merchant_id,campaign_id,revision,policy_revision,
            funding_party,budget_unit,total_budget_units,
            daily_budget_units,reward_units,min_watch_seconds,
            daily_claim_limit,repeat_reward_enabled,
            starts_at,ends_at,config_json,config_sha256,actor_user_id
         ) VALUES (?,?,1,1,?,?,?,?,?,?,?,?,?,?,?,?,1)"
    );
    $st->execute([
        $merchant,$id,
        $config['funding_party'],$config['budget_unit'],
        $config['total_budget_units'],$config['daily_budget_units'],
        $config['reward_units'],$config['min_watch_seconds'],
        $config['daily_claim_limit'],
        $config['repeat_reward_enabled']?1:0,
        $config['starts_at'],$config['ends_at'],
        $snapshot['config_json'],$snapshot['config_sha256']
    ]);
}

seedCampaign($db,1,1,$config);
seedCampaign($db,2,1,$config);
$platform=$config;
$platform['funding_party']='platform';
seedCampaign($db,3,1,$platform);
seedCampaign($db,4,2,$platform);

function fund(
    PDO $db,string $party,?string $merchant,int $amount
):string {
    return Tx::run($db,function() use ($db,$party,$merchant,$amount) {
        $account=Funding::open($db,$party,$merchant,'reward_units');
        $db->prepare(
            'UPDATE reward_campaign_funding_accounts
             SET funded_units=?,available_units=?
             WHERE id=?'
        )->execute([$amount,$amount,$account['id']]);
        $db->prepare(
            'INSERT INTO reward_campaign_funding_credit_postings
             (account_id,credit_id,amount,funded_after,available_after)
             VALUES (?,?,?,?,?)'
        )->execute([$account['id'],$account['id'],$amount,$amount,$amount]);
        return $account['id'];
    });
}

$merchantAccount=fund($db,'merchant','1',24);
$platformAccount=fund($db,'platform',null,24);
fund($db,'merchant','2',8);

denied(
    fn()=>Reserve::releaseExpired($db,'1','1'),
    'FUNDING_JOINT_RELEASE_REQUIRED'
);

$key=hash('sha256','dup-1');
$first=Tx::reserve($db,'1','1',$key);
$second=Tx::reserve($db,'1','1',$key);
check(!empty($second['replayed']),'duplicate freeze replay');
check($first['hold']['id']===$second['hold']['id'],'same hold id');

Tx::settle($db,'1','1',$key,'released');
$after=Tx::reconcile($db,$merchantAccount);
check($after['ok']===true,'reconcile after release');

$empty=Tx::run($db,function() use ($db,$merchantAccount) {
    $db->prepare(
        'UPDATE reward_campaign_funding_accounts
         SET available_units=0,funded_units=0
         WHERE id=?'
    )->execute([$merchantAccount]);
    $db->prepare(
        'UPDATE reward_campaign_funding_credit_postings
         SET amount=0,funded_after=0,available_after=0
         WHERE account_id=?'
    )->execute([$merchantAccount]);
    return true;
});

denied(
    fn()=>Tx::reserve($db,'1','1',hash('sha256','nofund')),
    'INSUFFICIENT_FUNDS'
);

$reserved=(int)$db->query(
    "SELECT COUNT(*) FROM reward_campaign_reservations
     WHERE reservation_key='".hash('sha256','nofund')."'"
)->fetchColumn();
check($reserved===0,'insufficient funds leaves no reservation');

$fundReset=$db->prepare(
    'UPDATE reward_campaign_funding_accounts
     SET funded_units=24,available_units=24,reserved_units=0,spent_units=0
     WHERE id=?'
);
$fundReset->execute([$merchantAccount]);
$db->prepare(
    'UPDATE reward_campaign_funding_credit_postings
     SET amount=24,funded_after=24,available_after=24
     WHERE account_id=?'
)->execute([$merchantAccount]);

$cross=hash('sha256','cross-day');
Tx::reserve($db,'1','1',$cross);
$db->exec(
    "UPDATE reward_campaign_reservations
     SET budget_day=DATE_SUB(UTC_DATE(),INTERVAL 1 DAY)
     WHERE reservation_key='".$cross."'"
);
$released=Tx::releaseExpired($db,'1','1');
check($released['released']===1,'cross day joint release');

$holdState=$db->query(
    "SELECT h.state FROM reward_campaign_funding_holds h
     JOIN reward_campaign_reservations r ON r.id=h.reservation_id
     WHERE r.reservation_key='".$cross."'"
)->fetchColumn();
check($holdState==='released','cross day hold released');

$bad=hash('sha256','broken-hold');
Tx::reserve($db,'1','1',$bad);
$db->exec(
    "UPDATE reward_campaign_funding_holds h
     JOIN reward_campaign_reservations r ON r.id=h.reservation_id
     SET h.state='consumed'
     WHERE r.reservation_key='".$bad."'"
);
$failed=false;
try {
    Tx::settle($db,'1','1',$bad,'released');
} catch (Throwable $e) {
    $failed=true;
}
check($failed,'joint release exception');
$state=$db->query(
    "SELECT state FROM reward_campaign_reservations
     WHERE reservation_key='".$bad."'"
)->fetchColumn();
check($state==='reserved','joint release rollback keeps reservation');
$db->exec(
    "UPDATE reward_campaign_funding_holds h
     JOIN reward_campaign_reservations r ON r.id=h.reservation_id
     SET h.state='reserved'
     WHERE r.reservation_key='".$bad."'"
);
Tx::settle($db,'1','1',$bad,'released');

putenv('VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=0');
$credit=Credit::apply(
    $db,'1','merchant','1','reward_units',10,
    'manual_application','src-1','隔离测试凭证'
);
check($credit['state']==='pending_review','credit apply');
denied(
    fn()=>Credit::apply(
        $db,'1','merchant','1','reward_units',10,
        'manual_application','src-1','重复来源'
    ),
    'CREDIT_SOURCE_DUPLICATE'
);
$decided=Credit::decide($db,'1',$credit['id'],'approved','ok');
check($decided['state']==='awaiting_receipt','credit awaiting receipt');
denied(
    fn()=>Credit::post($db,'1',$credit['id']),
    'FUNDING_POSTING_DISABLED'
);

putenv('VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=0');
putenv('VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=0');
$db->exec("UPDATE reward_campaigns SET state='approved' WHERE id=1");
denied(
    fn()=>Life::change($db,'1','1','1','start','start-closed'),
    'CAMPAIGN_DELIVERY_DISABLED'
);
$db->exec("UPDATE reward_campaigns SET state='active' WHERE id=1");

$worker=<<<'PHP'
<?php
$root='/data/value-ecommerce/services/backend/src/app';
require_once $root.'/RewardCampaignFundingTransaction.php';
$db=new PDO(
    'mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.getenv('TEST_DB').';charset=utf8mb4',
    'root',getenv('DB_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);
$key=$argv[2];
$merchant=$argv[3];
$campaign=$argv[4];
try {
    app\RewardCampaignFundingTransaction::reserve($db,$merchant,$campaign,$key);
    echo "OK\n";
} catch (Throwable $e) {
    echo $e->getMessage(),"\n";
}
PHP;
file_put_contents('/tmp/ve-reward-worker.php',$worker);

function spawn(array $jobs):array {
    $procs=[];
    foreach ($jobs as $i=>$job) {
        $cmd=[
            getenv('PHP_BIN'),
            '-c',
            getenv('P').'/run/php.ini',
            '/tmp/ve-reward-worker.php',
            '/tmp/ve-reward-campaign-isolated-test.php',
            $job[0],$job[1],$job[2]
        ];
        $procs[]=proc_open(
            $cmd,
            [1=>['pipe','w'],2=>['pipe','w']],
            $pipes
        );
        $procs[$i]=[$procs[$i],$pipes];
    }
    $out=[];
    foreach ($procs as [$proc,$pipes]) {
        $out[]=trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    return $out;
}

$db->prepare(
    'UPDATE reward_campaign_funding_accounts
     SET funded_units=24,available_units=24,reserved_units=0,spent_units=0
     WHERE id=?'
)->execute([$merchantAccount]);

$jobs=[];
for ($i=0;$i<8;$i++) {
    $jobs[]=[hash('sha256','race-'.$i),'1','1'];
}
$results=spawn($jobs);
$ok=count(array_filter($results,fn($r)=>$r==='OK'));
$fail=count(array_filter(
    $results,
    fn($r)=>in_array($r,['INSUFFICIENT_FUNDS','INSUFFICIENT_CAMPAIGN_BUDGET'],true)
));
check($ok===3,'8 connection funding competition winners');
check($fail===5,'8 connection funding competition losers');

$holds=(int)$db->query(
    "SELECT COUNT(*) FROM reward_campaign_funding_holds
     WHERE account_id=".$merchantAccount." AND state='reserved'"
)->fetchColumn();
check($holds===3,'holds match successful reserves');

$rows=$db->query(
    "SELECT reservation_key FROM reward_campaign_reservations
     WHERE campaign_id=1 AND state='reserved'"
)->fetchAll(PDO::FETCH_COLUMN);
foreach ($rows as $reservationKey) {
    Tx::settle($db,'1','1',$reservationKey,'released');
}

$dupJobs=[];
$dupKey=hash('sha256','same-freeze');
for ($i=0;$i<8;$i++) {
    $dupJobs[]=[$dupKey,'1','1'];
}
$dup=spawn($dupJobs);
check(
    count(array_filter($dup,fn($r)=>$r==='OK'))===8,
    '8 connection duplicate freeze idempotent'
);
$dupHolds=(int)$db->query(
    "SELECT COUNT(*) FROM reward_campaign_funding_holds h
     JOIN reward_campaign_reservations r ON r.id=h.reservation_id
     WHERE r.reservation_key='".$dupKey."'"
)->fetchColumn();
check($dupHolds===1,'duplicate freeze one hold');
Tx::settle($db,'1','1',$dupKey,'released');

$db->prepare(
    'UPDATE reward_campaign_funding_accounts
     SET funded_units=16,available_units=16,reserved_units=0,spent_units=0
     WHERE id=?'
)->execute([$merchantAccount]);
$db->prepare(
    'UPDATE reward_campaign_funding_credit_postings
     SET amount=16,funded_after=16,available_after=16
     WHERE account_id=?'
)->execute([$merchantAccount]);

$multi=[];
for ($i=0;$i<8;$i++) {
    $campaign=$i%2===0?'1':'2';
    $multi[]=[hash('sha256','multi-'.$i),'1',$campaign];
}
$multiRes=spawn($multi);
$multiOk=count(array_filter($multiRes,fn($r)=>$r==='OK'));
check($multiOk===2,'same merchant multi campaign funding cap');
$rows=$db->query(
    "SELECT CAST(campaign_id AS CHAR) AS campaign_id,reservation_key
     FROM reward_campaign_reservations
     WHERE merchant_id=1 AND state='reserved'"
)->fetchAll();
foreach ($rows as $row) {
    Tx::settle($db,'1',$row['campaign_id'],$row['reservation_key'],'released');
}

$db->prepare(
    'UPDATE reward_campaign_funding_accounts
     SET funded_units=16,available_units=16,reserved_units=0,spent_units=0
     WHERE id=?'
)->execute([$platformAccount]);
$db->prepare(
    'UPDATE reward_campaign_funding_credit_postings
     SET amount=16,funded_after=16,available_after=16
     WHERE account_id=?'
)->execute([$platformAccount]);

$share=[];
for ($i=0;$i<8;$i++) {
    if ($i%2===0) {
        $share[]=[hash('sha256','plat-a-'.$i),'1','3'];
    } else {
        $share[]=[hash('sha256','plat-b-'.$i),'2','4'];
    }
}
$shareRes=spawn($share);
$shareOk=count(array_filter($shareRes,fn($r)=>$r==='OK'));
check($shareOk===2,'cross merchant platform funding cap');
$rows=$db->query(
    "SELECT CAST(merchant_id AS CHAR) AS merchant_id,
            CAST(campaign_id AS CHAR) AS campaign_id,
            reservation_key
     FROM reward_campaign_reservations
     WHERE campaign_id IN (3,4) AND state='reserved'"
)->fetchAll();
foreach ($rows as $row) {
    Tx::settle(
        $db,$row['merchant_id'],$row['campaign_id'],
        $row['reservation_key'],'released'
    );
}

$openHolds=(int)$db->query(
    "SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'"
)->fetchColumn();
$openRes=(int)$db->query(
    "SELECT COUNT(*) FROM reward_campaign_reservations WHERE state='reserved'"
)->fetchColumn();
check($openHolds===$openRes,'holds match open reservations');

echo 'TOTAL '.$count.PHP_EOL;

ve_drop_db($admin,$testDb);
