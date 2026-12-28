<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/RewardCampaignPolicy.php';

final class RewardCampaignDraft
{
    private static function validId(string $id):bool
    {
        return preg_match(
            '/\A[1-9][0-9]{0,19}\z/D',$id
        )===1
        &&(
            strlen($id)<20
            ||strcmp(
                $id,'18446744073709551615'
            )<=0
        );
    }

    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function read(
        PDO $db,string $merchantId,string $campaignId
    ):array {
        if (
            !self::validId($merchantId)
            ||!self::validId($campaignId)
        ) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $row=self::q(
            $db,
            "SELECT
                CAST(c.id AS CHAR) AS id,
                CAST(c.version_id AS CHAR) AS version_id,
                c.campaign_name,c.state,
                v.revision,v.policy_revision,
                v.config_json,v.config_sha256
             FROM reward_campaigns c
             JOIN reward_campaign_config_versions v
               ON v.merchant_id=c.merchant_id
              AND v.campaign_id=c.id
             WHERE c.merchant_id=? AND c.id=?
             ORDER BY v.revision DESC LIMIT 1",
            [$merchantId,$campaignId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        $config=json_decode(
            $row['config_json'],
            true,32,JSON_THROW_ON_ERROR
        );

        $snapshot=RewardCampaignConfig::snapshot(
            $config
        );

        if (!hash_equals(
            $row['config_sha256'],
            $snapshot['config_sha256']
        )) {
            throw new DomainException(
                'CONFIG_INTEGRITY_FAILED'
            );
        }

        return [
            'id'=>$row['id'],
            'version_id'=>$row['version_id'],
            'campaign_name'=>$row['campaign_name'],
            'state'=>$row['state'],
            'revision'=>(int)$row['revision'],
            'policy_revision'=>(int)$row['policy_revision'],
            'config'=>$snapshot['config'],
            'config_sha256'=>$snapshot['config_sha256'],
            'delivery_enabled'=>false,
            'reward_enabled'=>false,
            'budget_reserved'=>false
        ];
    }

    public static function save(
        PDO $db,
        string $merchantId,
        string $actorId,
        string $versionId,
        ?string $campaignId,
        int $expectedRevision,
        string $name,
        array $config
    ):array {
        foreach ([
            $merchantId,$actorId,$versionId
        ] as $id) {
            if (!self::validId($id)) {
                throw new InvalidArgumentException(
                    'INVALID_REQUEST'
                );
            }
        }

        $name=trim($name);

        if (
            ($campaignId!==null
                &&!self::validId($campaignId))
            ||$expectedRevision<0
            ||$expectedRevision>4294967295
            ||($campaignId===null
                &&$expectedRevision!==0)
            ||$name===''
            ||!mb_check_encoding($name,'UTF-8')
            ||mb_strlen($name,'UTF-8')>160
        ) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        if ($db->inTransaction()) {
            throw new \RuntimeException(
                'UNEXPECTED_TRANSACTION'
            );
        }

        $snapshot=RewardCampaignConfig::snapshot(
            $config
        );

        $config=$snapshot['config'];

        $db->beginTransaction();

        try {
            // Same merchant lock as policy updates.
            $merchant=self::q(
                $db,
                'SELECT id FROM merchants
                 WHERE id=? FOR UPDATE',
                [$merchantId]
            )->fetchColumn();

            if ($merchant===false) {
                throw new DomainException('NOT_FOUND');
            }

            $policy=RewardCampaignPolicy::latest(
                $db,$merchantId
            );

            RewardCampaignPolicy::authorize(
                $policy['policy']??null,$config
            );

            // Reuse the actual approved-media
            // ownership and hash binding service.
            MerchantRewardMedia::resolve(
                $db,$merchantId,$versionId
            );

            if ($campaignId===null) {
                $existing=self::q(
                    $db,
                    "SELECT id FROM reward_campaigns
                     WHERE merchant_id=?
                       AND version_id=?
                       AND state='draft'
                     LIMIT 1",
                    [$merchantId,$versionId]
                )->fetchColumn();

                if ($existing!==false) {
                    throw new DomainException(
                        'CAMPAIGN_DRAFT_EXISTS'
                    );
                }

                self::q(
                    $db,
                    "INSERT INTO reward_campaigns
                     (merchant_id,version_id,
                      campaign_name,actor_user_id)
                     VALUES (?,?,?,?)",
                    [
                        $merchantId,$versionId,
                        $name,$actorId
                    ]
                );

                $campaignId=$db->lastInsertId();
                $revision=1;

            } else {
                $current=self::read(
                    $db,$merchantId,$campaignId
                );

                if (
                    $current['version_id']!==$versionId
                    ||$current['state']!=='draft'
                ) {
                    throw new DomainException(
                        'CAMPAIGN_NOT_EDITABLE'
                    );
                }

                if (
                    $current['revision']
                    !==$expectedRevision
                ) {
                    throw new DomainException(
                        'CAMPAIGN_REVISION_CONFLICT'
                    );
                }

                if (
                    $current['policy_revision']
                        ===$policy['revision']
                    &&$current['campaign_name']===$name
                    &&hash_equals(
                        $current['config_sha256'],
                        $snapshot['config_sha256']
                    )
                ) {
                    $db->commit();

                    return array_merge(
                        $current,['changed'=>false]
                    );
                }

                if ($expectedRevision>=4294967295) {
                    throw new DomainException(
                        'REVISION_EXHAUSTED'
                    );
                }

                $revision=$expectedRevision+1;

                self::q(
                    $db,
                    "UPDATE reward_campaigns
                     SET campaign_name=?,
                         updated_at=UTC_TIMESTAMP(3)
                     WHERE merchant_id=? AND id=?
                       AND state='draft'",
                    [$name,$merchantId,$campaignId]
                );
            }

            self::q(
                $db,
                "INSERT INTO reward_campaign_config_versions
                 (
                    merchant_id,campaign_id,revision,
                    policy_revision,funding_party,
                    budget_unit,total_budget_units,
                    daily_budget_units,reward_units,
                    min_watch_seconds,daily_claim_limit,
                    repeat_reward_enabled,
                    starts_at,ends_at,
                    config_json,config_sha256,
                    actor_user_id
                 )
                 VALUES (
                    ?,?,?,?,?,?,?,?,?,?,
                    ?,?,?,?,?,?,?
                 )",
                [
                    $merchantId,$campaignId,$revision,
                    $policy['revision'],
                    $config['funding_party'],
                    $config['budget_unit'],
                    $config['total_budget_units'],
                    $config['daily_budget_units'],
                    $config['reward_units'],
                    $config['min_watch_seconds'],
                    $config['daily_claim_limit'],
                    $config['repeat_reward_enabled']?1:0,
                    $config['starts_at'],
                    $config['ends_at'],
                    $snapshot['config_json'],
                    $snapshot['config_sha256'],
                    $actorId
                ]
            );

            $result=self::read(
                $db,$merchantId,$campaignId
            );

            if ($result['revision']!==$revision) {
                throw new \RuntimeException(
                    'CAMPAIGN_SAVE_FAILED'
                );
            }

            $db->commit();

            return array_merge(
                $result,['changed'=>true]
            );

        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }

    public static function reopen(
        PDO $db,string $merchantId,string $campaignId
    ):array {
        if (
            !self::validId($merchantId)
            ||!self::validId($campaignId)
        ) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        if ($db->inTransaction()) {
            throw new \RuntimeException(
                'UNEXPECTED_TRANSACTION'
            );
        }

        $db->exec(
            'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
        );
        $db->beginTransaction();

        try {
            $found=self::q(
                $db,
                'SELECT id FROM merchants
                 WHERE id=? FOR UPDATE',
                [$merchantId]
            )->fetchColumn();

            if ($found===false) {
                throw new DomainException('NOT_FOUND');
            }

            $current=self::read(
                $db,$merchantId,$campaignId
            );

            if (!in_array(
                $current['state'],
                ['approved','paused'],
                true
            )) {
                throw new DomainException(
                    'CAMPAIGN_NOT_EDITABLE'
                );
            }

            $spent=(int)self::q(
                $db,
                "SELECT COALESCE(SUM(
                    CASE WHEN state='consumed'
                    THEN amount ELSE 0 END
                 ),0)
                 FROM reward_campaign_reservations
                 WHERE merchant_id=? AND campaign_id=?",
                [$merchantId,$campaignId]
            )->fetchColumn();

            $open=(int)self::q(
                $db,
                "SELECT COUNT(*)
                 FROM reward_campaign_reservations
                 WHERE merchant_id=? AND campaign_id=?
                   AND state='reserved'",
                [$merchantId,$campaignId]
            )->fetchColumn();

            if ($spent>0||$open>0) {
                throw new DomainException(
                    'CAMPAIGN_HAS_BUDGET_ACTIVITY'
                );
            }

            $st=self::q(
                $db,
                "UPDATE reward_campaigns
                 SET state='draft',
                     updated_at=UTC_TIMESTAMP(3)
                 WHERE merchant_id=? AND id=?
                   AND state=?",
                [$merchantId,$campaignId,$current['state']]
            );

            if ($st->rowCount()!==1) {
                throw new DomainException(
                    'CAMPAIGN_STATE_CONFLICT'
                );
            }

            $db->commit();

            return self::read(
                $db,$merchantId,$campaignId
            );
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }
}
