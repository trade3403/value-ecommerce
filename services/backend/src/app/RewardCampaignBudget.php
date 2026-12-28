<?php
declare(strict_types=1);

namespace app;

use DomainException;
use InvalidArgumentException;

final class RewardCampaignBudget
{
    private static function integer(
        mixed $value,string $field
    ):int {
        if (!is_int($value)||$value<0) {
            throw new InvalidArgumentException(
                'INVALID_BUDGET:'.$field
            );
        }

        return $value;
    }

    public static function balance(array $state):array
    {
        $fields=[
            'total_limit',
            'daily_limit',
            'total_spent',
            'daily_spent',
            'total_reserved',
            'daily_reserved'
        ];

        if (
            array_diff(array_keys($state),$fields)
            ||array_diff($fields,array_keys($state))
        ) {
            throw new InvalidArgumentException(
                'INVALID_BUDGET_FIELDS'
            );
        }

        foreach ($fields as $field) {
            self::integer($state[$field],$field);
        }

        $total=$state['total_limit'];
        $daily=$state['daily_limit'];

        if (
            $total===0
            ||$daily===0
            ||$daily>$total
            ||$state['daily_spent']>$state['total_spent']
            ||$state['daily_reserved']>$state['total_reserved']
        ) {
            throw new DomainException(
                'BUDGET_INTEGRITY_FAILED'
            );
        }

        // Subtraction first prevents integer overflow.
        if (
            $state['total_spent']>$total
            ||$state['total_reserved']
                >$total-$state['total_spent']
            ||$state['daily_spent']>$daily
            ||$state['daily_reserved']
                >$daily-$state['daily_spent']
        ) {
            throw new DomainException(
                'BUDGET_INTEGRITY_FAILED'
            );
        }

        $totalAvailable=$total
            -$state['total_spent']
            -$state['total_reserved'];

        $dailyAvailable=$daily
            -$state['daily_spent']
            -$state['daily_reserved'];

        return [
            'total_available'=>$totalAvailable,
            'daily_available'=>$dailyAvailable,
            'available'=>min(
                $totalAvailable,$dailyAvailable
            ),
            'exhausted'=>
                min($totalAvailable,$dailyAvailable)===0
        ];
    }

    private static function amount(int $amount):void
    {
        if ($amount<=0) {
            throw new InvalidArgumentException(
                'INVALID_BUDGET_AMOUNT'
            );
        }
    }

    // Pure calculation only.
    // Caller must lock and persist the actual account.
    public static function reserve(
        array $state,int $amount
    ):array {
        self::amount($amount);

        $balance=self::balance($state);

        if ($amount>$balance['available']) {
            throw new DomainException(
                'INSUFFICIENT_CAMPAIGN_BUDGET'
            );
        }

        $state['total_reserved']+=$amount;
        $state['daily_reserved']+=$amount;

        self::balance($state);

        return $state;
    }

    public static function release(
        array $state,int $amount
    ):array {
        self::amount($amount);
        self::balance($state);

        if (
            $amount>$state['total_reserved']
            ||$amount>$state['daily_reserved']
        ) {
            throw new DomainException(
                'INVALID_RESERVATION_AMOUNT'
            );
        }

        $state['total_reserved']-=$amount;
        $state['daily_reserved']-=$amount;

        self::balance($state);

        return $state;
    }

    public static function consume(
        array $state,int $amount
    ):array {
        // Move reserved budget into spent budget.
        // This does not debit any financial account.
        $state=self::release($state,$amount);

        $state['total_spent']+=$amount;
        $state['daily_spent']+=$amount;

        self::balance($state);

        return $state;
    }

    public static function cost(
        string $unit,int $rewardUnits,
        ?int $configuredCashCost=null
    ):int {
        self::amount($rewardUnits);

        if ($unit==='reward_units') {
            if ($configuredCashCost!==null) {
                throw new InvalidArgumentException(
                    'UNEXPECTED_CASH_COST'
                );
            }

            return $rewardUnits;
        }

        if ($unit==='cny_fen') {
            if (
                $configuredCashCost===null
                ||$configuredCashCost<=0
            ) {
                throw new DomainException(
                    'CASH_COST_RULE_REQUIRED'
                );
            }

            return $configuredCashCost;
        }

        throw new InvalidArgumentException(
            'INVALID_BUDGET_UNIT'
        );
    }
}
