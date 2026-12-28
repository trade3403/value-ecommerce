<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/app/BeijingTime.php';

use app\BeijingTime;

function expect_eq($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, $label.' expected '.$expected.' got '.$actual."\n");
        exit(1);
    }
}

expect_eq(BeijingTime::utcStartOfDay('2026-12-25'), '2026-12-24 16:00:00', 'day start');
expect_eq(BeijingTime::utcStartOfNextDay('2026-12-25'), '2026-12-25 16:00:00', 'next day');
expect_eq(BeijingTime::beijingToUtc('2026-12-25 16:44:12'), '2026-12-25 08:44:12', 'to utc');
expect_eq(BeijingTime::beijingDateFromUtc('2026-12-25 16:30:00'), '2026-12-26', 'from utc');
$shanghaiToday=(new DateTimeImmutable('now', BeijingTime::zone()))->format('Y-m-d');
expect_eq(BeijingTime::today(), $shanghaiToday, 'today shanghai');
echo "beijing_time ok\n";
