<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignReservation.php';
require_once __DIR__.'/RewardCampaignFunding.php';

require_once __DIR__.'/RewardCampaignAmount.php';

/**
 * Unified budget + funding transaction entry.
 * Owns READ COMMITTED transactions and the lock order:
 * user -> merchant -> campaign -> watch sessions
 * -> reservation -> funding credit -> funding account -> hold.
 */
final class RewardCampaignFundingTransaction
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function run(PDO $db,callable $fn):mixed
    {
        if ($db->inTransaction()) {
            throw new RuntimeException(
                'UNEXPECTED_TRANSACTION'
            );
        }

        $attempt=0;

        while (true) {
            $attempt++;
            $db->exec(
                'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
            );
            $db->beginTransaction();

            try {
                $result=$fn();
                $db->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                $deadlock=$e instanceof \PDOException
                    &&(
                        (string)$e->getCode()==='40001'
                        ||(int)($e->errorInfo[1]??0)===1213
                    );

                if ($deadlock&&$attempt<3) {
                    usleep(20000*$attempt);
                    continue;
                }

                throw $e;
            }
        }
    }

    public static function reserve(
        PDO $db,string $merchant,
        string $campaign,string $key
    ):array {
        return self::run(
            $db,
            fn()=>self::reserveWithin(
                $db,$merchant,$campaign,$key
            )
        );
    }

    public static function reserveWithin(
        PDO $db,string $merchant,
        string $campaign,string $key
    ):array {
        $quota=RewardCampaignReservation::reserve(
            $db,$merchant,$campaign,$key
        );

        $hold=RewardCampaignFunding::hold(
            $db,$merchant,$quota['id']
        );

        return [
            'reservation'=>$quota,
            'hold'=>$hold,
            'replayed'=>
                !empty($quota['replayed'])
                &&!empty($hold['replayed'])
        ];
    }

    public static function settle(
        PDO $db,string $merchant,string $campaign,
        string $key,string $target
    ):array {
        return self::run(
            $db,
            fn()=>self::settleWithin(
                $db,$merchant,$campaign,$key,$target
            )
        );
    }

    public static function settleWithin(
        PDO $db,string $merchant,string $campaign,
        string $key,string $target
    ):array {
        if (!in_array(
            $target,['released','consumed'],true
        )) {
            throw new InvalidArgumentException(
                'INVALID_RESERVATION_STATE'
            );
        }

        $quota=RewardCampaignReservation::settle(
            $db,$merchant,$campaign,$key,$target
        );

        $hold=RewardCampaignFunding::settle(
            $db,$merchant,$quota['id'],$target
        );

        return [
            'reservation'=>$quota,
            'hold'=>$hold,
            'replayed'=>
                !empty($quota['replayed'])
                &&!empty($hold['replayed'])
        ];
    }

    public static function releaseExpired(
        PDO $db,string $merchant,string $campaign
    ):array {
        return self::run(
            $db,
            fn()=>self::releaseExpiredWithin(
                $db,$merchant,$campaign
            )
        );
    }

    public static function releaseExpiredWithin(
        PDO $db,string $merchant,string $campaign
    ):array {
        $rows=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                reservation_key
             FROM reward_campaign_reservations
             WHERE merchant_id=?
               AND campaign_id=?
               AND state='reserved'
               AND budget_day<UTC_DATE()
             ORDER BY id
             FOR UPDATE",
            [$merchant,$campaign]
        )->fetchAll(PDO::FETCH_ASSOC);

        $released=0;

        foreach ($rows as $row) {
            self::settleWithin(
                $db,$merchant,$campaign,
                $row['reservation_key'],'released'
            );
            $released++;
        }

        return ['released'=>$released];
    }

    public static function releaseOpen(
        PDO $db,string $merchant,string $campaign,
        string $reason
    ):array {
        return self::run(
            $db,
            fn()=>self::releaseOpenWithin(
                $db,$merchant,$campaign,$reason
            )
        );
    }

    public static function releaseOpenWithin(
        PDO $db,string $merchant,string $campaign,
        string $reason
    ):array {
        if ($reason===''||strlen($reason)>64) {
            throw new InvalidArgumentException(
                'INVALID_RELEASE_REASON'
            );
        }

        $rows=self::q(
            $db,
            "SELECT reservation_key
             FROM reward_campaign_reservations
             WHERE merchant_id=?
               AND campaign_id=?
               AND state='reserved'
             ORDER BY id
             FOR UPDATE",
            [$merchant,$campaign]
        )->fetchAll(PDO::FETCH_ASSOC);

        $released=0;

        foreach ($rows as $row) {
            self::settleWithin(
                $db,$merchant,$campaign,
                $row['reservation_key'],'released'
            );
            $released++;
        }

        return [
            'released'=>$released,
            'reason'=>$reason
        ];
    }

    public static function reconcile(
        PDO $db,string $accountId
    ):array {
        return self::run(
            $db,
            function() use ($db,$accountId) {
                $account=self::q(
                    $db,
                    "SELECT
                        CAST(id AS CHAR) AS id,
                        funded_units,available_units,
                        reserved_units,spent_units
                     FROM reward_campaign_funding_accounts
                     WHERE id=?
                     FOR UPDATE",
                    [$accountId]
                )->fetch(PDO::FETCH_ASSOC);

                if (!$account) {
                    throw new DomainException('NOT_FOUND');
                }

                $holds=self::q(
                    $db,
                    "SELECT
                        COALESCE(SUM(
                            CASE WHEN state='reserved'
                            THEN amount ELSE 0 END
                        ),0) AS reserved_holds,
                        COALESCE(SUM(
                            CASE WHEN state='consumed'
                            THEN amount ELSE 0 END
                        ),0) AS consumed_holds
                     FROM reward_campaign_funding_holds
                     WHERE account_id=?",
                    [$accountId]
                )->fetch(PDO::FETCH_ASSOC);

                $funded=RewardCampaignAmount::fromDatabase(
                    $account['funded_units']
                );
                $available=RewardCampaignAmount::fromDatabase(
                    $account['available_units']
                );
                $reserved=RewardCampaignAmount::fromDatabase(
                    $account['reserved_units']
                );
                $spent=RewardCampaignAmount::fromDatabase(
                    $account['spent_units']
                );
                $holdReserved=RewardCampaignAmount::fromDatabase(
                    $holds['reserved_holds']
                );
                $holdConsumed=RewardCampaignAmount::fromDatabase(
                    $holds['consumed_holds']
                );

                $posted=RewardCampaignAmount::fromDatabase(self::q(
                    $db,
                    'SELECT COALESCE(SUM(amount),0)
                     FROM reward_campaign_funding_credit_postings
                     WHERE account_id=?',
                    [$accountId]
                )->fetchColumn());

                $ok=$available===RewardCampaignAmount::sub(
                    RewardCampaignAmount::sub($funded,$spent),
                    $reserved
                )
                    &&$reserved===$holdReserved
                    &&$spent===$holdConsumed
                    &&$funded===$posted;

                if (!$ok) {
                    throw new RuntimeException(
                        'FUNDING_RECONCILE_FAILED'
                    );
                }

                return [
                    'account_id'=>$account['id'],
                    'ok'=>true,
                    'funded_units'=>$funded,
                    'available_units'=>$available,
                    'reserved_units'=>$reserved,
                    'spent_units'=>$spent
                ];
            }
        );
    }
}
