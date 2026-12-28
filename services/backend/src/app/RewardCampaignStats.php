<?php
declare(strict_types=1);

namespace app;

use PDO;

final class RewardCampaignStats
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function recordWithin(
        PDO $db,string $merchant,string $campaign,
        ?string $user,?string $session,string $kind,
        ?string $eventKey=null
    ):void {
        if ($eventKey!==null) {
            $existing=self::q(
                $db,
                'SELECT id FROM reward_campaign_stat_events
                 WHERE event_key=?',
                [$eventKey]
            )->fetchColumn();

            if ($existing!==false) {
                return;
            }
        }

        try {
            self::q(
                $db,
                'INSERT INTO reward_campaign_stat_events
                 (
                    merchant_id,campaign_id,user_id,
                    session_id,event_kind,event_key
                 )
                 VALUES (?,?,?,?,?,?)',
                [
                    $merchant,$campaign,$user,$session,
                    $kind,$eventKey
                ]
            );
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1]??0)!==1062) {
                throw $e;
            }
        }
    }

    public static function summary(
        PDO $db,?string $merchant,
        ?string $campaign,string $from,string $to,
        int $page,int $size
    ):array {
        $where=['1=1'];
        $args=[];

        if ($merchant!==null) {
            $where[]='c.merchant_id=?';
            $args[]=$merchant;
        }

        if ($campaign!==null) {
            $where[]='c.id=?';
            $args[]=$campaign;
        }

        $sqlWhere=implode(' AND ',$where);
        $offset=($page-1)*$size;

        $rows=self::q(
            $db,
            "SELECT
                CAST(c.merchant_id AS CHAR) AS merchant_id,
                CAST(c.id AS CHAR) AS campaign_id,
                c.campaign_name,c.state,
                CAST(v.total_budget_units AS CHAR)
                    AS total_budget_units,
                CAST(v.daily_budget_units AS CHAR)
                    AS daily_budget_units,
                CAST(v.reward_units AS CHAR) AS reward_units,
                v.budget_unit,v.funding_party,
                COALESCE(SUM(e.event_kind='budget_shortfall'),0)
                    AS budget_shortfalls,
                COALESCE(SUM(e.event_kind='funding_shortfall'),0)
                    AS funding_shortfalls,
                COALESCE(SUM(e.event_kind='impression'),0)
                    AS impressions,
                COALESCE(SUM(e.event_kind='play_start'),0)
                    AS play_sessions,
                COALESCE(SUM(e.event_kind='media_access'),0)
                    AS media_accesses,
                COALESCE(SUM(e.event_kind='valid_watch'),0)
                    AS valid_watches,
                COUNT(DISTINCT CASE
                    WHEN e.event_kind='valid_watch'
                    THEN e.user_id END) AS unique_watchers,
                COALESCE(SUM(e.event_kind='claim'),0) AS claims
             FROM reward_campaigns c
             JOIN reward_campaign_config_versions v
               ON v.merchant_id=c.merchant_id
              AND v.campaign_id=c.id
             JOIN (
                SELECT merchant_id,campaign_id,
                       MAX(revision) AS revision
                FROM reward_campaign_config_versions
                GROUP BY merchant_id,campaign_id
             ) latest
               ON latest.merchant_id=v.merchant_id
              AND latest.campaign_id=v.campaign_id
              AND latest.revision=v.revision
             LEFT JOIN reward_campaign_stat_events e
               ON e.merchant_id=c.merchant_id
              AND e.campaign_id=c.id
              AND e.created_at>=?
              AND e.created_at<?
             WHERE $sqlWhere
             GROUP BY c.merchant_id,c.id,c.campaign_name,c.state,
                      v.total_budget_units,v.daily_budget_units,
                      v.reward_units,v.budget_unit,v.funding_party
             ORDER BY c.id DESC
             LIMIT $size OFFSET $offset",
            array_merge([$from,$to],$args)
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $budget=self::q(
                $db,
                "SELECT
                    CAST(COALESCE(SUM(CASE WHEN state='consumed'
                        THEN amount ELSE 0 END),0) AS CHAR)
                        AS spent_budget,
                    CAST(COALESCE(SUM(CASE WHEN state='reserved'
                        THEN amount ELSE 0 END),0) AS CHAR)
                        AS reserved_budget
                 FROM reward_campaign_reservations
                 WHERE merchant_id=? AND campaign_id=?",
                [$row['merchant_id'],$row['campaign_id']]
            )->fetch(PDO::FETCH_ASSOC);

            $paid=self::q(
                $db,
                "SELECT
                    CAST(COALESCE(SUM(reward_units),0) AS CHAR)
                        AS paid_reward_units,
                    COUNT(*) AS paid_claims
                 FROM reward_campaign_claims
                 WHERE merchant_id=? AND campaign_id=?",
                [$row['merchant_id'],$row['campaign_id']]
            )->fetch(PDO::FETCH_ASSOC);

            $funding=self::q(
                $db,
                "SELECT
                    CAST(COALESCE(SUM(CASE WHEN h.state='consumed'
                        THEN h.amount ELSE 0 END),0) AS CHAR)
                        AS funding_spent,
                    CAST(COALESCE(SUM(CASE WHEN h.state='reserved'
                        THEN h.amount ELSE 0 END),0) AS CHAR)
                        AS funding_reserved
                 FROM reward_campaign_funding_holds h
                 JOIN reward_campaign_reservations r
                   ON r.id=h.reservation_id
                 WHERE r.merchant_id=? AND r.campaign_id=?",
                [$row['merchant_id'],$row['campaign_id']]
            )->fetch(PDO::FETCH_ASSOC);

            $spent=(int)$budget['spent_budget'];
            $reserved=(int)$budget['reserved_budget'];
            $total=(int)$row['total_budget_units'];

            $row['spent_budget']=$budget['spent_budget'];
            $row['reserved_budget']=$budget['reserved_budget'];
            $row['remaining_budget']=(string)max(
                0,$total-$spent-$reserved
            );
            $row['paid_reward_units']=$paid['paid_reward_units'];
            $row['paid_claims']=(string)$paid['paid_claims'];
            $row['funding_spent']=$funding['funding_spent'];
            $row['funding_reserved']=$funding['funding_reserved'];
            $row['budget_shortfalls']=(string)$row['budget_shortfalls'];
            $row['funding_shortfalls']=(string)$row['funding_shortfalls'];
            $row['impressions']=(string)$row['impressions'];
            $row['play_sessions']=(string)$row['play_sessions'];
            $row['media_accesses']=(string)$row['media_accesses'];
            $row['valid_watches']=(string)$row['valid_watches'];
            $row['unique_watchers']=(string)$row['unique_watchers'];
            $row['claims']=(string)$row['claims'];
        }
        unset($row);

        $total=(int)self::q(
            $db,
            "SELECT COUNT(*) FROM reward_campaigns c
             WHERE $sqlWhere",
            $args
        )->fetchColumn();

        return [
            'items'=>$rows,
            'page'=>$page,
            'page_size'=>$size,
            'total'=>$total
        ];
    }
}
