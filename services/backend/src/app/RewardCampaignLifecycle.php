<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignDraft.php';
require_once __DIR__.'/RewardCampaignPolicy.php';
require_once __DIR__.'/RewardCampaignReview.php';
require_once __DIR__.'/RewardCampaignFunding.php';
require_once __DIR__.'/RewardCampaignFundingTransaction.php';
require_once __DIR__.'/MerchantRewardMedia.php';
require_once __DIR__.'/RewardCampaignCleanup.php';
require_once __DIR__.'/RewardCampaignFundingCredit.php';
require_once __DIR__.'/RewardCampaignBudget.php';
require_once __DIR__.'/RewardCampaignLock.php';
require_once __DIR__.'/RewardCampaignAmount.php';
require_once __DIR__.'/RewardCampaignReservation.php';
require_once __DIR__.'/RewardCampaignGates.php';

final class RewardCampaignLifecycle
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function deliveryEnabled():bool
    {
        return RewardCampaignGates::deliveryFlagOn();
    }

    public static function deliveryAllowed(PDO $db):bool
    {
        return RewardCampaignGates::deliveryAllowed($db);
    }

    public static function change(
        PDO $db,string $merchant,string $campaign,
        string $actor,string $action,string $requestKey,
        ?string $reason=null
    ):array {
        if (!preg_match(
            '/\A[a-z0-9_-]{1,80}\z/D',$requestKey
        )) {
            throw new InvalidArgumentException(
                'INVALID_KEY'
            );
        }

        $map=[
            'start'=>['approved','active'],
            'pause'=>['active','paused'],
            'resume'=>['paused','active'],
            'stop'=>null
        ];

        if (!array_key_exists($action,$map)) {
            throw new InvalidArgumentException(
                'INVALID_LIFECYCLE_ACTION'
            );
        }

        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$merchant,$campaign,$actor,
                $action,$requestKey,$reason,$map
            ) {
                RewardCampaignLock::campaign(
                    $db,$merchant,$campaign
                );

                $existing=self::q(
                    $db,
                    "SELECT
                        CAST(campaign_id AS CHAR) AS campaign_id,
                        action,from_state,to_state,reason
                     FROM reward_campaign_lifecycle_events
                     WHERE merchant_id=? AND request_key=?
                     FOR UPDATE",
                    [$merchant,$requestKey]
                )->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    if (
                        $existing['campaign_id']!==$campaign
                        ||$existing['action']!==$action
                        ||(string)($existing['reason']??'')
                            !==(string)($reason??'')
                    ) {
                        throw new DomainException(
                            'IDEMPOTENCY_CONFLICT'
                        );
                    }

                    return [
                        'state'=>$existing['to_state'],
                        'replayed'=>true
                    ];
                }

                $current=RewardCampaignDraft::read(
                    $db,$merchant,$campaign
                );

                $from=$current['state'];
                $to=$action==='stop'?'stopped':$map[$action][1];

                if ($action==='stop') {
                    if (!in_array(
                        $from,
                        ['approved','active','paused'],
                        true
                    )) {
                        throw new DomainException(
                            'INVALID_CAMPAIGN_STATE'
                        );
                    }
                } elseif ($from!==$map[$action][0]) {
                    throw new DomainException(
                        'INVALID_CAMPAIGN_STATE'
                    );
                }

                if (in_array($action,['start','resume'],true)) {
                    self::assertStartable(
                        $db,$merchant,$campaign,$current
                    );
                }

                $st=self::q(
                    $db,
                    'UPDATE reward_campaigns
                     SET state=?,updated_at=UTC_TIMESTAMP(3)
                     WHERE merchant_id=? AND id=? AND state=?',
                    [$to,$merchant,$campaign,$from]
                );

                if ($st->rowCount()!==1) {
                    throw new RuntimeException(
                        'CAMPAIGN_STATE_CONFLICT'
                    );
                }

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_lifecycle_events
                     (
                        merchant_id,campaign_id,actor_user_id,
                        request_key,action,from_state,
                        to_state,reason
                     )
                     VALUES (?,?,?,?,?,?,?,?)',
                    [
                        $merchant,$campaign,$actor,
                        $requestKey,$action,$from,$to,
                        $reason
                    ]
                );

                if (in_array($action,['pause','stop'],true)) {
                    RewardCampaignCleanup::releaseCampaignWithin(
                        $db,$merchant,$campaign,
                        $action==='pause'
                            ?'campaign_paused'
                            :'campaign_stopped'
                    );
                }

                return [
                    'state'=>$to,
                    'replayed'=>false
                ];
            }
        );
    }

    public static function assertStartable(
        PDO $db,string $merchant,
        string $campaign,array $current
    ):void {
        RewardCampaignGates::assertDelivery($db);

        $review=RewardCampaignReview::read(
            $db,$merchant,$campaign,$current['revision']
        );

        if (!$review||$review['state']!=='approved') {
            throw new DomainException('REVIEW_REQUIRED');
        }

        $policy=RewardCampaignPolicy::latest(
            $db,$merchant
        );

        RewardCampaignPolicy::authorize(
            $policy['policy']??null,$current['config']
        );

        if (
            $policy['revision']
            !==$current['policy_revision']
        ) {
            throw new DomainException(
                'CAMPAIGN_POLICY_CHANGED'
            );
        }

        $merchantRow=self::q(
            $db,
            "SELECT status,review_status,closed_at
             FROM merchants WHERE id=?",
            [$merchant]
        )->fetch(PDO::FETCH_ASSOC);

        if (
            !$merchantRow
            ||(int)$merchantRow['status']!==1
            ||$merchantRow['review_status']!=='approved'
            ||$merchantRow['closed_at']!==null
        ) {
            throw new DomainException(
                'MERCHANT_UNAVAILABLE'
            );
        }

        MerchantRewardMedia::inspect(
            $db,$merchant,$current['version_id']
        );

        $now=$db->query(
            'SELECT UTC_TIMESTAMP()'
        )->fetchColumn();

        if (
            $now<$current['config']['starts_at']
            ||$now>=$current['config']['ends_at']
        ) {
            throw new DomainException(
                'CAMPAIGN_OUTSIDE_SCHEDULE'
            );
        }

        $party=$current['config']['funding_party'];
        $unit=$current['config']['budget_unit'];

        try {
            $account=RewardCampaignFunding::open(
                $db,$party,
                $party==='merchant'?$merchant:null,
                $unit
            );
        } catch (DomainException $e) {
            throw $e;
        }

        $need=RewardCampaignBudget::cost(
            $unit,$current['config']['reward_units']
        );

        if ($account['available_units']<$need) {
            throw new DomainException(
                'INSUFFICIENT_FUNDS'
            );
        }
    }

    public static function assertExistingWatch(
        PDO $db,string $merchant,string $campaign,
        array $current,string $reservationKey,
        bool $lockHold=true
    ):void {
        RewardCampaignGates::assertDelivery($db);
        self::assertClaimable(
            $db,$merchant,$campaign,$current,
            $reservationKey,$lockHold
        );
    }

    public static function assertClaimable(
        PDO $db,string $merchant,string $campaign,
        array $current,string $reservationKey,
        bool $lockHold=true
    ):void {
        RewardCampaignGates::assertDelivery($db);

        if ($current['state']!=='active') {
            throw new DomainException(
                'CAMPAIGN_NOT_ACTIVE'
            );
        }

        $review=RewardCampaignReview::read(
            $db,$merchant,$campaign,$current['revision']
        );

        if (!$review||$review['state']!=='approved') {
            throw new DomainException('REVIEW_REQUIRED');
        }

        $policy=RewardCampaignPolicy::latest(
            $db,$merchant
        );

        RewardCampaignPolicy::authorize(
            $policy['policy']??null,$current['config']
        );

        if (
            $policy['revision']
            !==$current['policy_revision']
        ) {
            throw new DomainException(
                'CAMPAIGN_POLICY_CHANGED'
            );
        }

        $merchantRow=self::q(
            $db,
            "SELECT status,review_status,closed_at
             FROM merchants WHERE id=?",
            [$merchant]
        )->fetch(PDO::FETCH_ASSOC);

        if (
            !$merchantRow
            ||(int)$merchantRow['status']!==1
            ||$merchantRow['review_status']!=='approved'
            ||$merchantRow['closed_at']!==null
        ) {
            throw new DomainException(
                'MERCHANT_UNAVAILABLE'
            );
        }

        MerchantRewardMedia::inspect(
            $db,$merchant,$current['version_id']
        );

        $now=$db->query(
            'SELECT UTC_TIMESTAMP()'
        )->fetchColumn();

        if (
            $now<$current['config']['starts_at']
            ||$now>=$current['config']['ends_at']
        ) {
            throw new DomainException(
                'CAMPAIGN_OUTSIDE_SCHEDULE'
            );
        }

        $reservation=self::q(
            $db,
            "SELECT
                CAST(r.id AS CHAR) AS id,r.state,
                CAST(h.id AS CHAR) AS hold_id,
                h.state AS hold_state
             FROM reward_campaign_reservations r
             LEFT JOIN reward_campaign_funding_holds h
               ON h.reservation_id=r.id
             WHERE r.merchant_id=?
               AND r.campaign_id=?
               AND r.reservation_key=?"
             .($lockHold?' FOR UPDATE':''),
            [$merchant,$campaign,$reservationKey]
        )->fetch(PDO::FETCH_ASSOC);

        if (
            !$reservation
            ||$reservation['state']!=='reserved'
            ||$reservation['hold_id']===null
            ||$reservation['hold_state']!=='reserved'
        ) {
            throw new DomainException(
                'FUNDING_HOLD_REQUIRED'
            );
        }
    }
}
