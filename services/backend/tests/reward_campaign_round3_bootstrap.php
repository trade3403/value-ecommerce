<?php
declare(strict_types=1);

function ve_require_app():void {
    $root='/data/value-ecommerce/services/backend/src/app';
    foreach ([
        'RewardCampaignAmount.php','RewardCampaignLock.php',
        'RewardCampaignPaymentVerification.php',
        'RewardCampaignIsolatedTestFunding.php',
        'RewardCampaignGates.php',
        'RewardCampaignConfig.php','RewardCampaignPolicy.php',
        'RewardCampaignDraft.php','RewardCampaignBudget.php',
        'RewardCampaignReservation.php','RewardCampaignFunding.php',
        'RewardCampaignFundingTransaction.php',
        'RewardCampaignFundingCredit.php',
        'RewardCampaignLifecycle.php','RewardCampaignCleanup.php',
        'RewardCampaignWatch.php','RewardCampaignSettlement.php',
        'RewardCampaignStats.php','MerchantRewardMedia.php',
        'ContributionLedger.php'
    ] as $file) {
        require_once $root.'/'.$file;
    }
}

function ve_pdo(string $db):PDO {
    $pdo=new PDO(
        'mysql:unix_socket='.getenv('P').'/run/mysql.sock;dbname='.$db.';charset=utf8mb4',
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

function ve_admin():PDO {
    return new PDO(
        'mysql:unix_socket='.getenv('P').'/run/mysql.sock;charset=utf8mb4',
        'root',
        getenv('DB_ROOT_PASSWORD'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
    );
}

function ve_assert_test_db(string $testDb,string $prodDb):void {
    if (
        !preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)
        ||$testDb===$prodDb
    ) {
        throw new RuntimeException('UNSAFE_TEST_DB');
    }
}

function ve_clone_schema(PDO $src,PDO $dst):void {
    $dst->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($src->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $create=$src->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM);
        $dst->exec($create[1]);
    }
    $dst->exec('SET FOREIGN_KEY_CHECKS=1');
}

function ve_column_exists(PDO $db,string $table,string $column):bool {
    $st=$db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE()
           AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $st->execute([$table,$column]);
    return (int)$st->fetchColumn()>0;
}

function ve_column_type(PDO $db,string $table,string $column):string {
    $st=$db->prepare(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE()
           AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $st->execute([$table,$column]);
    return (string)$st->fetchColumn();
}

function ve_apply_069(PDO $db):void {
    $type=ve_column_type(
        $db,'reward_campaign_watch_sessions','start_request_key'
    );
    if ($type!=='' && stripos($type,'varchar(80)')===false) {
        $db->exec(
            "ALTER TABLE reward_campaign_watch_sessions
             MODIFY COLUMN start_request_key VARCHAR(80)
                CHARACTER SET ascii COLLATE ascii_bin NULL"
        );
    }

    if (!ve_column_exists(
        $db,'reward_campaign_watch_sessions','last_request_state'
    )) {
        $db->exec(
            "ALTER TABLE reward_campaign_watch_sessions
             ADD COLUMN last_request_state VARCHAR(16)
                CHARACTER SET ascii COLLATE ascii_bin NULL
                AFTER last_sequence"
        );
    }
}

function ve_drop_db(PDO $admin,string $testDb):void {
    if (!preg_match('/^ve_budget_reserve_test_[0-9]+_[0-9]+$/D',$testDb)) {
        return;
    }
    $admin->exec('DROP DATABASE IF EXISTS `'.$testDb.'`');
}

function ve_rm_tree(?string $dir):void {
    if (!$dir||!is_dir($dir)) {
        return;
    }
    $it=new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $dir,FilesystemIterator::SKIP_DOTS
        ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
    }
    rmdir($dir);
}

function ve_make_media(string $storage,string $merchant='11',string $format='mp4'):array {
    @mkdir($storage.'/merchant/'.$merchant,0777,true);
    $webm=$format==='webm';
    $name=$webm?'reward.webm':'reward.mp4';
    $path=$storage.'/merchant/'.$merchant.'/'.$name;
    $cmd=$webm
        ? 'ffmpeg -y -f lavfi -i color=c=black:s=320x240:d=3 -c:v libvpx -pix_fmt yuv420p -an '
        : 'ffmpeg -y -f lavfi -i color=c=black:s=320x240:d=3 -c:v libx264 -pix_fmt yuv420p -movflags +faststart -an ';
    exec($cmd.escapeshellarg($path).' 2>/dev/null');
    if (!is_file($path)||filesize($path)<32) {
        throw new RuntimeException('MEDIA_FIXTURE_FAILED');
    }
    return [
        'path'=>$path,
        'hash'=>hash_file('sha256',$path),
        'size'=>(string)filesize($path),
        'mime'=>$webm?'video/webm':'video/mp4',
        'filename'=>$name,
        'object_key'=>'merchant/'.$merchant.'/'.$name
    ];
}

function ve_seed_auth(PDO $db,int $uid,string $token):void {
    $db->prepare(
        'INSERT INTO auth_sessions
         (token_hash,user_id,portal,merchant_id,expires_at)
         VALUES (?,?,\'consumer\',NULL,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 8 HOUR))'
    )->execute([hash('sha256',$token),$uid]);
}
