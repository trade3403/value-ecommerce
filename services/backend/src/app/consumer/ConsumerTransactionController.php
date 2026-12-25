<?php
declare(strict_types=1);
namespace app\consumer;

require_once __DIR__ . '/ConsumerCapability.php';

use app\ConsumerOrderCheckout;
use think\Request;
use think\Response;

final class ConsumerTransactionController
{
    private static function error(string $code,int $status):Response
    {
        return json(['code'=>$code,'message'=>$code],$status)->header(['Cache-Control'=>'no-store']);
    }
    private static function id(mixed $v):int
    {
        if(!is_string($v)||!preg_match('/^[1-9][0-9]{0,18}$/D',$v)||(string)(int)$v!==$v)throw new \InvalidArgumentException();
        return (int)$v;
    }

    public static function directPreview(Request $r):Response
    {
        if(!ConsumerCapability::enabledUnlessOff('CONSUMER_ORDER_TRANSACTION_ENABLED'))
            return self::error('CAPABILITY_DISABLED',503);

        $ctx=ConsumerAuthService::consumerContext($r);
        if($ctx instanceof Response)return $ctx;

        $db=$ctx['db'];

        try {
            $buyer=self::id((string)$ctx['session']['user_id']);
            $type=strtolower(trim(explode(';',(string)$r->header('content-type',''))[0]));
            $raw=$r->getContent();

            if($r->get(false)!==[]||$type!=='application/json'||strlen($raw)>8192)
                throw new \InvalidArgumentException();

            $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            $fields=['product_id','sku_id','store_id','quantity','address_id'];

            if(!is_array($body)||array_is_list($body)
                ||array_diff(array_keys($body),$fields)
                ||array_diff($fields,array_keys($body)))
                throw new \InvalidArgumentException();

            $product=self::id($body['product_id']);
            $sku=self::id($body['sku_id']);
            $store=self::id($body['store_id']);
            $address=self::id($body['address_id']);
            $qty=$body['quantity'];

            if(!is_int($qty)||$qty<1||$qty>1000)
                throw new \InvalidArgumentException();

            $db->beginTransaction();

            $offer=\app\ConsumerCatalogRead::offer(
                $db,(string)$sku,(string)$store
            );

            if(!$offer||(string)$offer['product_id']!==(string)$product)
                throw new \DomainException('SKU_UNAVAILABLE');

            $merchant=self::id((string)$offer['merchant_id']);

            $db->commit();

            $items=[['sku_id'=>$sku,'quantity'=>$qty]];
            $resource=[
                'store_id'=>(string)$store,
                'items'=>$items,
                'address_id'=>(string)$address
            ];

            $auth=ConsumerAuthService::checkoutAuthenticator(
                $r,(string)$buyer
            );

            $policy=static function(array $scope)
                use($merchant,$buyer,$resource):bool {
                if(!ConsumerCapability::enabledUnlessOff('CONSUMER_ORDER_TRANSACTION_ENABLED')
                    ||($scope['merchant_id']??null)!==(string)$merchant
                    ||($scope['buyer_id']??null)!==(string)$buyer
                    ||($scope['action']??null)!=='quote')
                    return false;

                foreach($resource as $key=>$value)
                    if(!array_key_exists($key,$scope)||$scope[$key]!==$value)
                        return false;

                return true;
            };

            $quote=ConsumerOrderCheckout::quote(
                $db,$merchant,$buyer,$store,$items,$auth,$policy,$address
            );

            $quote['confirmation_token']=hash_hmac(
                'sha256',
                'consumer-checkout-confirmation-v1:'.$quote['quote_fingerprint'],
                (string)$r->header('authorization','')
            );

            unset($quote['buyer_id'],$quote['delivery_address']);

            return json(['data'=>[
                'mode'=>'direct',
                'merchant_id'=>(string)$merchant,
                'store_id'=>(string)$store,
                'address_id'=>(string)$address,
                'product_id'=>(string)$product,
                'items'=>[[
                    'sku_id'=>(string)$sku,
                    'quantity'=>$qty
                ]],
                'quote'=>$quote
            ]])->header(['Cache-Control'=>'no-store']);

        }catch(\InvalidArgumentException|\JsonException){
            if($db->inTransaction())$db->rollBack();
            return self::error('INVALID_REQUEST',422);

        }catch(\DomainException $e){
            if($db->inTransaction())$db->rollBack();

            return match($e->getMessage()){
                'FORBIDDEN','INVALID_ACCOUNT'=>self::error('UNAUTHENTICATED',401),
                'ADDRESS_NOT_FOUND','INVALID_MERCHANT','INVALID_STORE'=>self::error('NOT_FOUND',404),
                'INVALID_ITEM','INVALID_ADDRESS','INVALID_DRAFT'=>self::error('INVALID_REQUEST',422),
                'SKU_UNAVAILABLE','INSUFFICIENT_STOCK','PRICE_CHANGED','QUOTE_CHANGED'=>self::error($e->getMessage(),409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };

        }catch(\Throwable){
            if($db->inTransaction())$db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function handle(Request $r,string $action):Response
    {
        if(!ConsumerCapability::enabledUnlessOff('CONSUMER_ORDER_TRANSACTION_ENABLED'))return self::error('CAPABILITY_DISABLED',503);
        $ctx=ConsumerAuthService::consumerContext($r);
        if($ctx instanceof Response)return $ctx;
        $db=$ctx['db'];
        try {
            $buyer=self::id((string)$ctx['session']['user_id']);
            $type=strtolower(trim(explode(';',(string)$r->header('content-type',''))[0]));
            $raw=$r->getContent();
            if($r->get(false)!==[]||$type!=='application/json'||strlen($raw)>8192)throw new \InvalidArgumentException();
            $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            $fields=match($action){
                'quote'=>['merchant_id','store_id','address_id','items'],
                'create'=>['merchant_id','store_id','address_id','items','quote_fingerprint','confirmation_token','idempotency_key'],
                'cancel'=>['idempotency_key'],
                default=>throw new \InvalidArgumentException()
            };
            if(!is_array($body)||array_is_list($body)||array_diff(array_keys($body),$fields)||array_diff($fields,array_keys($body)))throw new \InvalidArgumentException();
            $auth=ConsumerAuthService::checkoutAuthenticator($r,(string)$buyer);
            $public=null;$resource=[];
            $bearer=(string)$r->header('authorization','');
            $confirmation=static fn(string $fingerprint):string=>hash_hmac('sha256','consumer-checkout-confirmation-v1:'.$fingerprint,$bearer);
            if($action==='cancel'){
                $public=$r->route('id');
                if(!is_string($public)||!preg_match('/^[a-f0-9]{32}$/D',$public))throw new \InvalidArgumentException();
                $s=$db->prepare('SELECT CAST(merchant_id AS CHAR) FROM orders WHERE public_id=? AND buyer_id=? AND archived_at IS NULL');
                $s->execute([$public,$buyer]);$m=$s->fetchColumn();
                if($m===false)return self::error('NOT_FOUND',404);
                $merchant=self::id((string)$m);
                $resource=['order_public_id'=>$public,'idempotency_key'=>$body['idempotency_key'],'expires_at'=>null];
            }else{
                $merchant=self::id($body['merchant_id']);$store=self::id($body['store_id']);$address=self::id($body['address_id']);
                if(!is_array($body['items'])||!array_is_list($body['items'])||count($body['items'])<1||count($body['items'])>50)throw new \InvalidArgumentException();
                $items=[];
                foreach($body['items'] as $line){
                    if(!is_array($line)||count($line)!==2||!is_int($line['quantity']??null)||$line['quantity']<1||$line['quantity']>1000)throw new \InvalidArgumentException();
                    $items[]=['sku_id'=>self::id($line['sku_id']??null),'quantity'=>$line['quantity']];
                }
                $resource=['store_id'=>(string)$store,'items'=>$items,'address_id'=>(string)$address];
                if($action==='create'){
                    if(!is_string($body['quote_fingerprint'])||!preg_match('/^[a-f0-9]{64}$/D',$body['quote_fingerprint']))throw new \InvalidArgumentException();
                    if(!is_string($body['confirmation_token'])||!preg_match('/^[a-f0-9]{64}$/D',$body['confirmation_token']))throw new \InvalidArgumentException();
                    if(!hash_equals($confirmation($body['quote_fingerprint']),$body['confirmation_token']))return self::error('CHECKOUT_CHANGED',409);
                    $resource+=['quote_fingerprint'=>$body['quote_fingerprint'],'idempotency_key'=>$body['idempotency_key']];
                }
            }
            if($action!=='quote'&&(!is_string($body['idempotency_key'])||!preg_match('/^[a-z0-9_-]{1,80}$/D',$body['idempotency_key'])))throw new \InvalidArgumentException();
            // Explicit action/resource grant; A service independently verifies buyer ownership, price and stock inside its transaction.
            $policy=static function(array $scope)use($merchant,$buyer,$action,$resource):bool{
                if(!ConsumerCapability::enabledUnlessOff('CONSUMER_ORDER_TRANSACTION_ENABLED')||($scope['merchant_id']??null)!==(string)$merchant||($scope['buyer_id']??null)!==(string)$buyer||($scope['action']??null)!==$action)return false;
                foreach($resource as $key=>$value)if(!array_key_exists($key,$scope)||$scope[$key]!==$value)return false;
                return true;
            };
            if($action==='quote'){
                $data=ConsumerOrderCheckout::quote($db,$merchant,$buyer,$store,$items,$auth,$policy,$address);
                $data['confirmation_token']=$confirmation($data['quote_fingerprint']);
                unset($data['buyer_id'],$data['delivery_address']);
            }elseif($action==='create'){
                $data=ConsumerOrderCheckout::createConfirmed($db,$merchant,$buyer,$store,$body['idempotency_key'],$items,$body['quote_fingerprint'],$auth,$policy,$address);
                $data['merchandise_subtotal']=$data['total_amount'];unset($data['total_amount']);
                // V1.1：让利消费值在支付成功后入账，不在草稿创建时贷记。
                $data['concession_credit']=['credited'=>false,'reason'=>'WAIT_PAYMENT','note'=>'支付成功后按让利入账'];
            }else{
                $data=ConsumerOrderCheckout::transition($db,$merchant,$buyer,$public,'cancel',$body['idempotency_key'],null,$auth,$policy);
                if(($data['status']??null)==='cancelled'||($data['event_status']??null)==='cancelled'){
                    try{
                        require_once dirname(__DIR__).'/LocalCheckoutPayment.php';
                        $data['engagement_reversal']=\app\LocalCheckoutPayment::reversePaidOrderCredits(
                            $db,$merchant,$buyer,$buyer,(string)$public,'order_cancel'
                        );
                    }catch(\Throwable){
                        $data['engagement_reversal']=['reversed'=>false];
                    }
                }
            }
            require_once dirname(__DIR__).'/LocalCheckoutPayment.php';
            $canPay=\app\LocalCheckoutPayment::enabled() && in_array(($data['status']??'draft'),['draft','reserved'],true);
            $data+=['shipping_amount'=>null,'discount_amount'=>null,'voucher_amount'=>null,'payable_amount'=>null,'can_pay'=>$canPay];
            return json(['data'=>$data])->header(['Cache-Control'=>'no-store']);
        }catch(\InvalidArgumentException|\JsonException){return self::error('INVALID_REQUEST',422);}
        catch(\DomainException $e){
            return match($e->getMessage()){
                'FORBIDDEN','INVALID_ACCOUNT','INVALID_ACTOR'=>self::error('UNAUTHENTICATED',401),
                'ORDER_NOT_FOUND','ADDRESS_NOT_FOUND','INVALID_MERCHANT','INVALID_STORE'=>self::error('NOT_FOUND',404),
                'INVALID_DRAFT','INVALID_ITEM','INVALID_ADDRESS','INVALID_TRANSITION'=>self::error('INVALID_REQUEST',422),
                'QUOTE_CHANGED','PRICE_CHANGED','SKU_UNAVAILABLE','INSUFFICIENT_STOCK','IDEMPOTENCY_CONFLICT','INVALID_STATE','LEGACY_ORDER'=>self::error($e->getMessage(),409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        }catch(\Throwable){return self::error('SERVICE_UNAVAILABLE',503);}
    }
}
