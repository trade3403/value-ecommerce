<?php
declare(strict_types=1);

namespace app;

use InvalidArgumentException;
use RuntimeException;

final class RewardCampaignAmount
{
    public const PHP_MAX='9223372036854775807';
    public const JS_SAFE_MAX='9007199254740991';
    public const BIGINT_UNSIGNED_MAX='18446744073709551615';

    public static function parse(
        mixed $value,bool $allowZero=false
    ):int {
        if (is_int($value)) {
            $raw=(string)$value;
        } elseif (is_string($value)) {
            $raw=$value;
        } else {
            throw new InvalidArgumentException(
                'INVALID_AMOUNT'
            );
        }

        if (
            !preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$raw)
            ||(!$allowZero&&$raw==='0')
            ||strlen($raw)>strlen(self::PHP_MAX)
            ||(
                strlen($raw)===strlen(self::PHP_MAX)
                &&strcmp($raw,self::PHP_MAX)>0
            )
        ) {
            throw new InvalidArgumentException(
                'INVALID_AMOUNT'
            );
        }

        return (int)$raw;
    }

    public static function fromDatabase(mixed $value):int
    {
        $raw=(string)$value;

        if (
            !preg_match('/\A[0-9]+\z/D',$raw)
            ||strlen($raw)>strlen(self::PHP_MAX)
            ||(
                strlen($raw)===strlen(self::PHP_MAX)
                &&strcmp($raw,self::PHP_MAX)>0
            )
        ) {
            throw new RuntimeException(
                'FUNDING_INTEGER_OVERFLOW'
            );
        }

        return (int)$raw;
    }

    public static function add(int $left,int $right):int
    {
        if ($left<0||$right<0) {
            throw new RuntimeException(
                'FUNDING_INTEGER_OVERFLOW'
            );
        }

        if ($right>PHP_INT_MAX-$left) {
            throw new RuntimeException(
                'FUNDING_INTEGER_OVERFLOW'
            );
        }

        return $left+$right;
    }

    public static function sub(int $left,int $right):int
    {
        if ($left<0||$right<0||$right>$left) {
            throw new RuntimeException(
                'FUNDING_INTEGER_OVERFLOW'
            );
        }

        return $left-$right;
    }

    public static function jsSafe(int $value):bool
    {
        return $value>=0
            &&$value<=9007199254740991;
    }
}
