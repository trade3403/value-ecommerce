<?php
declare(strict_types=1);
namespace app;

use PDO;
use DomainException;

// Internal creation candidate. Keep the original new-product draft history
// immutable; link its resulting product separately. Never set sale status,
// inventory, cost, approval state or other unconfirmed business defaults.
final class CatalogProductCreation
{
    private static function q(PDO $db,string $sql,array $args=[]): \PDOStatement
    {
        $s=$db->prepare($sql);$s->execute($args);return $s;
    }
    private static function fail(string $code): never {throw new DomainException($code);}
    private static function id(string $v): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D',$v)||strlen($v)===20&&strcmp($v,'18446744073709551615')>0) self::fail('INVALID_REQUEST');
    }
    private static function hash(array $v): string
    {
        return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        if (!array_is_list($v)) ksort($v,SORT_STRING);
        foreach ($v as &$x) $x=self::canonical($x);
        unset($x);
        return $v;
    }
    private static function emptyAttributes(mixed $value): bool
    {
        if ($value===null) return true;
        if (!is_array($value)) return false;
        foreach (['spu_code','barcode','search_keywords','manufacturer_name','origin_country_code','warranty_summary'] as $field) {
            if (($value[$field]??null)!==null && ($value[$field]??'')!=='') return false;
        }
        return ($value['parameters']??[])===[];
    }
    private static function emptySpecifications(mixed $value): bool
    {
        if ($value===null) return true;
        if (!is_array($value)) return false;
        $options=$value['options']??[];
        $details=$value['sku_details']??[];
        if ($options!==[]) return false;
        if (!is_array($details)) return false;
        foreach ($details as $row) {
            if (!is_array($row)) return false;
            foreach (['barcode','weight_grams','length_mm','width_mm','height_mm'] as $field) {
                if (($row[$field]??null)!==null && ($row[$field]??'')!=='') return false;
            }
            if (($row['selections']??[])!==[]) return false;
        }
        return true;
    }
    private static function emptyMedia(mixed $value): bool
    {
        if ($value===null) return true;
        if (!is_array($value)) return false;
        return ($value['cover_key']??null)===null
            && ($value['gallery']??[])===[]
            && ($value['detail']??[])===[]
            && ($value['sku_images']??[])===[];
    }
    private static function load(PDO $db,string $merchant,string $draft,string $revision): array
    {
        if (!$db->inTransaction()) throw new \LogicException('Transaction required');
        foreach ([$merchant,$draft,$revision] as $v) self::id($v);
        $m=self::q($db,'SELECT public_id FROM merchants WHERE id=? AND status=1 FOR UPDATE',[$merchant])->fetchColumn();
        if ($m===false) self::fail('NOT_FOUND');
        $d=self::q($db,'SELECT product_id,CAST(revision AS CHAR) AS revision FROM catalog_product_drafts WHERE merchant_id=? AND id=? FOR UPDATE',[$merchant,$draft])->fetch();
        if (!$d||$d['product_id']!==null) self::fail('NOT_FOUND');
        if (self::q($db,'SELECT product_id FROM catalog_product_creation_links WHERE merchant_id=? AND draft_id=? FOR UPDATE',[$merchant,$draft])->fetchColumn()!==false) self::fail('CATALOG_ALREADY_CREATED');
        if ($d['revision']!==$revision) self::fail('VERSION_CONFLICT');
        $r=self::q($db,'SELECT request_hash,payload FROM catalog_product_draft_revisions WHERE merchant_id=? AND draft_id=? AND revision=? FOR UPDATE',[$merchant,$draft,$revision])->fetch();
        if (!$r) throw new \RuntimeException('Missing draft revision');
        $data=json_decode($r['payload'],true,16,JSON_THROW_ON_ERROR);
        if (!is_array($data)||($data['product_id']??null)!==null||($data['merchant_public_id']??null)!==$m) self::fail('PUBLICATION_DRAFT_INCOMPATIBLE');
        $input=$data;unset($input['product_id']);
        foreach ($input['skus'] as &$sku) {
            if (($sku['id']??null)!==null) self::fail('PUBLICATION_SKU_SCOPE_UNSUPPORTED');
            unset($sku['id']);
        }
        unset($sku);
        $input['draft_id']=$draft;$input['expected_version']=$revision;$input['idempotency_key']='creation-validation-only';
        $data=CatalogDraftInput::parse(json_encode($input,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $category=null;
        if ($data['category_id']!==null) {
            $category=self::q($db,'SELECT * FROM product_categories WHERE merchant_id=? AND id=? FOR UPDATE',[$merchant,$data['category_id']])->fetch();
            if (!$category) self::fail('NOT_FOUND');
        }
        $chain=[];$leaf=$data['platform_category_id'];$id=$leaf;
        for ($i=0;$id!==null&&$i<3;$i++) {
            $row=self::q($db,'SELECT * FROM platform_catalog_categories WHERE id=? FOR UPDATE',[$id])->fetch();
            if (!$row) self::fail('INVALID_CATEGORY');
            $chain[]=$row;$id=$row['parent_id'];
        }
        if ($id!==null||count($chain)!==3||self::q($db,'SELECT id FROM platform_catalog_categories WHERE parent_id=? LIMIT 1 FOR UPDATE',[$leaf])->fetchColumn()!==false) self::fail('INVALID_CATEGORY');
        $brand=null;
        if ($data['brand_id']!==null) {
            $brand=self::q($db,"SELECT * FROM platform_catalog_brands WHERE id=? AND status='active' FOR UPDATE",[$data['brand_id']])->fetch();
            if (!$brand) self::fail('NOT_FOUND');
        }
        if (isset($data['attributes']['spu_code'])&&self::q($db,'SELECT id FROM products WHERE merchant_id=? AND spu_code=? FOR UPDATE',[$merchant,$data['attributes']['spu_code']])->fetchColumn()!==false) self::fail('SPU_CODE_CONFLICT');
        foreach ($data['skus'] as $sku) if (self::q($db,'SELECT id FROM product_skus WHERE merchant_id=? AND sku_code=? FOR UPDATE',[$merchant,$sku['sku_code']])->fetchColumn()!==false) self::fail('SKU_CODE_CONFLICT');
        $assets=[];
        if (isset($data['media'])) {
            $media=$data['media'];
            $keys=array_merge($media['cover_key']===null?[]:[$media['cover_key']],array_column($media['gallery'],'object_key'),array_column($media['detail'],'object_key'),array_column($media['sku_images'],'object_key'));
            foreach (array_unique($keys) as $key) {
                if (!str_starts_with($key,'catalog-images/')) self::fail('MEDIA_NOT_AVAILABLE');
                $assets[$key]=hash('sha256',CatalogImageUpload::checkedBytes(CatalogImageUpload::registered($db,$merchant,$key,true)));
            }
            ksort($assets,SORT_STRING);
        }
        return ['data'=>$data,'fingerprint'=>self::hash([$merchant,$draft,$revision,$r['request_hash'],$r['payload'],$category,$chain,$brand,$assets])];
    }
    public static function inspect(PDO $db,string $merchant,string $draft,string $revision): array
    {
        require_once __DIR__.'/CatalogTransferProvenance.php';
        CatalogTransferProvenance::verify($db,$merchant,$draft,$revision);
        $v=self::load($db,$merchant,$draft,$revision);
        return ['draft_id'=>$draft,'revision'=>$revision,'fingerprint'=>$v['fingerprint'],'execution_allowed'=>false];
    }
    public static function requestHash(string $actor,string $merchant,string $draft,string $revision,string $fingerprint,string $key,string $receipt): string
    {
        foreach ([$actor,$merchant,$draft,$revision] as $v) self::id($v);
        if (!preg_match('/\A[0-9a-f]{64}\z/D',$fingerprint)) self::fail('INVALID_REQUEST');
        foreach ([$key,$receipt] as $v) if (!preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D',$v)) self::fail('INVALID_REQUEST');
        return self::hash(['catalog-create-v1',$actor,$merchant,$draft,$revision,$fingerprint,$key,$receipt]);
    }

    private static function materialize(
        PDO $db,string $merchant,array $loaded
    ): array {
            $d=$loaded['data'];$a=$d['attributes']??[];$media=$d['media']??['cover_key'=>null,'gallery'=>[],'detail'=>[],'sku_images'=>[]];
            self::q($db,'INSERT INTO products(merchant_id,category_id,name,subtitle,summary,description,unit_name,spu_code,barcode,search_keywords,manufacturer_name,origin_country_code,warranty_summary,cover_key,shipping_mode,free_shipping) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$merchant,$d['category_id'],$d['name'],$d['subtitle'],$d['summary'],$d['detail_html']??null,$d['unit_name'],$a['spu_code']??null,$a['barcode']??null,$a['search_keywords']??null,$a['manufacturer_name']??null,$a['origin_country_code']??null,$a['warranty_summary']??null,$media['cover_key'],$d['shipping_mode']??null,$d['free_shipping']??null]);
            $product=$db->lastInsertId();
            self::q($db,'INSERT INTO product_catalog_links(merchant_id,product_id,platform_brand_id,platform_category_id) VALUES (?,?,?,?)',[$merchant,$product,$d['brand_id'],$d['platform_category_id']]);
            foreach ($a['parameters']??[] as $i=>$p) self::q($db,'INSERT INTO product_parameters(merchant_id,product_id,parameter_name,parameter_value,sort_order) VALUES (?,?,?,?,?)',[$merchant,$product,$p['parameter_name'],$p['parameter_value'],$i+1]);
            $spec=$d['specifications']??['options'=>[],'sku_details'=>[]];
            $optionIds=[];$valueIds=[];
            foreach ($spec['options'] as $i=>$o) {
                self::q($db,'INSERT INTO product_options(merchant_id,product_id,option_name,sort_order) VALUES (?,?,?,?)',[$merchant,$product,$o['option_name'],$i+1]);
                $option=$db->lastInsertId();$optionIds[$o['option_name']]=$option;
                foreach ($o['values'] as $j=>$label) {
                    self::q($db,'INSERT INTO product_option_values(merchant_id,product_id,option_id,value_label,sort_order) VALUES (?,?,?,?,?)',[$merchant,$product,$option,$label,$j+1]);
                    $valueIds[$o['option_name']][$label]=$db->lastInsertId();
                }
            }
            $details=array_column($spec['sku_details'],null,'sku_code');
            $skuImages=array_column($media['sku_images'],'object_key','sku_code');$ids=[];
            foreach ($d['skus'] as $sku) {
                $code=$sku['sku_code'];$s=$details[$code]??[];
                self::q($db,'INSERT INTO product_skus(merchant_id,product_id,sku_code,spec_label,price,list_price,barcode,weight_grams,length_mm,width_mm,height_mm,image_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[$merchant,$product,$code,$sku['spec_label'],$sku['price'],$sku['list_price'],$s['barcode']??null,$s['weight_grams']??null,$s['length_mm']??null,$s['width_mm']??null,$s['height_mm']??null,$skuImages[$code]??null]);
                $skuId=$db->lastInsertId();$ids[$code]=$skuId;
                foreach ($s['selections']??[] as $selection) {
                    $name=$selection['option_name'];$label=$selection['value_label'];
                    self::q($db,'INSERT INTO product_sku_option_values(merchant_id,product_id,sku_id,option_id,option_value_id) VALUES (?,?,?,?,?)',[$merchant,$product,$skuId,$optionIds[$name],$valueIds[$name][$label]]);
                }
            }
            foreach (['gallery','detail'] as $role) foreach ($media[$role] as $i=>$item) self::q($db,"INSERT INTO product_media(merchant_id,product_id,media_kind,object_key,alt_text,image_role,sort_order) VALUES (?,?,'image',?,?,?,?)",[$merchant,$product,$item['object_key'],$item['alt_text'],$role,$i+1]);
            $read=CatalogDraftRead::prepareProduct($db,$merchant,$product);
            if ($read['truncated']) self::fail('PREFILL_INCOMPLETE');
            $actual=$read['payload'];
            foreach (['category_id','platform_category_id','brand_id','name','subtitle','summary','unit_name'] as $field) if ($actual[$field]!==$d[$field]) self::fail('PUBLICATION_READBACK_MISMATCH');
            foreach (['shipping_mode','free_shipping'] as $field) if (array_key_exists($field,$d) && ($actual[$field]??null)!==$d[$field]) self::fail('PUBLICATION_READBACK_MISMATCH');
            if (array_key_exists('detail_html',$d) && ($d['detail_html']??null)!==($actual['detail_html']??null) && !(($d['detail_html']??null)==='' && !array_key_exists('detail_html',$actual))) self::fail('PUBLICATION_READBACK_MISMATCH');
            $expectedSkus=$d['skus'];foreach ($expectedSkus as &$s) $s['id']=$ids[$s['sku_code']];unset($s);
            if (self::canonical($expectedSkus)!==self::canonical($actual['skus'])) self::fail('PUBLICATION_READBACK_MISMATCH');
            foreach (['attributes','specifications','media'] as $section) {
                if (!isset($d[$section])) continue;
                $actualSection=$actual[$section]??null;
                // Live prefill omits empty optional sections; drafts may still store the empty shape.
                if ($actualSection===null && (($section==='attributes'&&self::emptyAttributes($d[$section])) || ($section==='specifications'&&self::emptySpecifications($d[$section])) || ($section==='media'&&self::emptyMedia($d[$section])))) continue;
                if (self::canonical($d[$section])!==self::canonical($actualSection)) self::fail('PUBLICATION_READBACK_MISMATCH');
            }
            $status=self::q($db,'SELECT status FROM products WHERE merchant_id=? AND id=?',[$merchant,$product])->fetchColumn();
            if ((string)$status!=='0') self::fail('PUBLICATION_STATUS_UNSUPPORTED');
            $after=self::hash($actual);
        return [
            'product_id'=>$product,
            'sku_ids'=>$ids,
            'after_fingerprint'=>$after
        ];
    }

    public static function execute(PDO $db,string $actor,string $merchant,string $draft,string $revision,string $fingerprint,string $key,string $receipt,?string $sessionHash=null): array
    {
        if ($db->inTransaction()) throw new \LogicException('Operation owns transaction');
        $hash=self::requestHash($actor,$merchant,$draft,$revision,$fingerprint,$key,$receipt);
        $db->beginTransaction();
        try {
            if ($sessionHash===null||!preg_match('/\A[0-9a-f]{64}\z/D',$sessionHash)) self::fail('UNAUTHENTICATED');
            {
                $sessionActor=self::q($db,"SELECT CAST(s.user_id AS CHAR) FROM auth_sessions s WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$sessionHash])->fetchColumn();
                if ($sessionActor===false||$sessionActor!==$actor) self::fail('UNAUTHENTICATED');
            }
            if (self::q($db,'SELECT id FROM users WHERE id=? AND status=1 FOR UPDATE',[$actor])->fetchColumn()===false||
                self::q($db,"SELECT r.id FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.scope='platform' AND r.code='platform-admin' FOR UPDATE",[$actor])->fetchColumn()===false) self::fail('FORBIDDEN');
            if (self::q($db,'SELECT id FROM merchants WHERE id=? AND status=1 FOR UPDATE',[$merchant])->fetchColumn()===false) self::fail('NOT_FOUND');
            $prior=self::q($db,'SELECT CAST(id AS CHAR) AS operation_id,CAST(product_id AS CHAR) AS product_id,request_hash,after_fingerprint FROM catalog_media_role_operations WHERE actor_user_id=? AND request_key=? FOR UPDATE',[$actor,$key])->fetch();
            if ($prior&&!hash_equals($prior['request_hash'],$hash)) self::fail('IDEMPOTENCY_CONFLICT');
            $approval=self::q($db,'SELECT CAST(actor_user_id AS CHAR) AS actor,request_hash,CAST(operation_id AS CHAR) AS operation_id,revoked_at,(expires_at>UTC_TIMESTAMP()) AS unexpired FROM catalog_product_creation_receipts WHERE receipt_ref=? FOR UPDATE',[$receipt])->fetch();
            if (!$approval||$approval['actor']!==$actor||!hash_equals($approval['request_hash'],$hash)||$approval['revoked_at']!==null) self::fail('PUBLICATION_APPROVAL_REQUIRED');
            if ($prior) {
                if ($approval['operation_id']!==$prior['operation_id']) self::fail('PUBLICATION_APPROVAL_REQUIRED');
                $db->commit();
                return ['product_id'=>$prior['product_id'],'operation_id'=>$prior['operation_id'],'after_fingerprint'=>$prior['after_fingerprint'],'replayed'=>true];
            }
            if ($approval['operation_id']!==null||(int)$approval['unexpired']!==1) self::fail('PUBLICATION_APPROVAL_REQUIRED');
            require_once __DIR__.'/CatalogTransferProvenance.php';
            CatalogTransferProvenance::verify($db,$merchant,$draft,$revision);
            $loaded=self::load($db,$merchant,$draft,$revision);
            if (!hash_equals($loaded['fingerprint'],$fingerprint)) self::fail('PUBLICATION_SCOPE_CONFLICT');
            $written=self::materialize(
                $db,$merchant,$loaded
            );
            $product=$written['product_id'];
            $after=$written['after_fingerprint'];
            self::q($db,'INSERT INTO catalog_media_role_operations(merchant_id,product_id,draft_id,revision,actor_user_id,request_key,request_hash,before_fingerprint,after_fingerprint) VALUES (?,?,?,?,?,?,?,?,?)',[$merchant,$product,$draft,$revision,$actor,$key,$hash,$fingerprint,$after]);
            $op=$db->lastInsertId();
            self::q($db,'INSERT INTO catalog_product_creation_links(merchant_id,draft_id,revision,product_id,operation_id) VALUES (?,?,?,?,?)',[$merchant,$draft,$revision,$product,$op]);
            self::q($db,"INSERT INTO platform_audit_event_records(actor_user_id,event_key,resource_kind,resource_reference,action_code,outcome_code,detail_hash,correlation_key) VALUES (?,?,'catalog_media_role_operation',?,'create_catalog_product','success',?,?)",[$actor,hash('sha256','catalog-media-role:'.$actor.':'.$key),$op,$hash,$key]);
            if (self::q($db,'UPDATE catalog_product_creation_receipts SET operation_id=? WHERE receipt_ref=? AND operation_id IS NULL',[$op,$receipt])->rowCount()!==1) self::fail('PUBLICATION_APPROVAL_REQUIRED');
            $db->commit();
            return ['product_id'=>$product,'operation_id'=>$op,'after_fingerprint'=>$after,'replayed'=>false];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function createPlatformGift(
        PDO $db,
        string $actor,
        string $sessionHash,
        string $merchant,
        string $draft,
        string $revision,
        string $store,
        string $key,
        array $stock,
        int $listed,
        int $sort,
        array $items
    ): array {
        if ($db->inTransaction()) {
            throw new \LogicException('Operation owns transaction');
        }

        foreach ([$actor,$merchant,$draft,$revision,$store] as $id) {
            self::id($id);
        }

        if (!preg_match('/\A[0-9a-f]{32}\z/D',$key)
            || !in_array($listed,[0,1],true)
            || $sort<0 || $sort>100000
            || count($stock)<1 || count($stock)>100
            || !array_is_list($items)
            || count($items)>50) {
            self::fail('INVALID_REQUEST');
        }

        foreach ($stock as $code=>$qty) {
            if (!is_int($qty) || $qty<0 || $qty>9999999) {
                self::fail('INVALID_STOCK');
            }
        }

        ksort($stock,SORT_STRING);

        $hash=self::hash([
            'platform-gift-create-v1',
            $actor,$merchant,$draft,$revision,
            $store,$key,$stock,$listed,$sort,$items
        ]);

        $db->beginTransaction();

        try {
            if (!preg_match('/\\A[0-9a-f]{64}\\z/D',$sessionHash)
                || self::q(
                    $db,
                    "SELECT CAST(user_id AS CHAR)
                     FROM auth_sessions
                     WHERE token_hash=?
                     AND portal='admin'
                     AND merchant_id IS NULL
                     AND revoked_at IS NULL
                     AND expires_at>UTC_TIMESTAMP()
                     FOR UPDATE",
                    [$sessionHash]
                )->fetchColumn()!==$actor) {
                self::fail('UNAUTHENTICATED');
            }

            if (self::q(
                $db,
                "SELECT u.id FROM users u
                 JOIN user_roles ur ON ur.user_id=u.id
                 JOIN roles r ON r.id=ur.role_id
                 WHERE u.id=? AND u.status=1
                 AND r.scope='platform'
                 AND r.code='platform-admin'
                 LIMIT 1 FOR UPDATE",
                [$actor]
            )->fetchColumn()===false) {
                self::fail('FORBIDDEN');
            }

            // Explicit platform-owned merchant allowlist.
            if (self::q(
                $db,
                "SELECT m.id FROM merchants m
                 WHERE m.id=?
                 AND m.status=1
                 AND BINARY m.review_status='approved'
                 AND m.approved_at<=UTC_TIMESTAMP()
                 AND m.closed_at IS NULL
                 FOR UPDATE",
                [$merchant]
            )->fetchColumn()===false) {
                self::fail('GIFT_MERCHANT_NOT_ALLOWED');
            }

            $prior=self::q(
                $db,
                'SELECT CAST(product_id AS CHAR) AS product_id,
                        request_hash
                 FROM catalog_media_role_operations
                 WHERE actor_user_id=? AND request_key=?
                 FOR UPDATE',
                [$actor,$key]
            )->fetch();

            if ($prior) {
                if (!hash_equals($prior['request_hash'],$hash)) {
                    self::fail('IDEMPOTENCY_CONFLICT');
                }

                $db->commit();

                return [
                    'product_id'=>$prior['product_id'],
                    'replayed'=>true
                ];
            }

            if (self::q(
                $db,
                'SELECT id FROM stores
                 WHERE merchant_id=? AND id=?
                 AND status=1 AND closed_at IS NULL
                 FOR UPDATE',
                [$merchant,$store]
            )->fetchColumn()===false) {
                self::fail('INVALID_STORE');
            }

            if (self::q(
                $db,
                'SELECT id FROM catalog_product_drafts
                 WHERE merchant_id=? AND id=?
                 AND created_by=? AND product_id IS NULL
                 FOR UPDATE',
                [$merchant,$draft,$actor]
            )->fetchColumn()===false) {
                self::fail('FORBIDDEN');
            }

            // Reuse full category, SKU and media validation.
            $loaded=self::load(
                $db,$merchant,$draft,$revision
            );

            $codes=array_column(
                $loaded['data']['skus'],'sku_code'
            );

            if (count($codes)!==count($stock)) {
                self::fail('INVALID_STOCK');
            }

            foreach ($codes as $code) {
                if (!array_key_exists($code,$stock)) {
                    self::fail('INVALID_STOCK');
                }
            }

            if ($listed===1 && array_sum($stock)===0) {
                self::fail('SALE_NOT_READY');
            }

            $written=self::materialize(
                $db,$merchant,$loaded
            );

            $product=$written['product_id'];

            foreach ($written['sku_ids'] as $code=>$sku) {
                self::q(
                    $db,
                    'UPDATE product_skus
                     SET sale_status=1,
                         updated_at=UTC_TIMESTAMP()
                     WHERE merchant_id=? AND id=?',
                    [$merchant,$sku]
                );

                self::q(
                    $db,
                    'INSERT INTO inventory
                     (merchant_id,store_id,sku_id,
                      quantity,reserved_quantity)
                     VALUES (?,?,?,?,0)',
                    [$merchant,$store,$sku,$stock[$code]]
                );
            }

            require_once __DIR__.'/CatalogProductStatus.php';
            require_once __DIR__.'/GiftZoneCommerce.php';

            self::q(
                $db,
                "UPDATE products
                 SET review_status='approved'
                 WHERE merchant_id=? AND id=?",
                [$merchant,$product]
            );

            if ($listed===1) {
                $state=CatalogProductStatus::inspect(
                    $db,$merchant,$product
                );

                if (!$state['merchant_admitted']
                    || !$state['category_visible']
                    || !$state['ordinary_sale']
                    || !$state['stock_available']) {
                    self::fail('SALE_NOT_READY');
                }

                self::q(
                    $db,
                    "UPDATE products
                     SET review_status='approved',
                         status=1,
                         published_at=UTC_TIMESTAMP()
                     WHERE merchant_id=? AND id=?",
                    [$merchant,$product]
                );
            }

            GiftZoneCommerce::saveAssociation(
                $db,(int)$actor,$product,$listed,$sort
            );

            GiftZoneCommerce::savePackItems(
                $db,(int)$actor,$product,$items
            );

            self::q(
                $db,
                'INSERT INTO catalog_media_role_operations
                 (merchant_id,product_id,draft_id,revision,
                  actor_user_id,request_key,request_hash,
                  before_fingerprint,after_fingerprint)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [
                    $merchant,$product,$draft,$revision,
                    $actor,$key,$hash,$loaded['fingerprint'],
                    $written['after_fingerprint']
                ]
            );

            $op=$db->lastInsertId();

            self::q(
                $db,
                'INSERT INTO catalog_product_creation_links
                 (merchant_id,draft_id,revision,
                  product_id,operation_id)
                 VALUES (?,?,?,?,?)',
                [$merchant,$draft,$revision,$product,$op]
            );

            self::q(
                $db,
                "INSERT INTO platform_audit_event_records
                 (actor_user_id,event_key,resource_kind,
                  resource_reference,action_code,outcome_code,
                  detail_hash,correlation_key)
                 VALUES (?,?,'catalog_media_role_operation',
                         ?,'create_platform_gift','success',?,?)",
                [
                    $actor,
                    hash('sha256','platform-gift:'.$actor.':'.$key),
                    $op,$hash,$key
                ]
            );

            $db->commit();

            return [
                'product_id'=>$product,
                'listed'=>$listed,
                'replayed'=>false
            ];

        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }


}
