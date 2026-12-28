<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__.'/EngagementConfig.php';

final class AdminSigninOps
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private static function task(
        PDO $db,bool $lock=false
    ): array {
        // Reuse the existing published daily sign-in definition.
        // Never create or activate additional draft test tasks.
        $row=self::q(
            $db,
            "SELECT CAST(id AS CHAR) AS id,title,state
             FROM task_definitions
             WHERE task_key='DEMO-TASK-0001'
               AND BINARY kind='checkin'".
             ($lock?' FOR UPDATE':'')
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    public static function config(PDO $db): array
    {
        $task=self::task($db);

        $reward=self::q(
            $db,
            "SELECT CAST(reward_units AS CHAR)
             FROM task_reward_configs
             WHERE task_id=?",
            [$task['id']]
        )->fetchColumn();

        $task['reward_units']=$reward===false
            ?null:(string)$reward;

        $task['enabled']=$task['state']==='published';

        $task['credit_executable']=
            EngagementConfig::creditExecutable();

        $task['consumer_available']=
            getenv('CONSUMER_TASKS_ENABLED')==='1'
            && getenv('CONSUMER_TASK_SUBMIT_ENABLED')==='1';

        $task['timezone']='Asia/Shanghai';

        return $task;
    }

    public static function save(
        PDO $db,int $actor,string $raw
    ): array {
        if (!$db->inTransaction()) {
            throw new \LogicException('Transaction required');
        }

        if (strlen($raw)>4096) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $data=json_decode(
            $raw,true,8,JSON_THROW_ON_ERROR
        );

        if (!is_array($data)
            || array_is_list($data)
            || array_diff(
                array_keys($data),
                ['enabled','reward_units']
            )
            || !array_key_exists('enabled',$data)
            || !array_key_exists('reward_units',$data)
            || !is_bool($data['enabled'])) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $value=$data['reward_units'];

        if ((!is_string($value)&&!is_int($value))
            || !preg_match(
                '/^(0|[1-9][0-9]{0,9})$/D',
                (string)$value
            )
            || (int)$value>EngagementConfig::MAX_UNITS
            || ($data['enabled']&&(int)$value<1)) {
            throw new InvalidArgumentException('INVALID_UNITS');
        }

        $task=self::task($db,true);

        self::q(
            $db,
            "INSERT INTO task_reward_configs
             (task_id,reward_units,actor_user_id)
             VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE
               reward_units=VALUES(reward_units),
               actor_user_id=VALUES(actor_user_id)",
            [$task['id'],(int)$value,$actor]
        );

        self::q(
            $db,
            "UPDATE task_definitions
             SET state=?
             WHERE id=?",
            [
                $data['enabled']?'published':'draft',
                $task['id']
            ]
        );

        return self::config($db);
    }

    public static function records(
        PDO $db,array $query
    ): array {
        if (array_diff(
            array_keys($query),
            ['page','page_size','date']
        )) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $page=$query['page']??'1';
        $size=$query['page_size']??'20';

        foreach ([$page,$size] as $value) {
            if (!is_string($value)
                || !preg_match(
                    '/^[1-9][0-9]{0,4}$/D',$value
                )) {
                throw new InvalidArgumentException(
                    'INVALID_REQUEST'
                );
            }
        }

        $page=(int)$page;
        $size=(int)$size;

        if ($page>10000 || $size>100) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $today=(new DateTimeImmutable(
            'now',new DateTimeZone('Asia/Shanghai')
        ))->format('Y-m-d');

        $date=$query['date']??'';

        if (!is_string($date)) {
            throw new InvalidArgumentException('INVALID_DATE');
        }

        if ($date!=='') {
            if (!preg_match(
                '/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',
                $date
            )) {
                throw new InvalidArgumentException('INVALID_DATE');
            }

            [$y,$m,$d]=array_map(
                'intval',explode('-',$date)
            );

            if (!checkdate($m,$d,$y)) {
                throw new InvalidArgumentException('INVALID_DATE');
            }
        }

        $summary=self::q(
            $db,
            "SELECT COUNT(*) AS users,
                    COALESCE(SUM(reward_units),0)
                        AS reward_units
             FROM daily_signin_records
             WHERE signin_date=?",
            [$today]
        )->fetch(PDO::FETCH_ASSOC);

        $scope=" FROM daily_signin_records d
                 JOIN users u ON u.id=d.user_id
                 WHERE 1=1";

        $args=[];

        if ($date!=='') {
            $scope.=" AND d.signin_date=?";
            $args[]=$date;
        }

        $total=(int)self::q(
            $db,'SELECT COUNT(*)'.$scope,$args
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT CAST(d.id AS CHAR) AS id,
                    u.public_id AS user_public_id,
                    d.signin_date,
                    CAST(d.reward_units AS CHAR)
                        AS reward_units,
                    CAST(d.contribution_entry_id AS CHAR)
                        AS contribution_entry_id,
                    d.created_at".
            $scope.
            ' ORDER BY d.signin_date DESC,d.id DESC
              LIMIT '.$size.' OFFSET '.(($page-1)*$size),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'total'=>$total,
            'page'=>$page,
            'page_size'=>$size,
            'business_date'=>$today,
            'today_users'=>(string)$summary['users'],
            'today_reward_units'=>
                (string)$summary['reward_units']
        ];
    }
}
