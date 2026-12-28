<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/RewardCampaignConfig.php';

final class RewardCampaignPolicy
{
    private static function fail(string $field):never
    {
        throw new InvalidArgumentException(
            'INVALID_POLICY:'.$field
        );
    }

    private static function fields(
        array $data,array $fields
    ):void {
        if (
            array_diff(array_keys($data),$fields)
            ||array_diff($fields,array_keys($data))
        ) {
            self::fail('fields');
        }
    }

    private static function positive(
        mixed $value,string $field
    ):int {
        if (!is_int($value)||$value<1) {
            self::fail($field);
        }

        return $value;
    }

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

    public static function validate(array $input):array
    {
        $fields=[
            'enabled',
            'modes',
            'min_reward_units',
            'max_reward_units',
            'min_watch_seconds',
            'max_watch_seconds',
            'max_daily_claim_limit',
            'allow_repeat_reward'
        ];

        self::fields($input,$fields);

        foreach ([
            'enabled','allow_repeat_reward'
        ] as $key) {
            if (!is_bool($input[$key])) {
                self::fail($key);
            }
        }

        foreach ([
            'min_reward_units',
            'max_reward_units',
            'min_watch_seconds',
            'max_watch_seconds',
            'max_daily_claim_limit'
        ] as $key) {
            self::positive($input[$key],$key);
        }

        if (
            $input['min_reward_units']
                >$input['max_reward_units']
        ) {
            self::fail('reward_range');
        }

        if (
            $input['min_watch_seconds']
                >$input['max_watch_seconds']
            ||$input['max_watch_seconds']>86400
        ) {
            self::fail('watch_range');
        }

        if (
            $input['max_daily_claim_limit']
                >4294967295
        ) {
            self::fail('max_daily_claim_limit');
        }

        if (
            !is_array($input['modes'])
            ||!array_is_list($input['modes'])
            ||count($input['modes'])>4
            ||(
                $input['enabled']
                &&$input['modes']===[]
            )
        ) {
            self::fail('modes');
        }

        $modes=[];

        foreach ($input['modes'] as $mode) {
            if (!is_array($mode)) {
                self::fail('mode');
            }

            self::fields($mode,[
                'funding_party',
                'budget_unit',
                'max_total_budget_units',
                'max_daily_budget_units'
            ]);

            if (!in_array(
                $mode['funding_party'],
                ['merchant','platform'],true
            )) {
                self::fail('funding_party');
            }

            if (!in_array(
                $mode['budget_unit'],
                ['reward_units','cny_fen'],true
            )) {
                self::fail('budget_unit');
            }

            $total=self::positive(
                $mode['max_total_budget_units'],
                'max_total_budget_units'
            );

            $daily=self::positive(
                $mode['max_daily_budget_units'],
                'max_daily_budget_units'
            );

            if ($daily>$total) {
                self::fail('budget_range');
            }

            if (
                $mode['budget_unit']==='reward_units'
                &&$daily<$input['min_reward_units']
            ) {
                self::fail('budget_reward_range');
            }

            $key=$mode['funding_party']
                .':'.$mode['budget_unit'];

            if (isset($modes[$key])) {
                self::fail('duplicate_mode');
            }

            $modes[$key]=[
                'funding_party'=>$mode['funding_party'],
                'budget_unit'=>$mode['budget_unit'],
                'max_total_budget_units'=>$total,
                'max_daily_budget_units'=>$daily
            ];
        }

        ksort($modes,SORT_STRING);

        $input['modes']=array_values($modes);

        $normalized=[];

        foreach ($fields as $field) {
            $normalized[$field]=$input[$field];
        }

        return $normalized;
    }

    public static function snapshot(array $input):array
    {
        $policy=self::validate($input);

        $json=json_encode(
            $policy,
            JSON_THROW_ON_ERROR|
            JSON_UNESCAPED_UNICODE|
            JSON_UNESCAPED_SLASHES
        );

        return [
            'policy'=>$policy,
            'policy_json'=>$json,
            'policy_sha256'=>hash('sha256',$json)
        ];
    }

