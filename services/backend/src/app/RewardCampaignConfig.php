<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;
use DateTimeImmutable;
use DateTimeZone;

final class RewardCampaignConfig
{
    private static function fail(string $field):never
    {
        throw new InvalidArgumentException(
            'INVALID_CONFIG:'.$field
        );
    }

    private static function positive(
        mixed $value,string $field
    ):int {
        if (!is_int($value)||$value<1) {
            self::fail($field);
        }

        return $value;
    }

    private static function utc(
        mixed $value,string $field
    ):DateTimeImmutable {
        if (!is_string($value)) {
            self::fail($field);
        }

        $date=DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $value,
            new DateTimeZone('UTC')
        );

        if (
            !$date
            ||$date->format('Y-m-d H:i:s')!==$value
            ||(int)$date->format('Y')<1000
        ) {
            self::fail($field);
        }

        return $date;
    }

    public static function validate(
        array $input
    ):array {
        $fields=[
            'funding_party',
            'budget_unit',
            'total_budget_units',
            'daily_budget_units',
            'reward_units',
            'min_watch_seconds',
            'daily_claim_limit',
            'repeat_reward_enabled',
            'starts_at',
            'ends_at'
        ];

        if (
            array_diff(array_keys($input),$fields)
            ||array_diff($fields,array_keys($input))
        ) {
            self::fail('fields');
        }

        if (!in_array(
            $input['funding_party'],
            ['platform','merchant'],
            true
        )) {
            self::fail('funding_party');
        }

        if (!in_array(
            $input['budget_unit'],
            ['reward_units','cny_fen'],
            true
        )) {
            self::fail('budget_unit');
        }

        $total=self::positive(
            $input['total_budget_units'],
            'total_budget_units'
        );

        $daily=self::positive(
            $input['daily_budget_units'],
            'daily_budget_units'
        );

        $reward=self::positive(
            $input['reward_units'],
            'reward_units'
        );

        $watch=self::positive(
            $input['min_watch_seconds'],
            'min_watch_seconds'
        );

        $claims=self::positive(
            $input['daily_claim_limit'],
            'daily_claim_limit'
        );

        if ($daily>$total) {
            self::fail('daily_budget_units');
        }

        if (
            $input['budget_unit']==='reward_units'
            &&$reward>$daily
        ) {
            self::fail('reward_units');
        }

        // Technical media-duration limit.
        // This is not an operating reward rule.
        if ($watch>86400) {
            self::fail('min_watch_seconds');
        }

        if ($claims>4294967295) {
            self::fail('daily_claim_limit');
        }

        if (!is_bool(
            $input['repeat_reward_enabled']
        )) {
            self::fail('repeat_reward_enabled');
        }

        $start=self::utc(
            $input['starts_at'],'starts_at'
        );

        $end=self::utc(
            $input['ends_at'],'ends_at'
        );

        if ($end<=$start) {
            self::fail('ends_at');
        }

        $normalized=[];

        foreach ($fields as $field) {
            $normalized[$field]=$input[$field];
        }

        return $normalized;
    }

    public static function snapshot(
        array $input
    ):array {
        $config=self::validate($input);

        $json=json_encode(
            $config,
            JSON_THROW_ON_ERROR|
            JSON_UNESCAPED_UNICODE|
            JSON_UNESCAPED_SLASHES
        );

        return [
            'config'=>$config,
            'config_json'=>$json,
            'config_sha256'=>hash('sha256',$json),
            'timezone'=>'UTC'
        ];
    }
}
