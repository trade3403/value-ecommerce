<?php
declare(strict_types=1);

namespace app;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Storage stays UTC. User-facing calendar days and clock times use Asia/Shanghai.
 */
final class BeijingTime
{
    public static function zone(): DateTimeZone
    {
        return new DateTimeZone('Asia/Shanghai');
    }

    public static function utcZone(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', self::zone()))->format('Y-m-d');
    }

    public static function utcStartOfDay(string $ymd): string
    {
        return self::day($ymd)
            ->setTimezone(self::utcZone())
            ->format('Y-m-d H:i:s');
    }

    public static function utcStartOfNextDay(string $ymd): string
    {
        return self::day($ymd)
            ->modify('+1 day')
            ->setTimezone(self::utcZone())
            ->format('Y-m-d H:i:s');
    }

    public static function beijingToUtc(string $value): string
    {
        $raw = str_replace('T', ' ', trim($value));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $raw .= ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw)) {
            $raw .= ':00';
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, self::zone());
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $raw) {
            throw new \InvalidArgumentException('INVALID_TIME');
        }
        return $dt->setTimezone(self::utcZone())->format('Y-m-d H:i:s');
    }

    public static function beijingDateFromUtc(string $utc): string
    {
        $raw = str_replace('T', ' ', trim($utc));
        if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $raw, $m)) {
            return $m[1];
        }
        if (!preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})/', $raw, $m)) {
            return substr($raw, 0, 10);
        }
        $dt = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            $m[1].' '.$m[2],
            self::utcZone()
        );
        if (!$dt) {
            return $m[1];
        }
        return $dt->setTimezone(self::zone())->format('Y-m-d');
    }

    private static function day(string $ymd): DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, self::zone());
        if (!$dt || $dt->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException('INVALID_DATE');
        }
        return $dt;
    }
}
