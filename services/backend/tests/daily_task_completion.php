<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/app/DailyTaskCompletion.php';
require_once dirname(__DIR__).'/src/app/BeijingTime.php';

use app\BeijingTime;
use app\DailyTaskCompletion;

function expect_eq($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, $label.' expected '.var_export($expected, true).' got '.var_export($actual, true)."\n");
        exit(1);
    }
}

function expect_throw(callable $fn, string $class, string $label): void
{
    try {
        $fn();
        fwrite(STDERR, $label." expected throw\n");
        exit(1);
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            fwrite(STDERR, $label.' wrong exception '.$e::class."\n");
            exit(1);
        }
    }
}

expect_eq(DailyTaskCompletion::parseTarget('1'), 1, 'target 1');
expect_eq(DailyTaskCompletion::parseTarget(3), 3, 'target 3');
expect_throw(static fn () => DailyTaskCompletion::parseTarget('0'), InvalidArgumentException::class, 'target 0');
expect_eq(DailyTaskCompletion::parseVideoId(''), null, 'empty video');
expect_eq(DailyTaskCompletion::parseVideoId('600052'), '600052', 'video id');
expect_throw(static fn () => DailyTaskCompletion::parseVideoId('abc'), InvalidArgumentException::class, 'bad video');
expect_eq(DailyTaskCompletion::parseState('published'), 'published', 'published');
expect_eq(DailyTaskCompletion::defaultCopy('video')['title'], '观看短视频', 'video title');
expect_eq(DailyTaskCompletion::defaultCopy('video')['description'], '观看已发布短视频', 'video desc unspecified');
expect_eq(DailyTaskCompletion::defaultCopy('browse')['description'], '浏览推荐商品页面', 'browse desc');
expect_eq(DailyTaskCompletion::defaultCopy('follow')['description'], '关注感兴趣的店铺', 'follow desc');
expect_eq(DailyTaskCompletion::isActionKind('checkin'), false, 'checkin not action');
$src = file_get_contents(dirname(__DIR__).'/src/app/DailyTaskCompletion.php');
expect_eq(str_contains($src, 'created_at>=? AND created_at<?'), true, 'follow counts today favorites');
expect_eq(substr_count($src, 'COUNT(DISTINCT e.video_id)'), 2, 'video progress counts distinct videos');
expect_eq(str_contains($src, 'LIMIT {$size} OFFSET {$offset}'), true, 'records paginate in SQL');
expect_eq(str_contains($src, '观看指定视频内容'), true, 'specified video copy');
expect_eq(BeijingTime::today() !== '', true, 'beijing today');

echo "daily_task_completion ok\n";
