<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__.'/ContributionLedger.php';
require_once __DIR__.'/EngagementCredit.php';

final class DailySignin
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            'now',new DateTimeZone('Asia/Shanghai')
        );
    }

    private static function task(
        PDO $db,string $taskId,bool $lock=false
    ): array {
        if (!preg_match('/^[1-9][0-9]{0,19}$/D',$taskId)) {
            throw new InvalidArgumentException('INVALID_TASK');
        }

        $row=self::q(
            $db,
            "SELECT CAST(id AS CHAR) AS id,title,state
             FROM task_definitions
             WHERE id=?
               AND BINARY kind='checkin'".
             ($lock?' FOR UPDATE':''),
            [$taskId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        $reward=self::q(
            $db,
            "SELECT reward_units
             FROM task_reward_configs
             WHERE task_id=?".
             ($lock?' FOR UPDATE':''),
            [$taskId]
        )->fetchColumn();

        $row['reward_units']=$reward===false
            ?null:(string)$reward;

        $row['enabled']=
            $row['state']==='published'
            && EngagementCredit::enabled()
            && $reward!==false
            && (int)$reward>0
            && (int)$reward<=EngagementConfig::MAX_UNITS;

        return $row;
    }

    private static function record(
        PDO $db,int $userId,string $date,bool $lock=false
    ): ?array {
        $row=self::q(
            $db,
            "SELECT CAST(id AS CHAR) AS id,
                    CAST(task_id AS CHAR) AS task_id,
                    signin_date,
                    CAST(reward_units AS CHAR) AS reward_units,
                    CAST(contribution_entry_id AS CHAR)
                        AS contribution_entry_id,
                    created_at
             FROM daily_signin_records
             WHERE user_id=? AND signin_date=?".($lock?" FOR UPDATE":""),
            [$userId,$date]
        )->fetch(PDO::FETCH_ASSOC);

        return $row?:null;
    }

    // Detect an actual reward from the legacy evidence endpoint.
    // Unverified submissions without ledger entries are not sign-ins.
    private static function legacyReward(
        PDO $db,int $userId,DateTimeImmutable $day
    ): bool {
        $utc=new DateTimeZone('UTC');

        $from=$day->setTime(0,0)
            ->setTimezone($utc)->format('Y-m-d H:i:s');

        $until=$day->setTime(0,0)->modify('+1 day')
            ->setTimezone($utc)->format('Y-m-d H:i:s');

        return (bool)self::q(
            $db,
            "SELECT 1
             FROM contribution_entries e
             JOIN contribution_accounts a
               ON a.id=e.account_id
             JOIN task_submissions s
               ON s.user_id=a.user_id
              AND e.event_key=CONCAT('task_',s.id)
             JOIN task_definitions t ON t.id=s.task_id
             WHERE a.user_id=?
               AND a.merchant_id IS NULL
               AND t.kind='checkin'
               AND e.delta_units>0
               AND e.created_at>=?
               AND e.created_at<?
             LIMIT 1",
            [$userId,$from,$until]
        )->fetchColumn();
    }

    public static function status(
        PDO $db,int $userId,string $taskId,
        ?string $month=null
    ): array {
        $now=self::now();
        $date=$now->format('Y-m-d');

        $month=$month??$now->format('Y-m');

        if (!preg_match(
            '/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month
        )) {
            throw new InvalidArgumentException('INVALID_MONTH');
        }

        $start=new DateTimeImmutable(
            $month.'-01',new DateTimeZone('Asia/Shanghai')
        );

        $task=self::task($db,$taskId);

        $today=self::record($db,$userId,$date);

        $legacy=$today===null
            && self::legacyReward($db,$userId,$now);

        $records=self::q(
            $db,
            "SELECT signin_date,
                    CAST(reward_units AS CHAR) AS reward_units,
                    created_at
             FROM daily_signin_records
             WHERE user_id=?
               AND signin_date>=?
               AND signin_date<?
             ORDER BY signin_date",
            [
                $userId,
                $start->format('Y-m-d'),
                $start->modify('+1 month')->format('Y-m-d')
            ]
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'task_id'=>$taskId,
            'title'=>$task['title'],
            'enabled'=>$task['enabled'],
            'reward_units'=>$task['reward_units'],
            'business_date'=>$date,
            'timezone'=>'Asia/Shanghai',
            'signed_today'=>$today!==null,
            'legacy_reward_today'=>$legacy,
            'can_signin'=>$task['enabled']
                && $today===null && !$legacy,
            'today_record'=>$today,
            'month'=>$month,
            'records'=>$records
        ];
    }

    public static function signin(
        PDO $db,int $userId,string $taskId
    ): array {
        if (!$db->inTransaction()) {
            throw new \LogicException('Transaction required');
        }

        // Serialize sign-ins across sessions of the same user.
        $active=self::q(
            $db,
            "SELECT id FROM users
             WHERE id=? AND status=1 FOR UPDATE",
            [$userId]
        )->fetchColumn();

        if (!$active) {
            throw new DomainException('FORBIDDEN');
        }

        $now=self::now();
        $date=$now->format('Y-m-d');

        $task=self::task($db,$taskId,true);

        $prior=self::record($db,$userId,$date,true);

        if ($prior!==null) {
            return [
                'record'=>$prior,
                'credited'=>true,
                'replayed'=>true
            ];
        }

        if (!$task['enabled']) {
            throw new DomainException('SIGNIN_DISABLED');
        }

        if (self::legacyReward($db,$userId,$now)) {
            throw new DomainException('LEGACY_REWARD_EXISTS');
        }

        $reward=(int)$task['reward_units'];

        EngagementCredit::ensureUserAccount($db,$userId);

        $event='signin_'.str_replace('-','',$date);

        $entry=ContributionLedger::postWithinTransaction(
            $db,'user',$userId,$userId,$event,$reward
        );

        if ($entry['replayed']) {
            // An orphaned ledger entry must be investigated,
            // never silently issue another reward.
            throw new DomainException('SIGNIN_INCONSISTENT');
        }

        $entryId=self::q(
            $db,
            "SELECT CAST(e.id AS CHAR)
             FROM contribution_entries e
             JOIN contribution_accounts a
               ON a.id=e.account_id
             WHERE a.user_id=?
               AND a.merchant_id IS NULL
               AND e.event_key=?
               AND e.revision=?
               AND e.delta_units=?",
            [$userId,$event,$entry['revision'],$reward]
        )->fetchColumn();

        if (!$entryId) {
            throw new DomainException('SIGNIN_INCONSISTENT');
        }

        self::q(
            $db,
            "INSERT INTO daily_signin_records
             (user_id,task_id,signin_date,reward_units,
              contribution_entry_id,created_at)
             VALUES (?,?,?,?,?,UTC_TIMESTAMP())",
            [$userId,$taskId,$date,$reward,$entryId]
        );

        $record=self::record($db,$userId,$date);

        if (!$record) {
            throw new DomainException('SIGNIN_INCONSISTENT');
        }

        return [
            'record'=>$record,
            'credited'=>true,
            'replayed'=>false,
            'balance_units'=>$entry['after_units']
        ];
    }
}
