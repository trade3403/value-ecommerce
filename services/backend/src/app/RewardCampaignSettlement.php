<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignWatch.php';
require_once __DIR__.'/RewardCampaignFundingTransaction.php';
require_once __DIR__.'/RewardCampaignDraft.php';
require_once __DIR__.'/RewardCampaignPolicy.php';
require_once __DIR__.'/ContributionLedger.php';
require_once __DIR__.'/RewardCampaignStats.php';
require_once __DIR__.'/RewardCampaignLifecycle.php';
require_once __DIR__.'/RewardCampaignLock.php';
require_once __DIR__.'/RewardCampaignAmount.php';

final class RewardCampaignSettlement
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function claim(
        PDO $db,int $uid,string $authToken,
        string $sessionKey,string $playbackToken
    ):array {
        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$uid,$authToken,
                $sessionKey,$playbackToken
            ) {
                RewardCampaignLock::user($db,$uid);

                $preview=self::q(
                    $db,
                    "SELECT
                        CAST(merchant_id AS CHAR)
                            AS merchant_id,
                        CAST(campaign_id AS CHAR)
                            AS campaign_id
                     FROM reward_campaign_watch_sessions
                     WHERE user_id=? AND session_key=?",
                    [$uid,$sessionKey]
                )->fetch(PDO::FETCH_ASSOC);

                if (!$preview) {
                    throw new DomainException('NOT_FOUND');
                }

                RewardCampaignLock::campaign(
                    $db,$preview['merchant_id'],
                    $preview['campaign_id']
                );

                $row=RewardCampaignLock::sessionByKey(
                    $db,$uid,$sessionKey
                );

                if (
                    !hash_equals(
                        $row['auth_token_hash'],
                        hash('sha256',$authToken)
                    )
                    ||!hash_equals(
                        $row['playback_token_hash'],
                        hash('sha256',$playbackToken)
                    )
                ) {
                    throw new DomainException('FORBIDDEN');
                }

                if ($row['state']==='claimed') {
                    $claim=self::q(
                        $db,
                        "SELECT
                            CAST(id AS CHAR) AS claim_id,
                            CAST(reward_units AS CHAR)
                                AS reward_units,
                            CAST(contribution_entry_id AS CHAR)
                                AS contribution_entry_id
                         FROM reward_campaign_claims
                         WHERE session_id=?",
                        [$row['id']]
                    )->fetch(PDO::FETCH_ASSOC);

                    return array_merge(
                        $claim,
                        [
                            'credited'=>true,
                            'replayed'=>true,
                            'source'=>'merchant_campaign'
                        ]
                    );
                }

                if (
                    (bool)$row['expired']
                    ||$row['state']==='expired'
                ) {
                    throw new DomainException(
                        'SESSION_EXPIRED'
                    );
                }

                if ($row['state']==='cancelled') {
                    throw new DomainException(
                        'SESSION_CLOSED'
                    );
                }

                if (
                    $row['state']!=='ready'
                    ||(int)$row['valid_watch_ms']
                        <(int)$row['min_watch_seconds']*1000
                ) {
                    throw new DomainException(
                        'WATCH_TOO_SHORT'
                    );
                }

                if ($row['media_accessed_at']===null) {
                    throw new DomainException(
                        'MEDIA_ACCESS_REQUIRED'
                    );
                }

                $current=RewardCampaignDraft::read(
                    $db,$row['merchant_id'],$row['campaign_id']
                );

                RewardCampaignLifecycle::assertClaimable(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],$current,
                    $row['reservation_key']
                );

                $today=(int)self::q(
                    $db,
                    "SELECT COUNT(*)
                     FROM reward_campaign_claims
                     WHERE user_id=?
                       AND campaign_id=?
                       AND created_at>=?
                       AND created_at<?",
                    [
                        $uid,
                        $row['campaign_id'],
                        BeijingTime::utcStartOfDay(BeijingTime::today()),
                        BeijingTime::utcStartOfNextDay(BeijingTime::today())
                    ]
                )->fetchColumn();

                if (
                    $today
                    >=(int)$current['config']['daily_claim_limit']
                ) {
                    throw new DomainException(
                        'DAILY_CLAIM_LIMIT'
                    );
                }

                if (
                    !$current['config']['repeat_reward_enabled']
                    &&$today>0
                ) {
                    throw new DomainException(
                        'REPEAT_REWARD_DISABLED'
                    );
                }

                $settled=RewardCampaignFundingTransaction::settleWithin(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],
                    $row['reservation_key'],
                    'consumed'
                );

                $eventKey='rc-claim-'.$row['id'];
                $reward=RewardCampaignAmount::fromDatabase(
                    $row['reward_units']
                );

                ContributionLedger::postWithinTransaction(
                    $db,'user',$uid,$uid,$eventKey,$reward
                );

                $entryId=self::q(
                    $db,
                    'SELECT CAST(e.id AS CHAR)
                     FROM contribution_entries e
                     JOIN contribution_accounts a
                       ON a.id=e.account_id
                     WHERE a.user_id=? AND e.event_key=?',
                    [$uid,$eventKey]
                )->fetchColumn();

                if ($entryId===false) {
                    throw new RuntimeException(
                        'LEDGER_ENTRY_MISSING'
                    );
                }

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_claims
                     (
                        session_id,user_id,merchant_id,
                        campaign_id,reservation_id,hold_id,
                        contribution_entry_id,reward_units
                     )
                     VALUES (?,?,?,?,?,?,?,?)',
                    [
                        $row['id'],$uid,$row['merchant_id'],
                        $row['campaign_id'],
                        $row['reservation_id'],
                        $settled['hold']['id'],
                        $entryId,
                        $row['reward_units']
                    ]
                );

                $claimId=(string)$db->lastInsertId();

                self::q(
                    $db,
                    "UPDATE reward_campaign_watch_sessions
                     SET state='claimed',claim_id=?,
                         updated_at=UTC_TIMESTAMP(3)
                     WHERE id=?",
                    [$claimId,$row['id']]
                );

                RewardCampaignStats::recordWithin(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],(string)$uid,
                    $row['id'],'claim','claim:'.$row['id']
                );

                return [
                    'credited'=>true,
                    'replayed'=>false,
                    'claim_id'=>$claimId,
                    'reward_units'=>(string)$row['reward_units'],
                    'contribution_entry_id'=>(string)$entryId,
                    'source'=>'merchant_campaign'
                ];
            }
        );
    }
}
