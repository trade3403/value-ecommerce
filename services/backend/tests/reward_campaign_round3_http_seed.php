<?php
declare(strict_types=1);

require_once __DIR__.'/reward_campaign_round3_bootstrap.php';
ve_require_app();

$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');
ve_assert_test_db($testDb,$prodDb);
$out=getenv('SEED_OUT');
$storage=getenv('VALUE_VIDEO_STORAGE_ROOT');
if (!$out||!$storage) {
    throw new RuntimeException('SEED_ENV_REQUIRED');
}

$admin=ve_admin();
$admin->exec('DROP DATABASE IF EXISTS `'.$testDb.'`');
$admin->exec(
    'CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);
$src=ve_pdo($prodDb);
$dst=ve_pdo($testDb);
ve_clone_schema($src,$dst);
ve_apply_069($dst);
$appUser=getenv('VALUE_DB_USER');
if (!is_string($appUser)||!preg_match('/\A[A-Za-z0-9_]+\z/',$appUser)) {
    throw new RuntimeException('APP_USER_REQUIRED');
}
$admin->exec(
    'GRANT ALL PRIVILEGES ON `'.$testDb.'`.* TO `'
    .$appUser.'`@\'127.0.0.1\''
);
$admin->exec('FLUSH PRIVILEGES');
foreach ($src->query('SELECT id,code,scope FROM roles') as $role) {
    $dst->prepare('INSERT INTO roles (id,code,scope) VALUES (?,?,?)')
        ->execute([$role['id'],$role['code'],$role['scope']]);
}
foreach ($src->query(
    'SELECT id,name,icon_key,sort_order,enabled FROM video_categories'
) as $category) {
    $dst->prepare(
        'INSERT INTO video_categories
         (id,name,icon_key,sort_order,enabled)
         VALUES (?,?,?,?,?)'
    )->execute([
        $category['id'],$category['name'],$category['icon_key'],
        $category['sort_order'],$category['enabled']
    ]);
}

$media=ve_make_media(
    $storage,
    '21',
    getenv('VALUE_REWARD_BROWSER_WEBM')==='1'?'webm':'mp4'
);
$db=$dst;
$db->exec("INSERT INTO users (id,public_id,status,display_name) VALUES (21,'u_http_21',1,'闭环消费者'),(22,'u_http_22',1,'闭环商家'),(23,'u_http_23',1,'闭环管理')");
$db->exec("INSERT INTO merchants (id,public_id,name,status,review_status,approved_at) VALUES (21,'m-http-21','闭环商家',1,'approved',UTC_TIMESTAMP())");
$db->exec("INSERT INTO contribution_accounts (user_id,balance_units,revision) VALUES (21,0,0)");

$passConsumer=bin2hex(random_bytes(8)).'Aa1!';
$passMerchant=bin2hex(random_bytes(8)).'Aa1!';
$passAdmin=bin2hex(random_bytes(8)).'Aa1!';
$hashC=password_hash($passConsumer,PASSWORD_DEFAULT);
$hashM=password_hash($passMerchant,PASSWORD_DEFAULT);
$hashA=password_hash($passAdmin,PASSWORD_DEFAULT);
$db->prepare('INSERT INTO auth_credentials (user_id,login_name,password_hash) VALUES (21,?,?),(22,?,?),(23,?,?)')
    ->execute(['http_consumer_21',$hashC,'http_merchant_22',$hashM,'http_admin_23',$hashA]);

$adminRole=$db->query("SELECT id FROM roles WHERE scope='platform' AND code='platform-admin'")->fetchColumn();
$ownerRole=$db->query("SELECT id FROM roles WHERE scope='merchant' AND code='merchant-owner'")->fetchColumn();
if ($adminRole===false||$ownerRole===false) {
    throw new RuntimeException('ROLE_MISSING');
}
$db->prepare('INSERT INTO user_roles (user_id,role_id) VALUES (23,?)')->execute([$adminRole]);
$db->prepare('INSERT INTO merchant_members (merchant_id,user_id,role_id) VALUES (21,22,?)')->execute([$ownerRole]);

file_put_contents($out, json_encode([
    'consumer_login'=>'http_consumer_21',
    'consumer_password'=>$passConsumer,
    'merchant_login'=>'http_merchant_22',
    'merchant_password'=>$passMerchant,
    'merchant_public_id'=>'m-http-21',
    'admin_login'=>'http_admin_23',
    'admin_password'=>$passAdmin,
    'merchant_id'=>'21',
    'campaign_id'=>'',
    'user_id'=>'21',
    'media_path'=>$media['path'],
    'media_hash'=>$media['hash'],
    'media_mime'=>$media['mime'],
    'media_name'=>$media['filename']
], JSON_UNESCAPED_SLASHES));
chmod($out,0600);
echo "SEEDED\n";
