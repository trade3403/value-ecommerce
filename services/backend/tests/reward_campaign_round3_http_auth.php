<?php
declare(strict_types=1);

require_once __DIR__.'/reward_campaign_round3_bootstrap.php';

$testDb=getenv('TEST_DB');
$prodDb=getenv('VALUE_DB_NAME');
ve_assert_test_db($testDb,$prodDb);
$base=getenv('HTTP_BASE');
$seed=json_decode(file_get_contents(getenv('SEED_OUT')),true);
$session=getenv('OPEN_SESSION');
$db=ve_pdo($testDb);

function http_get(string $url):array {
    $ctx=stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>10]]);
    $body=file_get_contents($url,false,$ctx);
    $status=0;
    if (isset($http_response_header[0])&&preg_match('/\s(\d{3})\s/',$http_response_header[0],$m)) {
        $status=(int)$m[1];
    }
    return [$status,$body];
}

$count=0;
function check(bool $ok,string $label):void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    $count++;
    echo 'PASS: '.$label.PHP_EOL;
}

$row=$db->prepare('SELECT playback_token_hash,media_accessed_at FROM reward_campaign_watch_sessions WHERE session_key=?');
$row->execute([$session]);
$sess=$row->fetch();
check($sess!==false,'open session exists after logout test');
check($sess['media_accessed_at']===null,'logout playback did not mark media');

$tokenHash=$db->query("SELECT auth_token_hash FROM reward_campaign_watch_sessions WHERE session_key=".$db->quote($session))->fetchColumn();
$db->prepare('UPDATE auth_sessions SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR) WHERE token_hash=?')->execute([$tokenHash]);
// Need raw token? We only have hash. Start a fresh login+start via HTTP in python instead.
echo "AUTH_PARTIAL $count\n";
