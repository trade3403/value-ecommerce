<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/RewardCampaignDraft.php';
require_once __DIR__.'/MerchantRewardMedia.php';

final class RewardCampaignReview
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
                'INVALID_REQUEST'
            );
        }
    }

    private static function transaction(
        PDO $db,callable $fn
    ):array {
        if ($db->inTransaction()) {
            throw new RuntimeException(
                'UNEXPECTED_TRANSACTION'
            );
        }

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

            throw $e;
        }
    }

    private static function lock(
        PDO $db,string $merchant,string $campaign
    ):array {
        self::id($merchant);
        self::id($campaign);

        $merchantRow=self::q(
            $db,
            'SELECT id FROM merchants
             WHERE id=? FOR UPDATE',
            [$merchant]
        )->fetchColumn();

        if ($merchantRow===false) {
            throw new DomainException('NOT_FOUND');
        }

        $row=self::q(
            $db,
            'SELECT state FROM reward_campaigns
             WHERE merchant_id=? AND id=?
             FOR UPDATE',
            [$merchant,$campaign]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return RewardCampaignDraft::read(
            $db,$merchant,$campaign
        );
    }

    private static function validate(
        PDO $db,string $merchant,array $current
    ):void {
        $policy=RewardCampaignPolicy::latest(
            $db,$merchant
        );

        RewardCampaignPolicy::authorize(
            $policy['policy']??null,
            $current['config']
        );

        if (
            $policy['revision']
            !==$current['policy_revision']
        ) {
            throw new DomainException(
                'CAMPAIGN_POLICY_CHANGED'
            );
        }

        MerchantRewardMedia::resolve(
            $db,$merchant,$current['version_id']
        );

        $now=$db->query(
            'SELECT UTC_TIMESTAMP()'
        )->fetchColumn();

        if ($current['config']['ends_at']<=$now) {
            throw new DomainException(
                'CAMPAIGN_SCHEDULE_EXPIRED'
            );
        }
    }

    private static function transition(
        PDO $db,string $merchant,string $campaign,
        string $from,string $to
    ):void {
        $st=self::q(
            $db,
            'UPDATE reward_campaigns
             SET state=?,updated_at=UTC_TIMESTAMP(3)
             WHERE merchant_id=? AND id=?
               AND state=?',
            [$to,$merchant,$campaign,$from]
        );

        if ($st->rowCount()!==1) {
            throw new RuntimeException(
                'CAMPAIGN_TRANSITION_FAILED'
            );
        }
    }

    public static function read(
        PDO $db,string $merchant,string $campaign,
        int $revision
    ):?array {
        self::id($merchant);
        self::id($campaign);

        if ($revision<1||$revision>4294967295) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $row=self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id,
                    CAST(campaign_id AS CHAR) AS campaign_id,
                    config_revision,campaign_name_snapshot,
                    state,reason,
                    CAST(applicant_user_id AS CHAR)
                        AS applicant_user_id,
                    CAST(reviewer_user_id AS CHAR)
                        AS reviewer_user_id,
                    created_at,reviewed_at
             FROM reward_campaign_reviews
             WHERE merchant_id=? AND campaign_id=?
               AND config_revision=?',
            [$merchant,$campaign,$revision]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $row['config_revision']=(int)$row['config_revision'];
        $row['delivery_enabled']=false;
        $row['reward_enabled']=false;

        return $row;
    }

    // Internal service. HTTP caller must authenticate
    // merchant identity and operation permissions.
    public static function submit(
        PDO $db,string $merchant,string $campaign,
        string $actor,int $revision
    ):array {
        self::id($actor);

        return self::transaction(
            $db,
            function() use (
                $db,$merchant,$campaign,$actor,$revision
            ):array {
                $current=self::lock(
                    $db,$merchant,$campaign
                );

                if ($current['revision']!==$revision) {
                    throw new DomainException(
                        'CAMPAIGN_REVISION_CONFLICT'
                    );
                }

                $existing=self::read(
                    $db,$merchant,$campaign,$revision
                );

                if ($existing!==null) {
                    if (
                        $existing['state']==='pending_review'
                        &&$current['state']==='pending_review'
                    ) {
                        return array_merge(
                            $existing,['replayed'=>true]
                        );
                    }

                    throw new DomainException(
                        'NEW_CONFIG_REVISION_REQUIRED'
                    );
                }

                if ($current['state']!=='draft') {
                    throw new DomainException(
                        'CAMPAIGN_NOT_EDITABLE'
                    );
                }

                self::validate($db,$merchant,$current);

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_reviews
                     (
                        merchant_id,campaign_id,
                        config_revision,campaign_name_snapshot,
                        applicant_user_id
                     )
                     VALUES (?,?,?,?,?)',
                    [
                        $merchant,$campaign,$revision,
                        $current['campaign_name'],$actor
                    ]
                );

                self::transition(
                    $db,$merchant,$campaign,
                    'draft','pending_review'
                );

                return array_merge(
                    self::read(
                        $db,$merchant,$campaign,$revision
                    ),
                    ['replayed'=>false]
                );
            }
        );
    }

    // Internal service. Only authorized platform
    // administrators may invoke this operation.
    public static function decide(
        PDO $db,string $merchant,string $campaign,
        string $actor,int $revision,
        string $decision,string $reason
    ):array {
        self::id($actor);

        $reason=trim($reason);

        if (
            !in_array(
                $decision,['approved','rejected'],true
            )
            ||!mb_check_encoding($reason,'UTF-8')
            ||mb_strlen($reason,'UTF-8')>500
            ||($decision==='rejected'&&$reason==='')
        ) {
            throw new InvalidArgumentException(
                'INVALID_REVIEW_DECISION'
            );
        }

        return self::transaction(
            $db,
            function() use (
                $db,$merchant,$campaign,$actor,
                $revision,$decision,$reason
            ):array {
                $current=self::lock(
                    $db,$merchant,$campaign
                );

                if ($current['revision']!==$revision) {
                    throw new DomainException(
                        'CAMPAIGN_REVISION_CONFLICT'
                    );
                }

                $review=self::read(
                    $db,$merchant,$campaign,$revision
                );

                if (!$review) {
                    throw new DomainException(
                        'REVIEW_REQUIRED'
                    );
                }

                if ($review['state']!=='pending_review') {
                    if (
                        $review['state']===$decision
                        &&$review['reviewer_user_id']===$actor
                        &&$review['reason']===$reason
                    ) {
                        return array_merge(
                            $review,['replayed'=>true]
                        );
                    }

                    throw new DomainException(
                        'REVIEW_ALREADY_DECIDED'
                    );
                }

                if ($current['state']!=='pending_review') {
                    throw new DomainException(
                        'INVALID_CAMPAIGN_STATE'
                    );
                }

                if ($decision==='approved') {
                    self::validate(
                        $db,$merchant,$current
                    );
                }

                $st=self::q(
                    $db,
                    'UPDATE reward_campaign_reviews
                     SET state=?,reason=?,
                         reviewer_user_id=?,
                         reviewed_at=UTC_TIMESTAMP(3)
                     WHERE merchant_id=?
                       AND campaign_id=?
                       AND config_revision=?
                       AND state=\'pending_review\'',
                    [
                        $decision,$reason,$actor,
                        $merchant,$campaign,$revision
                    ]
                );

                if ($st->rowCount()!==1) {
                    throw new RuntimeException(
                        'REVIEW_SAVE_FAILED'
                    );
                }

                self::transition(
                    $db,$merchant,$campaign,
                    'pending_review',
                    $decision==='approved'
                        ?'approved':'draft'
                );

                return array_merge(
                    self::read(
                        $db,$merchant,$campaign,$revision
                    ),
                    ['replayed'=>false]
                );
            }
        );
    }
}