    public static function authorize(
        ?array $policy,array $config
    ):array {
        if ($policy===null) {
            throw new DomainException(
                'CAMPAIGN_POLICY_REQUIRED'
            );
        }

        $policy=self::validate($policy);

        if (!$policy['enabled']) {
            throw new DomainException(
                'CAMPAIGN_NOT_AUTHORIZED'
            );
        }

        $config=RewardCampaignConfig::validate(
            $config
        );

        $allowed=null;

        foreach ($policy['modes'] as $mode) {
            if (
                $mode['funding_party']
                    ===$config['funding_party']
                &&$mode['budget_unit']
                    ===$config['budget_unit']
            ) {
                $allowed=$mode;
                break;
            }
        }

        if ($allowed===null) {
            throw new DomainException(
                'FUNDING_MODE_NOT_AUTHORIZED'
            );
        }

        if (
            $config['total_budget_units']
                >$allowed['max_total_budget_units']
            ||$config['daily_budget_units']
                >$allowed['max_daily_budget_units']
        ) {
            throw new DomainException(
                'BUDGET_POLICY_EXCEEDED'
            );
        }

        if (
            $config['reward_units']
                <$policy['min_reward_units']
            ||$config['reward_units']
                >$policy['max_reward_units']
        ) {
            throw new DomainException(
                'REWARD_POLICY_EXCEEDED'
            );
        }

        if (
            $config['min_watch_seconds']
                <$policy['min_watch_seconds']
            ||$config['min_watch_seconds']
                >$policy['max_watch_seconds']
        ) {
            throw new DomainException(
                'WATCH_POLICY_EXCEEDED'
            );
        }

        if (
            $config['daily_claim_limit']
                >$policy['max_daily_claim_limit']
        ) {
            throw new DomainException(
                'CLAIM_POLICY_EXCEEDED'
            );
        }

        if (
            $config['repeat_reward_enabled']
            &&!$policy['allow_repeat_reward']
        ) {
            throw new DomainException(
                'REPEAT_REWARD_NOT_AUTHORIZED'
            );
        }

        return [
            'configuration_authorized'=>true,
            'delivery_enabled'=>false,
            'budget_reserved'=>false,
            'reward_enabled'=>false
        ];
    }

    public static function save(
        PDO $db,
        string $merchantId,
        string $actorId,
        int $expectedRevision,
        array $policy
    ):array {
        if (
            !self::validId($merchantId)
            ||!self::validId($actorId)
            ||$expectedRevision<0
            ||$expectedRevision>4294967295
        ) {
            self::fail('identity_or_revision');
        }

        if ($db->inTransaction()) {
            throw new \RuntimeException(
                'UNEXPECTED_TRANSACTION'
            );
        }

        $snapshot=self::snapshot($policy);

        $db->beginTransaction();

        try {
            // Serialize all policy changes for this merchant.
            $st=$db->prepare(
                'SELECT id FROM merchants
                 WHERE id=? FOR UPDATE'
            );

            $st->execute([$merchantId]);

            if ($st->fetchColumn()===false) {
                throw new DomainException('NOT_FOUND');
            }

            $current=self::latest(
                $db,$merchantId
            );

            $revision=$current['revision']??0;

            if ($revision!==$expectedRevision) {
                throw new DomainException(
                    'POLICY_REVISION_CONFLICT'
                );
            }

            if (
                $current!==null
                &&hash_equals(
                    $current['policy_sha256'],
                    $snapshot['policy_sha256']
                )
            ) {
                $db->commit();

                return array_merge($current,[
                    'changed'=>false
                ]);
            }

            if ($revision>=4294967295) {
                throw new DomainException(
                    'POLICY_REVISION_EXHAUSTED'
                );
            }

            $next=$revision+1;

            $st=$db->prepare(
                "INSERT INTO reward_campaign_policy_versions
                 (merchant_id,revision,enabled,
                  policy_json,policy_sha256,actor_user_id)
                 VALUES (?,?,?,?,?,?)"
            );

            $st->execute([
                $merchantId,
                $next,
                $snapshot['policy']['enabled']?1:0,
                $snapshot['policy_json'],
                $snapshot['policy_sha256'],
                $actorId
            ]);

            $result=self::latest(
                $db,$merchantId
            );

            if (
                $result===null
                ||$result['revision']!==$next
                ||!hash_equals(
                    $result['policy_sha256'],
                    $snapshot['policy_sha256']
                )
            ) {
                throw new \RuntimeException(
                    'POLICY_SAVE_FAILED'
                );
            }

            $db->commit();

            return array_merge($result,[
                'changed'=>true
            ]);

        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }

    public static function latest(
        PDO $db,string $merchantId
    ):?array {
        if (!self::validId($merchantId)) {
            self::fail('merchant_id');
        }

        $st=$db->prepare(
            "SELECT
                CAST(id AS CHAR) AS id,
                revision,enabled,
                policy_json,policy_sha256
             FROM reward_campaign_policy_versions
             WHERE merchant_id=?
             ORDER BY revision DESC
             LIMIT 1"
        );

        $st->execute([$merchantId]);

        $row=$st->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $policy=json_decode(
            $row['policy_json'],
            true,32,JSON_THROW_ON_ERROR
        );

        if (!is_array($policy)) {
            throw new DomainException(
                'POLICY_INTEGRITY_FAILED'
            );
        }

        $snapshot=self::snapshot($policy);

        if (
            !hash_equals(
                $row['policy_sha256'],
                $snapshot['policy_sha256']
            )
            ||(string)$row['enabled']
                !==($policy['enabled']?'1':'0')
        ) {
            throw new DomainException(
                'POLICY_INTEGRITY_FAILED'
            );
        }

        return [
            'id'=>$row['id'],
            'revision'=>(int)$row['revision'],
            'policy'=>$snapshot['policy'],
            'policy_sha256'=>$snapshot['policy_sha256']
        ];
    }
}
