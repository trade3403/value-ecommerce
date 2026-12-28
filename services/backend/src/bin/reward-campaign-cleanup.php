<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {
    exit(1);
}

require_once dirname(__DIR__).'/app/RewardCampaignCleanup.php';

$host=getenv('VALUE_DB_HOST');
$name=getenv('VALUE_DB_NAME');
$user=getenv('VALUE_DB_USER');
$pass=getenv('VALUE_DB_PASSWORD');
$port=getenv('VALUE_DB_PORT')?:'3306';

if (!$host||!$name||!$user||$pass===false||$pass==='') {
    fwrite(STDERR,"database unavailable\n");
    exit(1);
}

$db=new PDO(
    "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
    $user,$pass,
    [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]
);
$db->exec("SET time_zone='+00:00'");

$result=app\RewardCampaignCleanup::runDue($db);
echo json_encode($result,JSON_UNESCAPED_SLASHES),"\n";
