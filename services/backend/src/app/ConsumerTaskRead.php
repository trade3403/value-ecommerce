<?php
declare(strict_types=1);
namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

/** Read-only task projection. Publication and verification remain separate workflows. */
final class ConsumerTaskRead
{
    private static function q(PDO $db,string $sql,array $args=[]):\PDOStatement
    {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }
    private static function number(mixed $v,int $max):int
    {
        if (!is_string($v)||!preg_match('/^[1-9][0-9]{0,6}$/D',$v)||(int)$v>$max) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return (int)$v;
    }
    public static function read(PDO $db,string $user,string $action,array $query):array
    {
        if (!$db->inTransaction()) throw new \LogicException('Transaction required');
        if (!preg_match('/^[1-9][0-9]{0,19}$/D',$user)||!self::q($db,'SELECT id FROM users WHERE id=CAST(? AS UNSIGNED) AND status=1',[$user])->fetchColumn()) {
            throw new DomainException('FORBIDDEN');
        }
        $allowed=match($action){
            'list','submissions','completions'=>['page','page_size'],
            'detail'=>['id'],
            default=>throw new InvalidArgumentException('INVALID_REQUEST')
        };
        if (array_diff(array_keys($query),$allowed)!==[]) throw new InvalidArgumentException('INVALID_REQUEST');
        require_once __DIR__.'/DailySignin.php';
        require_once __DIR__.'/DailyTaskCompletion.php';
        if ($action==='detail') {
            $id=$query['id']??null;
            if (!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)
                ||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0)) throw new InvalidArgumentException('INVALID_REQUEST');
            $row=self::q($db,"SELECT CAST(id AS CHAR) AS id,kind,title FROM task_definitions
                WHERE id=CAST(? AS UNSIGNED) AND BINARY state='published'",[$id])->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('NOT_FOUND');
            $mine=self::q($db,"SELECT CAST(id AS CHAR) AS id,state,created_at FROM task_submissions
                WHERE task_id=CAST(? AS UNSIGNED) AND user_id=CAST(? AS UNSIGNED) ORDER BY id DESC LIMIT 1",[$id,$user])->fetch(PDO::FETCH_ASSOC);
            $row['own_submission']=$mine===false?null:$mine;
            if ((string)(int)$user!==$user) {
                throw new DomainException('FORBIDDEN');
            }
            if ($row['kind']==='checkin') {
                $signin=DailySignin::status($db,(int)$user,(string)$row['id']);
                $row['signin']=[
                    'signed_today'=>$signin['signed_today'],
                    'legacy_reward_today'=>$signin['legacy_reward_today'],
                    'reward_units'=>$signin['reward_units'],
                    'can_signin'=>$signin['can_signin'] && getenv('CONSUMER_TASK_SUBMIT_ENABLED')==='1',
                    'business_date'=>$signin['business_date']
                ];
                $row['completed_today']=$signin['signed_today'] || $signin['legacy_reward_today'];
                $row['description']=DailyTaskCompletion::defaultCopy('checkin')['description'];
            } elseif (DailyTaskCompletion::isActionKind((string)$row['kind'])) {
                $status=DailyTaskCompletion::status($db,(int)$user,(string)$row['id']);
                $row['completion']=$status;
                $row['completed_today']=$status['completed_today'];
                $row['description']=$status['description'];
            }
            return $row;
        }
        $page=self::number($query['page']??'1',10000);
        $size=self::number($query['page_size']??'20',100);
        if ($action==='completions') {
            if ((string)(int)$user!==$user) {
                throw new DomainException('FORBIDDEN');
            }
            return DailyTaskCompletion::listRecords($db,(int)$user,$page,$size);
        }
        if ($action==='submissions') {
            $scope=" FROM task_submissions s JOIN task_definitions t ON t.id=s.task_id
                WHERE s.user_id=CAST(? AS UNSIGNED) AND BINARY t.state='published'";
            $args=[$user];
            $fields='CAST(s.id AS CHAR) AS id,CAST(t.id AS CHAR) AS task_id,t.kind,t.title,s.state,s.created_at';
            $order='s.id DESC';
            $total=(string)self::q($db,'SELECT COUNT(*)'.$scope,$args)->fetchColumn();
            $items=self::q($db,'SELECT '.$fields.$scope.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args)->fetchAll(PDO::FETCH_ASSOC);
            return ['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>$size];
        }
        $scope=" FROM task_definitions t WHERE BINARY t.state='published'";
        $args=[];
        $fields='CAST(t.id AS CHAR) AS id,t.kind,t.title';
        $order="CASE t.kind WHEN 'checkin' THEN 1 WHEN 'video' THEN 2 WHEN 'browse' THEN 3 WHEN 'follow' THEN 4 ELSE 9 END, t.id";
        $total=(string)self::q($db,'SELECT COUNT(*)'.$scope,$args)->fetchColumn();
        $items=self::q($db,'SELECT '.$fields.$scope.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args)->fetchAll(PDO::FETCH_ASSOC);
        if ((string)(int)$user!==$user) {
            throw new DomainException('FORBIDDEN');
        }
        foreach ($items as &$item) {
            $copy=DailyTaskCompletion::defaultCopy((string)$item['kind']);
            $item['description']=$copy['description'];
            $item['completed_today']=false;
            if ($item['kind']==='checkin') {
                $signin=DailySignin::status($db,(int)$user,(string)$item['id']);
                $item['signin']=[
                    'signed_today'=>$signin['signed_today'],
                    'legacy_reward_today'=>$signin['legacy_reward_today'],
                    'reward_units'=>$signin['reward_units'],
                    'can_signin'=>$signin['can_signin']
                        && getenv('CONSUMER_TASK_SUBMIT_ENABLED')==='1',
                    'business_date'=>$signin['business_date']
                ];
                $item['completed_today']=$signin['signed_today'] || $signin['legacy_reward_today'];
                $item['reward_units']=$signin['reward_units'];
            } elseif (DailyTaskCompletion::isActionKind((string)$item['kind'])) {
                $status=DailyTaskCompletion::status($db,(int)$user,(string)$item['id']);
                $item['completion']=[
                    'completed_today'=>$status['completed_today'],
                    'can_complete'=>$status['can_complete'],
                    'reward_units'=>$status['reward_units'],
                    'progress'=>$status['progress'],
                    'action_path'=>$status['action_path'],
                    'action_tab'=>$status['action_tab'],
                    'specified_video_id'=>$status['specified_video_id'],
                ];
                $item['completed_today']=$status['completed_today'];
                $item['reward_units']=$status['reward_units'];
                $item['description']=$status['description'];
            }
        }
        unset($item);
        return ['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>$size];
    }
}
