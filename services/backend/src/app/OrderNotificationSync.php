<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use LogicException;

/**
 * Project committed order events into the buyer's notification inbox.
 * No order, inventory, payment or refund state changes.
 */
final class OrderNotificationSync
{
    private static function q(
        PDO $db,
        string $sql,
        array $args = []
    ): \PDOStatement {
        $q = $db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    public static function sync(PDO $db, string $buyer): int
    {
        if (!$db->inTransaction()) {
            throw new LogicException('Transaction required');
        }

        if (self::q(
            $db,
            'SELECT id FROM users WHERE id=? AND status=1 FOR UPDATE',
            [$buyer]
        )->fetchColumn() === false) {
            throw new DomainException('FORBIDDEN');
        }

        $orderSql = "
            SELECT
                CAST(e.id AS CHAR) AS event_id,
                o.public_id AS order_public_id,
                e.event_key,
                e.to_status AS target_state,
                e.created_at,
                COALESCE(e.actor_user_id,o.buyer_id) AS publisher_id,
                SHA2(CONCAT('order-event-v1:',e.id),256) AS source_key
            FROM orders o
            JOIN order_status_events e
              ON e.merchant_id=o.merchant_id
             AND e.order_id=o.id
            LEFT JOIN app_notifications n
              ON n.source_event_key=
                 SHA2(CONCAT('order-event-v1:',e.id),256)
            WHERE o.buyer_id=?
              AND n.id IS NULL
              AND (
                  (e.event_key='draft-created' AND e.to_status='draft')
                  OR (e.event_key IN (
                    'payment-local-verified','payment-verified'
                  ) AND e.to_status='paid')
                  OR (e.event_key='fulfillment-shipped'
                    AND e.to_status='shipped')
                  OR (e.event_key='fulfillment-received'
                    AND e.to_status='received')
                  OR e.to_status='cancelled'
              )
            ORDER BY e.id ASC
            LIMIT 100";

        $refundSql = "
            SELECT
                CAST(e.id AS CHAR) AS event_id,
                o.public_id AS order_public_id,
                e.event_kind AS event_key,
                e.to_state AS target_state,
                e.created_at,
                e.actor_user_id AS publisher_id,
                SHA2(CONCAT('refund-event-v1:',e.id),256) AS source_key
            FROM orders o
            JOIN refund_request_events e
              ON e.merchant_id=o.merchant_id
             AND e.order_id=o.id
            LEFT JOIN app_notifications n
              ON n.source_event_key=
                 SHA2(CONCAT('refund-event-v1:',e.id),256)
            WHERE o.buyer_id=?
              AND n.id IS NULL
              AND (
                (e.event_kind='submit' AND e.to_state='submitted')
                OR (e.event_kind='review'
                    AND e.to_state IN ('approved','rejected'))
                OR (e.event_kind='withdraw'
                    AND e.to_state='withdrawn')
                OR (e.event_kind='apply_observed'
                    AND e.to_state='verified_refunded')
              )
            ORDER BY e.id ASC
            LIMIT 100";

        $orders = self::q(
            $db, $orderSql, [$buyer]
        )->fetchAll(PDO::FETCH_ASSOC);

        $refunds = self::q(
            $db, $refundSql, [$buyer]
        )->fetchAll(PDO::FETCH_ASSOC);

        $count = 0;

        foreach ($orders as $row) {
            $title = match ($row['event_key']) {
                'draft-created' => '订单提交成功',
                'payment-local-verified' => '本地测试支付成功',
                'payment-verified' => '订单支付成功',
                'fulfillment-shipped' => '您的订单已发货',
                'fulfillment-received' => '订单已确认收货',
                default => $row['target_state'] === 'cancelled'
                    ? '订单已取消' : null,
            };

            if ($title === null) continue;

            $body = $title.'。请查看订单详情了解最新状态。';

            if ($row['event_key'] === 'payment-local-verified') {
                $body = '本地测试支付已完成，不代表真实资金扣款。';
            }

            self::insert($db,$buyer,$row,$title,$body);
            $count++;
        }

        foreach ($refunds as $row) {
            $title = match ($row['target_state']) {
                'submitted' => '售后申请已提交',
                'approved' => '售后审核通过',
                'rejected' => '售后审核未通过',
                'withdrawn' => '售后申请已撤回',
                'verified_refunded' => '退款结果已核验',
                default => null,
            };

            if ($title === null) continue;

            $body = $title.'。请查看订单及售后详情。';

            if ($row['target_state'] === 'approved') {
                $body = '售后申请审核通过，不代表退款已经到账。';
            }

            self::insert($db,$buyer,$row,$title,$body);
            $count++;
        }

        return $count;
    }

    private static function insert(
        PDO $db,
        string $buyer,
        array $row,
        string $title,
        string $body
    ): void {
        $key = (string)$row['source_key'];

        if (!preg_match('/^[a-f0-9]{64}$/D',$key)) {
            throw new LogicException('Invalid event key');
        }

        $public = substr($key,0,32);

        self::q($db,"
            INSERT INTO app_notifications(
                public_id,
                publisher_user_id,
                publish_key,
                title,
                body_text,
                published_at,
                category,
                order_public_id,
                source_event_key
            ) VALUES(?,?,?,?,?,?,'order',?,?)
        ",[
            $public,
            $row['publisher_id'],
            'order_notice_'.$key,
            $title,
            $body,
            $row['created_at'],
            $row['order_public_id'],
            $key
        ]);

        $id = $db->lastInsertId();

        self::q($db,"
            INSERT INTO app_notification_inbox(
                user_id,notification_id,received_at
            ) VALUES(?,?,?)
        ",[
            $buyer,
            $id,
            $row['created_at']
        ]);
    }
}
