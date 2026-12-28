<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/app/GiftZoneCommerce.php';
require dirname(__DIR__).'/src/app/MemberGiftFoundation.php';

use app\GiftZoneCommerce;
use app\MemberGiftFoundation;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$host = getenv('VALUE_DB_HOST') ?: 'localhost';
$name = getenv('VALUE_DB_NAME') ?: '';
$user = getenv('VALUE_DB_USER') ?: '';
$pass = getenv('VALUE_DB_PASSWORD');
$sock = getenv('VALUE_DB_SOCKET') ?: '';
if ($name === '' || $user === '' || $pass === false) {
    fwrite(STDERR, "DB env required\n");
    exit(1);
}
$dsn = $sock !== ''
    ? "mysql:unix_socket={$sock};dbname={$name};charset=utf8mb4"
    : "mysql:host={$host};dbname={$name};charset=utf8mb4";
if ($sock !== '' && is_string(getenv('DB_ROOT_PASSWORD')) && getenv('DB_ROOT_PASSWORD') !== '') {
    $user = 'root';
    $pass = getenv('DB_ROOT_PASSWORD');
}
$db = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("SET time_zone='+00:00'");

$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('Failed: '.$label);
    }
    $checks++;
    echo "PASS $label\n";
}

check(GiftZoneCommerce::schemaReady($db), 'gift zone schema ready');
check(MemberGiftFoundation::schemaReady($db), 'member gift schema ready');
$reward = GiftZoneCommerce::rewardConfig($db);
check($reward['grant_enabled'] === false, 'gift zone grant closed');
$cfg = MemberGiftFoundation::config($db);
check($cfg['grant_enabled'] === false && $cfg['enabled'] === false, 'member gift grant closed');

$actor = (int)$db->query("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE r.code='platform-admin' LIMIT 1")->fetchColumn();
check($actor > 0, 'platform admin actor exists');
$product = $db->query("SELECT CAST(p.id AS CHAR) AS id FROM products p JOIN merchants m ON m.id=p.merchant_id WHERE p.status=1 AND BINARY p.review_status='approved' AND p.published_at IS NOT NULL AND p.archived_at IS NULL AND m.status=1 ORDER BY p.id DESC LIMIT 1")->fetch();
check(is_array($product), 'published catalog product exists');
$productId = (string)$product['id'];
$sku = $db->query('SELECT CAST(id AS CHAR) AS id FROM product_skus WHERE product_id=CAST('.$db->quote($productId).' AS UNSIGNED) AND archived_at IS NULL ORDER BY id LIMIT 1')->fetch();
check(is_array($sku), 'component sku exists');

$beforeListed = (int)$db->query('SELECT COUNT(*) FROM gift_zone_products WHERE listed=1')->fetchColumn();
GiftZoneCommerce::saveAssociation($db, $actor, $productId, 1, 0);
GiftZoneCommerce::savePackItems($db, $actor, $productId, [['sku_id' => $sku['id'], 'quantity' => 2]]);
$list = GiftZoneCommerce::listConsumer($db, 1, 10);
check(($list['query_ok'] ?? false) === true, 'consumer gift list ok');
$found = false;
foreach ($list['items'] as $item) {
    if ((string)$item['id'] === $productId) {
        $found = true;
        check(($item['kind'] ?? '') === 'gift_product', 'listed item is gift product');
        check(($item['claim_enabled'] ?? true) === false, 'gift product claim closed');
        check(($item['pack_items'][0]['quantity'] ?? '') === '2', 'pack quantity returned');
    }
}
check($found, 'listed gift product appears in consumer list');
$detail = GiftZoneCommerce::consumerDetail($db, $productId);
check(is_array($detail) && ($detail['kind'] ?? '') === 'gift_product', 'consumer gift detail reuses catalog');
check(isset($detail['skus']) && is_array($detail['skus']), 'gift detail includes skus');
check(($detail['reward']['grant_enabled'] ?? true) === false, 'detail reward grant closed');

