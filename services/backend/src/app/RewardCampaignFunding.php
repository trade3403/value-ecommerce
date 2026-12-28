<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignAmount.php';

final class RewardCampaignFunding
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function id(string $id):void
    {
        if (
            !preg_match('/\A[1-9][0-9]{0,19}\z/D',$id)
            ||(
                strlen($id)===20
                &&strcmp($id,'18446744073709551615')>0
            )
        ) {
            throw new InvalidArgumentException(
                'INVALID_ID'
            );
        }
    }

    private static function number(mixed $value):int
    {
        $raw=(string)$value;
        $max=(string)PHP_INT_MAX;

        if (
            !preg_match('/\A[0-9]+\z/D',$raw)
            ||strlen($raw)>strlen($max)
            ||(
                strlen($raw)===strlen($max)
                &&strcmp($raw,$max)>0
            )
        ) {
            throw new RuntimeException(
                'FUNDING_INTEGER_OVERFLOW'
            );
        }

        return (int)$raw;
    }

    private static function requireTransaction(
        PDO $db
    ):void {
        if (!$db->inTransaction()) {
            throw new RuntimeException(
                'TRANSACTION_REQUIRED'
            );
        }
    }

    private static function owner(
        string $party,?string $merchant,string $unit
    ):string {
        if (!in_array(
            $unit,['reward_units','cny_fen'],true
        )) {
            throw new InvalidArgumentException(
                'INVALID_BUDGET_UNIT'
            );
        }

        if ($party==='platform'&&$merchant===null) {
            return 'platform';
        }

        if ($party==='merchant'&&$merchant!==null) {
            self::id($merchant);

            return 'merchant:'.$merchant;
        }

        throw new InvalidArgumentException(
            'INVALID_FUNDING_OWNER'
        );
    }

    private static function account(
        PDO $db,string $party,
        ?string $merchant,string $unit
    ):array {
        self::requireTransaction($db);

        $owner=self::owner(
            $party,$merchant,$unit
        );

        $row=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                owner_key,funding_party,budget_unit,
                funded_units,available_units,
                reserved_units,spent_units
             FROM reward_campaign_funding_accounts
             WHERE owner_key=? AND budget_unit=?
             FOR UPDATE",
            [$owner,$unit]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException(
                'FUNDING_ACCOUNT_REQUIRED'
            );
        }

        if (
            $row['funding_party']!==$party
            ||$row['merchant_id']!==$merchant
        ) {
            throw new RuntimeException(
                'FUNDING_OWNER_MISMATCH'
            );
        }

        foreach ([
            'funded_units','available_units',
            'reserved_units','spent_units'
        ] as $field) {
            $row[$field]=self::number($row[$field]);
        }

        $funded=$row['funded_units'];
        $spent=$row['spent_units'];
        $reserved=$row['reserved_units'];

        if (
            $spent>$funded
            ||$reserved>$funded-$spent
            ||$row['available_units']
                !==$funded-$spent-$reserved
        ) {
            throw new RuntimeException(
                'FUNDING_BALANCE_INTEGRITY_FAILED'
            );
        }

        return $row;
    }

    // Internal zero-balance account creation.
    // No recharge, grant or credit operation.
    public static function open(
        PDO $db,string $party,
        ?string $merchant,string $unit
    ):array {
        self::requireTransaction($db);

        $owner=self::owner(
            $party,$merchant,$unit
        );

        if ($merchant!==null) {
            $found=self::q(
                $db,
                'SELECT id FROM merchants
                 WHERE id=? FOR UPDATE',
                [$merchant]
            )->fetchColumn();

            if ($found===false) {
                throw new DomainException('NOT_FOUND');
            }
        }

        try {
            return self::account(
                $db,$party,$merchant,$unit
            );
        } catch (DomainException $e) {
            if (
                $e->getMessage()
                !=='FUNDING_ACCOUNT_REQUIRED'
            ) {
                throw $e;
            }
        }

        try {
            self::q(
                $db,
                'INSERT INTO reward_campaign_funding_accounts
                 (
                    owner_key,merchant_id,
                    funding_party,budget_unit
                 )
                 VALUES (?,?,?,?)',
                [$owner,$merchant,$party,$unit]
            );

        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1]??0)!==1062) {
                throw $e;
            }
        }

        return self::account(
            $db,$party,$merchant,$unit
        );
    }

    private static function quota(
        PDO $db,string $merchant,string $reservation
    ):array {
        self::requireTransaction($db);
        self::id($merchant);
        self::id($reservation);

        $found=self::q(
            $db,
            'SELECT id FROM merchants
             WHERE id=? FOR UPDATE',
            [$merchant]
        )->fetchColumn();

        if ($found===false) {
            throw new DomainException('NOT_FOUND');
        }

        $row=self::q(
            $db,
            "SELECT
                CAST(r.id AS CHAR) AS id,
                CAST(r.campaign_id AS CHAR) AS campaign_id,
                r.state,r.amount,r.budget_unit,
                v.funding_party,
                v.budget_unit AS config_unit
             FROM reward_campaign_reservations r
             JOIN reward_campaign_config_versions v
               ON v.merchant_id=r.merchant_id
              AND v.campaign_id=r.campaign_id
              AND v.revision=r.config_revision
             WHERE r.merchant_id=? AND r.id=?
             FOR UPDATE",
            [$merchant,$reservation]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        $row['amount']=self::number($row['amount']);

        if (
            $row['amount']<=0
            ||$row['budget_unit']!==$row['config_unit']
        ) {
            throw new RuntimeException(
                'FUNDING_RESERVATION_INTEGRITY_FAILED'
            );
        }

        return $row;
    }

    private static function holdRow(
        PDO $db,string $reservation
    ):?array {
        $row=self::q(
            $db,
            'SELECT
                CAST(id AS CHAR) AS id,
                CAST(account_id AS CHAR) AS account_id,
                CAST(reservation_id AS CHAR)
                    AS reservation_id,
                amount,state
             FROM reward_campaign_funding_holds
             WHERE reservation_id=?
             FOR UPDATE',
            [$reservation]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $row['amount']=self::number($row['amount']);

        return $row;
    }

    private static function writeBalance(
        PDO $db,array $account,array $hold,
        string $event
    ):void {
        $st=self::q(
            $db,
            'UPDATE reward_campaign_funding_accounts
             SET available_units=?,
                 reserved_units=?,
                 spent_units=?,
                 updated_at=UTC_TIMESTAMP(3)
             WHERE id=?',
            [
                $account['available_units'],
                $account['reserved_units'],
                $account['spent_units'],
                $account['id']
            ]
        );

        if ($st->rowCount()!==1) {
            throw new RuntimeException(
                'FUNDING_UPDATE_FAILED'
            );
        }

        self::q(
            $db,
            'INSERT INTO reward_campaign_funding_entries
             (
                account_id,hold_id,event_type,amount,
                available_after,reserved_after,spent_after
             )
             VALUES (?,?,?,?,?,?,?)',
            [
                $account['id'],
                $hold['id'],
                $event,
                $hold['amount'],
                $account['available_units'],
                $account['reserved_units'],
                $account['spent_units']
            ]
        );
    }

    // Must be called after quota reservation,
    // in the same READ COMMITTED transaction.
    public static function hold(
        PDO $db,string $merchant,string $reservation
    ):array {
        $quota=self::quota(
            $db,$merchant,$reservation
        );

        $party=$quota['funding_party'];

        $account=self::account(
            $db,$party,
            $party==='merchant'?$merchant:null,
            $quota['budget_unit']
        );

        $existing=self::holdRow(
            $db,$reservation
        );

        if ($existing!==null) {
            if (
                $existing['account_id']!==$account['id']
                ||$existing['amount']!==$quota['amount']
                ||$existing['state']!==$quota['state']
            ) {
                throw new RuntimeException(
                    'FUNDING_HOLD_MISMATCH'
                );
            }

            return array_merge(
                $existing,['replayed'=>true]
            );
        }

        if ($quota['state']!=='reserved') {
            throw new DomainException(
                'RESERVATION_NOT_OPEN'
            );
        }

        $amount=$quota['amount'];

        if ($account['available_units']<$amount) {
            throw new DomainException(
                'INSUFFICIENT_FUNDS'
            );
        }

        self::q(
            $db,
            'INSERT INTO reward_campaign_funding_holds
             (account_id,reservation_id,amount)
             VALUES (?,?,?)',
            [
                $account['id'],
                $reservation,
                $amount
            ]
        );

        $hold=self::holdRow(
            $db,$reservation
        );

        $account['available_units']=RewardCampaignAmount::sub(
            $account['available_units'],$amount
        );
        $account['reserved_units']=RewardCampaignAmount::add(
            $account['reserved_units'],$amount
        );

        self::writeBalance(
            $db,$account,$hold,'reserve'
        );

        return array_merge(
            $hold,['replayed'=>false]
        );
    }

    // Must follow the matching quota settlement
    // within the same transaction.
    // Consumer reward posting is not implemented here.
    public static function settle(
        PDO $db,string $merchant,
        string $reservation,string $target
    ):array {
        if (!in_array(
            $target,['released','consumed'],true
        )) {
            throw new InvalidArgumentException(
                'INVALID_FUNDING_STATE'
            );
        }

        $quota=self::quota(
            $db,$merchant,$reservation
        );

        if ($quota['state']!==$target) {
            throw new DomainException(
                'QUOTA_SETTLEMENT_REQUIRED'
            );
        }

        $party=$quota['funding_party'];

        $account=self::account(
            $db,$party,
            $party==='merchant'?$merchant:null,
            $quota['budget_unit']
        );

        $hold=self::holdRow(
            $db,$reservation
        );

        if (
            !$hold
            ||$hold['account_id']!==$account['id']
            ||$hold['amount']!==$quota['amount']
        ) {
            throw new DomainException(
                'FUNDING_HOLD_REQUIRED'
            );
        }

        if ($hold['state']===$target) {
            return array_merge(
                $hold,['replayed'=>true]
            );
        }

        if ($hold['state']!=='reserved') {
            throw new DomainException(
                'FUNDING_ALREADY_SETTLED'
            );
        }

        $amount=$hold['amount'];

        if ($account['reserved_units']<$amount) {
            throw new RuntimeException(
                'FUNDING_BALANCE_INTEGRITY_FAILED'
            );
        }

        $account['reserved_units']=RewardCampaignAmount::sub(
            $account['reserved_units'],$amount
        );

        if ($target==='released') {
            $account['available_units']=RewardCampaignAmount::add(
                $account['available_units'],$amount
            );
        } else {
            $account['spent_units']=RewardCampaignAmount::add(
                $account['spent_units'],$amount
            );
        }

        $st=self::q(
            $db,
            "UPDATE reward_campaign_funding_holds
             SET state=?,settled_at=UTC_TIMESTAMP(3)
             WHERE id=? AND state='reserved'",
            [$target,$hold['id']]
        );

        if ($st->rowCount()!==1) {
            throw new RuntimeException(
                'FUNDING_SETTLE_FAILED'
            );
        }

        self::writeBalance(
            $db,$account,$hold,
            $target==='released'?'release':'consume'
        );

        return array_merge(
            self::holdRow($db,$reservation),
            ['replayed'=>false]
        );
    }
}
