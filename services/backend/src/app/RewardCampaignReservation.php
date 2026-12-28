<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignBudget.php';
require_once __DIR__.'/RewardCampaignPolicy.php';
require_once __DIR__.'/RewardCampaignDraft.php';

final class RewardCampaignReservation
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function number(mixed $value):int
    {
        $raw=(string)$value;

        if (
            !preg_match('/\A[0-9]+\z/D',$raw)
            ||strlen($raw)>strlen((string)PHP_INT_MAX)
            ||(
                strlen($raw)===strlen((string)PHP_INT_MAX)
                &&strcmp($raw,(string)PHP_INT_MAX)>0
            )
        ) {
            throw new RuntimeException(
                'BUDGET_INTEGER_OVERFLOW'
            );
        }

        return (int)$raw;
    }

    private static function lock(
        PDO $db,string $merchant,string $campaign
    ):array {
        if (!$db->inTransaction()) {
            throw new RuntimeException(
                'TRANSACTION_REQUIRED'
            );
        }

        $id=self::q(
            $db,
            'SELECT id FROM merchants
             WHERE id=? FOR UPDATE',
            [$merchant]
        )->fetchColumn();

        if ($id===false) {
            throw new DomainException('NOT_FOUND');
        }

        $row=self::q(
            $db,
            "SELECT state
             FROM reward_campaigns
             WHERE merchant_id=? AND id=?
             FOR UPDATE",
            [$merchant,$campaign]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    private static function key(string $key):void
    {
        if (!preg_match(
            '/\A[a-f0-9]{64}\z/D',$key
        )) {
            throw new InvalidArgumentException(
                'INVALID_RESERVATION_KEY'
            );
        }
    }

    private static function find(
        PDO $db,string $merchant,string $key
    ):?array {
        $row=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(campaign_id AS CHAR) AS campaign_id,
                config_revision,budget_unit,
                budget_day,amount,state
             FROM reward_campaign_reservations
             WHERE merchant_id=?
               AND reservation_key=?
             FOR UPDATE",
            [$merchant,$key]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $row['amount']=self::number($row['amount']);
        $row['config_revision']=(int)$row['config_revision'];

        return $row;
    }

    public static function balance(
        PDO $db,string $merchant,string $campaign,
        array $config,string $day
    ):array {
        // Caller must hold the merchant and campaign locks.
        if (!$db->inTransaction()) {
            throw new RuntimeException(
                'TRANSACTION_REQUIRED'
            );
        }

        $row=self::q(
            $db,
            "SELECT
                COALESCE(SUM(
                    CASE WHEN state='consumed'
                    THEN amount ELSE 0 END
                ),0) AS total_spent,
                COALESCE(SUM(
                    CASE WHEN state='reserved'
                    THEN amount ELSE 0 END
                ),0) AS total_reserved,
                COALESCE(SUM(
                    CASE WHEN state='consumed'
                         AND budget_day=?
                    THEN amount ELSE 0 END
                ),0) AS daily_spent,
                COALESCE(SUM(
                    CASE WHEN state='reserved'
                         AND budget_day=?
                    THEN amount ELSE 0 END
                ),0) AS daily_reserved
             FROM reward_campaign_reservations
             WHERE merchant_id=? AND campaign_id=?",
            [$day,$day,$merchant,$campaign]
        )->fetch(PDO::FETCH_ASSOC);

        $state=[
            'total_limit'=>$config['total_budget_units'],
            'daily_limit'=>$config['daily_budget_units']
        ];

        foreach ($row as $key=>$value) {
            $state[$key]=self::number($value);
        }

        return array_merge(
            $state,
            RewardCampaignBudget::balance($state)
        );
    }

    // Internal quota operation only.
    // No financial-account debit or consumer reward.
    public static function reserve(
        PDO $db,string $merchant,string $campaign,
        string $key
    ):array {
        self::key($key);

        $locked=self::lock(
            $db,$merchant,$campaign
        );

        $current=RewardCampaignDraft::read(
            $db,$merchant,$campaign
        );

        $config=$current['config'];

        $existing=self::find($db,$merchant,$key);

        if ($existing!==null) {
            if (
                $existing['campaign_id']!==$campaign
                ||$existing['config_revision']
                    !==$current['revision']
            ) {
                throw new DomainException(
                    'RESERVATION_KEY_CONFLICT'
                );
            }

            return array_merge(
                $existing,['replayed'=>true]
            );
        }

        if ($locked['state']!=='active') {
            throw new DomainException(
                'CAMPAIGN_NOT_ACTIVE'
            );
        }

        $policy=RewardCampaignPolicy::latest(
            $db,$merchant
        );

        RewardCampaignPolicy::authorize(
            $policy['policy']??null,$config
        );

        if (
            $policy['revision']
            !==$current['policy_revision']
        ) {
            throw new DomainException(
                'CAMPAIGN_POLICY_CHANGED'
            );
        }

        $clock=$db->query(
            'SELECT UTC_DATE() AS day,
                    UTC_TIMESTAMP() AS now_at'
        )->fetch(PDO::FETCH_ASSOC);

        if (
            $clock['now_at']<$config['starts_at']
            ||$clock['now_at']>=$config['ends_at']
        ) {
            throw new DomainException(
                'CAMPAIGN_OUTSIDE_SCHEDULE'
            );
        }

        // Cash mode requires a separately approved
        // cost rule and funding-account adapter.
        $amount=RewardCampaignBudget::cost(
            $config['budget_unit'],
            $config['reward_units']
        );

        $balance=self::balance(
            $db,$merchant,$campaign,
            $config,$clock['day']
        );

        if ($amount>$balance['available']) {
            throw new DomainException(
                'INSUFFICIENT_CAMPAIGN_BUDGET'
            );
        }

        self::q(
            $db,
            "INSERT INTO reward_campaign_reservations
             (
                merchant_id,campaign_id,
                config_revision,reservation_key,
                budget_unit,budget_day,amount
             )
             VALUES (?,?,?,?,?,?,?)",
            [
                $merchant,$campaign,
                $current['revision'],$key,
                $config['budget_unit'],
                $clock['day'],$amount
            ]
        );

        return array_merge(
            self::find($db,$merchant,$key),
            ['replayed'=>false]
        );
    }

    // Standalone quota expiry is forbidden.
    // Budget release must jointly release funding holds
    // through RewardCampaignFundingTransaction.
    public static function releaseExpired(
        PDO $db,string $merchant,string $campaign
    ):int {
        throw new RuntimeException(
            'FUNDING_JOINT_RELEASE_REQUIRED'
        );
    }

    public static function settle(
        PDO $db,string $merchant,string $campaign,
        string $key,string $target
    ):array {
        self::key($key);

        if (!in_array(
            $target,['released','consumed'],true
        )) {
            throw new InvalidArgumentException(
                'INVALID_RESERVATION_STATE'
            );
        }

        $locked=self::lock(
            $db,$merchant,$campaign
        );

        $row=self::find($db,$merchant,$key);

        if (
            !$row
            ||$row['campaign_id']!==$campaign
        ) {
            throw new DomainException('NOT_FOUND');
        }

        if ($row['state']===$target) {
            return array_merge(
                $row,['replayed'=>true]
            );
        }

        if ($row['state']!=='reserved') {
            throw new DomainException(
                'RESERVATION_ALREADY_SETTLED'
            );
        }

        if ($target==='consumed') {
            $today=$db->query(
                'SELECT UTC_DATE()'
            )->fetchColumn();

            if ($row['budget_day']!==$today) {
                throw new DomainException(
                    'RESERVATION_DAY_EXPIRED'
                );
            }

            if ($locked['state']!=='active') {
                throw new DomainException(
                    'CAMPAIGN_NOT_ACTIVE'
                );
            }

            $current=RewardCampaignDraft::read(
                $db,$merchant,$campaign
            );

            $policy=RewardCampaignPolicy::latest(
                $db,$merchant
            );

            RewardCampaignPolicy::authorize(
                $policy['policy']??null,
                $current['config']
            );

            if (
                $current['revision']
                    !==$row['config_revision']
                ||$current['policy_revision']
                    !==$policy['revision']
            ) {
                throw new DomainException(
                    'CAMPAIGN_POLICY_CHANGED'
                );
            }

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
        }

        $st=self::q(
            $db,
            "UPDATE reward_campaign_reservations
             SET state=?,settled_at=UTC_TIMESTAMP(3)
             WHERE merchant_id=? AND id=?
               AND state='reserved'",
            [$target,$merchant,$row['id']]
        );

        if ($st->rowCount()!==1) {
            throw new RuntimeException(
                'RESERVATION_SETTLE_FAILED'
            );
        }

        return array_merge(
            self::find($db,$merchant,$key),
            ['replayed'=>false]
        );
    }
}
