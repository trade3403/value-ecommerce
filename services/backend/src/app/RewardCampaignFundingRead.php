<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;

require_once __DIR__.'/RewardCampaignGates.php';

final class RewardCampaignFundingRead
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function accounts(
        PDO $db,?string $merchant,int $page,int $size
    ):array {
        $where='1=1';
        $args=[];

        if ($merchant!==null) {
            $where='a.merchant_id=?';
            $args[]=$merchant;
        }

        $total=(int)self::q(
            $db,
            "SELECT COUNT(*)
             FROM reward_campaign_funding_accounts a
             WHERE $where",
            $args
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT
                CAST(a.id AS CHAR) AS id,
                CAST(a.merchant_id AS CHAR) AS merchant_id,
                m.name AS merchant_name,
                a.owner_key,a.funding_party,a.budget_unit,
                CAST(a.funded_units AS CHAR) AS funded_units,
                CAST(a.available_units AS CHAR)
                    AS available_units,
                CAST(a.reserved_units AS CHAR)
                    AS reserved_units,
                CAST(a.spent_units AS CHAR) AS spent_units,
                a.updated_at
             FROM reward_campaign_funding_accounts a
             LEFT JOIN merchants m ON m.id=a.merchant_id
             WHERE $where
             ORDER BY a.id DESC
             LIMIT $size OFFSET ".(($page-1)*$size),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total,
            'posting_enabled'=>
                \app\RewardCampaignGates::postingAllowed($db)
        ];
    }

    public static function entries(
        PDO $db,string $accountId,
        ?string $merchant,int $page,int $size
    ):array {
        $account=self::q(
            $db,
            "SELECT CAST(id AS CHAR) AS id,
                    CAST(merchant_id AS CHAR) AS merchant_id
             FROM reward_campaign_funding_accounts
             WHERE id=?",
            [$accountId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$account) {
            throw new DomainException('NOT_FOUND');
        }

        if (
            $merchant!==null
            &&$account['merchant_id']!==$merchant
        ) {
            throw new DomainException('FORBIDDEN');
        }

        $total=(int)self::q(
            $db,
            'SELECT COUNT(*)
             FROM reward_campaign_funding_entries
             WHERE account_id=?',
            [$accountId]
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(hold_id AS CHAR) AS hold_id,
                event_type,
                CAST(amount AS CHAR) AS amount,
                CAST(available_after AS CHAR)
                    AS available_after,
                CAST(reserved_after AS CHAR)
                    AS reserved_after,
                CAST(spent_after AS CHAR) AS spent_after,
                created_at
             FROM reward_campaign_funding_entries
             WHERE account_id=?
             ORDER BY id DESC
             LIMIT $size OFFSET ".(($page-1)*$size),
            [$accountId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total
        ];
    }

    public static function credits(
        PDO $db,?string $merchant,int $page,int $size
    ):array {
        $where='1=1';
        $args=[];

        if ($merchant!==null) {
            $where='merchant_id=?';
            $args[]=$merchant;
        }

        $total=(int)self::q(
            $db,
            "SELECT COUNT(*)
             FROM reward_campaign_funding_credits
             WHERE $where",
            $args
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(account_id AS CHAR) AS account_id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                funding_party,budget_unit,
                CAST(amount AS CHAR) AS amount,
                source_kind,source_ref,evidence_note,
                state,review_reason,created_at,
                reviewed_at,posted_at
             FROM reward_campaign_funding_credits
             WHERE $where
             ORDER BY id DESC
             LIMIT $size OFFSET ".(($page-1)*$size),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total
        ];
    }

    public static function holds(
        PDO $db,?string $merchant,int $page,int $size
    ):array {
        $where='1=1';
        $args=[];

        if ($merchant!==null) {
            $where='r.merchant_id=?';
            $args[]=$merchant;
        }

        $total=(int)self::q(
            $db,
            "SELECT COUNT(*)
             FROM reward_campaign_funding_holds h
             JOIN reward_campaign_reservations r
               ON r.id=h.reservation_id
             WHERE $where",
            $args
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT
                CAST(h.id AS CHAR) AS id,
                CAST(h.account_id AS CHAR) AS account_id,
                CAST(h.reservation_id AS CHAR)
                    AS reservation_id,
                CAST(r.merchant_id AS CHAR) AS merchant_id,
                CAST(r.campaign_id AS CHAR) AS campaign_id,
                CAST(h.amount AS CHAR) AS amount,
                h.state,h.created_at,h.settled_at
             FROM reward_campaign_funding_holds h
             JOIN reward_campaign_reservations r
               ON r.id=h.reservation_id
             WHERE $where
             ORDER BY h.id DESC
             LIMIT $size OFFSET ".(($page-1)*$size),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total
        ];
    }
}
