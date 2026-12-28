<?php
declare(strict_types=1);

namespace app;

use PDO;

/** Read immutable gift composition within an authorized order scope. */
final class OrderGiftSnapshotRead
{
    public static function attach(
        PDO $db,
        string $merchantId,
        string $orderId,
        array $items
    ): array {
        if (!$items) return $items;

        $ready=$db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME='order_gift_snapshots'"
        )->fetchColumn();

        if ((int)$ready!==1) return $items;

        $q=$db->prepare(
            'SELECT CAST(gift_sku_id AS CHAR) AS sku_id,
                    gift_quantity,composition_json
             FROM order_gift_snapshots
             WHERE merchant_id=CAST(? AS UNSIGNED)
               AND order_id=CAST(? AS UNSIGNED)
             ORDER BY gift_sku_id'
        );

        $q->execute([$merchantId,$orderId]);

        $map=[];

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pack=json_decode(
                $row['composition_json'],
                true,512,JSON_THROW_ON_ERROR
            );

            if (!is_array($pack) || !array_is_list($pack)) {
                throw new \RuntimeException('Invalid gift snapshot');
            }

            $map[$row['sku_id']]=[
                'gift_quantity'=>(int)$row['gift_quantity'],
                'items'=>$pack
            ];
        }

        foreach ($items as &$item) {
            $sku=(string)($item['sku_id'] ?? '');

            if (isset($map[$sku])) {
                $item['gift_snapshot']=$map[$sku];
            }
        }

        unset($item);

        return $items;
    }
}
