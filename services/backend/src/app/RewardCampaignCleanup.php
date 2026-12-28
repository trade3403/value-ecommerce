<?php
declare(strict_types=1);

namespace app;

use PDO;

require_once __DIR__.'/RewardCampaignFundingTransaction.php';
require_once __DIR__.'/RewardCampaignLock.php';

final class RewardCampaignCleanup
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function releaseCampaignWithin(
        PDO $db,string $merchant,
        string $campaign,string $reason
    ):array {
        RewardCampaignLock::campaign(
            $db,$merchant,$campaign
        );
        RewardCampaignLock::campaignOpenSessions(
            $db,$merchant,$campaign
        );

        self::cancelOpenSessionsWithin(
            $db,$merchant,$campaign,$reason
        );

        return RewardCampaignFundingTransaction::releaseOpenWithin(
            $db,$merchant,$campaign,$reason
        );
    }

    public static function cancelOpenSessionsWithin(
        PDO $db,string $merchant,
        string $campaign,string $reason
    ):int {
        $st=self::q(
            $db,
            "UPDATE reward_campaign_watch_sessions
             SET state='cancelled',
                 updated_at=UTC_TIMESTAMP(3)
             WHERE merchant_id=?
               AND campaign_id=?
               AND state IN (
                    'created','watching','paused','ready'
               )",
            [$merchant,$campaign]
        );

        return $st->rowCount();
    }

    public static function expireSessionsForReservationsWithin(
        PDO $db,string $merchant,string $campaign
    ):int {
        $st=self::q(
            $db,
            "UPDATE reward_campaign_watch_sessions s
             JOIN reward_campaign_reservations r
               ON r.id=s.reservation_id
             SET s.state='expired',
                 s.updated_at=UTC_TIMESTAMP(3)
             WHERE s.merchant_id=?
               AND s.campaign_id=?
               AND r.budget_day<UTC_DATE()
               AND r.state='reserved'
               AND s.state IN (
                    'created','watching','paused','ready'
               )",
            [$merchant,$campaign]
        );

        return $st->rowCount();
    }

    public static function runDue(PDO $db):array
    {
        $expired=self::q(
            $db,
            "SELECT DISTINCT
                CAST(merchant_id AS CHAR) AS merchant_id,
                CAST(campaign_id AS CHAR) AS campaign_id
             FROM reward_campaign_reservations
             WHERE state='reserved'
               AND budget_day<UTC_DATE()"
        )->fetchAll(PDO::FETCH_ASSOC);

        $released=0;
        $errors=0;

        foreach ($expired as $row) {
            try {
                $result=RewardCampaignFundingTransaction::run(
                    $db,
                    function() use ($db,$row) {
                        RewardCampaignLock::campaign(
                            $db,$row['merchant_id'],
                            $row['campaign_id']
                        );
                        RewardCampaignLock::campaignOpenSessions(
                            $db,$row['merchant_id'],
                            $row['campaign_id']
                        );
                        self::expireSessionsForReservationsWithin(
                            $db,$row['merchant_id'],
                            $row['campaign_id']
                        );
                        return RewardCampaignFundingTransaction::releaseExpiredWithin(
                            $db,$row['merchant_id'],
                            $row['campaign_id']
                        );
                    }
                );
                $released+=(int)$result['released'];
            } catch (\Throwable $e) {
                $errors++;
                self::record(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],null,null,
                    'CROSS_DAY_RELEASE_FAILED',
                    $e->getMessage()
                );
            }
        }

        $timeouts=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(user_id AS CHAR) AS user_id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                CAST(campaign_id AS CHAR) AS campaign_id,
                reservation_key
             FROM reward_campaign_watch_sessions
             WHERE state IN (
                    'created','watching','paused','ready'
               )
               AND expires_at<=UTC_TIMESTAMP(3)"
        )->fetchAll(PDO::FETCH_ASSOC);

        $timedOut=0;

        foreach ($timeouts as $row) {
            try {
                RewardCampaignFundingTransaction::run(
                    $db,
                    function() use ($db,$row) {
                        RewardCampaignLock::user(
                            $db,(int)$row['user_id']
                        );
                        RewardCampaignLock::campaign(
                            $db,$row['merchant_id'],
                            $row['campaign_id']
                        );

                        $locked=self::q(
                            $db,
                            "SELECT state,reservation_key
                             FROM reward_campaign_watch_sessions
                             WHERE id=?
                             FOR UPDATE",
                            [$row['id']]
                        )->fetch(\PDO::FETCH_ASSOC);

                        if (
                            !$locked
                            ||!in_array(
                                $locked['state'],
                                [
                                    'created','watching',
                                    'paused','ready'
                                ],
                                true
                            )
                        ) {
                            return;
                        }

                        self::q(
                            $db,
                            "UPDATE reward_campaign_watch_sessions
                             SET state='expired',
                                 updated_at=UTC_TIMESTAMP(3)
                             WHERE id=?",
                            [$row['id']]
                        );

                        RewardCampaignFundingTransaction::settleWithin(
                            $db,$row['merchant_id'],
                            $row['campaign_id'],
                            $locked['reservation_key'],
                            'released'
                        );
                    }
                );
                $timedOut++;
            } catch (\Throwable $e) {
                $errors++;
                self::record(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],null,$row['id'],
                    'SESSION_TIMEOUT_RELEASE_FAILED',
                    $e->getMessage()
                );
            }
        }

        return [
            'cross_day_released'=>$released,
            'sessions_timed_out'=>$timedOut,
            'errors'=>$errors
        ];
    }

    public static function record(
        PDO $db,?string $merchant,?string $campaign,
        ?string $reservation,?string $session,
        string $code,string $detail
    ):void {
        self::q(
            $db,
            'INSERT INTO reward_campaign_ops_exceptions
             (
                merchant_id,campaign_id,reservation_id,
                session_id,exception_code,detail
             )
             VALUES (?,?,?,?,?,?)',
            [
                $merchant,$campaign,$reservation,
                $session,$code,substr($detail,0,500)
            ]
        );
    }
}
