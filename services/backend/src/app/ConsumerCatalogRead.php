<?php
declare(strict_types=1);
namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

/** Public catalog candidate: read-only, positive eligibility, no implicit publication. */
final class ConsumerCatalogRead
{
    private const FROM_SQL=" FROM products p JOIN merchants m ON m.id=p.merchant_id LEFT JOIN product_catalog_links cl ON cl.merchant_id=p.merchant_id AND cl.product_id=p.id LEFT JOIN platform_catalog_categories pc ON pc.id=cl.platform_category_id WHERE p.status=1 AND BINARY p.review_status='approved' AND p.published_at IS NOT NULL AND p.published_at<=UTC_TIMESTAMP() AND p.archived_at IS NULL AND p.presale_starts_at IS NULL AND p.presale_ends_at IS NULL AND m.status=1 AND BINARY m.review_status='approved' AND m.approved_at IS NOT NULL AND m.approved_at<=UTC_TIMESTAMP() AND m.closed_at IS NULL";
    private const SKU_SQL=" FROM product_skus s WHERE s.merchant_id=p.merchant_id AND s.product_id=p.id AND s.sale_status=1 AND s.archived_at IS NULL AND EXISTS (SELECT 1 FROM inventory i JOIN stores st ON st.merchant_id=i.merchant_id AND st.id=i.store_id WHERE i.merchant_id=s.merchant_id AND i.sku_id=s.id AND st.status=1 AND st.closed_at IS NULL AND i.quantity>i.reserved_quantity)";
    private static function q(PDO $db,string $sql,array $args=[]): \PDOStatement
    {
        $s=$db->prepare($sql);$s->execute($args);return $s;
    }
    private static function id(mixed $v): string
    {
        if(!is_string($v)||!preg_match('/\A[1-9][0-9]{0,19}\z/D',$v)||(strlen($v)===20&&strcmp($v,'18446744073709551615')>0))throw new InvalidArgumentException('INVALID_REQUEST');
        return $v;
    }
    private static function number(mixed $v,int $max): int
    {
        if(!is_string($v)||!preg_match('/\A[1-9][0-9]{0,4}\z/D',$v)||(int)$v>$max)throw new InvalidArgumentException('INVALID_REQUEST');
        return (int)$v;
    }
    private static function money(mixed $v): string
    {
        if(!is_string($v)||!preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?\z/D',$v))throw new InvalidArgumentException('INVALID_REQUEST');
        return $v;
    }
    private static function salesSql(): string
    {
        return "(SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi JOIN orders o ON o.merchant_id=oi.merchant_id AND o.id=oi.order_id JOIN product_skus ps ON ps.merchant_id=oi.merchant_id AND ps.id=oi.sku_id WHERE ps.merchant_id=p.merchant_id AND ps.product_id=p.id AND o.archived_at IS NULL AND o.status IN ('paid','shipped','received'))";
    }
    public static function read(PDO $db,array $query,bool $detail=false): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        $allowed=$detail?['id']:['page','page_size','keyword','category_id','merchant_public_id','store_id','sort','order','price_dir','min_price','max_price','free_shipping','shipping_mode'];
        if(array_diff(array_keys($query),$allowed)!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        $from=self::FROM_SQL.' AND EXISTS (SELECT 1'.self::SKU_SQL.')';
        $fields="CAST(p.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,CAST(pc.id AS CHAR) AS category_id,pc.category_name AS category_name,p.name,p.subtitle,p.summary,p.unit_name,p.published_at,(SELECT CASE WHEN a.object_key IS NOT NULL THEN CONCAT('/api/v1/public/catalog/cover?id=',CAST(p.id AS CHAR)) END FROM catalog_image_assets a WHERE a.merchant_id=p.merchant_id AND BINARY a.object_key=".self::coverKeySql($db)." LIMIT 1) AS cover_url,CAST((SELECT MIN(s.price)".self::SKU_SQL.") AS CHAR) AS min_price,CAST((SELECT MAX(s.price)".self::SKU_SQL.") AS CHAR) AS max_price".($detail?",p.description,p.shipping_mode,p.free_shipping,p.warranty_summary,b.brand_name,CAST((SELECT MIN(s.list_price)".self::SKU_SQL." AND s.list_price IS NOT NULL) AS CHAR) AS list_price":'');
        $args=[];
        if($detail){
            $id=self::id($query['id']??null);
            $detailFrom=str_replace(' LEFT JOIN platform_catalog_categories pc ON pc.id=cl.platform_category_id ',' LEFT JOIN platform_catalog_categories pc ON pc.id=cl.platform_category_id LEFT JOIN platform_catalog_brands b ON b.id=cl.platform_brand_id ',$from);
            $row=self::q($db,'SELECT '.$fields.$detailFrom.' AND p.id=CAST(? AS UNSIGNED)',[$id])->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('NOT_FOUND');
            $row['shipping_mode']=is_string($row['shipping_mode']??null)&&$row['shipping_mode']!==''?$row['shipping_mode']:null;
            $row['free_shipping']=$row['free_shipping']===null||$row['free_shipping']===''?null:(int)$row['free_shipping'];
            $row['warranty_summary']=is_string($row['warranty_summary']??null)&&$row['warranty_summary']!==''?$row['warranty_summary']:null;
            $row['brand_name']=is_string($row['brand_name']??null)&&$row['brand_name']!==''?$row['brand_name']:null;
            $row['list_price']=is_string($row['list_price']??null)&&$row['list_price']!==''?$row['list_price']:null;
            $row['parameters']=self::q($db,'SELECT pp.parameter_name,pp.parameter_value FROM product_parameters pp JOIN products p ON p.id=pp.product_id AND p.merchant_id=pp.merchant_id WHERE p.id=CAST(? AS UNSIGNED) ORDER BY pp.sort_order,pp.id LIMIT 50',[$id])->fetchAll(PDO::FETCH_ASSOC);
            if (!in_array($row['shipping_mode'],['express','pickup'],true)) $row['shipping_mode']=null;
            if ($row['free_shipping']!==0 && $row['free_shipping']!==1) $row['free_shipping']=null;
            // Reuse the identical eligibility predicate, never sum stock across stores.
            $skus=self::q($db,"SELECT CAST(s.id AS CHAR) AS id,s.spec_label,CAST(s.price AS CHAR) AS price,CAST(s.list_price AS CHAR) AS list_price,CAST(st.id AS CHAR) AS store_id,st.name AS store_name FROM products p JOIN product_skus s ON s.merchant_id=p.merchant_id AND s.product_id=p.id JOIN inventory i ON i.merchant_id=s.merchant_id AND i.sku_id=s.id JOIN stores st ON st.merchant_id=i.merchant_id AND st.id=i.store_id WHERE p.id=CAST(? AS UNSIGNED) AND s.sale_status=1 AND s.archived_at IS NULL AND st.status=1 AND st.closed_at IS NULL AND i.quantity>i.reserved_quantity ORDER BY s.id,st.id LIMIT 101",[$id])->fetchAll(PDO::FETCH_ASSOC);
            if(count($skus)>100)throw new DomainException('CATALOG_DETAIL_LIMIT');
            $row['skus']=$skus;
            $row+=self::mediaUrls($db,$id);
            require_once __DIR__.'/CatalogDetailHtml.php';
            $ids=[];
            foreach (self::q($db,"SELECT CAST(id AS CHAR) AS id,object_key FROM product_media WHERE product_id=CAST(? AS UNSIGNED) AND media_kind='image'".self::mediaRoleSql($db,true)." ORDER BY sort_order,id LIMIT 50",[$id])->fetchAll(PDO::FETCH_ASSOC) as $media) {
                if (is_string($media['object_key']??null)) $ids[$media['object_key']]=$media['id'];
            }
            $row['detail_html']=CatalogDetailHtml::consumerHtml(is_string($row['description']??null)?$row['description']:null,$id,$ids);
            unset($row['description']);
            $row['review_summary']=self::reviewSummary($db,(string)$row['id']);
            return $row;
        }
        $page=self::number($query['page']??'1',10000);$size=self::number($query['page_size']??'20',100);
        $keyword=$query['keyword']??'';
        if(!is_string($keyword)||!mb_check_encoding($keyword,'UTF-8')||mb_strlen($keyword,'UTF-8')>200||preg_match('/[\x00-\x1f\x7f]/',$keyword))throw new InvalidArgumentException('INVALID_REQUEST');
        if($keyword!==''){$from.=" AND p.name LIKE ? ESCAPE '!'";$args[]='%'.strtr($keyword,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
        if(array_key_exists('category_id',$query)){
            $categoryId=self::id($query['category_id']);
            $platformIds=self::platformCategoryScope($db,$categoryId);
            if($platformIds===null){
                $from.=' AND 1=0';
            }else{
                $from.=' AND cl.platform_category_id IN ('.implode(',',array_fill(0,count($platformIds),'CAST(? AS UNSIGNED)')).')';
                foreach($platformIds as $platformId)$args[]=$platformId;
            }
        }
        if(array_key_exists('merchant_public_id',$query)){
            $m=$query['merchant_public_id'];
            if(!is_string($m)||!preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D',$m))throw new InvalidArgumentException('INVALID_REQUEST');
            $from.=' AND BINARY m.public_id=?';$args[]=$m;
        }
        $skuSql=self::SKU_SQL;
        $store=null;
        if(array_key_exists('store_id',$query)){
            $store=self::id($query['store_id']);
            // Scope price range and eligibility to the selected store, not another store.
            $skuSql=str_replace('AND st.status=1','AND st.id=CAST(? AS UNSIGNED) AND st.status=1',self::SKU_SQL);
            $from=str_replace(' AND EXISTS (SELECT 1'.self::SKU_SQL.')',' AND EXISTS (SELECT 1'.$skuSql.')',$from);
            // The eligibility placeholder precedes category/merchant/keyword filters.
            array_unshift($args,$store);
            $fields=str_replace(self::SKU_SQL,$skuSql,$fields);
            $fieldArgs=[$store,$store];
        }else $fieldArgs=[];
        $minPrice='(SELECT MIN(s.price)'.$skuSql.')';
        $skuBind=$store===null?[]:[$store];
        $minBound=null;$maxBound=null;
        if(array_key_exists('min_price',$query)){
            $minBound=self::money($query['min_price']);
            $from.=' AND CAST('.$minPrice.' AS DECIMAL(20,2))>=CAST(? AS DECIMAL(20,2))';
            foreach($skuBind as $bind)$args[]=$bind;
            $args[]=$minBound;
        }
        if(array_key_exists('max_price',$query)){
            $maxBound=self::money($query['max_price']);
            $from.=' AND CAST('.$minPrice.' AS DECIMAL(20,2))<=CAST(? AS DECIMAL(20,2))';
            foreach($skuBind as $bind)$args[]=$bind;
            $args[]=$maxBound;
        }
        if($minBound!==null&&$maxBound!==null&&(float)$minBound>(float)$maxBound)throw new InvalidArgumentException('INVALID_REQUEST');
        if(array_key_exists('free_shipping',$query)){
            $free=$query['free_shipping'];
            if($free!=='0'&&$free!=='1')throw new InvalidArgumentException('INVALID_REQUEST');
            $from.=' AND p.free_shipping=?';$args[]=(int)$free;
        }
        if(array_key_exists('shipping_mode',$query)){
            $mode=$query['shipping_mode'];
            if(!is_string($mode)||!in_array($mode,['express','pickup'],true))throw new InvalidArgumentException('INVALID_REQUEST');
            $from.=' AND p.shipping_mode=?';$args[]=$mode;
        }
        $sort=$query['sort']??'comprehensive';
        if(!is_string($sort)||!in_array($sort,['comprehensive','sales','price'],true))throw new InvalidArgumentException('INVALID_REQUEST');
        $dir=$query['order']??($query['price_dir']??'asc');
        if(!is_string($dir)||!in_array($dir,['asc','desc'],true))throw new InvalidArgumentException('INVALID_REQUEST');
        $orderSql='p.published_at DESC,p.id DESC';
        $orderArgs=[];
        if($sort==='price'){
            $orderSql='CAST('.$minPrice.' AS DECIMAL(20,2)) '.($dir==='desc'?'DESC':'ASC').',p.id DESC';
            $orderArgs=$skuBind;
        }elseif($sort==='sales'){
            $orderSql=self::salesSql().' DESC,p.id DESC';
        }
        $total=(string)self::q($db,'SELECT COUNT(*)'.$from,$args)->fetchColumn();
        $items=self::q($db,'SELECT '.$fields.$from.' ORDER BY '.$orderSql.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),[...$fieldArgs,...$args,...$orderArgs])->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>$size];
    }

    /** Public approved review count and average; empty catalog stays unpublished. */
    private static function reviewSummary(PDO $db,string $productId): array
    {
        $product=self::q($db,'SELECT CAST(merchant_id AS CHAR) AS merchant_id FROM products WHERE id=CAST(? AS UNSIGNED)',[$productId])->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            return ['available'=>true,'has_reviews'=>false,'score'=>null,'total'=>0,'summary'=>'暂无评价'];
        }
        $scope=" FROM product_reviews r WHERE r.merchant_id=? AND r.product_id=CAST(? AS UNSIGNED)
            AND BINARY r.moderation_status='approved' AND r.published_at IS NOT NULL
            AND r.published_at<=UTC_TIMESTAMP() AND r.archived_at IS NULL";
        $args=[$product['merchant_id'],$productId];
        $total=(int)self::q($db,'SELECT COUNT(*)'.$scope,$args)->fetchColumn();
        if ($total<1) {
            return ['available'=>true,'has_reviews'=>false,'score'=>null,'total'=>0,'summary'=>'暂无评价'];
        }
        $avg=self::q($db,'SELECT AVG(r.product_rating)'.$scope,$args)->fetchColumn();
        $score=is_numeric($avg)?number_format((float)$avg,1,'.',''):null;
        return ['available'=>true,'has_reviews'=>true,'score'=>$score,'total'=>$total,'summary'=>$score===null?'查看评价':($score.'分 · '.$total.'条评价')];
    }

    /** Only registered current formal covers; never accept an object key. */
    /** Public reviews exclude buyer identity and unpublished moderation records. */
    public static function reviews(PDO $db,array $query):array
    {
        if (!$db->inTransaction()) throw new \LogicException('Transaction required');
        if (array_diff(array_keys($query),['id','page','page_size'])!==[]) throw new InvalidArgumentException('INVALID_REQUEST');
        $id=self::id($query['id']??null);
        $page=self::number($query['page']??'1',10000);
        $size=self::number($query['page_size']??'20',100);
        $product=self::q($db,'SELECT p.id,p.merchant_id'.self::FROM_SQL.' AND EXISTS (SELECT 1'.self::SKU_SQL.') AND p.id=CAST(? AS UNSIGNED)',[$id])->fetch(PDO::FETCH_ASSOC);
        if (!$product) throw new DomainException('NOT_FOUND');
        $scope=" FROM product_reviews r WHERE r.merchant_id=? AND r.product_id=?
            AND BINARY r.moderation_status='approved' AND r.published_at IS NOT NULL
            AND r.published_at<=UTC_TIMESTAMP() AND r.archived_at IS NULL";
        $args=[$product['merchant_id'],$product['id']];
        $total=(int)self::q($db,'SELECT COUNT(*)'.$scope,$args)->fetchColumn();
        $items=self::q($db,'SELECT CAST(r.id AS CHAR) AS id,CAST(r.product_rating AS CHAR) AS product_rating,
            CAST(r.service_rating AS CHAR) AS service_rating,r.review_text,r.published_at'.$scope.
            ' ORDER BY r.published_at DESC,r.id DESC LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args)->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'page'=>$page,'page_size'=>$size,'total'=>$total];
    }

    public static function cover(PDO $db,array $query): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        if(array_diff(array_keys($query),['id'])!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        $id=self::id($query['id']??null);
        $row=self::q($db,'SELECT CAST(p.merchant_id AS CHAR) AS owner,'.self::coverKeySql($db).' AS cover_key'.self::FROM_SQL.' AND EXISTS (SELECT 1'.self::SKU_SQL.') AND p.id=CAST(? AS UNSIGNED)',[$id])->fetch(PDO::FETCH_ASSOC);
        if(!$row||!is_string($row['cover_key'])||!preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D',$row['cover_key']))throw new DomainException('NOT_FOUND');
        $asset=CatalogImageUpload::registered($db,$row['owner'],$row['cover_key']);
        return ['mime_type'=>$asset['mime_type'],'bytes'=>CatalogImageUpload::checkedBytes($asset)];
    }

    public static function categoryImage(PDO $db,array $query): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        if(array_diff(array_keys($query),['id'])!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        return CatalogImageUpload::categoryCover($db,self::id($query['id']??null));
    }

    /** Public cover path when the published product cover endpoint can serve bytes. */
    public static function publicCoverUrl(PDO $db,string $productId): ?string
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        try {
            self::cover($db,['id'=>$productId]);
        } catch(DomainException|InvalidArgumentException) {
            return null;
        }
        return '/api/app/v1/products/'.$productId.'/cover';
    }

    /** Registered gallery/detail bytes for an eligible published product. Never accept an object key. */
    public static function media(PDO $db,array $query): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        if(array_diff(array_keys($query),['id','media_id'])!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        $id=self::id($query['id']??null);
        $media=self::id($query['media_id']??null);
        $row=self::q($db,'SELECT CAST(p.merchant_id AS CHAR) AS owner'.self::FROM_SQL.' AND EXISTS (SELECT 1'.self::SKU_SQL.') AND p.id=CAST(? AS UNSIGNED)',[$id])->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('NOT_FOUND');
        $role=self::hasMediaRole($db)?" AND (image_role IS NULL OR BINARY image_role IN ('gallery','detail'))":'';
        $key=self::q($db,"SELECT object_key FROM product_media WHERE merchant_id=? AND product_id=CAST(? AS UNSIGNED) AND id=CAST(? AS UNSIGNED) AND media_kind='image'".$role,[$row['owner'],$id,$media])->fetchColumn();
        if(!is_string($key)||!preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D',$key))throw new DomainException('NOT_FOUND');
        $asset=CatalogImageUpload::registered($db,$row['owner'],$key);
        return ['mime_type'=>$asset['mime_type'],'bytes'=>CatalogImageUpload::checkedBytes($asset)];
    }

    private static function hasMediaRole(PDO $db): bool
    {
        static $ready=null;
        if($ready===null)$ready=self::q($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_media' AND COLUMN_NAME='image_role'")->fetchColumn()==='1'||self::q($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_media' AND COLUMN_NAME='image_role'")->fetchColumn()===1;
        return $ready;
    }
    private static function coverKeySql(PDO $db): string
    {
        $gallery=self::hasMediaRole($db)?" AND (pm.image_role IS NULL OR BINARY pm.image_role='gallery')":'';
        return "COALESCE(NULLIF(p.cover_key,''),(SELECT pm.object_key FROM product_media pm WHERE pm.merchant_id=p.merchant_id AND pm.product_id=p.id AND pm.media_kind='image'".$gallery." ORDER BY pm.sort_order,pm.id LIMIT 1))";
    }
    private static function mediaRoleSql(PDO $db,bool $detail): string
    {
        if(!self::hasMediaRole($db))return $detail?' AND 1=0':'';
        return $detail?" AND BINARY image_role='detail'":" AND (image_role IS NULL OR BINARY image_role='gallery')";
    }
    private static function mediaUrls(PDO $db,string $id): array
    {
        $gallery=[];$detail=[];
        foreach([['gallery_images',false],['detail_images',true]] as [$field,$isDetail]){
            $rows=self::q($db,"SELECT CAST(id AS CHAR) AS id FROM product_media WHERE product_id=CAST(? AS UNSIGNED) AND media_kind='image'".self::mediaRoleSql($db,$isDetail)." ORDER BY sort_order,id LIMIT 50",[$id])->fetchAll(PDO::FETCH_ASSOC);
            $urls=[];
            foreach($rows as $media)$urls[]='/api/v1/public/catalog/media?id='.$id.'&media_id='.$media['id'];
            if($field==='gallery_images')$gallery=$urls; else $detail=$urls;
        }
        return ['gallery_images'=>$gallery,'detail_images'=>$detail];
    }

    /** Mall category page reads the platform tree maintained by the admin console. */
    public static function platformCategories(PDO $db,array $query): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        if(array_diff(array_keys($query),['page','page_size'])!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        if(array_key_exists('page',$query))self::number($query['page'],10000);
        if(array_key_exists('page_size',$query))self::number($query['page_size'],100);
        $rows=self::q($db,'SELECT CAST(c.id AS CHAR) AS id,CAST(c.parent_id AS CHAR) AS parent_id,c.category_name AS name,c.icon_key,a.object_key AS image_key FROM platform_catalog_categories c LEFT JOIN platform_catalog_image_assets a ON BINARY a.object_key=BINARY c.icon_key ORDER BY c.sort_order,c.id')->fetchAll(PDO::FETCH_ASSOC);
        $grouped=[];
        foreach($rows as $row){
            $parent=$row['parent_id']===null||$row['parent_id']===''?'':(string)$row['parent_id'];
            $cover=is_string($row['image_key']??null)&&CatalogImageUpload::validObjectKey($row['image_key'])?'/api/app/v1/categories/'.$row['id'].'/image':'';
            $grouped[$parent][]=['id'=>(string)$row['id'],'name'=>(string)$row['name'],'cover_url'=>$cover];
        }
        $branch=function(string $parent) use (&$branch,&$grouped): array {
            $nodes=[];
            foreach($grouped[$parent]??[] as $node){
                $node['children']=$branch($node['id']);
                $nodes[]=$node;
            }
            return $nodes;
        };
        $items=$branch('');
        return ['items'=>$items,'total'=>(string)count($items),'page'=>'1','page_size'=>(string)max(count($items),1)];
    }

    /** @return list<string>|null Null means the id is not a platform category. */
    private static function platformCategoryScope(PDO $db,string $id): ?array
    {
        $exists=self::q($db,'SELECT CAST(id AS CHAR) FROM platform_catalog_categories WHERE id=CAST(? AS UNSIGNED)',[$id])->fetchColumn();
        if($exists===false)return null;
        $ids=[(string)$exists];
        $frontier=$ids;
        for($depth=0;$depth<3&&$frontier;$depth++){
            $next=self::q($db,'SELECT CAST(id AS CHAR) FROM platform_catalog_categories WHERE parent_id IN ('.implode(',',array_fill(0,count($frontier),'CAST(? AS UNSIGNED)')).')',$frontier)->fetchAll(PDO::FETCH_COLUMN);
            $frontier=[];
            foreach($next as $child){
                $child=(string)$child;
                if(!in_array($child,$ids,true)){$ids[]=$child;$frontier[]=$child;}
            }
        }
        return $ids;
    }

    /** Public directory projections use precisely the existing eligible product set. */
    public static function directory(PDO $db,array $query,string $action): array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        $detail=in_array($action,['merchant-detail','store-detail'],true);
        $allowed=$detail?($action==='merchant-detail'?['merchant_public_id']:['id']):['page','page_size','merchant_public_id'];
        if(array_diff(array_keys($query),$allowed)!==[])throw new InvalidArgumentException('INVALID_REQUEST');
        $from=self::FROM_SQL.' AND EXISTS (SELECT 1'.self::SKU_SQL.')';
        $args=[];
        if(array_key_exists('merchant_public_id',$query)||$action==='merchant-detail'){
            $m=$query['merchant_public_id']??null;
            if(!is_string($m)||!preg_match('/\A[A-Za-z0-9_-]{1,36}\z/D',$m))throw new InvalidArgumentException('INVALID_REQUEST');
            $from.=' AND BINARY m.public_id=?';$args[]=$m;
        }
        if($action==='categories'){
            // Merchant directory categories are the platform categories of eligible goods.
            $from.=' AND pc.id IS NOT NULL';
            $select="CAST(pc.id AS CHAR) AS id,pc.category_name AS name,m.public_id AS merchant_public_id,CAST(COUNT(DISTINCT p.id) AS CHAR) AS product_count";
            $group=' GROUP BY pc.id,pc.category_name,m.public_id ORDER BY pc.id';
        }elseif(in_array($action,['merchants','merchant-detail'],true)){
            $select="m.public_id AS id,m.name,CAST(COUNT(DISTINCT p.id) AS CHAR) AS product_count";
            $group=' GROUP BY m.id,m.public_id,m.name ORDER BY m.id';
        }elseif(in_array($action,['stores','store-detail'],true)){
            $from=str_replace(' WHERE p.status=1'," JOIN product_skus ds ON ds.merchant_id=p.merchant_id AND ds.product_id=p.id AND ds.sale_status=1 AND ds.archived_at IS NULL JOIN inventory di ON di.merchant_id=ds.merchant_id AND di.sku_id=ds.id AND di.quantity>di.reserved_quantity JOIN stores dt ON dt.merchant_id=di.merchant_id AND dt.id=di.store_id AND dt.status=1 AND dt.closed_at IS NULL WHERE p.status=1",$from);
            if($action==='store-detail'){$from.=' AND dt.id=CAST(? AS UNSIGNED)';$args[]=self::id($query['id']??null);}
            $select="CAST(dt.id AS CHAR) AS id,dt.name,m.public_id AS merchant_public_id,CAST(COUNT(DISTINCT p.id) AS CHAR) AS product_count";
            $group=' GROUP BY dt.id,dt.name,m.public_id ORDER BY dt.id';
        }else throw new InvalidArgumentException('INVALID_REQUEST');
        if($detail){
            $row=self::q($db,'SELECT '.$select.$from.$group,$args)->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('NOT_FOUND');
            return $row;
        }
        $page=self::number($query['page']??'1',10000);$size=self::number($query['page_size']??'20',100);
        $total=(string)self::q($db,'SELECT COUNT(*) FROM (SELECT '.$select.$from.$group.') directory_rows',$args)->fetchColumn();
        $items=self::q($db,'SELECT '.$select.$from.$group.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),$args)->fetchAll(PDO::FETCH_ASSOC);
        return ['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>$size];
    }

    /** Internal cart/checkout selector. Locks exact current eligible SKU/store rows. */
    public static function offer(PDO $db,string $sku,string $store): ?array
    {
        if(!$db->inTransaction())throw new \LogicException('Transaction required');
        self::id($sku);self::id($store);
        $from=str_replace(' WHERE p.status=1'," JOIN product_skus ds ON ds.merchant_id=p.merchant_id AND ds.product_id=p.id AND ds.sale_status=1 AND ds.archived_at IS NULL JOIN inventory di ON di.merchant_id=ds.merchant_id AND di.sku_id=ds.id AND di.quantity>di.reserved_quantity JOIN stores dt ON dt.merchant_id=di.merchant_id AND dt.id=di.store_id AND dt.status=1 AND dt.closed_at IS NULL WHERE p.status=1",self::FROM_SQL);
        $cover=self::hasImageAssets($db)
            ? "(SELECT CASE WHEN a.object_key IS NOT NULL THEN CONCAT('/api/app/v1/products/',CAST(p.id AS CHAR),'/cover') END FROM catalog_image_assets a WHERE a.merchant_id=p.merchant_id AND BINARY a.object_key=".self::coverKeySql($db)." LIMIT 1)"
            : 'NULL';
        $row=self::q($db,"SELECT CAST(p.merchant_id AS CHAR) AS merchant_id,m.public_id AS merchant_public_id,m.name AS merchant_name,CAST(p.id AS CHAR) AS product_id,p.name,ds.spec_label,CAST(ds.price AS CHAR) AS price,CAST(di.quantity-di.reserved_quantity AS CHAR) AS available_quantity,dt.name AS store_name,".$cover." AS cover_url".$from.' AND ds.id=CAST(? AS UNSIGNED) AND dt.id=CAST(? AS UNSIGNED) FOR UPDATE',[$sku,$store])->fetch(PDO::FETCH_ASSOC);
        return $row?:null;
    }
    private static function hasImageAssets(PDO $db): bool
    {
        static $ready=null;
        if($ready===null)$ready=self::q($db,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='catalog_image_assets'")->fetchColumn()>0;
        return $ready;
    }
}
