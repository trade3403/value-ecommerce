<?php
declare(strict_types=1);

namespace app\consumer;

use app\DailySignin;
use think\Request;
use think\Response;

require_once dirname(__DIR__).'/DailySignin.php';

final class ConsumerSigninController
{
    private static function error(
        string $code,int $status
    ): Response {
        return json(
            ['code'=>$code,'message'=>$code],$status
        )->header(['Cache-Control'=>'no-store']);
    }

    public static function handle(
        Request $request,string $action
    ): Response {
        if (getenv('CONSUMER_TASKS_ENABLED')!=='1') {
            return self::error('CAPABILITY_DISABLED',503);
        }

        $ctx=ConsumerAuthService::consumerContext($request);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        $db=$ctx['db'];
        $user=(string)$ctx['session']['user_id'];
        $task=$request->route('id');

        try {
            if (!is_string($task)
                || !preg_match('/^[1-9][0-9]{0,19}$/D',$task)
                || (string)(int)$user!==$user
                || (int)$user<1) {
                throw new \InvalidArgumentException();
            }

            $query=$request->get(false);

            if (!is_array($query)) {
                throw new \InvalidArgumentException();
            }

            if ($action==='status') {
                if (array_diff(
                    array_keys($query),['month']
                ) || trim((string)$request->getContent())!=='') {
                    throw new \InvalidArgumentException();
                }

                if (isset($query['month'])
                    && !is_string($query['month'])) {
                    throw new \InvalidArgumentException();
                }

                $result=DailySignin::status(
                    $db,(int)$user,$task,$query['month']??null
                );
                if (getenv('CONSUMER_TASK_SUBMIT_ENABLED')!=='1') {
                    $result['enabled']=false;
                    $result['can_signin']=false;
                }

            } elseif ($action==='signin') {
                if ($query!==[]
                    || trim((string)$request->getContent())!=='{}'
                    || strtolower(trim(explode(';',
                        (string)$request->header(
                            'content-type',''
                        )
                    )[0]))!=='application/json') {
                    throw new \InvalidArgumentException();
                }

                if (getenv('CONSUMER_TASK_SUBMIT_ENABLED')!=='1') {
                    return self::error('CAPABILITY_DISABLED',503);
                }

                $db->exec(
                    'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
                );

                $db->beginTransaction();

                if (!ConsumerAuthService::recheckConsumerSession(
                    $db,$request,$user
                )) {
                    $db->rollBack();

                    return self::error('UNAUTHENTICATED',401);
                }

                $result=DailySignin::signin(
                    $db,(int)$user,$task
                );

                $db->commit();

            } else {
                throw new \InvalidArgumentException();
            }

            return json(['data'=>$result])
                ->header(['Cache-Control'=>'no-store']);

        } catch (\InvalidArgumentException) {
            if ($db->inTransaction()) $db->rollBack();

            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();

            $code=$e->getMessage();

            $status=match($code) {
                'NOT_FOUND'=>404,
                'FORBIDDEN'=>403,
                'SIGNIN_DISABLED',
                'LEGACY_REWARD_EXISTS'=>409,
                default=>503
            };

            return self::error(
                $status===503?'SERVICE_UNAVAILABLE':$code,
                $status
            );

        } catch (\Throwable) {
            if ($db->inTransaction()) $db->rollBack();

            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }
}
