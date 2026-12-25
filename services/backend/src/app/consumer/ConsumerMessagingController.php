<?php
declare(strict_types=1);
namespace app\consumer;

use app\AppMessagingService;
use app\AppMessagingWrite;
use think\Request;
use think\Response;

final class ConsumerMessagingController
{
    private static function error(string $code,int $status): Response
    {
        return json(['code'=>$code,'message'=>$code],$status)->header(['Cache-Control'=>'no-store']);
    }
    private static function number(mixed $v,int $max): int
    {
        if ((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)$v)||(int)$v>$max) {
            throw new \InvalidArgumentException('INVALID_REQUEST');
        }
        return (int)$v;
    }
    private static function key(mixed $v): string
    {
        if (!is_string($v)||!preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$v)) throw new \InvalidArgumentException('INVALID_REQUEST');
        return $v;
    }
    private static function utc(array $value): array
    {
        foreach ($value as $k=>$v) {
            if (is_array($v)) $value[$k]=self::utc($v);
            elseif (is_string($v)&&in_array($k,['created_at','joined_at','published_at','received_at','read_at'],true)) {
                $value[$k]=str_replace(' ','T',$v).'Z';
            }
        }
        return $value;
    }
    /** Caller owns the transaction; same active-actor lock as the A read service. */
    private static function readAll(\PDO $db,string $actor,?string $conversation): array
    {
        $lock=$db->prepare('SELECT id FROM users WHERE id=? AND status=1 FOR UPDATE');
        $lock->execute([$actor]);
        if ($lock->fetchColumn()===false) throw new \DomainException('FORBIDDEN');
        if ($conversation===null) {
            $q=$db->prepare('UPDATE app_notification_inbox SET read_at=UTC_TIMESTAMP() WHERE user_id=? AND read_at IS NULL');
            $q->execute([$actor]);
            return ['updated'=>(string)$q->rowCount()];
        }
        $q=$db->prepare('SELECT CAST(c.id AS CHAR) AS id,p.joined_at FROM app_private_conversations c JOIN app_private_members p ON p.conversation_id=c.id WHERE c.public_id=? AND p.user_id=? FOR UPDATE');
        $q->execute([$conversation,$actor]);
        $member=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$member) throw new \DomainException('NOT_FOUND');
        $q=$db->prepare('INSERT INTO app_private_message_receipts(conversation_id,message_id,user_id,read_at) SELECT m.conversation_id,m.id,?,UTC_TIMESTAMP() FROM app_private_messages m LEFT JOIN app_private_message_receipts r ON r.conversation_id=m.conversation_id AND r.message_id=m.id AND r.user_id=? WHERE m.conversation_id=? AND m.created_at>=? AND m.sender_user_id<>? AND r.message_id IS NULL');
        $q->execute([$actor,$actor,$member['id'],$member['joined_at'],$actor]);
        return ['updated'=>(string)$q->rowCount()];
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 15) | 64);
        $b[8] = chr((ord($b[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return array{merchant_id:string}|null */
    private static function resolveMerchant(\PDO $db, array $body): ?array
    {
        if (isset($body['store_id'])) {
            $storeId = (string) $body['store_id'];
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $storeId)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $q = $db->prepare('SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM stores WHERE id=CAST(? AS UNSIGNED) AND status=1 AND closed_at IS NULL');
            $q->execute([$storeId]);
            $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
            return count($rows) === 1 ? $rows[0] : null;
        }
        if (isset($body['product_id'])) {
            $productId = (string) $body['product_id'];
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $productId)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $q = $db->prepare('SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM products WHERE id=CAST(? AS UNSIGNED)');
            $q->execute([$productId]);
            $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
            return count($rows) === 1 ? $rows[0] : null;
        }
        if (isset($body['merchant_public_id'])) {
            $public = (string) $body['merchant_public_id'];
            if (!preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D', $public)) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $q = $db->prepare('SELECT CAST(id AS CHAR) AS merchant_id FROM merchants WHERE public_id=? AND status=1');
            $q->execute([$public]);
            $row = $q->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        }
        throw new \InvalidArgumentException('INVALID_REQUEST');
    }

    /**
     * Open or reuse a two-party conversation with the merchant owner.
     * Gated by CONSUMER_CHAT_SEND_ENABLED. Does not send a message.
     */
    public static function open(Request $request): Response
    {
        if (getenv('CONSUMER_CHAT_SEND_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $db = $ctx['db'];
        $actor = (string) $ctx['session']['user_id'];
        try {
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 2048) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)
                || array_diff(array_keys($body), ['store_id', 'product_id', 'merchant_public_id']) !== []
                || count(array_intersect(['store_id', 'product_id', 'merchant_public_id'], array_keys($body))) !== 1) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            foreach (['store_id', 'product_id', 'merchant_public_id'] as $key) {
                if (isset($body[$key]) && !is_string($body[$key]) && !is_int($body[$key])) {
                    throw new \InvalidArgumentException('INVALID_REQUEST');
                }
                if (isset($body[$key])) {
                    $body[$key] = (string) $body[$key];
                }
            }
            $db->exec("SET time_zone='+00:00'");
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, $actor)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $lock = $db->prepare('SELECT id FROM users WHERE id=? AND status=1 FOR UPDATE');
            $lock->execute([$actor]);
            if ($lock->fetchColumn() === false) {
                throw new \DomainException('FORBIDDEN');
            }
            $merchant = self::resolveMerchant($db, $body);
            if ($merchant === null) {
                throw new \DomainException('NOT_FOUND');
            }
            $ownerQ = $db->prepare("SELECT CAST(mm.user_id AS CHAR) AS user_id FROM merchant_members mm JOIN roles r ON r.id=mm.role_id JOIN users u ON u.id=mm.user_id AND u.status=1 WHERE mm.merchant_id=CAST(? AS UNSIGNED) AND r.scope='merchant' AND r.code='merchant-owner' ORDER BY mm.user_id LIMIT 1");
            $ownerQ->execute([$merchant['merchant_id']]);
            $owner = $ownerQ->fetchColumn();
            if ($owner === false) {
                throw new \DomainException('NOT_FOUND');
            }
            $owner = (string) $owner;
            if ($owner === $actor) {
                throw new \DomainException('FORBIDDEN');
            }
            $existing = $db->prepare('SELECT c.public_id FROM app_private_conversations c JOIN app_private_members a ON a.conversation_id=c.id AND a.user_id=? JOIN app_private_members b ON b.conversation_id=c.id AND b.user_id=? WHERE (SELECT COUNT(*) FROM app_private_members m WHERE m.conversation_id=c.id)=2 ORDER BY c.id DESC LIMIT 1 FOR UPDATE');
            $existing->execute([$actor, $owner]);
            $public = $existing->fetchColumn();
            if ($public === false) {
                $public = self::uuid();
                $ins = $db->prepare('INSERT INTO app_private_conversations(public_id,creator_user_id,created_at) VALUES(?,?,UTC_TIMESTAMP())');
                $ins->execute([$public, $actor]);
                $cid = $db->lastInsertId();
                $mem = $db->prepare('INSERT INTO app_private_members(conversation_id,user_id,joined_at) VALUES(?,?,UTC_TIMESTAMP())');
                $mem->execute([$cid, $actor]);
                $mem->execute([$cid, $owner]);
            }
            $db->commit();
            return json(['data' => ['public_id' => (string) $public]])->header(['Cache-Control' => 'no-store']);
        } catch (\JsonException) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $code = ($e instanceof \DomainException || $e instanceof \InvalidArgumentException) ? $e->getMessage() : 'SERVICE_UNAVAILABLE';
            $status = match ($code) {
                'INVALID_REQUEST' => 422,
                'NOT_FOUND' => 404,
                'FORBIDDEN' => 403,
                'CAPABILITY_DISABLED' => 503,
                default => 503,
            };
            if ($status === 503 && $code !== 'CAPABILITY_DISABLED') {
                $code = 'SERVICE_UNAVAILABLE';
            }
            return self::error($code, $status);
        }
    }

    /**
     * Member-only send into an existing two-party conversation via AppMessagingWrite.
     * Default off CONSUMER_CHAT_SEND_ENABLED. Does not create conversations or publish notices.
     * Trusted policy is exact action=send + conversation public_id target; membership/activity still enforced by Write::send.
     */
    public static function send(Request $request): Response
    {
        if (getenv('CONSUMER_CHAT_SEND_ENABLED') !== '1') {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        $ctx = ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $conversation = $request->route('id');
        if (!is_string($conversation) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $conversation)) {
            return self::error('NOT_FOUND', 404);
        }
        $db = $ctx['db'];
        $actor = (string) $ctx['session']['user_id'];
        try {
            $type = strtolower(trim(explode(';', (string) $request->header('content-type', ''))[0]));
            $raw = $request->getContent();
            if ($request->get(false) !== [] || $type !== 'application/json' || strlen($raw) > 8192) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body)
                || array_diff(array_keys($body), ['idempotency_key', 'body_text']) !== []
                || array_diff(['idempotency_key', 'body_text'], array_keys($body)) !== []) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            if (!is_string($body['idempotency_key']) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $body['idempotency_key'])) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            if (!is_string($body['body_text'])) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }
            $db->exec("SET time_zone='+00:00'");
            $db->beginTransaction();
            if (!ConsumerAuthService::recheckConsumerSession($db, $request, $actor)) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED', 401);
            }
            $policy = static function (string $action, string $policyActor, array $targets) use ($actor, $conversation): bool {
                return $action === 'send'
                    && $policyActor === $actor
                    && $targets === [$conversation];
            };
            $row = AppMessagingWrite::send($db, $actor, $conversation, $body['idempotency_key'], $body['body_text'], $policy);
            $db->commit();
            return json(['data' => self::utc($row)])->header(['Cache-Control' => 'no-store']);
        } catch (\JsonException) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $code = ($e instanceof \DomainException || $e instanceof \InvalidArgumentException) ? $e->getMessage() : 'SERVICE_UNAVAILABLE';
            $status = match ($code) {
                'INVALID_REQUEST' => 422,
                'NOT_FOUND' => 404,
                'FORBIDDEN' => 403,
                'IDEMPOTENCY_CONFLICT' => 409,
                'CAPABILITY_DISABLED' => 503,
                default => 503,
            };
            if ($status === 503 && $code !== 'CAPABILITY_DISABLED') {
                $code = 'SERVICE_UNAVAILABLE';
            }
            return self::error($code, $status);
        }
    }

    public static function handle(Request $request,string $action): Response
    {
        $ctx=ConsumerAuthService::consumerContext($request);
        if ($ctx instanceof Response) return $ctx;
        $db=$ctx['db']; $actor=(string)$ctx['session']['user_id'];
        try {
            if ($action==='disabled') throw new \DomainException('CAPABILITY_DISABLED');
            $p=$request->get(false);
            $allowed=match($action) {
                'inbox'=>['page','page_size','unread_only','category'],
                'conversations'=>['page','page_size'],
                'history'=>['before','page_size'],
                default=>[],
            };
            if (array_diff(array_keys($p),$allowed)!==[]||trim((string)$request->getContent())!=='') throw new \InvalidArgumentException('INVALID_REQUEST');
            $page=self::number($p['page']??'1',10000);
            $size=self::number($p['page_size']??'20',100);
            $only=$p['unread_only']??'0';
            if (!in_array($only,['0','1'],true)) throw new \InvalidArgumentException('INVALID_REQUEST');
            $db->exec("SET time_zone='+00:00'");
            $db->beginTransaction();

            // Synchronize only the authenticated buyer's committed events.
            if (in_array($action,[
                'inbox','unread','read_all_notices'
            ],true)) {
                require_once dirname(__DIR__).'/OrderNotificationSync.php';
                $db->exec('SAVEPOINT order_notice_sync');
                try {
                    \app\OrderNotificationSync::sync($db,$actor);
                    $db->exec('RELEASE SAVEPOINT order_notice_sync');
                } catch (\Throwable $syncError) {
                    $db->exec('ROLLBACK TO SAVEPOINT order_notice_sync');
                    $db->exec('RELEASE SAVEPOINT order_notice_sync');
                    error_log('Order notification sync failed: '.get_class($syncError));
                    if ($action === 'inbox' && ($p['category']??'all') === 'order') {
                        throw new \DomainException('SERVICE_UNAVAILABLE');
                    }
                }
            }

            $data=match($action) {
                'inbox'=>AppMessagingService::inbox(
                    $db,$actor,$page,$size,$only==='1',
                    is_string($p['category']??'all')
                        ? ($p['category']??'all')
                        : throw new \InvalidArgumentException('INVALID_REQUEST')
                ),
                'notice'=>AppMessagingService::notification($db,$actor,self::key($request->route('id'))),
                'read_notice'=>AppMessagingService::readNotification($db,$actor,self::key($request->route('id'))),
                'conversations'=>AppMessagingService::conversations($db,$actor,$page,$size),
                'history'=>AppMessagingService::history($db,$actor,self::key($request->route('id')),isset($p['before'])?self::key($p['before']):null,$size),
                'read_message'=>AppMessagingService::readMessage($db,$actor,self::key($request->route('id')),self::key($request->route('message_id'))),
                'unread'=>AppMessagingService::unread($db,$actor),
                'read_all_notices'=>self::readAll($db,$actor,null),
                'read_all_chat'=>self::readAll($db,$actor,self::key($request->route('id'))),
                default=>throw new \DomainException('CAPABILITY_DISABLED'),
            };
            $db->commit();
            return json(['data'=>self::utc($data)])->header(['Cache-Control'=>'no-store']);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $code=($e instanceof \DomainException||$e instanceof \InvalidArgumentException)?$e->getMessage():'SERVICE_UNAVAILABLE';
            $status=match($code) {'INVALID_REQUEST'=>422,'NOT_FOUND'=>404,'FORBIDDEN'=>403,'CAPABILITY_DISABLED'=>503,default=>503};
            if ($status===503&&$code!=='CAPABILITY_DISABLED') $code='SERVICE_UNAVAILABLE';
            return self::error($code,$status);
        }
    }
}
