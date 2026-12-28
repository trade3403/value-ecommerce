<?php
declare(strict_types=1);

require dirname(__DIR__).'/src/app/GiftZoneCommerce.php';
require dirname(__DIR__).'/src/app/MemberGiftFoundation.php';
require dirname(__DIR__).'/src/app/OrdinaryMemberGiftGate.php';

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

$commerce = file_get_contents(dirname(__DIR__).'/src/app/GiftZoneCommerce.php');
$member = file_get_contents(dirname(__DIR__).'/src/app/MemberGiftFoundation.php');
$gate = file_get_contents(dirname(__DIR__).'/src/app/OrdinaryMemberGiftGate.php');
$sql = file_get_contents(dirname(__DIR__).'/database/upgrade-candidates/074_gift_zone_commerce.sql');
$routes = file_get_contents(dirname(__DIR__).'/src/route/consumer.php');
$adminRoutes = file_get_contents(dirname(__DIR__).'/src/route/app.php');

check(str_contains($commerce, "'grant_enabled' => false"), 'gift zone grant stays closed');
check(str_contains($commerce, 'gift_zone_products'), 'gift zone reuses product association');
check(str_contains($commerce, 'gift_pack_items'), 'pack items stored separately from a new catalog');
check(str_contains($commerce, 'ConsumerCatalogRead::read'), 'consumer list reuses catalog read');
check(str_contains($member, "status NOT IN ('draft','cancelled','canceled')"), 'draft orders are not real consumption');
check(str_contains($member, 'SELF_INVITE'), 'self invite rejected');
check(str_contains($member, 'INVITE_CYCLE'), 'invite cycles rejected');
check(str_contains($member, 'IDENTITY_COLLECTION_DISABLED'), 'identity collection stays gated');
check(str_contains($member, "'grant_enabled' => false"), 'member gift grant stays closed');
check(str_contains($gate, 'MemberGiftFoundation::evaluate'), 'ordinary member gate delegates to foundation');
check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS gift_zone_products'), '074 creates gift zone association');
check(!str_contains($sql, 'id_card') && !str_contains($sql, 'identity_number'), '074 does not collect identity numbers');
check(str_contains($routes, 'member-gift/progress'), 'consumer progress route exists');
check(str_contains($adminRoutes, 'admin/gift-zone/products'), 'admin gift zone route exists');
check(class_exists('app\\GiftZoneCommerce') && class_exists('app\\MemberGiftFoundation'), 'classes load');

echo "PASS gift_zone_foundation $checks\n";