$uuid = static function (): string {
    $h = bin2hex(random_bytes(16));
    return substr($h, 0, 8).'-'.substr($h, 8, 4).'-4'.substr($h, 13, 3).'-8'.substr($h, 17, 3).'-'.substr($h, 20, 12);
};
$suffix = bin2hex(random_bytes(4));
$db->prepare('INSERT INTO users (public_id, nickname) VALUES (?,?)')->execute([$uuid(), 'gz-a-'.$suffix]);
$a = (int)$db->lastInsertId();
$db->prepare('INSERT INTO users (public_id, nickname) VALUES (?,?)')->execute([$uuid(), 'gz-b-'.$suffix]);
$b = (int)$db->lastInsertId();
$db->prepare('INSERT INTO users (public_id, nickname) VALUES (?,?)')->execute([$uuid(), 'gz-c-'.$suffix]);
$c = (int)$db->lastInsertId();

try {
    $codeA = MemberGiftFoundation::ensureInviteCode($db, $a);
    $codeB = MemberGiftFoundation::ensureInviteCode($db, $b);
    check($codeA !== '' && $codeA !== $codeB, 'invite codes issued');
    try {
        MemberGiftFoundation::bindInvite($db, $a, $codeA);
        check(false, 'self invite should fail');
    } catch (DomainException $e) {
        check($e->getMessage() === 'SELF_INVITE', 'self invite rejected');
    }
    MemberGiftFoundation::bindInvite($db, $b, $codeA);
    try {
        MemberGiftFoundation::bindInvite($db, $a, $codeB);
        check(false, 'cycle should fail');
    } catch (DomainException $e) {
        check($e->getMessage() === 'INVITE_CYCLE', 'invite cycle rejected');
    }
    try {
        MemberGiftFoundation::bindInvite($db, $b, $codeA);
        check(true, 'repeat bind to same inviter is idempotent');
    } catch (DomainException $e) {
        check(false, 'repeat bind should be idempotent');
    }
    $share = MemberGiftFoundation::consumingInviteeCount($db, $a);
    check($share['invitee_count'] === 1 && $share['consuming_invitee_count'] === 0, 'invite register is not consumption');
    check(MemberGiftFoundation::realConsumptionCount($db, $b) === 0, 'new invitee has no real consumption');
    $eval = MemberGiftFoundation::evaluate($db, $a);
    check($eval['grant_enabled'] === false && $eval['eligible'] === false, 'eligibility never grants');
    check($eval['conditions']['share_three_consumers']['target'] === 3, 'share target is 3');
    try {
        MemberGiftFoundation::applyIdentity($db, $a);
        check(false, 'identity apply should stay gated');
    } catch (DomainException $e) {
        check($e->getMessage() === 'IDENTITY_COLLECTION_DISABLED', 'identity collection gated');
    }
    MemberGiftFoundation::reviewIdentity($db, $actor, $a, 'verified', 'isolated preview');
    $identity = MemberGiftFoundation::identityStatus($db, $a);
    check($identity['verified'] === true && $identity['collection_enabled'] === false, 'identity status can be reviewed without collecting id numbers');
    $draftOnly = (int)$db->query("SELECT COUNT(*) FROM orders WHERE buyer_id={$b} AND status='draft'")->fetchColumn();
    check($draftOnly === 0, 'isolated invitee has no draft orders counted later');
} finally {
    $db->exec('DELETE FROM identity_verifications WHERE user_id IN ('.$a.','.$b.','.$c.')');
    $db->exec('DELETE FROM referral_bindings WHERE invitee_user_id IN ('.$a.','.$b.','.$c.') OR inviter_user_id IN ('.$a.','.$b.','.$c.')');
    $db->exec('DELETE FROM invite_codes WHERE user_id IN ('.$a.','.$b.','.$c.')');
    $db->exec('DELETE FROM users WHERE id IN ('.$a.','.$b.','.$c.')');
    GiftZoneCommerce::saveAssociation($db, $actor, $productId, 0, 0);
}

$after = GiftZoneCommerce::listConsumer($db, 1, 10);
$still = false;
foreach ($after['items'] as $item) {
    if ((string)$item['id'] === $productId) {
        $still = true;
    }
}
check($still === false, 'temporary gift listing removed after test');
check((int)$db->query("SELECT COUNT(*) FROM gift_packages WHERE state='published'")->fetchColumn() === 0, 'archived digital gifts stay unpublished');
check((int)$db->query('SELECT COUNT(*) FROM gift_claims')->fetchColumn() === 7, 'historical gift claims unchanged');
check($beforeListed === (int)$db->query('SELECT COUNT(*) FROM gift_zone_products WHERE listed=1')->fetchColumn(), 'listed gift count restored');

echo "PASS gift_zone_preview $checks\n";
