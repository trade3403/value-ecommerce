<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignFunding.php';
require_once __DIR__.'/RewardCampaignFundingTransaction.php';
require_once __DIR__.'/RewardCampaignAmount.php';
require_once __DIR__.'/RewardCampaignLock.php';
require_once __DIR__.'/RewardCampaignPaymentVerification.php';
require_once __DIR__.'/RewardCampaignGates.php';
require_once __DIR__.'/RewardCampaignIsolatedTestFunding.php';

final class RewardCampaignFundingCredit
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function postingEnabled():bool
    {
        return RewardCampaignGates::postingFlagOn();
    }

    public static function postingAllowed(PDO $db):bool
    {
        return RewardCampaignGates::postingAllowed($db);
    }

    public static function apply(
        PDO $db,string $actor,string $party,
        ?string $merchant,string $unit,mixed $amount,
        string $sourceKind,string $sourceRef,
        string $note
    ):array {
        $units=RewardCampaignAmount::parse($amount);

        if (
            !in_array(
                $sourceKind,
                ['manual_application','payment_proof'],
                true
            )
            ||!preg_match(
                '/\A[A-Za-z0-9._:-]{1,80}\z/D',$sourceRef
            )
            ||trim($note)===''
            ||mb_strlen($note,'UTF-8')>500
        ) {
            throw new InvalidArgumentException(
                'INVALID_CREDIT_APPLICATION'
            );
        }

        if ($sourceKind==='verified_payment') {
            throw new InvalidArgumentException(
                'INVALID_CREDIT_APPLICATION'
            );
        }

        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$actor,$party,$merchant,$unit,
                $units,$sourceKind,$sourceRef,$note
            ) {
                if ($merchant!==null) {
                    RewardCampaignLock::merchant(
                        $db,$merchant
                    );
                }

                $account=RewardCampaignFunding::open(
                    $db,$party,$merchant,$unit
                );

                $existing=self::q(
                    $db,
                    "SELECT CAST(id AS CHAR) AS id,state
                     FROM reward_campaign_funding_credits
                     WHERE source_ref=?
                     FOR UPDATE",
                    [$sourceRef]
                )->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    throw new DomainException(
                        'CREDIT_SOURCE_DUPLICATE'
                    );
                }

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_funding_credits
                     (
                        account_id,merchant_id,funding_party,
                        budget_unit,amount,source_kind,
                        source_ref,evidence_note,
                        applicant_user_id
                     )
                     VALUES (?,?,?,?,?,?,?,?,?)',
                    [
                        $account['id'],$merchant,$party,
                        $unit,$units,$sourceKind,
                        $sourceRef,trim($note),$actor
                    ]
                );

                $id=(string)$db->lastInsertId();

                self::event(
                    $db,$id,$actor,'apply',
                    null,'pending_review',null
                );

                return self::read($db,$id);
            }
        );
    }

    public static function decide(
        PDO $db,string $actor,string $creditId,
        string $decision,string $reason
    ):array {
        $reason=trim($reason);

        if (
            !in_array($decision,['approved','rejected'],true)
            ||($decision==='rejected'&&$reason==='')
            ||mb_strlen($reason,'UTF-8')>500
        ) {
            throw new InvalidArgumentException(
                'INVALID_REVIEW_DECISION'
            );
        }

        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$actor,$creditId,$decision,$reason
            ) {
                $preview=self::read($db,$creditId);

                if ($preview['merchant_id']!==null) {
                    RewardCampaignLock::merchant(
                        $db,$preview['merchant_id']
                    );
                }

                self::q(
                    $db,
                    'SELECT id FROM reward_campaign_funding_accounts
                     WHERE id=? FOR UPDATE',
                    [$preview['account_id']]
                );

                $row=self::lock($db,$creditId);

                if ($row['state']!=='pending_review') {
                    if (
                        $row['state']===$decision
                        ||(
                            $decision==='approved'
                            &&in_array(
                                $row['state'],
                                [
                                    'approved',
                                    'posted',
                                    'awaiting_receipt'
                                ],
                                true
                            )
                        )
                    ) {
                        return array_merge(
                            $row,['replayed'=>true]
                        );
                    }

                    throw new DomainException(
                        'REVIEW_ALREADY_DECIDED'
                    );
                }

                $next=$decision==='rejected'
                    ?'rejected'
                    :(
                        self::postingEnabled()
                        &&RewardCampaignPaymentVerification::channelAvailable()
                        ?'approved'
                        :'awaiting_receipt'
                    );

                self::q(
                    $db,
                    'UPDATE reward_campaign_funding_credits
                     SET state=?,reviewer_user_id=?,
                         review_reason=?,
                         reviewed_at=UTC_TIMESTAMP(3)
                     WHERE id=? AND state=\'pending_review\'',
                    [$next,$actor,$reason,$creditId]
                );

                self::event(
                    $db,$creditId,$actor,'decide',
                    'pending_review',$next,$reason
                );

                return array_merge(
                    self::read($db,$creditId),
                    ['replayed'=>false]
                );
            }
        );
    }

    public static function post(
        PDO $db,string $actor,string $creditId
    ):array {
        RewardCampaignGates::assertPosting($db);
        $isolated=RewardCampaignIsolatedTestFunding::allowed($db);

        return RewardCampaignFundingTransaction::run(
            $db,
            function() use ($db,$actor,$creditId,$isolated) {
                $preview=self::read($db,$creditId);

                if ($preview['merchant_id']!==null) {
                    RewardCampaignLock::merchant(
                        $db,$preview['merchant_id']
                    );
                }

                $account=self::q(
                    $db,
                    "SELECT
                        CAST(id AS CHAR) AS id,
                        funded_units,available_units,
                        reserved_units,spent_units
                     FROM reward_campaign_funding_accounts
                     WHERE id=?
                     FOR UPDATE",
                    [$preview['account_id']]
                )->fetch(PDO::FETCH_ASSOC);

                $row=self::lock($db,$creditId);

                if ($row['state']==='posted') {
                    return array_merge(
                        $row,['replayed'=>true]
                    );
                }

                if (!in_array(
                    $row['state'],
                    ['approved','awaiting_receipt'],
                    true
                )) {
                    throw new DomainException(
                        'CREDIT_NOT_APPROVED'
                    );
                }

                if (!$isolated) {
                    RewardCampaignPaymentVerification::assertVerified(
                        $db,$row
                    );
                }

                $amount=RewardCampaignAmount::fromDatabase(
                    $row['amount']
                );
                $funded=RewardCampaignAmount::add(
                    RewardCampaignAmount::fromDatabase(
                        $account['funded_units']
                    ),
                    $amount
                );
                $available=RewardCampaignAmount::add(
                    RewardCampaignAmount::fromDatabase(
                        $account['available_units']
                    ),
                    $amount
                );

                self::q(
                    $db,
                    'UPDATE reward_campaign_funding_accounts
                     SET funded_units=?,available_units=?,
                         updated_at=UTC_TIMESTAMP(3)
                     WHERE id=?',
                    [$funded,$available,$account['id']]
                );

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_funding_credit_postings
                     (
                        account_id,credit_id,amount,
                        funded_after,available_after
                     )
                     VALUES (?,?,?,?,?)',
                    [
                        $account['id'],$creditId,$amount,
                        $funded,$available
                    ]
                );

                self::q(
                    $db,
                    "UPDATE reward_campaign_funding_credits
                     SET state='posted',
                         posted_at=UTC_TIMESTAMP(3)
                     WHERE id=?",
                    [$creditId]
                );

                self::event(
                    $db,$creditId,$actor,'post',
                    $row['state'],'posted',null
                );

                return array_merge(
                    self::read($db,$creditId),
                    ['replayed'=>false]
                );
            }
        );
    }

    public static function read(
        PDO $db,string $id
    ):array {
        $row=self::q(
            $db,
            "SELECT
                CAST(c.id AS CHAR) AS id,
                CAST(c.account_id AS CHAR) AS account_id,
                CAST(c.merchant_id AS CHAR) AS merchant_id,
                c.funding_party,c.budget_unit,
                CAST(c.amount AS CHAR) AS amount,
                c.source_kind,c.source_ref,c.evidence_note,
                c.state,c.review_reason,
                CAST(c.applicant_user_id AS CHAR)
                    AS applicant_user_id,
                CAST(c.reviewer_user_id AS CHAR)
                    AS reviewer_user_id,
                c.created_at,c.reviewed_at,c.posted_at
             FROM reward_campaign_funding_credits c
             WHERE c.id=?",
            [$id]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    private static function lock(
        PDO $db,string $id
    ):array {
        $row=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(account_id AS CHAR) AS account_id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                funding_party,budget_unit,amount,
                source_kind,source_ref,state
             FROM reward_campaign_funding_credits
             WHERE id=?
             FOR UPDATE",
            [$id]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    private static function event(
        PDO $db,string $credit,string $actor,
        string $type,?string $from,string $to,
        ?string $reason
    ):void {
        self::q(
            $db,
            'INSERT INTO reward_campaign_funding_credit_events
             (
                credit_id,actor_user_id,event_type,
                from_state,to_state,reason
             )
             VALUES (?,?,?,?,?,?)',
            [$credit,$actor,$type,$from,$to,$reason]
        );
    }
}
