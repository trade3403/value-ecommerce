<?php
declare(strict_types=1);

namespace app;

require_once __DIR__.'/BeijingTime.php';

use PDO;
use PDOException;
use think\Request;
use think\Response;

final class AuthApi
{
    private static function db(): PDO
    {
        $host = getenv('VALUE_DB_HOST');
        $name = getenv('VALUE_DB_NAME');
        $user = getenv('VALUE_DB_USER');
        $pass = getenv('VALUE_DB_PASSWORD');
        $port = getenv('VALUE_DB_PORT') ?: '3306';
        if (!$host || !$name || !$user || $pass === false || $pass === '') {
            throw new \RuntimeException('Database unavailable');
        }
        $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private static function query(PDO $db, string $sql, array $args = []): \PDOStatement
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    private static function error(string $code, int $status): Response
    {
        return json(['code' => $code, 'message' => $code], $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function ok(array $data): Response
    {
        return json(['data' => $data])->header(['Cache-Control' => 'no-store']);
    }

    // Default deny; current role assignments are loaded for every request.
    private const GRANTS = [
        'platform-admin' => ['admin-users','admin-merchants','admin-merchant-onboarding-requests','admin-stores','admin-products','admin-orders','admin-inventory','admin-contribution-accounts','admin-contribution-entries','admin-voucher-accounts','admin-voucher-intents','admin-voucher-batches','admin-providers','admin-regions','admin-teams','admin-rank-definitions','admin-rank-reviews','admin-tasks','admin-task-submissions','admin-ad-placements','admin-ad-reviews','admin-ad-view-reports','admin-video-content','admin-video-versions','admin-video-products','admin-video-reviews','admin-risk-cases','admin-risk-events','admin-refund-requests','admin-refund-events','admin-shipments','admin-shipment-events','admin-supply-suppliers','admin-supply-mappings','admin-supply-sync-drafts','admin-supply-audit-events','admin-reconciliation-drafts'],
        'merchant-owner' => ['merchant-stores','merchant-products','merchant-orders','merchant-inventory','merchant-contribution-accounts','merchant-contribution-entries','merchant-voucher-accounts','merchant-voucher-intents','merchant-concession-drafts','merchant-tip-intents','merchant-ad-content','merchant-ad-view-reports','merchant-video-content','merchant-video-versions','merchant-video-products','merchant-video-reviews','merchant-refund-requests','merchant-refund-events','merchant-shipments','merchant-shipment-events','merchant-supply-suppliers','merchant-supply-mappings','merchant-supply-sync-drafts','merchant-supply-audit-events','merchant-reconciliation-drafts','merchant-onboarding-requests','merchant-chat-sessions'],
        'merchant-staff' => ['merchant-stores','merchant-products'],
        'provider-owner' => ['provider-overview','provider-regions','provider-teams'],
    ];
    private static function permissions(PDO $db, int $user, string $portal, ?int $merchant): array
    {
        if ($portal === 'admin' && $merchant === null) {
            $roles = self::query($db, "SELECT r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.scope='platform' AND r.code='platform-admin'", [$user])->fetchAll(PDO::FETCH_COLUMN);
        } elseif ($portal === 'merchant' && $merchant !== null) {
            $roles = self::query($db, "SELECT r.code FROM merchant_members mm JOIN roles r ON r.id=mm.role_id JOIN merchants m ON m.id=mm.merchant_id WHERE mm.user_id=? AND mm.merchant_id=? AND m.status=1 AND r.scope='merchant' AND r.code IN ('merchant-owner','merchant-staff')", [$user,$merchant])->fetchAll(PDO::FETCH_COLUMN);
        } elseif ($portal === 'provider' && $merchant === null) {
            $roles = self::query($db, "SELECT r.code FROM user_roles ur JOIN roles r ON r.id=ur.role_id JOIN service_providers sp ON sp.user_id=ur.user_id WHERE ur.user_id=? AND r.scope='provider' AND r.code='provider-owner' AND sp.status=1", [$user])->fetchAll(PDO::FETCH_COLUMN);
        } else return [];
        $grants=[];
        foreach ($roles as $role) $grants=array_merge($grants,self::GRANTS[$role]??[]);
        $grants=array_values(array_unique($grants));
        sort($grants);
        return $grants;
    }
    private static function permitted(PDO $db, int $user, string $portal, ?int $merchant): bool
    {
        return self::permissions($db,$user,$portal,$merchant)!==[];
    }

    public static function login(Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_string($body['login'] ?? null) || !is_string($body['password'] ?? null) || !is_string($body['portal'] ?? null)) {
            return self::error('INVALID_REQUEST',422);
        }
        $login = trim($body['login']); $password = $body['password']; $portal = $body['portal'];
        $merchantPublic = $body['merchant'] ?? null;
        if ($login === '' || strlen($login)>100 || strlen($password)<1 || strlen($password)>72 || str_contains($password,"\0") || !in_array($portal,['admin','merchant','provider'],true) ||
            ($portal==='merchant' && (!is_string($merchantPublic) || strlen($merchantPublic)>36 || $merchantPublic==='')) ||
            ($portal!=='merchant' && $merchantPublic!==null) ||
            ($portal==='provider' && (array_key_exists('provider_id',$body)||array_key_exists('role',$body)||array_key_exists('merchant_id',$body)))) {
            return self::error('INVALID_REQUEST',422);
        }
        try {
            $db = self::db();
            $db->beginTransaction();
            $row = self::query($db, 'SELECT c.*,u.status FROM auth_credentials c JOIN users u ON u.id=c.user_id WHERE c.login_name=? FOR UPDATE', [$login])->fetch();
            // Dummy hash is only for a missing account timing check; never authenticates.
            $hash = $row['password_hash'] ?? '$2y$12$0P5U6/7BB.VjkB.ZZCO1b.0iB8Vp6ph5IKCkZc0RSX3NNDR/ApY.q';
            $verified = password_verify($password,$hash);
            $locked = $row && $row['locked_until'] !== null && strtotime($row['locked_until'].' UTC') > time();
            if (!$row || !$verified || (int)$row['status']!==1 || $locked) {
                if ($row && !$locked) {
                    $attempts = $row['locked_until'] !== null ? 1 : min(5,(int)$row['failed_attempts']+1);
                    self::query($db,'UPDATE auth_credentials SET failed_attempts=?,locked_until=? WHERE user_id=?',[$attempts,$attempts>=5?gmdate('Y-m-d H:i:s',time()+900):null,$row['user_id']]);
                }
                $db->commit();
                return self::error('INVALID_CREDENTIALS',401);
            }
            $merchant = null;
            if ($portal==='merchant') {
                $value = self::query($db,'SELECT id FROM merchants WHERE public_id=? AND status=1',[$merchantPublic])->fetchColumn();
                if ($value === false) { $db->commit(); return self::error('FORBIDDEN',403); }
                $merchant=(int)$value;
            }
            if (!self::permitted($db,(int)$row['user_id'],$portal,$merchant)) {
                $db->commit(); return self::error('FORBIDDEN',403);
            }
            $token = bin2hex(random_bytes(32));
            self::query($db,'UPDATE auth_credentials SET failed_attempts=0,locked_until=NULL WHERE user_id=?',[$row['user_id']]);
            self::query($db,'INSERT INTO auth_sessions(token_hash,user_id,portal,merchant_id,expires_at) VALUES (?,?,?,?,?)',[hash('sha256',$token),$row['user_id'],$portal,$merchant,gmdate('Y-m-d H:i:s',time()+28800)]);
            $db->commit();
            return self::ok(['access_token'=>$token,'token_type'=>'Bearer','expires_in'=>28800,'portal'=>$portal]);
        } catch (PDOException|\RuntimeException $e) {
            if (isset($db) && $db->inTransaction()) { $db->rollBack(); }
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    private static function session(PDO $db, Request $request): ?array
    {
        $header = $request->header('authorization','');
        if (!is_string($header) || !preg_match('/^Bearer ([a-f0-9]{64})$/D',$header,$m)) return null;
        $row = self::query($db,'SELECT s.token_hash,s.user_id,s.portal,s.merchant_id,u.public_id FROM auth_sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=? AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() AND u.status=1',[hash('sha256',$m[1])])->fetch();
        return $row ?: null;
    }

    // Object keys only, not public URLs. Restrict to the approved demo namespace.
    private static function catalogImage(?string $key): ?string
    {
        return $key!==null && preg_match('/^demo-products\/[a-z0-9-]{1,80}\.jpg$/D',$key) ? $key : null;
    }

    private static function catalogV2(PDO $db, Request $request, string $kind, ?int $merchant, bool $detail): Response
    {
        if ($kind==='admin-users') {
            $id=$request->get('public_id');
            if (!$detail||!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$id)||$request->get('record_id')!==null) return self::error('INVALID_REQUEST',422);
            $row=self::query($db,'SELECT public_id,status,display_name,nickname FROM users WHERE public_id=?',[$id])->fetch();
            return $row ? self::ok(['record'=>$row]) : self::error('NOT_FOUND',404);
        }
        if (!in_array($kind,['admin-products','merchant-products'],true)) return self::error('FORBIDDEN',403);
        $sql="SELECT CAST(p.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,p.name,p.status,p.spu_code,p.subtitle,p.summary,p.product_kind,p.unit_name,p.review_status,p.cover_key,pc.category_name AS category_name,CAST(pc.id AS CHAR) AS platform_category_id,pc.category_name AS platform_category_name,parent.category_name AS platform_parent_name,root.category_name AS platform_root_name,b.brand_name AS catalog_brand_name FROM products p JOIN merchants m ON m.id=p.merchant_id LEFT JOIN product_catalog_links l ON l.merchant_id=p.merchant_id AND l.product_id=p.id LEFT JOIN platform_catalog_categories pc ON pc.id=l.platform_category_id LEFT JOIN platform_catalog_categories parent ON parent.id=pc.parent_id LEFT JOIN platform_catalog_categories root ON root.id=parent.parent_id LEFT JOIN platform_catalog_brands b ON b.id=l.platform_brand_id WHERE 1=1";
        $args=[];
        if ($kind==='merchant-products') {
            if ($merchant===null) return self::error('FORBIDDEN',403);
            $sql.=' AND p.merchant_id=?';$args[]=$merchant;
        }
        if ($detail) {
            $id=$request->get('record_id');
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0)||$request->get('public_id')!==null) return self::error('INVALID_REQUEST',422);
            $db->beginTransaction();
            $record=self::query($db,$sql.' AND p.id=CAST(? AS UNSIGNED)',array_merge($args,[$id]))->fetch();
            if (!$record) {$db->commit();return self::error('NOT_FOUND',404);}
            $record['cover_key']=self::catalogImage($record['cover_key']);
            $owner=self::query($db,'SELECT merchant_id FROM products WHERE id=CAST(? AS UNSIGNED)',[$id])->fetchColumn();
            $ship=self::query($db,'SELECT shipping_mode,free_shipping,warranty_summary FROM products WHERE merchant_id=? AND id=CAST(? AS UNSIGNED)',[$owner,$id])->fetch();
            $record['shipping_mode']=is_array($ship)&&in_array($ship['shipping_mode']??null,['express','pickup'],true)?$ship['shipping_mode']:null;
            $record['free_shipping']=is_array($ship)&&($ship['free_shipping']===0||$ship['free_shipping']===1||$ship['free_shipping']==='0'||$ship['free_shipping']==='1')?(int)$ship['free_shipping']:null;
            $record['warranty_summary']=is_array($ship)&&is_string($ship['warranty_summary']??null)&&$ship['warranty_summary']!==''?$ship['warranty_summary']:null;
            $skus=self::query($db,"SELECT CAST(id AS CHAR) AS id,sku_code,CAST(price AS CHAR) AS price,spec_label,CAST(list_price AS CHAR) AS list_price,image_key,weight_grams,sale_status FROM product_skus WHERE merchant_id=? AND product_id=CAST(? AS UNSIGNED) ORDER BY id LIMIT 101",[$owner,$id])->fetchAll();
            foreach($skus as &$sku)$sku['image_key']=self::catalogImage($sku['image_key']);
            unset($sku);
            $media=self::query($db,"SELECT CAST(id AS CHAR) AS id,media_kind,object_key,alt_text,sort_order FROM product_media WHERE merchant_id=? AND product_id=CAST(? AS UNSIGNED) AND media_kind='image' ORDER BY sort_order,id LIMIT 101",[$owner,$id])->fetchAll();
            $truncated=count($media)>100||count($skus)>100;
            $media=array_values(array_filter(array_slice($media,0,100),fn($r)=>self::catalogImage($r['object_key'])!==null));
            $db->commit();
            return self::ok(['record'=>$record,'skus'=>array_slice($skus,0,100),'media'=>$media,'truncated'=>$truncated]);
        }
        $p=$request->get('page','1');$n=$request->get('page_size','100');
        if ((!is_string($p)&&!is_int($p))||(!is_string($n)&&!is_int($n))||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)$p)||!preg_match('/^[1-9][0-9]{0,2}$/D',(string)$n)||(int)$p>10000||(int)$n>100) return self::error('INVALID_REQUEST',422);
        $page=(int)$p;$size=(int)$n;$offset=($page-1)*$size;
        $order='p.id DESC';
        if ($kind==='merchant-products') {
            // MERCHANT-CATALOG-LIST-V4
            $sku=' FROM product_skus k WHERE k.merchant_id=p.merchant_id AND k.product_id=p.id';
            $inventory=' FROM inventory i JOIN product_skus k ON k.merchant_id=i.merchant_id AND k.id=i.sku_id WHERE k.merchant_id=p.merchant_id AND k.product_id=p.id';
            $metrics=
                ",CAST((SELECT COUNT(*)".$sku.") AS CHAR) AS sku_count".
                ",CAST((SELECT MIN(k.price)".$sku.") AS CHAR) AS catalog_price_min".
                ",CAST((SELECT MAX(k.price)".$sku.") AS CHAR) AS catalog_price_max".
                ",CAST((SELECT SUM(i.quantity)".$inventory.") AS CHAR) AS recorded_stock_quantity".
                ",CAST((SELECT SUM(i.reserved_quantity)".$inventory.") AS CHAR) AS recorded_reserved_quantity";
            $category=$request->get('platform_category_id','');
            if ($category!=='' && (
                !is_string($category)
                || !preg_match('/^[1-9][0-9]{0,19}$/D',$category)
                || (strlen($category)===20 && strcmp($category,'18446744073709551615')>0)
            )) return self::error('INVALID_REQUEST',422);
            $keyword=$request->get('keyword','');
            $status=$request->get('status','all');
            if (!is_string($keyword)||strlen($keyword)>800||!in_array($status,['all','on','off'],true)) return self::error('INVALID_REQUEST',422);
            $keyword=trim($keyword);
            if ($keyword!=='') {
                $sql.=' AND (LOCATE(?,p.name)>0 OR LOCATE(?,CAST(p.id AS CHAR))>0 OR LOCATE(?,p.spu_code)>0)';
                array_push($args,$keyword,$keyword,$keyword);
            }
            if ($status==='on') $sql.=' AND p.status=1';
            if ($status==='off') $sql.=' AND p.status<>1';
            if ($category!=='') {
                $sql.=' AND pc.id=CAST(? AS UNSIGNED)';
                $args[]=$category;
            }
            $position=strpos($sql,' FROM products p ');
            if ($position===false) throw new \LogicException('Invalid catalog projection');
            $listSql=substr_replace($sql,$metrics,$position,0);
            $hasCreated=self::query($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='created_at'",[])->fetchColumn();
            if ((int)$hasCreated===1) $order='p.created_at DESC,p.id DESC';
        }
        $db->beginTransaction();
        $total=(int)self::query($db,'SELECT COUNT(*) FROM ('.$sql.') AS scoped_catalog',$args)->fetchColumn();
        $rows=self::query($db,($listSql??$sql).' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.$offset,$args)->fetchAll();
        foreach($rows as &$r){
            $key=$r['cover_key'];
            $r['cover_key']=$kind==='merchant-products'&&is_string($key)&&preg_match('/\Acatalog-images\/[0-9a-f]{32}\.(?:jpg|png)\z/D',$key)
                ?$key:self::catalogImage($key);
        }
        unset($r);
        $db->commit();
        return self::ok(['items'=>$rows,'limit'=>$size,'page'=>$page,'page_size'=>$size,'total'=>$total]);
    }

    public static function read(Request $request, string $kind, bool $detail=false, bool $v2Catalog=false, bool $expandedUser=false, bool $userBusiness=false, bool $expandedCatalog=false, bool $membershipTiers=false): Response
    {
        try {
            $db=self::db(); $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            $merchant=$s['merchant_id']===null?null:(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],$s['portal'],$merchant);
            if ($permissions===[]) return self::error('FORBIDDEN',403);
            if ($kind==='me') return self::ok(['user'=>$s['public_id'],'portal'=>$s['portal'],'permissions'=>$permissions]);
            if (!in_array($kind,$permissions,true)) return self::error('FORBIDDEN',403);
            // No client-supplied tenant or role may override the session.
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            if ($s['portal']==='provider' && ($request->get('provider_id')!==null || $request->get('region_id')!==null || $request->get('team_id')!==null)) return self::error('INVALID_REQUEST',422);
            if ($expandedUser || $userBusiness || $membershipTiers) {
                if ($kind!=='admin-users'||$s['portal']!=='admin'||$merchant!==null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    $data=$membershipTiers?AdminUserRead::tiers($db,$request->get()):($userBusiness?AdminUserBusinessRead::read($db,$request->get()):AdminUserRead::read($db,$request->get(),$detail));
                    $db->commit();return self::ok($data);
                } catch (\InvalidArgumentException $e) {
                    $db->rollBack();return self::error('INVALID_REQUEST',422);
                } catch (\DomainException $e) {
                    $db->rollBack();return self::error('NOT_FOUND',404);
                }
            }
            if ($expandedCatalog) {
                if ($kind!=='admin-products'||$s['portal']!=='admin'||$merchant!==null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    $data=$detail?AdminCatalogRead::detail($db,$request->get()):AdminCatalogRead::read($db,$request->get());
                    $db->commit();return self::ok($data);
                } catch (\InvalidArgumentException $e) {
                    $db->rollBack();return self::error('INVALID_REQUEST',422);
                } catch (\DomainException $e) {
                    $db->rollBack();return self::error('NOT_FOUND',404);
                }
            }

            if ($kind==='merchant-stores' && $detail) {
                if ($s['portal']!=='merchant'
                    || $merchant===null) {
                    return self::error('FORBIDDEN',403);
                }

                $row=self::query(
                    $db,
                    "SELECT public_id,name,merchant_code,
                     brand_name,description,status,
                     review_status,approved_at
                     FROM merchants WHERE id=?",
                    [$merchant]
                )->fetch();

                if (!$row) {
                    return self::error('NOT_FOUND',404);
                }

                $row['store_count']=(int)self::query(
                    $db,
                    'SELECT COUNT(*) FROM stores
                     WHERE merchant_id=?',
                    [$merchant]
                )->fetchColumn();

                return self::ok($row);
            }

            if ($v2Catalog) return self::catalogV2($db,$request,$kind,$merchant,$detail);
            if ($kind==='provider-overview') {
                $row=self::query($db,"SELECT CAST((SELECT COUNT(*) FROM provider_regions pr WHERE pr.provider_id=sp.id) AS CHAR) AS region_count,CAST((SELECT COUNT(*) FROM teams t WHERE t.provider_id=sp.id) AS CHAR) AS team_count,CAST((SELECT COUNT(*) FROM team_members tm WHERE tm.provider_id=sp.id) AS CHAR) AS membership_count FROM service_providers sp JOIN users u ON u.id=sp.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=sp.user_id JOIN roles ro ON ro.id=ur.role_id AND ro.scope='provider' AND ro.code='provider-owner' WHERE sp.user_id=? AND sp.status=1",[(int)$s['user_id']])->fetch();
                if(!$row)return self::error('FORBIDDEN',403);
                return self::ok($row);
            }
            if ($detail && in_array($kind,['provider-regions','provider-teams'],true)) {
                $id=$request->get('record_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                $guard=" JOIN users u ON u.id=sp.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=sp.user_id JOIN roles ro ON ro.id=ur.role_id AND ro.scope='provider' AND ro.code='provider-owner' WHERE sp.user_id=? AND sp.status=1";
                $db->beginTransaction();
                if($kind==='provider-regions'){
                    $select="SELECT CAST(r.id AS CHAR) AS id,r.code,r.name,r.level FROM provider_regions pr JOIN service_providers sp ON sp.id=pr.provider_id JOIN regions r ON r.id=pr.region_id".$guard;
                    $record=self::query($db,$select." AND r.id=CAST(? AS UNSIGNED)",[(int)$s['user_id'],$id])->fetch();
                    if(!$record){$db->commit();return self::error('NOT_FOUND',404);}
                    $children=self::query($db,$select." AND r.parent_id=CAST(? AS UNSIGNED) ORDER BY r.id LIMIT 101",[(int)$s['user_id'],$id])->fetchAll();
                }else{
                    $select="SELECT CAST(t.id AS CHAR) AS id,t.name,p.name AS parent_name,CAST((SELECT COUNT(*) FROM team_members tm WHERE tm.provider_id=t.provider_id AND tm.team_id=t.id) AS CHAR) AS membership_count FROM teams t JOIN service_providers sp ON sp.id=t.provider_id LEFT JOIN teams p ON p.provider_id=t.provider_id AND p.id=t.parent_id".$guard;
                    $record=self::query($db,$select." AND t.id=CAST(? AS UNSIGNED)",[(int)$s['user_id'],$id])->fetch();
                    if(!$record){$db->commit();return self::error('NOT_FOUND',404);}
                    $children=self::query($db,$select." AND t.parent_id=CAST(? AS UNSIGNED) ORDER BY t.id LIMIT 101",[(int)$s['user_id'],$id])->fetchAll();
                }
                $db->commit();
                return self::ok(['record'=>$record,'children'=>array_slice($children,0,100),'truncated'=>count($children)>100]);
            }
            // Legacy merchant detail is separately tenant-scoped; V2 may
            // be unavailable. Never fall through to platform or order detail.
            if ($detail && $kind==='merchant-products') {
                if ($merchant===null) return self::error('FORBIDDEN',403);
                $id=$request->get('record_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0)||$request->get('public_id')!==null) return self::error('INVALID_REQUEST',422);
                $db->beginTransaction();
                $record=self::query($db,"SELECT CAST(p.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,p.name,pc.category_name AS category_name,p.status,CAST((SELECT COUNT(*) FROM product_skus k WHERE k.merchant_id=p.merchant_id AND k.product_id=p.id) AS CHAR) AS sku_count FROM products p JOIN merchants m ON m.id=p.merchant_id LEFT JOIN product_catalog_links l ON l.merchant_id=p.merchant_id AND l.product_id=p.id LEFT JOIN platform_catalog_categories pc ON pc.id=l.platform_category_id WHERE p.merchant_id=? AND p.id=CAST(? AS UNSIGNED)",[$merchant,$id])->fetch();
                if (!$record) {$db->commit();return self::error('NOT_FOUND',404);}
                $skus=self::query($db,"SELECT CAST(id AS CHAR) AS id,sku_code,CAST(price AS CHAR) AS price FROM product_skus WHERE merchant_id=? AND product_id=CAST(? AS UNSIGNED) ORDER BY id LIMIT 101",[$merchant,$id])->fetchAll();
                $db->commit();
                return self::ok(['record'=>$record,'skus'=>array_slice($skus,0,100),'truncated'=>count($skus)>100]);
            }
            // Platform master data detail is a fixed, whitelisted projection.
            if ($detail && in_array($kind,['admin-users','admin-merchants','admin-stores','admin-products'],true)) {
                $publicKind=in_array($kind,['admin-users','admin-merchants'],true);
                $id=$request->get($publicKind?'public_id':'record_id');
                if ($publicKind) {
                    if (!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$id)||$request->get('record_id')!==null) return self::error('INVALID_REQUEST',422);
                } else {
                    if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0)||$request->get('public_id')!==null) return self::error('INVALID_REQUEST',422);
                }
                $sql=match($kind){
                    'admin-users'=>"SELECT u.public_id,u.status,u.created_at,CAST((SELECT COUNT(*) FROM orders o WHERE o.buyer_id=u.id) AS CHAR) AS order_count FROM users u WHERE u.public_id=?",
                    'admin-merchants'=>"SELECT m.public_id,m.name,m.status,m.created_at,CAST((SELECT COUNT(*) FROM stores s WHERE s.merchant_id=m.id) AS CHAR) AS store_count,CAST((SELECT COUNT(*) FROM products p WHERE p.merchant_id=m.id) AS CHAR) AS product_count FROM merchants m WHERE m.public_id=?",
                    'admin-stores'=>"SELECT CAST(s.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,s.name,s.status,CAST((SELECT COUNT(*) FROM inventory i WHERE i.merchant_id=s.merchant_id AND i.store_id=s.id) AS CHAR) AS inventory_count FROM stores s JOIN merchants m ON m.id=s.merchant_id WHERE s.id=CAST(? AS UNSIGNED)",
                    'admin-products'=>"SELECT CAST(p.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,p.name,pc.category_name AS category_name,p.status,CAST((SELECT COUNT(*) FROM product_skus k WHERE k.merchant_id=p.merchant_id AND k.product_id=p.id) AS CHAR) AS sku_count FROM products p JOIN merchants m ON m.id=p.merchant_id LEFT JOIN product_catalog_links l ON l.merchant_id=p.merchant_id AND l.product_id=p.id LEFT JOIN platform_catalog_categories pc ON pc.id=l.platform_category_id WHERE p.id=CAST(? AS UNSIGNED)"
                };
                $db->beginTransaction();
                $record=self::query($db,$sql,[$id])->fetch();
                if(!$record){$db->commit();return self::error('NOT_FOUND',404);}
                $skus=[];
                if($kind==='admin-products'){
                    $skus=self::query($db,"SELECT CAST(k.id AS CHAR) AS id,k.sku_code,CAST(k.price AS CHAR) AS price FROM product_skus k JOIN products p ON p.merchant_id=k.merchant_id AND p.id=k.product_id WHERE p.id=CAST(? AS UNSIGNED) ORDER BY k.id LIMIT 101",[$id])->fetchAll();
                }
                $db->commit();
                return self::ok(['record'=>$record,'skus'=>array_slice($skus,0,100),'truncated'=>count($skus)>100]);
            }
            if ($detail && $kind==='admin-risk-cases') {
                $id=$request->get('case_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                $db->beginTransaction();
                $case=self::query($db,"SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,o.public_id AS order_public_id,c.category,c.state,CAST(c.revision AS CHAR) AS revision,c.created_at FROM risk_review_cases c JOIN merchants m ON m.id=c.merchant_id JOIN orders o ON o.merchant_id=c.merchant_id AND o.id=c.order_id WHERE c.id=CAST(? AS UNSIGNED)",[$id])->fetch();
                if(!$case){$db->commit();return self::error('NOT_FOUND',404);}
                $events=self::query($db,"SELECT CAST(e.id AS CHAR) AS id,CAST(c.id AS CHAR) AS case_id,m.public_id AS merchant_public_id,o.public_id AS order_public_id,u.public_id AS actor_public_id,CAST(e.revision AS CHAR) AS revision,e.from_state,e.to_state,e.reason_code,e.created_at FROM risk_case_events e JOIN risk_review_cases c ON c.merchant_id=e.merchant_id AND c.id=e.case_id JOIN merchants m ON m.id=c.merchant_id JOIN orders o ON o.merchant_id=c.merchant_id AND o.id=c.order_id JOIN users u ON u.id=e.actor_user_id WHERE c.id=CAST(? AS UNSIGNED) ORDER BY e.revision LIMIT 101",[$id])->fetchAll();
                $db->commit();
                return self::ok(['case'=>$case,'events'=>array_slice($events,0,100),'truncated'=>count($events)>100]);
            }
            if ($detail && in_array($kind,['admin-refund-requests','merchant-refund-requests'],true)) {
                $id=$request->get('refund_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                if ($kind==='merchant-refund-requests' && $merchant===null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    require_once __DIR__.'/RefundOpsRead.php';
                    $data=RefundOpsRead::detail($db,$id,$kind==='merchant-refund-requests'?$merchant:null);
                    if(!$data){$db->commit();return self::error('NOT_FOUND',404);}
                    $db->commit();
                    return self::ok($data);
                } catch (PDOException $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    return self::error('SERVICE_UNAVAILABLE',503);
                }
            }
            if ($detail && in_array($kind,['admin-shipments','merchant-shipments'],true)) {
                $id=$request->get('shipment_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                if ($kind==='merchant-shipments' && $merchant===null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    require_once __DIR__.'/FulfillmentOpsRead.php';
                    $data=FulfillmentOpsRead::detail($db,$id,$kind==='merchant-shipments'?$merchant:null);
                    if(!$data){$db->commit();return self::error('NOT_FOUND',404);}
                    $db->commit();
                    return self::ok($data);
                } catch (PDOException $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    return self::error('SERVICE_UNAVAILABLE',503);
                }
            }
            if ($detail && $kind==='admin-providers') {
                $id=$request->get('provider_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                $db->beginTransaction();
                try {
                    require_once __DIR__.'/ProviderOps.php';
                    $data=ProviderOps::detail($db,$id);
                    if(!$data){$db->commit();return self::error('NOT_FOUND',404);}
                    $db->commit();
                    return self::ok($data);
                } catch (PDOException $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    return self::error('SERVICE_UNAVAILABLE',503);
                }
            }
            if ($detail && in_array($kind,['admin-merchant-onboarding-requests','merchant-onboarding-requests'],true)) {
                $id=$request->get('request_id');
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                if ($kind==='merchant-onboarding-requests' && $merchant===null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    require_once __DIR__.'/MerchantOnboardingOps.php';
                    if (!MerchantOnboardingOps::available($db)) {$db->commit();return self::error('SERVICE_UNAVAILABLE',503);}
                    $data=MerchantOnboardingOps::detail($db,$id,$kind==='merchant-onboarding-requests'?$merchant:null);
                    if(!$data){$db->commit();return self::error('NOT_FOUND',404);}
                    $db->commit();
                    return self::ok($data);
                } catch (PDOException $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    return self::error('SERVICE_UNAVAILABLE',503);
                }
            }
            if ($detail && in_array($kind,['admin-contribution-accounts','merchant-contribution-accounts','admin-voucher-accounts','merchant-voucher-accounts','admin-reconciliation-drafts','merchant-reconciliation-drafts'],true)) {
                $idKey=str_contains($kind,'reconciliation')?'draft_id':'account_id';
                $id=$request->get($idKey);
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||(strlen($id)===20&&strcmp($id,'18446744073709551615')>0))return self::error('INVALID_REQUEST',422);
                if (str_starts_with($kind,'merchant-') && $merchant===null) return self::error('FORBIDDEN',403);
                $db->beginTransaction();
                try {
                    require_once __DIR__.'/LedgerOpsRead.php';
                    $scope=$merchant;
                    $data=match($kind){
                        'admin-contribution-accounts','merchant-contribution-accounts'=>LedgerOpsRead::contributionAccountDetail($db,$id,str_starts_with($kind,'merchant-')?$scope:null),
                        'admin-voucher-accounts','merchant-voucher-accounts'=>LedgerOpsRead::voucherAccountDetail($db,$id,str_starts_with($kind,'merchant-')?$scope:null),
                        default=>LedgerOpsRead::reconciliationDraftDetail($db,$id,str_starts_with($kind,'merchant-')?$scope:null),
                    };
                    if(!$data){$db->commit();return self::error('NOT_FOUND',404);}
                    $db->commit();
                    return self::ok($data);
                } catch (PDOException $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    return self::error('SERVICE_UNAVAILABLE',503);
                }
            }
            if ($detail) {
                $public=$request->get('public_id');
                if (!is_string($public)||!preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$public)) return self::error('INVALID_REQUEST',422);
                $db->beginTransaction();
                $sql='SELECT o.id,o.merchant_id,o.public_id,o.status,o.total_amount,o.created_at,m.name AS merchant_name,st.name AS store_name FROM orders o JOIN merchants m ON m.id=o.merchant_id JOIN stores st ON st.merchant_id=o.merchant_id AND st.id=o.store_id WHERE o.public_id=?';
                $args=[$public];
                if ($merchant!==null) {$sql.=' AND o.merchant_id=?';$args[]=$merchant;}
                $order=self::query($db,$sql,$args)->fetch();
                if (!$order) {$db->commit();return self::error('NOT_FOUND',404);}
                $scope=[$order['merchant_id'],$order['id']];
                $items=self::query($db,'SELECT id,sku_id,sku_name_snapshot,quantity,unit_price FROM order_items WHERE merchant_id=? AND order_id=? ORDER BY id LIMIT 101',$scope)->fetchAll();
                $events=self::query($db,'SELECT e.id,e.from_status,e.to_status,e.created_at FROM order_status_events e WHERE e.merchant_id=? AND e.order_id=? ORDER BY e.id DESC LIMIT 101',$scope)->fetchAll();
                $reservations=self::query($db,'SELECT sku_id,quantity,created_at,released_at FROM order_stock_reservations WHERE merchant_id=? AND order_id=? ORDER BY sku_id LIMIT 101',$scope)->fetchAll();

                require_once __DIR__.'/OrderGiftSnapshotRead.php';

                $items=OrderGiftSnapshotRead::attach(
                    $db,
                    (string)$order['merchant_id'],
                    (string)$order['id'],
                    $items
                );
                $shipments=[];
                require_once __DIR__.'/OrderOpsRead.php';
                if (OrderOpsRead::shipmentsAvailable($db)) {
                    $shipments=OrderOpsRead::shipmentsForOrder($db,(int)$order['merchant_id'],(int)$order['id']);
                }
                $db->commit();
                unset($order['id'],$order['merchant_id']);
                return self::ok([
                    'order'=>$order,
                    'items'=>array_slice($items,0,100),
                    'events'=>array_slice($events,0,100),
                    'reservations'=>array_slice($reservations,0,100),
                    'shipments'=>$shipments,
                    'carrier_verified'=>false,
                    'truncated'=>count($items)>100||count($events)>100||count($reservations)>100||count($shipments)>100,
                ]);
            }
            $rawPage=$request->get('page','1');$rawSize=$request->get('page_size','100');
            if ((!is_string($rawPage)&&!is_int($rawPage))||(!is_string($rawSize)&&!is_int($rawSize))||
                !preg_match('/^[1-9][0-9]{0,4}$/D',(string)$rawPage)||!preg_match('/^[1-9][0-9]{0,2}$/D',(string)$rawSize)) return self::error('INVALID_REQUEST',422);
            $page=(int)$rawPage;$size=(int)$rawSize;
            if ($page>10000||$size>100) return self::error('INVALID_REQUEST',422);
            if (in_array($kind,['merchant-refund-requests','merchant-refund-events','merchant-shipments','merchant-shipment-events','merchant-onboarding-requests'],true) && $merchant===null) return self::error('FORBIDDEN',403);
            if (str_contains($kind,'refund-')) require_once __DIR__.'/RefundOpsRead.php';
            if (str_contains($kind,'shipment')) require_once __DIR__.'/FulfillmentOpsRead.php';
            if (str_contains($kind,'onboarding')) require_once __DIR__.'/MerchantOnboardingOps.php';
            $refundState=null;$shipState=null;$orderStatus=null;$orderStatusGroup=null;$orderStart=null;$orderEnd=null;$orderKeyword='';$ledgerOwnerType=null;$ledgerAccountId=null;$reconState=null;$onboardStatus=null;$providerStatus=null;
            if (in_array($kind,['admin-refund-requests','merchant-refund-requests'],true)) {
                $rawState=$request->get('state');
                if ($rawState!==null) {
                    if (!is_string($rawState)||!in_array($rawState,['submitted','approved','rejected','dispatch_pending','verified_refunded'],true)) return self::error('INVALID_REQUEST',422);
                    $refundState=$rawState;
                }
            }
            if (in_array($kind,['admin-shipments','merchant-shipments'],true)) {
                $rawState=$request->get('state');
                if ($rawState!==null) {
                    if (!is_string($rawState)||!in_array($rawState,['draft','shipped','delivered'],true)) return self::error('INVALID_REQUEST',422);
                    $shipState=$rawState;
                }
            }
            if (in_array($kind,['admin-orders','merchant-orders'],true)) {
                $rawStatus=$request->get('status');
                if ($rawStatus!==null) {
                    if (!is_string($rawStatus)||!in_array($rawStatus,['draft','reserved','paid','shipped','received','cancelled','expired','business_all','pending_payment'],true)) return self::error('INVALID_REQUEST',422);
                    if ($rawStatus==='pending_payment') $orderStatusGroup=['draft','reserved'];
                    elseif ($rawStatus!=='business_all') $orderStatus=$rawStatus;
                }
                $validOrderDate=static function($value):bool {
                    if (!is_string($value)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$value)) return false;
                    $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,BeijingTime::zone());
                    return $date!==false&&$date->format('Y-m-d')===$value&&$value>='2000-01-01'&&$value<='2099-12-31';
                };
                $rawStart=$request->get('start_date');
                $rawEnd=$request->get('end_date');
                if ($rawStart!==null) {
                    if (!$validOrderDate($rawStart)) return self::error('INVALID_REQUEST',422);
                    $orderStart=$rawStart;
                }
                if ($rawEnd!==null) {
                    if (!$validOrderDate($rawEnd)) return self::error('INVALID_REQUEST',422);
                    $orderEnd=$rawEnd;
                }
                if ($orderStart!==null&&$orderEnd!==null&&$orderStart>$orderEnd) return self::error('INVALID_REQUEST',422);
                $rawKeyword=$request->get('keyword');
                if ($rawKeyword!==null) {
                    if (!is_string($rawKeyword)||preg_match('//u',$rawKeyword)!==1||preg_match('/[\x00-\x1f\x7f]/',$rawKeyword)||preg_match('/^.{0,100}$/usD',$rawKeyword)!==1) return self::error('INVALID_REQUEST',422);
                    $orderKeyword=trim($rawKeyword);
                }
            }
            if (in_array($kind,['admin-contribution-accounts','admin-voucher-accounts'],true)) {
                $rawOwner=$request->get('owner_type');
                if ($rawOwner!==null) {
                    if (!is_string($rawOwner)||!in_array($rawOwner,['user','merchant'],true)) return self::error('INVALID_REQUEST',422);
                    $ledgerOwnerType=$rawOwner;
                }
            }
            if (in_array($kind,['admin-contribution-entries','merchant-contribution-entries'],true)) {
                $rawAccount=$request->get('account_id');
                if ($rawAccount!==null) {
                    if (!is_string($rawAccount)||!preg_match('/^[1-9][0-9]{0,19}$/D',$rawAccount)||(strlen($rawAccount)===20&&strcmp($rawAccount,'18446744073709551615')>0)) return self::error('INVALID_REQUEST',422);
                    $ledgerAccountId=$rawAccount;
                }
            }
            if (in_array($kind,['admin-reconciliation-drafts','merchant-reconciliation-drafts'],true)) {
                $rawState=$request->get('state');
                if ($rawState!==null) {
                    if (!is_string($rawState)||$rawState!=='draft') return self::error('INVALID_REQUEST',422);
                    $reconState=$rawState;
                }
            }
            if (in_array($kind,['admin-merchant-onboarding-requests','merchant-onboarding-requests'],true)) {
                if (!MerchantOnboardingOps::available($db)) return self::error('SERVICE_UNAVAILABLE',503);
                $rawState=$request->get('review_status');
                if ($rawState!==null) {
                    if (!is_string($rawState)||!in_array($rawState,['draft','submitted','approved','rejected'],true)) return self::error('INVALID_REQUEST',422);
                    $onboardStatus=$rawState;
                }
            }
            if ($kind==='admin-providers') {
                require_once __DIR__.'/ProviderOps.php';
                $rawStatus=$request->get('status');
                if ($rawStatus!==null) {
                    if (!is_string($rawStatus)||!in_array($rawStatus,['0','1'],true)) return self::error('INVALID_REQUEST',422);
                    $providerStatus=(int)$rawStatus;
                }
            }
            if (str_contains($kind,'contribution-')||str_contains($kind,'voucher-accounts')||str_contains($kind,'reconciliation-')) require_once __DIR__.'/LedgerOpsRead.php';
            $orderKeywordSql='(LOCATE(?,o.public_id)>0 OR EXISTS (SELECT 1 FROM order_items search_item WHERE search_item.merchant_id=o.merchant_id AND search_item.order_id=o.id AND (LOCATE(?,search_item.sku_name_snapshot)>0 OR LOCATE(?,IFNULL(search_item.product_name_snapshot,\'\'))>0 OR LOCATE(?,IFNULL(search_item.sku_code_snapshot,\'\'))>0)))';
            $adminOrdersSql='SELECT o.public_id,m.name AS merchant_name,o.status,o.total_amount,o.created_at FROM orders o JOIN merchants m ON m.id=o.merchant_id';
            $adminOrdersArgs=[];
            $adminOrderWhere=[];
            if ($orderStatusGroup!==null) {$adminOrderWhere[]='o.status IN (?,?)';$adminOrdersArgs[]=$orderStatusGroup[0];$adminOrdersArgs[]=$orderStatusGroup[1];}
            elseif ($orderStatus!==null) {$adminOrderWhere[]='o.status=?';$adminOrdersArgs[]=$orderStatus;}
            if ($orderStart!==null) {$adminOrderWhere[]='o.created_at>=?';$adminOrdersArgs[]=BeijingTime::utcStartOfDay($orderStart);}
            if ($orderEnd!==null) {$adminOrderWhere[]='o.created_at<?';$adminOrdersArgs[]=BeijingTime::utcStartOfNextDay($orderEnd);}
            if ($orderKeyword!=='') {$adminOrderWhere[]=$orderKeywordSql;array_push($adminOrdersArgs,$orderKeyword,$orderKeyword,$orderKeyword,$orderKeyword);}
            if ($adminOrderWhere) $adminOrdersSql.=' WHERE '.implode(' AND ',$adminOrderWhere);
            $adminOrdersSql.=' ORDER BY o.created_at DESC,o.id DESC';
            $merchantOrdersSql='SELECT o.public_id,o.status,o.total_amount,o.created_at FROM orders o WHERE o.merchant_id=?';
            $merchantOrdersArgs=[$merchant];
            if ($orderStatusGroup!==null) {$merchantOrdersSql.=' AND o.status IN (?,?)';$merchantOrdersArgs[]=$orderStatusGroup[0];$merchantOrdersArgs[]=$orderStatusGroup[1];}
            elseif ($orderStatus!==null) {$merchantOrdersSql.=' AND o.status=?';$merchantOrdersArgs[]=$orderStatus;}
            if ($orderStart!==null) {$merchantOrdersSql.=' AND o.created_at>=?';$merchantOrdersArgs[]=BeijingTime::utcStartOfDay($orderStart);}
            if ($orderEnd!==null) {$merchantOrdersSql.=' AND o.created_at<?';$merchantOrdersArgs[]=BeijingTime::utcStartOfNextDay($orderEnd);}
            if ($orderKeyword!=='') {$merchantOrdersSql.=' AND '.$orderKeywordSql;array_push($merchantOrdersArgs,$orderKeyword,$orderKeyword,$orderKeyword,$orderKeyword);}
            $merchantOrdersSql.=' ORDER BY o.created_at DESC,o.id DESC';
            $query=match($kind) {
                'admin-supply-suppliers'=>["SELECT CAST(s.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state,s.created_at FROM supply_suppliers s JOIN merchants m ON m.id=s.merchant_id ORDER BY s.created_at DESC,s.id DESC",[]],
                'admin-supply-mappings'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state AS supplier_state,x.external_sku_key,k.sku_code,p.name AS product_name,x.created_at FROM supply_sku_mappings x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id JOIN product_skus k ON k.merchant_id=x.merchant_id AND k.id=x.sku_id JOIN products p ON p.merchant_id=k.merchant_id AND p.id=k.product_id ORDER BY x.created_at DESC,x.id DESC",[]],
                'admin-supply-sync-drafts'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state AS supplier_state,x.state,x.created_at FROM supply_sync_drafts x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id ORDER BY x.created_at DESC,x.id DESC",[]],
                'admin-supply-audit-events'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,x.operation,x.created_at FROM supply_audit_events x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id ORDER BY x.created_at DESC,x.id DESC",[]],
                'merchant-supply-suppliers'=>["SELECT CAST(s.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state,s.created_at FROM supply_suppliers s JOIN merchants m ON m.id=s.merchant_id WHERE s.merchant_id=? ORDER BY s.created_at DESC,s.id DESC",[$merchant]],
                'merchant-supply-mappings'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state AS supplier_state,x.external_sku_key,k.sku_code,p.name AS product_name,x.created_at FROM supply_sku_mappings x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id JOIN product_skus k ON k.merchant_id=x.merchant_id AND k.id=x.sku_id JOIN products p ON p.merchant_id=k.merchant_id AND p.id=k.product_id WHERE x.merchant_id=? ORDER BY x.created_at DESC,x.id DESC",[$merchant]],
                'merchant-supply-sync-drafts'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,s.state AS supplier_state,x.state,x.created_at FROM supply_sync_drafts x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id WHERE x.merchant_id=? ORDER BY x.created_at DESC,x.id DESC",[$merchant]],
                'merchant-supply-audit-events'=>["SELECT CAST(x.id AS CHAR) AS id,m.public_id AS merchant_public_id,s.name AS supplier_name,x.operation,x.created_at FROM supply_audit_events x JOIN supply_suppliers s ON s.merchant_id=x.merchant_id AND s.id=x.supplier_id JOIN merchants m ON m.id=x.merchant_id WHERE x.merchant_id=? ORDER BY x.created_at DESC,x.id DESC",[$merchant]],
                'admin-reconciliation-drafts'=>LedgerOpsRead::reconciliationDraftsSql(null,$reconState),
                'merchant-reconciliation-drafts'=>LedgerOpsRead::reconciliationDraftsSql($merchant,$reconState),
                'provider-regions'=>["SELECT CAST(r.id AS CHAR) AS id,r.code,r.name,r.level FROM provider_regions pr JOIN service_providers sp ON sp.id=pr.provider_id JOIN regions r ON r.id=pr.region_id JOIN user_roles ur ON ur.user_id=sp.user_id JOIN roles ro ON ro.id=ur.role_id AND ro.scope='provider' AND ro.code='provider-owner' JOIN users u ON u.id=sp.user_id AND u.status=1 WHERE sp.user_id=? AND sp.status=1 ORDER BY r.id",[(int)$s['user_id']]],
                'provider-teams'=>["SELECT CAST(t.id AS CHAR) AS id,t.name,p.name AS parent_name,CAST((SELECT COUNT(*) FROM team_members tm WHERE tm.provider_id=t.provider_id AND tm.team_id=t.id) AS CHAR) AS membership_count FROM teams t JOIN service_providers sp ON sp.id=t.provider_id LEFT JOIN teams p ON p.provider_id=t.provider_id AND p.id=t.parent_id JOIN user_roles ur ON ur.user_id=sp.user_id JOIN roles ro ON ro.id=ur.role_id AND ro.scope='provider' AND ro.code='provider-owner' JOIN users u ON u.id=sp.user_id AND u.status=1 WHERE sp.user_id=? AND sp.status=1 ORDER BY t.id",[(int)$s['user_id']]],
                'admin-users'=>['SELECT public_id,status,created_at FROM users ORDER BY created_at DESC,id DESC',[]],
                'admin-merchants'=>['SELECT public_id,name,status FROM merchants ORDER BY created_at DESC,id DESC',[]],
                'admin-stores'=>["SELECT CAST(s.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,s.name,s.status FROM stores s JOIN merchants m ON m.id=s.merchant_id ORDER BY s.id DESC",[]],
                'admin-products'=>["SELECT CAST(p.id AS CHAR) AS id,m.public_id AS merchant_public_id,m.name AS merchant_name,p.name,pc.category_name AS category_name,p.status FROM products p JOIN merchants m ON m.id=p.merchant_id LEFT JOIN product_catalog_links l ON l.merchant_id=p.merchant_id AND l.product_id=p.id LEFT JOIN platform_catalog_categories pc ON pc.id=l.platform_category_id ORDER BY p.id DESC",[]],
                'merchant-stores'=>['SELECT id,name,status FROM stores WHERE merchant_id=? ORDER BY id DESC',[$merchant]],
                'merchant-products'=>['SELECT id,name,status FROM products WHERE merchant_id=? ORDER BY id DESC',[$merchant]],
                'admin-orders'=>[$adminOrdersSql,$adminOrdersArgs],
                'merchant-orders'=>[$merchantOrdersSql,$merchantOrdersArgs],
                'admin-inventory'=>["SELECT CONCAT(i.store_id,':',i.sku_id) AS id,m.name AS merchant_name,st.name AS store_name,p.name AS product_name,s.sku_code,i.quantity,i.reserved_quantity,CAST(i.quantity AS SIGNED)-CAST(i.reserved_quantity AS SIGNED) AS available_quantity FROM inventory i JOIN merchants m ON m.id=i.merchant_id JOIN stores st ON st.merchant_id=i.merchant_id AND st.id=i.store_id JOIN product_skus s ON s.merchant_id=i.merchant_id AND s.id=i.sku_id JOIN products p ON p.merchant_id=s.merchant_id AND p.id=s.product_id ORDER BY i.merchant_id,i.store_id,i.sku_id",[]],
                'merchant-inventory'=>["SELECT CONCAT(i.store_id,':',i.sku_id) AS id,m.name AS merchant_name,st.name AS store_name,p.name AS product_name,s.sku_code,i.quantity,i.reserved_quantity,CAST(i.quantity AS SIGNED)-CAST(i.reserved_quantity AS SIGNED) AS available_quantity FROM inventory i JOIN merchants m ON m.id=i.merchant_id JOIN stores st ON st.merchant_id=i.merchant_id AND st.id=i.store_id JOIN product_skus s ON s.merchant_id=i.merchant_id AND s.id=i.sku_id JOIN products p ON p.merchant_id=s.merchant_id AND p.id=s.product_id WHERE i.merchant_id=? ORDER BY i.store_id,i.sku_id",[$merchant]],
                'admin-contribution-accounts'=>LedgerOpsRead::contributionAccountsSql(null,$ledgerOwnerType),
                'admin-contribution-entries'=>LedgerOpsRead::contributionEntriesSql(null,$ledgerAccountId),
                'admin-voucher-accounts'=>LedgerOpsRead::voucherAccountsSql(null,$ledgerOwnerType),
                'admin-voucher-intents'=>["SELECT CAST(e.id AS CHAR) AS id,CAST(a.id AS CHAR) AS account_id,CASE WHEN a.user_id IS NOT NULL THEN 'user' ELSE 'merchant' END AS owner_type,COALESCE(u.public_id,m.public_id) AS owner_public_id,e.event_kind,CAST(e.planned_units AS CHAR) AS planned_units,e.state,e.created_at FROM voucher_lifecycle_intents e JOIN voucher_accounts a ON a.id=e.account_id LEFT JOIN users u ON u.id=a.user_id LEFT JOIN merchants m ON m.id=a.merchant_id WHERE ((a.user_id IS NOT NULL AND a.merchant_id IS NULL) OR (a.user_id IS NULL AND a.merchant_id IS NOT NULL)) AND e.state='draft' ORDER BY e.created_at DESC,e.id DESC",[]],
                'merchant-contribution-accounts'=>LedgerOpsRead::contributionAccountsSql($merchant,null),
                'merchant-contribution-entries'=>LedgerOpsRead::contributionEntriesSql($merchant,$ledgerAccountId),
                'merchant-voucher-accounts'=>LedgerOpsRead::voucherAccountsSql($merchant,null),
                'merchant-voucher-intents'=>["SELECT CAST(e.id AS CHAR) AS id,CAST(a.id AS CHAR) AS account_id,CASE WHEN a.user_id IS NOT NULL THEN 'user' ELSE 'merchant' END AS owner_type,COALESCE(u.public_id,m.public_id) AS owner_public_id,e.event_kind,CAST(e.planned_units AS CHAR) AS planned_units,e.state,e.created_at FROM voucher_lifecycle_intents e JOIN voucher_accounts a ON a.id=e.account_id LEFT JOIN users u ON u.id=a.user_id LEFT JOIN merchants m ON m.id=a.merchant_id WHERE a.user_id IS NULL AND a.merchant_id=? AND e.state='draft' ORDER BY e.created_at DESC,e.id DESC",[$merchant]],
                'admin-voucher-batches'=>["SELECT CAST(id AS CHAR) AS id,batch_key,CAST(planned_units AS CHAR) AS planned_units,CAST(allocated_units AS CHAR) AS allocated_units,state,created_at FROM voucher_dispatch_batches WHERE state='draft' ORDER BY created_at DESC,id DESC",[]],
                'admin-providers'=>ProviderOps::listSql($providerStatus),
                'admin-regions'=>["SELECT CAST(r.id AS CHAR) AS id,r.code,r.name,r.level,p.code AS parent_code FROM regions r LEFT JOIN regions p ON p.id=r.parent_id ORDER BY r.id",[]],
                'admin-teams'=>["SELECT CAST(t.id AS CHAR) AS id,t.name,u.public_id AS provider_public_id,p.name AS parent_name,(SELECT COUNT(*) FROM team_members tm WHERE tm.provider_id=t.provider_id AND tm.team_id=t.id) AS member_count FROM teams t JOIN service_providers sp ON sp.id=t.provider_id JOIN users u ON u.id=sp.user_id LEFT JOIN teams p ON p.provider_id=t.provider_id AND p.id=t.parent_id ORDER BY t.id",[]],
                'admin-rank-definitions'=>["SELECT CONCAT(v.id,':',r.ordinal) AS id,v.version_key,r.ordinal,r.label,v.state,v.created_at FROM rank_definitions r JOIN rank_config_versions v ON v.id=r.version_id WHERE v.state='draft' ORDER BY v.id,r.ordinal",[]],
                'admin-rank-reviews'=>["SELECT CAST(q.id AS CHAR) AS id,u.public_id AS user_public_id,v.version_key,r.ordinal,r.label,q.state,q.created_at FROM rank_review_requests q JOIN users u ON u.id=q.user_id JOIN rank_config_versions v ON v.id=q.version_id JOIN rank_definitions r ON r.version_id=q.version_id AND r.ordinal=q.target_ordinal WHERE q.state='draft' AND v.state='draft' ORDER BY q.created_at DESC,q.id DESC",[]],
                'merchant-concession-drafts'=>["SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.version_key,c.state,c.created_at FROM merchant_concession_drafts c JOIN merchants m ON m.id=c.merchant_id WHERE c.merchant_id=? AND c.state='draft' ORDER BY c.created_at DESC,c.id DESC",[$merchant]],
                'merchant-tip-intents'=>["SELECT CAST(t.id AS CHAR) AS id,m.public_id AS merchant_public_id,o.public_id AS order_public_id,c.version_key,t.state,t.created_at FROM merchant_tip_intents t JOIN merchants m ON m.id=t.merchant_id JOIN orders o ON o.merchant_id=t.merchant_id AND o.id=t.order_id JOIN merchant_concession_drafts c ON c.merchant_id=t.merchant_id AND c.id=t.config_id WHERE t.merchant_id=? AND t.state='draft' AND c.state='draft' ORDER BY t.created_at DESC,t.id DESC",[$merchant]],
                'admin-tasks'=>["SELECT CAST(id AS CHAR) AS id,task_key,kind,title,state,created_at FROM task_definitions WHERE state='draft' ORDER BY created_at DESC,id DESC",[]],
                'admin-task-submissions'=>["SELECT CAST(s.id AS CHAR) AS id,t.title,t.kind,u.public_id AS user_public_id,s.state,s.created_at FROM task_submissions s JOIN task_definitions t ON t.id=s.task_id JOIN users u ON u.id=s.user_id WHERE s.state='unverified' AND t.state='draft' ORDER BY s.created_at DESC,s.id DESC",[]],
                'admin-ad-placements'=>["SELECT CAST(id AS CHAR) AS id,placement_key,title,state,created_at FROM ad_placements WHERE state='draft' ORDER BY created_at DESC,id DESC",[]],
                'admin-ad-reviews'=>["SELECT CAST(r.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.title,c.version_key,p.title AS placement_title,r.state,r.created_at FROM ad_review_requests r JOIN ad_content_drafts c ON c.merchant_id=r.merchant_id AND c.id=r.content_id JOIN merchants m ON m.id=r.merchant_id JOIN ad_placements p ON p.id=c.placement_id WHERE r.state='pending_review' AND c.state='draft' ORDER BY r.created_at DESC,r.id DESC",[]],
                'admin-ad-view-reports'=>["SELECT CAST(r.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.title,c.version_key,r.state,r.created_at FROM ad_view_reports r JOIN ad_content_drafts c ON c.merchant_id=r.merchant_id AND c.id=r.content_id JOIN merchants m ON m.id=r.merchant_id WHERE r.state='unverified' AND c.state='draft' ORDER BY r.created_at DESC,r.id DESC",[]],
                'merchant-ad-content'=>["SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.title,c.version_key,p.title AS placement_title,c.state,COALESCE(r.state,'not_requested') AS review_state,c.created_at FROM ad_content_drafts c JOIN merchants m ON m.id=c.merchant_id JOIN ad_placements p ON p.id=c.placement_id LEFT JOIN ad_review_requests r ON r.merchant_id=c.merchant_id AND r.content_id=c.id WHERE c.merchant_id=? AND c.state='draft' ORDER BY c.created_at DESC,c.id DESC",[$merchant]],
                'merchant-ad-view-reports'=>["SELECT CAST(r.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.title,c.version_key,r.state,r.created_at FROM ad_view_reports r JOIN ad_content_drafts c ON c.merchant_id=r.merchant_id AND c.id=r.content_id JOIN merchants m ON m.id=r.merchant_id WHERE r.merchant_id=? AND r.state='unverified' AND c.state='draft' ORDER BY r.created_at DESC,r.id DESC",[$merchant]],
                'admin-video-content'=>["SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,c.creator_kind,c.state,(SELECT COUNT(*) FROM video_versions v WHERE v.merchant_id=c.merchant_id AND v.video_id=c.id AND v.state='draft') AS version_count,c.created_at FROM video_content c JOIN merchants m ON m.id=c.merchant_id WHERE c.state='draft' ORDER BY c.created_at DESC,c.id DESC",[]],
                'admin-video-versions'=>["SELECT CAST(v.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,c.creator_kind,v.state,COALESCE(r.state,'not_requested') AS review_state,v.created_at FROM video_versions v JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN merchants m ON m.id=v.merchant_id LEFT JOIN video_review_requests r ON r.merchant_id=v.merchant_id AND r.version_id=v.id WHERE c.state='draft' AND v.state='draft' ORDER BY v.created_at DESC,v.id DESC",[]],
                'admin-video-products'=>["SELECT CONCAT(v.id,':',p.id) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,p.name AS product_name,p.status AS product_status FROM video_version_products l JOIN video_versions v ON v.merchant_id=l.merchant_id AND v.id=l.version_id JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN products p ON p.merchant_id=l.merchant_id AND p.id=l.product_id JOIN merchants m ON m.id=l.merchant_id WHERE c.state='draft' AND v.state='draft' ORDER BY v.id,p.id",[]],
                'admin-video-reviews'=>["SELECT CAST(r.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,r.state,r.created_at FROM video_review_requests r JOIN video_versions v ON v.merchant_id=r.merchant_id AND v.id=r.version_id JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN merchants m ON m.id=r.merchant_id WHERE c.state='draft' AND v.state='draft' AND r.state='pending_review' ORDER BY r.created_at DESC,r.id DESC",[]],
                'merchant-video-content'=>["SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,c.creator_kind,c.state,(SELECT COUNT(*) FROM video_versions v WHERE v.merchant_id=c.merchant_id AND v.video_id=c.id AND v.state='draft') AS version_count,c.created_at FROM video_content c JOIN merchants m ON m.id=c.merchant_id WHERE c.state='draft' AND c.merchant_id=? ORDER BY c.created_at DESC,c.id DESC",[$merchant]],
                'merchant-video-versions'=>["SELECT CAST(v.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,c.creator_kind,v.state,COALESCE(r.state,'not_requested') AS review_state,v.created_at FROM video_versions v JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN merchants m ON m.id=v.merchant_id LEFT JOIN video_review_requests r ON r.merchant_id=v.merchant_id AND r.version_id=v.id WHERE c.state='draft' AND v.state='draft' AND v.merchant_id=? ORDER BY v.created_at DESC,v.id DESC",[$merchant]],
                'merchant-video-products'=>["SELECT CONCAT(v.id,':',p.id) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,p.name AS product_name,p.status AS product_status FROM video_version_products l JOIN video_versions v ON v.merchant_id=l.merchant_id AND v.id=l.version_id JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN products p ON p.merchant_id=l.merchant_id AND p.id=l.product_id JOIN merchants m ON m.id=l.merchant_id WHERE c.state='draft' AND v.state='draft' AND l.merchant_id=? ORDER BY v.id,p.id",[$merchant]],
                'merchant-video-reviews'=>["SELECT CAST(r.id AS CHAR) AS id,m.public_id AS merchant_public_id,c.content_key,v.version_key,v.title,r.state,r.created_at FROM video_review_requests r JOIN video_versions v ON v.merchant_id=r.merchant_id AND v.id=r.version_id JOIN video_content c ON c.merchant_id=v.merchant_id AND c.id=v.video_id JOIN merchants m ON m.id=r.merchant_id WHERE c.state='draft' AND v.state='draft' AND r.state='pending_review' AND r.merchant_id=? ORDER BY r.created_at DESC,r.id DESC",[$merchant]],
                'admin-risk-cases'=>["SELECT CAST(c.id AS CHAR) AS id,m.public_id AS merchant_public_id,o.public_id AS order_public_id,c.category,c.state,CAST(c.revision AS CHAR) AS revision,c.created_at FROM risk_review_cases c JOIN merchants m ON m.id=c.merchant_id JOIN orders o ON o.merchant_id=c.merchant_id AND o.id=c.order_id ORDER BY c.created_at DESC,c.id DESC",[]],
                'admin-risk-events'=>["SELECT CAST(e.id AS CHAR) AS id,CAST(c.id AS CHAR) AS case_id,m.public_id AS merchant_public_id,o.public_id AS order_public_id,u.public_id AS actor_public_id,CAST(e.revision AS CHAR) AS revision,e.from_state,e.to_state,e.reason_code,e.created_at FROM risk_case_events e JOIN risk_review_cases c ON c.merchant_id=e.merchant_id AND c.id=e.case_id JOIN merchants m ON m.id=c.merchant_id JOIN orders o ON o.merchant_id=c.merchant_id AND o.id=c.order_id JOIN users u ON u.id=e.actor_user_id ORDER BY e.created_at DESC,e.id DESC",[]],
                'admin-refund-requests'=>RefundOpsRead::listSql(null,$refundState),
                'merchant-refund-requests'=>RefundOpsRead::listSql($merchant,$refundState),
                'admin-refund-events'=>RefundOpsRead::eventsSql(null),
                'merchant-refund-events'=>RefundOpsRead::eventsSql($merchant),
                'admin-shipments'=>FulfillmentOpsRead::listSql(null,$shipState),
                'merchant-shipments'=>FulfillmentOpsRead::listSql($merchant,$shipState),
                'admin-shipment-events'=>FulfillmentOpsRead::eventsSql(null),
                'merchant-shipment-events'=>FulfillmentOpsRead::eventsSql($merchant),
                'admin-merchant-onboarding-requests'=>MerchantOnboardingOps::listSql(null,$onboardStatus),
                'merchant-onboarding-requests'=>MerchantOnboardingOps::listSql($merchant,$onboardStatus),
                default=>null,
            };
            if ($query===null) return self::error('NOT_FOUND',404);
            [$sql,$args]=$query;
            // Both count and page share the exact same fixed tenant-scoped query.
            // Only validated bounded integers enter LIMIT/OFFSET.
            $offset=($page-1)*$size;
            $countSql=preg_replace('/ ORDER BY [^;]+$/D','',$sql);
            $db->beginTransaction();
            $total=(int)self::query($db,'SELECT COUNT(*) FROM ('.$countSql.') AS scoped_rows',$args)->fetchColumn();
            $rows=self::query($db,$sql.' LIMIT '.$size.' OFFSET '.$offset,$args)->fetchAll();
            $db->commit();
            return self::ok(['items'=>$rows,'limit'=>$size,'page'=>$page,'page_size'=>$size,'total'=>$total]);
        } catch (PDOException|\RuntimeException $e) { if (isset($db)&&$db->inTransaction()) $db->rollBack(); return self::error('SERVICE_UNAVAILABLE',503); }
    }



    public static function publicCatalog(Request $request,string $action): Response
    {
        if(getenv('VALUE_PUBLIC_CATALOG_ENABLED')!=='1')return self::error('CAPABILITY_DISABLED',503);
        try{
            $db=self::db();$db->beginTransaction();
            $data=match($action){'cover'=>ConsumerCatalogRead::cover($db,$request->get()),'media'=>ConsumerCatalogRead::media($db,$request->get()),'list','detail'=>ConsumerCatalogRead::read($db,$request->get(),$action==='detail'),default=>ConsumerCatalogRead::directory($db,$request->get(),$action)};
            $db->commit();
            if($action!=='cover'&&$action!=='media')return self::ok($data);
            return Response::create($data['bytes'],'html',200)->header([
                'Content-Type'=>$data['mime_type'],'Content-Length'=>(string)strlen($data['bytes']),
                'Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff',
                'Content-Disposition'=>'inline','Cross-Origin-Resource-Policy'=>'same-origin'
            ]);
        }catch(\InvalidArgumentException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('INVALID_REQUEST',422);
        }catch(\DomainException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return $e->getMessage()==='NOT_FOUND'?self::error('NOT_FOUND',404):self::error('SERVICE_UNAVAILABLE',503);
        }catch(\Throwable $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function readNotifications(Request $request,bool $detail=false): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if(!$s){$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if($s['portal']!=='admin'||$s['merchant_id']!==null){$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if($actor===false){$db->rollBack();return self::error('FORBIDDEN',403);}
            $data=AdminNotificationRead::read($db,$request->get(),$detail);
            $db->commit();return self::ok($data);
        }catch(\InvalidArgumentException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('INVALID_REQUEST',422);
        }catch(\DomainException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('NOT_FOUND',404);
        }catch(\Throwable $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function readCatalogDraft(Request $request,string $action): Response
    {
        try {
            $db=self::db();
            $db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) { $db->rollBack(); return self::error('UNAUTHENTICATED',401); }
            if ($s['portal']!=='admin'||$s['merchant_id']!==null||!self::permitted($db,(int)$s['user_id'],'admin',null)) {
                $db->rollBack(); return self::error('FORBIDDEN',403);
            }
            $result=CatalogDraftRead::read($db,$action,$request->get());
            $db->commit();
            return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'PREFILL_INCOMPLETE'=>self::error('PREFILL_INCOMPLETE',409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException|\JsonException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }


    /**
     * Authenticated platform review preview.
     * Never exposes private storage paths.
     * Does not approve, publish or issue rewards.
     */
    public static function videoReviewPreview(
        Request $request
    ): Response {
        $handle = null;

        try {
            $db = self::db();
            $session = self::session($db, $request);

            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }

            if ($session['portal'] !== 'admin'
                || $session['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }

            $permissions = self::permissions(
                $db,
                (int)$session['user_id'],
                'admin',
                null
            );

            if (!in_array(
                'admin-video-reviews',
                $permissions,
                true
            )) {
                return self::error('FORBIDDEN', 403);
            }

            $input = $request->get();

            if (array_keys($input) !== ['version_id']) {
                return self::error('INVALID_REQUEST', 422);
            }

            $id = $input['version_id'];

            if (!is_string($id)
                || !preg_match(
                    '/\A[1-9][0-9]{0,19}\z/D',
                    $id
                )
                || (strlen($id) === 20
                    && strcmp(
                        $id,'18446744073709551615'
                    ) > 0)) {
                return self::error('INVALID_REQUEST', 422);
            }

            $asset = self::query(
                $db,
                "SELECT a.object_key,
                        a.content_sha256,
                        a.mime_type,
                        a.size_bytes
                 FROM video_draft_assets a
                 JOIN video_versions v
                   ON v.merchant_id=a.merchant_id
                  AND v.id=a.version_id
                 JOIN video_content c
                   ON c.merchant_id=v.merchant_id
                  AND c.id=v.video_id
                 WHERE v.id=?
                   AND a.content_sha256=v.content_hash",
                [$id]
            )->fetch(\PDO::FETCH_ASSOC);

            if (!$asset) {
                return self::error('MEDIA_REQUIRED', 404);
            }

            require_once __DIR__ . '/VideoPrivateStorage.php';
            require_once __DIR__ . '/VideoStreamResponse.php';

            $opened = VideoPrivateStorage::open($asset);
            $handle = $opened['handle'];
            $size = $opened['size'];

            if ((string)$size !==
                (string)$asset['size_bytes']) {
                throw new \DomainException(
                    'MEDIA_INTEGRITY_FAILED'
                );
            }

            try {
                $range = VideoPrivateStorage::range(
                    $size,
                    $request->header('range', '')
                );
            } catch (\DomainException $e) {
                if ($e->getMessage() !==
                    'RANGE_NOT_SATISFIABLE') {
                    throw $e;
                }

                return self::error(
                    'RANGE_NOT_SATISFIABLE', 416
                )->header([
                    'Content-Range' => 'bytes */'.$size,
                    'Cache-Control' => 'private, no-store'
                ]);
            }

            $headers = [
                'Content-Type' => $opened['mime_type'],
                'Content-Length' => (string)$range['length'],
                'Accept-Ranges' => 'bytes',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Cross-Origin-Resource-Policy' => 'same-origin'
            ];

            if ($range['status'] === 206) {
                $headers['Content-Range'] =
                    'bytes '.$range['start'].'-'.
                    $range['end'].'/'.$size;
            }

            $response = new VideoStreamResponse(
                $handle,
                $range['status'],
                $range['start'],
                $range['length'],
                $headers
            );

            // Response now owns the verified handle.
            $handle = null;

            return $response;

        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'MEDIA_UNAVAILABLE' =>
                    self::error('MEDIA_UNAVAILABLE',404),
                'MEDIA_STORAGE_DISABLED' =>
                    self::error('MEDIA_STORAGE_DISABLED',503),
                'MEDIA_INTEGRITY_FAILED',
                'INVALID_MEDIA' =>
                    self::error('MEDIA_INTEGRITY_FAILED',409),
                default =>
                    self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }


    public static function videoSavedMedia(
        Request $request,
        string $expectedPortal,
        string $kind
    ): Response {
        try {
            $db=self::db();
            $session=self::session($db,$request);

            if (!$session) {
                return self::error('UNAUTHENTICATED',401);
            }

            $portal=(string)$session['portal'];

            $merchant=$session['merchant_id']===null
                ?null:(int)$session['merchant_id'];

            if ($portal!==$expectedPortal
                || !in_array($portal,['admin','merchant'],true)
                || !in_array($kind,['video','cover'],true)) {
                return self::error('FORBIDDEN',403);
            }

            $permissions=self::permissions(
                $db,
                (int)$session['user_id'],
                $portal,
                $merchant
            );

            $permission=$portal==='admin'
                ?'admin-video-reviews'
                :'merchant-video-versions';

            if (!in_array($permission,$permissions,true)
                || ($portal==='merchant' && $merchant===null)
                || ($portal==='admin' && $merchant!==null)) {
                return self::error('FORBIDDEN',403);
            }

            $version=$request->get('version_id');

            if (!is_string($version)
                || !preg_match(
                    '/\A[1-9][0-9]{0,19}\z/D',$version
                )
                || (strlen($version)===20
                    && strcmp(
                        $version,
                        '18446744073709551615'
                    )>0)) {
                return self::error('INVALID_REQUEST',422);
            }

            $params=$request->get();

            if (!is_array($params)
                || array_keys($params)!==['version_id']) {
                return self::error('INVALID_REQUEST',422);
            }

            $sql="SELECT v.id,v.merchant_id,
                         v.content_hash,v.cover_key,
                         a.object_key,a.content_sha256,
                         a.mime_type,a.size_bytes
                  FROM video_versions v
                  JOIN merchants m ON m.id=v.merchant_id
                  LEFT JOIN video_draft_assets a
                    ON a.merchant_id=v.merchant_id
                   AND a.version_id=v.id
                  WHERE v.id=?";

            $args=[$version];

            if ($portal==='merchant') {
                $sql.=' AND v.merchant_id=? AND m.status=1';
                $args[]=$merchant;
            }

            $row=self::query(
                $db,$sql,$args
            )->fetch(\PDO::FETCH_ASSOC);

            if (!$row) {
                return self::error('NOT_FOUND',404);
            }

            if ($kind==='cover') {
                $key=$row['cover_key'];

                if (!is_string($key)) {
                    return self::error('NOT_FOUND',404);
                }

                $pattern='~\Acovers/'.
                    preg_quote((string)$row['merchant_id'],'~').
                    '-'.
                    preg_quote((string)$row['id'],'~').
                    '-([0-9a-f]{64})\.(jpg|png|webp)\z~D';

                if (!preg_match($pattern,$key,$matches)) {
                    return self::error('INVALID_MEDIA',409);
                }

                $hash=$matches[1];

                $mime=[
                    'jpg'=>'image/jpeg',
                    'png'=>'image/png',
                    'webp'=>'image/webp'
                ][$matches[2]];

                $max=5242880;
                $expectedSize=null;

            } else {
                $key=$row['object_key'];
                $hash=$row['content_sha256'];
                $mime=$row['mime_type'];
                $expectedSize=(int)$row['size_bytes'];

                if (!is_string($key)
                    || !is_string($hash)
                    || !is_string($row['content_hash'])
                    || !hash_equals(
                        $row['content_hash'],$hash
                    )
                    || !in_array(
                        $mime,['video/mp4','video/webm'],true
                    )) {
                    return self::error('NOT_FOUND',404);
                }

                $max=67108864;
            }

            if (!preg_match(
                '/\A[0-9a-f]{64}\z/D',$hash
            )) {
                return self::error('INVALID_MEDIA',409);
            }

            if (!preg_match(
                '~\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)+\z~D',
                $key
            )) {
                return self::error('INVALID_MEDIA',409);
            }

            foreach (explode('/',$key) as $segment) {
                if ($segment==='.' || $segment==='..') {
                    return self::error('INVALID_MEDIA',409);
                }
            }

            $configured=getenv('VALUE_VIDEO_STORAGE_ROOT');

            if (!is_string($configured)
                || !is_dir($configured)
                || is_link($configured)) {
                return self::error('SERVICE_UNAVAILABLE',503);
            }

            $root=realpath($configured);

            if ($root===false) {
                return self::error('SERVICE_UNAVAILABLE',503);
            }

            $path=$root.'/'.$key;

            $public=realpath(dirname(__DIR__).'/public');

            if ($public!==false
                && ($root===$public
                    || strpos($root,$public.'/')===0)) {
                return self::error('SERVICE_UNAVAILABLE',503);
            }

            if (realpath($path)!==$path
                || !is_file($path)
                || is_link($path)) {
                return self::error('NOT_FOUND',404);
            }

            $size=filesize($path);

            if ($size===false
                || $size<1
                || $size>$max
                || ($expectedSize!==null
                    && $size!==$expectedSize)) {
                return self::error('INVALID_MEDIA',409);
            }

            $handle=@fopen($path,'rb');

            if ($handle===false) {
                return self::error('NOT_FOUND',404);
            }

            try {
                $bytes=stream_get_contents($handle,$max+1);
            } finally {
                fclose($handle);
            }

            if (!is_string($bytes)
                || strlen($bytes)!==$size
                || !hash_equals(
                    $hash,hash('sha256',$bytes)
                )) {
                return self::error('INVALID_MEDIA',409);
            }

            $actualMime=(new \finfo(FILEINFO_MIME_TYPE))
                ->buffer($bytes);

            if ($actualMime!==$mime) {
                return self::error('INVALID_MEDIA',409);
            }

            return Response::create(
                $bytes,'html',200
            )->header([
                'Content-Type'=>$mime,
                'Content-Length'=>(string)$size,
                'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
                'Content-Disposition'=>'inline',
                'Accept-Ranges'=>'none'
            ]);

        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function videoStatistics(
        Request $request
    ): Response {
        try {
            $db=self::db();
            $session=self::session($db,$request);

            if (!$session) {
                return self::error('UNAUTHENTICATED',401);
            }

            if ($session['portal']!=='merchant'
                || $session['merchant_id']===null) {
                return self::error('FORBIDDEN',403);
            }

            $merchant=(string)$session['merchant_id'];

            $permissions=self::permissions(
                $db,
                (int)$session['user_id'],
                'merchant',
                (int)$merchant
            );

            if (!in_array(
                'merchant-video-versions',
                $permissions,true
            )) {
                return self::error('FORBIDDEN',403);
            }

            $query=$request->get(false);

            if (!is_array($query)
                || array_diff(
                    array_keys($query),
                    ['start_date','end_date',
                     'video_id','page','page_size']
                )!==[]
                || trim((string)$request->getContent())!=='') {
                return self::error('INVALID_REQUEST',422);
            }

            $start=$query['start_date']??
                (new \DateTimeImmutable(
                    BeijingTime::today().' 00:00:00',
                    BeijingTime::zone()
                ))->modify('-6 day')->format('Y-m-d');

            $end=$query['end_date']??
                BeijingTime::today();

            $validDate=static function($value):bool {
                if (!is_string($value)
                    || !preg_match(
                        '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',
                        $value
                    )) {
                    return false;
                }

                $date=\DateTimeImmutable::createFromFormat(
                    '!Y-m-d',$value,
                    BeijingTime::zone()
                );

                return $date!==false
                    && $date->format('Y-m-d')===$value
                    && $value>='2000-01-01'
                    && $value<='2099-12-31';
            };

            if (!$validDate($start)
                || !$validDate($end)
                || $start>$end
                || $end>BeijingTime::today()) {
                return self::error('INVALID_REQUEST',422);
            }

            $from=BeijingTime::utcStartOfDay($start);
            $until=BeijingTime::utcStartOfNextDay($end);

            if (strtotime($until.' UTC')-
                strtotime($from.' UTC')>366*86400) {
                return self::error('INVALID_REQUEST',422);
            }

            $page=$query['page']??'1';
            $size=$query['page_size']??'20';

            foreach ([$page,$size] as $number) {
                if (!is_string($number)
                    || !preg_match(
                        '/\A[1-9][0-9]{0,4}\z/D',
                        $number
                    )) {
                    return self::error('INVALID_REQUEST',422);
                }
            }

            $page=(int)$page;
            $size=(int)$size;

            if ($page>10000 || $size>100) {
                return self::error('INVALID_REQUEST',422);
            }

            $videoId=$query['video_id']??null;

            if ($videoId!==null
                && (!is_string($videoId)
                    || !preg_match(
                        '/\A[1-9][0-9]{0,19}\z/D',
                        $videoId
                    )
                    || (strlen($videoId)===20
                        && strcmp(
                            $videoId,
                            '18446744073709551615'
                        )>0))) {
                return self::error('INVALID_REQUEST',422);
            }

            $scope=" WHERE e.merchant_id=?
                       AND e.created_at>=?
                       AND e.created_at<?";

            $args=[$merchant,$from,$until];

            if ($videoId!==null) {
                $scope.=" AND e.video_id=?";
                $args[]=$videoId;
            }

            $metrics="
                COUNT(CASE
                    WHEN e.event_type='play_start'
                    THEN 1 END) AS play_events,

                COUNT(CASE
                    WHEN e.event_type='product_click'
                    THEN 1 END) AS product_click_events,

                COUNT(DISTINCT CASE
                    WHEN e.event_type='play_start'
                    THEN e.user_id END) AS play_users,

                COUNT(DISTINCT CASE
                    WHEN e.event_type='product_click'
                    THEN e.user_id END) AS product_click_users
            ";

            $db->beginTransaction();

            if ($videoId!==null) {
                $owned=self::query(
                    $db,
                    "SELECT id FROM video_content
                     WHERE merchant_id=? AND id=?",
                    [$merchant,$videoId]
                )->fetchColumn();

                if ($owned===false) {
                    $db->rollBack();

                    return self::error('NOT_FOUND',404);
                }
            }

            $summary=self::query(
                $db,
                "SELECT ".$metrics.
                " FROM video_engagement_events e".
                $scope,
                $args
            )->fetch(PDO::FETCH_ASSOC);

            $total=self::query(
                $db,
                "SELECT COUNT(DISTINCT e.video_id)
                 FROM video_engagement_events e".
                $scope,
                $args
            )->fetchColumn();

            $offset=($page-1)*$size;

            $items=self::query(
                $db,
                "SELECT CAST(e.video_id AS CHAR) AS video_id,".
                $metrics.
                " FROM video_engagement_events e".
                $scope.
                " GROUP BY e.video_id
                  ORDER BY play_events DESC,
                           product_click_events DESC,
                           e.video_id DESC
                  LIMIT ".$size." OFFSET ".$offset,
                $args
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($items as &$item) {
                $title=self::query(
                    $db,
                    "SELECT title FROM video_versions
                     WHERE merchant_id=? AND video_id=?
                     ORDER BY id DESC LIMIT 1",
                    [$merchant,$item['video_id']]
                )->fetchColumn();

                $item['title']=$title===false
                    ?null:(string)$title;

                foreach ([
                    'play_events',
                    'product_click_events',
                    'play_users',
                    'product_click_users'
                ] as $field) {
                    $item[$field]=(string)$item[$field];
                }
            }

            unset($item);

            foreach ($summary as &$value) {
                $value=(string)$value;
            }

            unset($value);

            $db->commit();

            return self::ok([
                'summary'=>$summary,
                'items'=>$items,
                'total'=>(string)$total,
                'page'=>$page,
                'page_size'=>$size,
                'start_date'=>$start,
                'end_date'=>$end,
                'timezone'=>'Asia/Shanghai',
                'scope'=>'authenticated_client_events',
                'order_attribution_available'=>false,
                'reward_verified'=>false
            ]);

        } catch (\Throwable $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }

            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /* VE_VIDEO_CATEGORY_READ_FIELDS */
    public static function merchantRewardCampaignAction(
        Request $request,string $action
    ):Response {
        try {
            $db=self::db();
            $s=self::session($db,$request);

            if (!$s) {
                return self::error('UNAUTHENTICATED',401);
            }

            if (
                $s['portal']!=='merchant'
                ||$s['merchant_id']===null
            ) {
                return self::error('FORBIDDEN',403);
            }

            $merchant=(string)$s['merchant_id'];
            $actor=(string)$s['user_id'];

            $permissions=self::permissions(
                $db,(int)$actor,'merchant',(int)$merchant
            );

            foreach ([
                'merchant-ad-content',
                'merchant-video-versions'
            ] as $permission) {
                if (!in_array(
                    $permission,$permissions,true
                )) {
                    return self::error('FORBIDDEN',403);
                }
            }

            require_once __DIR__.'/RewardCampaignPolicy.php';
            require_once __DIR__.'/MerchantRewardMedia.php';
            require_once __DIR__.'/RewardCampaignDraft.php';

            $validId=static function(mixed $id):bool {
                return is_string($id)
                    &&preg_match(
                        '/\A[1-9][0-9]{0,19}\z/D',$id
                    )===1
                    &&(
                        strlen($id)<20
                        ||strcmp(
                            $id,'18446744073709551615'
                        )<=0
                    );
            };

            $query=$request->get();

            if (!is_array($query)) {
                return self::error('INVALID_REQUEST',422);
            }

            if ($action==='policy') {
                if ($query!==[]) {
                    return self::error('INVALID_REQUEST',422);
                }

                $current=RewardCampaignPolicy::latest(
                    $db,$merchant
                );

                return self::ok([
                    'configured'=>$current!==null,
                    'current'=>$current,
                    'configuration_authorized'=>
                        ($current['policy']['enabled']??false)
                        ===true,
                    'delivery_enabled'=>false,
                    'reward_enabled'=>false
                ]);
            }

            if ($action==='read') {
                if (
                    array_keys($query)!==['version_id']
                    ||!$validId($query['version_id'])
                ) {
                    return self::error('INVALID_REQUEST',422);
                }

                $version=$query['version_id'];

                $st=$db->prepare(
                    "SELECT id FROM video_versions
                     WHERE merchant_id=? AND id=?
                       AND BINARY video_purpose='reward'"
                );

                $st->execute([$merchant,$version]);

                if ($st->fetchColumn()===false) {
                    return self::error('NOT_FOUND',404);
                }

                $st=$db->prepare(
                    "SELECT CAST(id AS CHAR) AS id
                     FROM reward_campaigns
                     WHERE merchant_id=? AND version_id=?
                       ORDER BY id DESC LIMIT 2"
                );

                $st->execute([$merchant,$version]);

                $ids=$st->fetchAll(PDO::FETCH_COLUMN);

                if (count($ids)>1) {
                    return self::error(
                        'SERVICE_UNAVAILABLE',503
                    );
                }

                $item=$ids===[]?null:
                    RewardCampaignDraft::read(
                        $db,$merchant,(string)$ids[0]
                    );

                require_once __DIR__.'/RewardCampaignReview.php';

                $review=$item===null?null:
                    RewardCampaignReview::read(
                        $db,$merchant,$item['id'],
                        $item['revision']
                    );

                $policy=RewardCampaignPolicy::latest(
                    $db,$merchant
                );

                $mediaReady=false;

                try {
                    MerchantRewardMedia::resolve(
                        $db,$merchant,$version
                    );

                    $mediaReady=true;

                } catch (\DomainException $e) {
                    $mediaReady=false;
                }

                return self::ok([
                    'version_id'=>$version,
                    'item'=>$item,
                    'review'=>$review,
                    'policy'=>$policy,
                    'media_binding_ready'=>$mediaReady,
                    'configuration_authorized'=>
                        ($policy['policy']['enabled']??false)
                        ===true,
                    'delivery_enabled'=>false,
                    'reward_enabled'=>false,
                    'budget_reserved'=>false
                ]);
            }

            if ($action!=='save') {
                return self::error('FORBIDDEN',403);
            }

            if ($query!==[]) {
                return self::error('INVALID_REQUEST',422);
            }

            $raw=$request->getContent();

            if (
                !is_string($raw)
                ||strlen($raw)>16384
            ) {
                return self::error('INVALID_REQUEST',422);
            }

            $body=json_decode(
                $raw,true,32,JSON_THROW_ON_ERROR
            );

            $fields=[
                'version_id',
                'campaign_id',
                'expected_revision',
                'campaign_name',
                'config'
            ];

            if (
                !is_array($body)
                ||array_diff(array_keys($body),$fields)
                ||array_diff($fields,array_keys($body))
                ||!$validId($body['version_id'])
                ||(
                    $body['campaign_id']!==null
                    &&!$validId($body['campaign_id'])
                )
                ||!is_int($body['expected_revision'])
                ||!is_string($body['campaign_name'])
                ||!is_array($body['config'])
            ) {
                return self::error('INVALID_REQUEST',422);
            }

            $item=RewardCampaignDraft::save(
                $db,
                $merchant,
                $actor,
                $body['version_id'],
                $body['campaign_id'],
                $body['expected_revision'],
                $body['campaign_name'],
                $body['config']
            );

            return self::ok([
                'item'=>$item,
                'delivery_enabled'=>false,
                'reward_enabled'=>false,
                'budget_reserved'=>false
            ]);

        } catch (\JsonException|\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            $code=$e->getMessage();

            if ($code==='NOT_FOUND') {
                return self::error('NOT_FOUND',404);
            }

            if (in_array($code,[
                'CAMPAIGN_POLICY_REQUIRED',
                'CAMPAIGN_NOT_AUTHORIZED',
                'FUNDING_MODE_NOT_AUTHORIZED',
                'REPEAT_REWARD_NOT_AUTHORIZED'
            ],true)) {
                return self::error($code,403);
            }

            if (in_array($code,[
                'CAMPAIGN_DRAFT_EXISTS',
                'CAMPAIGN_NOT_EDITABLE',
                'CAMPAIGN_REVISION_CONFLICT',
                'REVISION_EXHAUSTED',
                'INVALID_VIDEO_PURPOSE',
                'INVALID_STATE',
                'REVIEW_REQUIRED',
                'MEDIA_REQUIRED',
                'CONTENT_HASH_MISMATCH'
            ],true)) {
                return self::error($code,409);
            }

            if (in_array($code,[
                'BUDGET_POLICY_EXCEEDED',
                'REWARD_POLICY_EXCEEDED',
                'WATCH_POLICY_EXCEEDED',
                'CLAIM_POLICY_EXCEEDED'
            ],true)) {
                return self::error($code,422);
            }

            return self::error('SERVICE_UNAVAILABLE',503);

        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function rewardCampaignReviewAction(
        Request $request,string $action
    ):Response {
        try {
            $db=self::db();
            $s=self::session($db,$request);

            if (!$s) {
                return self::error('UNAUTHENTICATED',401);
            }

            $actor=(string)$s['user_id'];
            $merchant=null;

            if ($action==='submit') {
                if (
                    $s['portal']!=='merchant'
                    ||$s['merchant_id']===null
                ) {
                    return self::error('FORBIDDEN',403);
                }

                $merchant=(string)$s['merchant_id'];

                $permissions=self::permissions(
                    $db,(int)$actor,
                    'merchant',(int)$merchant
                );

                foreach ([
                    'merchant-ad-content',
                    'merchant-video-versions'
                ] as $permission) {
                    if (!in_array(
                        $permission,$permissions,true
                    )) {
                        return self::error('FORBIDDEN',403);
                    }
                }

            } elseif (in_array(
                $action,['list','decide'],true
            )) {
                if (
                    $s['portal']!=='admin'
                    ||$s['merchant_id']!==null
                ) {
                    return self::error('FORBIDDEN',403);
                }

                $permissions=self::permissions(
                    $db,(int)$actor,'admin',null
                );

                if (!in_array(
                    'admin-ad-placements',
                    $permissions,true
                )) {
                    return self::error('FORBIDDEN',403);
                }

            } else {
                return self::error('FORBIDDEN',403);
            }

            require_once __DIR__.'/RewardCampaignReview.php';

            $validId=static function(mixed $id):bool {
                return is_string($id)
                    &&preg_match(
                        '/\A[1-9][0-9]{0,19}\z/D',$id
                    )===1
                    &&(
                        strlen($id)<20
                        ||strcmp(
                            $id,'18446744073709551615'
                        )<=0
                    );
            };

            $query=$request->get();

            if (!is_array($query)) {
                return self::error('INVALID_REQUEST',422);
            }

            if ($action==='list') {
                $allowed=['page','page_size','state'];

                if (array_diff(
                    array_keys($query),$allowed
                )) {
                    return self::error('INVALID_REQUEST',422);
                }

                $page=$query['page']??'1';
                $size=$query['page_size']??'20';
                $state=$query['state']??'pending_review';

                if (
                    !is_string($page)
                    ||!preg_match(
                        '/\A[1-9][0-9]{0,4}\z/D',$page
                    )
                    ||(int)$page>10000
                    ||!is_string($size)
                    ||!preg_match(
                        '/\A[1-9][0-9]{0,2}\z/D',$size
                    )
                    ||(int)$size>100
                    ||!in_array($state,[
                        'pending_review',
                        'approved','rejected','all'
                    ],true)
                ) {
                    return self::error('INVALID_REQUEST',422);
                }

                $page=(int)$page;
                $size=(int)$size;
                $offset=($page-1)*$size;

                $where=$state==='all'
                    ?'1=1':'r.state=?';

                $args=$state==='all'?[]:[$state];

                $count=$db->prepare(
                    "SELECT COUNT(*)
                     FROM reward_campaign_reviews r
                     WHERE $where"
                );

                $count->execute($args);
                $total=(string)$count->fetchColumn();

                $sql="
                    SELECT
                        CAST(r.id AS CHAR) AS id,
                        CAST(r.merchant_id AS CHAR)
                            AS merchant_id,
                        m.public_id AS merchant_public_id,
                        CAST(r.campaign_id AS CHAR)
                            AS campaign_id,
                        CAST(c.version_id AS CHAR)
                            AS version_id,
                        COALESCE(
                            r.campaign_name_snapshot,
                            c.campaign_name
                        ) AS campaign_name,
                        c.state AS campaign_state,
                        r.config_revision,
                        r.state,r.reason,
                        r.created_at,r.reviewed_at,
                        v.policy_revision,
                        v.config_json,v.config_sha256
                    FROM reward_campaign_reviews r
                    JOIN reward_campaigns c
                      ON c.merchant_id=r.merchant_id
                     AND c.id=r.campaign_id
                    JOIN merchants m
                      ON m.id=r.merchant_id
                    JOIN reward_campaign_config_versions v
                      ON v.merchant_id=r.merchant_id
                     AND v.campaign_id=r.campaign_id
                     AND v.revision=r.config_revision
                    WHERE $where
                    ORDER BY r.id DESC
                    LIMIT $size OFFSET $offset
                ";

                $st=$db->prepare($sql);
                $st->execute($args);

                $items=$st->fetchAll(PDO::FETCH_ASSOC);

                foreach ($items as &$item) {
                    $config=json_decode(
                        $item['config_json'],
                        true,32,JSON_THROW_ON_ERROR
                    );

                    $snapshot=RewardCampaignConfig::snapshot(
                        $config
                    );

                    if (!hash_equals(
                        $item['config_sha256'],
                        $snapshot['config_sha256']
                    )) {
                        throw new \RuntimeException(
                            'CONFIG_INTEGRITY_FAILED'
                        );
                    }

                    $item['config']=$snapshot['config'];

                    $item['config_revision']=
                        (int)$item['config_revision'];

                    $item['policy_revision']=
                        (int)$item['policy_revision'];

                    $item['delivery_enabled']=false;
                    $item['reward_enabled']=false;

                    unset($item['config_json']);
                }

                unset($item);

                return self::ok([
                    'items'=>$items,
                    'total'=>$total,
                    'page'=>$page,
                    'page_size'=>$size,
                    'timezone'=>'Asia/Shanghai',
                    'delivery_enabled'=>false
                ]);
            }

            if ($query!==[]) {
                return self::error('INVALID_REQUEST',422);
            }

            $raw=$request->getContent();

            if (
                !is_string($raw)
                ||strlen($raw)>16384
            ) {
                return self::error('INVALID_REQUEST',422);
            }

            $body=json_decode(
                $raw,true,32,JSON_THROW_ON_ERROR
            );

            $fields=$action==='submit'
                ?['campaign_id','config_revision']
                :[
                    'merchant_id','campaign_id',
                    'config_revision','decision','reason'
                ];

            if (
                !is_array($body)
                ||array_diff(array_keys($body),$fields)
                ||array_diff($fields,array_keys($body))
                ||!$validId($body['campaign_id'])
                ||!is_int($body['config_revision'])
                ||$body['config_revision']<1
                ||$body['config_revision']>4294967295
            ) {
                return self::error('INVALID_REQUEST',422);
            }

            if ($action==='submit') {
                $item=RewardCampaignReview::submit(
                    $db,$merchant,$body['campaign_id'],
                    $actor,$body['config_revision']
                );

            } else {
                if (
                    !$validId($body['merchant_id'])
                    ||!is_string($body['decision'])
                    ||!is_string($body['reason'])
                ) {
                    return self::error('INVALID_REQUEST',422);
                }

                $item=RewardCampaignReview::decide(
                    $db,
                    $body['merchant_id'],
                    $body['campaign_id'],
                    $actor,
                    $body['config_revision'],
                    $body['decision'],
                    $body['reason']
                );
            }

            return self::ok([
                'item'=>$item,
                'delivery_enabled'=>false,
                'reward_enabled'=>false,
                'budget_reserved'=>false
            ]);

        } catch (\JsonException|\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            $code=$e->getMessage();

            if ($code==='NOT_FOUND') {
                return self::error($code,404);
            }

            if (in_array($code,[
                'CAMPAIGN_POLICY_REQUIRED',
                'CAMPAIGN_NOT_AUTHORIZED',
                'FUNDING_MODE_NOT_AUTHORIZED',
                'REPEAT_REWARD_NOT_AUTHORIZED'
            ],true)) {
                return self::error($code,403);
            }

            if (in_array($code,[
                'CAMPAIGN_REVISION_CONFLICT',
                'CAMPAIGN_POLICY_CHANGED',
                'CAMPAIGN_NOT_EDITABLE',
                'CAMPAIGN_SCHEDULE_EXPIRED',
                'NEW_CONFIG_REVISION_REQUIRED',
                'REVIEW_ALREADY_DECIDED',
                'REVIEW_REQUIRED',
                'INVALID_CAMPAIGN_STATE',
                'INVALID_VIDEO_PURPOSE',
                'INVALID_STATE',
                'MEDIA_REQUIRED',
                'CONTENT_HASH_MISMATCH'
            ],true)) {
                return self::error($code,409);
            }

            if (in_array($code,[
                'BUDGET_POLICY_EXCEEDED',
                'REWARD_POLICY_EXCEEDED',
                'WATCH_POLICY_EXCEEDED',
                'CLAIM_POLICY_EXCEEDED'
            ],true)) {
                return self::error($code,422);
            }

            return self::error('SERVICE_UNAVAILABLE',503);

        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function videoLifecycleRead(
        Request $request,
        string $expectedPortal
    ): Response {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if (!in_array($expectedPortal, ['admin', 'merchant'], true)) {
                return self::error('NOT_FOUND', 404);
            }
            $merchant = $session['merchant_id'] === null
                ? null : (int)$session['merchant_id'];
            $portal = (string)$session['portal'];
            if ($portal !== $expectedPortal) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions(
                $db,
                (int)$session['user_id'],
                $portal,
                $merchant
            );
            $needed = $portal === 'admin'
                ? 'admin-video-reviews'
                : 'merchant-video-versions';
            if ($portal === 'admin') {
                if ($merchant !== null
                    || !in_array($needed, $permissions, true)) {
                    return self::error('FORBIDDEN', 403);
                }
            } elseif ($portal !== 'merchant'
                || $merchant === null
                || !in_array($needed, $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            if ($request->get('merchant_id') !== null
                || $request->get('role') !== null) {
                return self::error('INVALID_REQUEST', 422);
            }
            $rawPage = $request->get('page', '1');
            $rawSize = $request->get('page_size', '100');
            if ((!is_string($rawPage) && !is_int($rawPage))
                || (!is_string($rawSize) && !is_int($rawSize))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$rawPage)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$rawSize)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $page = (int)$rawPage;
            $size = (int)$rawSize;
            if ($page > 10000 || $size > 100) {
                return self::error('INVALID_REQUEST', 422);
            }
            $versionId = $request->get('version_id');
            if ($versionId !== null) {
                if (!is_string($versionId)
                    || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $versionId)
                    || (strlen($versionId) === 20
                        && strcmp(
                            $versionId,
                            '18446744073709551615'
                        ) > 0)) {
                    return self::error('INVALID_REQUEST', 422);
                }
            }

            $status = 'all';
            $keyword = '';
            $view = 'all';

            if ($portal === 'merchant') {
                $status = $request->get('status','all');
                $keyword = $request->get('keyword','');
                $view = $request->get('view','all');

                if (!is_string($status)
                    || !in_array($status,[
                        'all','draft','pending_review',
                        'approved','published',
                        'rejected','unpublished'
                    ],true)
                    || !is_string($keyword)
                    || !preg_match('/\A.{0,160}\z/usD',$keyword)
                    || !is_string($view)
                    || !in_array($view,['all','reviews'],true)) {
                    return self::error('INVALID_REQUEST',422);
                }

                $keyword = trim($keyword);
            }

            $hasAssets = (bool)self::query(
                $db,
                "SELECT 1 FROM information_schema.tables
                 WHERE table_schema=DATABASE()
                   AND table_name='video_draft_assets'"
            )->fetchColumn();
            $assetSelect = $hasAssets
                ? "CASE WHEN a.id IS NULL THEN '0' ELSE '1' END
                        AS asset_uploaded"
                : "'0' AS asset_uploaded";
            $assetJoin = $hasAssets
                ? "LEFT JOIN video_draft_assets a
                     ON a.merchant_id=v.merchant_id
                    AND a.version_id=v.id"
                : '';
            $sql = "SELECT CAST(v.id AS CHAR) AS id,
                           m.public_id AS merchant_public_id,
                           m.name AS merchant_name,
                           CAST(c.id AS CHAR) AS video_id,
                           c.creator_kind,
                           creator.public_id AS creator_public_id,
                           r.created_at AS submitted_at,
                           c.content_key,
                           v.version_key,
                           v.title,
                           v.video_purpose,
                           CAST(v.category_id AS CHAR) AS category_id,
                           (SELECT vc.name
                            FROM video_categories vc
                            WHERE vc.id=v.category_id) AS category_name,
                           c.is_recommended,
                           c.recommend_sort,
                           v.state AS version_state,
                           c.state AS content_state,
                           CAST(r.id AS CHAR) AS review_id,
                           COALESCE(r.state,'not_requested')
                               AS review_state,
                           {$assetSelect},

                            (
                                SELECT COUNT(*)
                                FROM video_version_products vp
                                WHERE vp.merchant_id=v.merchant_id
                                  AND vp.version_id=v.id
                            ) AS product_count,
                           v.created_at
                    FROM video_versions v
                    JOIN video_content c
                      ON c.merchant_id=v.merchant_id
                     AND c.id=v.video_id
                    JOIN merchants m ON m.id=v.merchant_id
                    JOIN users creator
                      ON creator.id=c.creator_user_id
                    LEFT JOIN video_review_requests r
                      ON r.merchant_id=v.merchant_id
                     AND r.version_id=v.id
                    {$assetJoin}
                    WHERE 1=1";
            $args = [];
            if ($portal === 'merchant') {
                $sql .= ' AND v.merchant_id=?';
                $args[] = $merchant;
            }
            if ($versionId !== null) {
                $sql .= ' AND v.id=?';
                $args[] = $versionId;
            }
            
            if ($portal === 'merchant' && $versionId === null) {
                if ($keyword !== '') {
                    $sql .= ' AND LOCATE(?,v.title)>0';
                    $args[] = $keyword;
                }

                
                // Business list: one latest version per video.
                // Review list: retain every submitted review.
                if ($view === 'all') {
                    $sql .= " AND NOT EXISTS (
                        SELECT 1
                        FROM video_versions newer
                        WHERE newer.merchant_id=v.merchant_id
                          AND newer.video_id=v.video_id
                          AND newer.id>v.id
                    )";
                }

                if ($view === 'reviews') {
                    $sql .= ' AND r.id IS NOT NULL';
                }

                $statusSql = [
                    'all' => '',
                    'draft' =>
                        " AND v.state='draft' AND r.id IS NULL",
                    'pending_review' =>
                        " AND v.state='draft'
                          AND r.state='pending_review'",
                    'approved' =>
                        " AND v.state='draft'
                          AND r.state='approved'",
                    'rejected' =>
                        " AND v.state='draft'
                          AND r.state='rejected'",
                    'published' =>
                        " AND v.state='published'",
                    'unpublished' =>
                        " AND v.state='unpublished'"
                ];

                $sql .= $statusSql[$status];
                $sql .= ' ORDER BY v.created_at DESC,v.id DESC';
            } else {
                $sql .= ' ORDER BY v.id';
            }

            $offset = ($page - 1) * $size;
            $db->beginTransaction();
            $total = (int)self::query(
                $db,
                'SELECT COUNT(*) FROM ('.$sql.') AS scoped_rows',
                $args
            )->fetchColumn();
            $rows = self::query(
                $db,
                $sql.' LIMIT '.$size.' OFFSET '.$offset,
                $args
            )->fetchAll();
            $db->commit();

            // VE_MERCHANT_REWARD_DELIVERY_STATUS
            require_once __DIR__.'/MerchantRewardMedia.php';

            foreach ($rows as &$rewardRow) {
                $rewardRow=array_merge(
                    $rewardRow,
                    \app\MerchantRewardMedia::deliveryStatus(
                        $rewardRow
                    )
                );
            }

            unset($rewardRow);

            if ($versionId !== null) {
                if ($rows === []) {
                    return self::error('NOT_FOUND', 404);
                }
                $item = $rows[0];

                // VE_MERCHANT_REWARD_MEDIA_DETAIL
                if (($item['video_purpose']??null)==='reward') {
                    $item['reward_media']=[
                        'media_verified'=>false,
                        'inspection_state'=>'not_ready'
                    ];

                    if (
                        $item['delivery_state']
                        ==='awaiting_configuration'
                    ) {
                        try {
                            // The selected version has already
                            // passed the portal and tenant scope.
                            $merchantId=self::query(
                                $db,
                                'SELECT CAST(merchant_id AS CHAR)
                                 FROM video_versions WHERE id=?',
                                [$item['id']]
                            )->fetchColumn();

                            if (!is_string($merchantId)) {
                                throw new \DomainException('NOT_FOUND');
                            }

                            if (
                                $portal==='merchant'
                                && $merchantId!==(string)$merchant
                            ) {
                                throw new \DomainException('NOT_FOUND');
                            }

                            $checked=\app\MerchantRewardMedia::inspect(
                                $db,
                                $merchantId,
                                (string)$item['id']
                            );

                            // Expose only display metadata.
                            $item['reward_media']=[
                                'media_verified'=>true,
                                'inspection_state'=>'verified',
                                'duration_ms'=>$checked['duration_ms'],
                                'mime_type'=>$checked['mime_type']
                            ];

                        } catch (\Throwable $e) {
                            $item['reward_media']=[
                                'media_verified'=>false,
                                'inspection_state'=>'unavailable'
                            ];
                        }
                    }
                }



                $metadata=self::query(
                    $db,
                    "SELECT description,
                            CASE WHEN cover_key IS NULL
                                 THEN 0 ELSE 1 END AS cover_saved
                     FROM video_versions
                     WHERE id=?",
                    [$item['id']]
                )->fetch(\PDO::FETCH_ASSOC);

                $item['description']=
                    $metadata['description']??'';

                $item['cover_saved']=
                    (bool)($metadata['cover_saved']??false);

                if ($portal === 'admin') {
                    $policyAvailable = self::videoPlatformPolicyEnabled();

                    $item['review_operations_enabled'] =
                        $policyAvailable
                        && getenv('VALUE_VIDEO_REVIEW_DECIDE_ENABLED') === '1';

                    $item['publication_operations_enabled'] =
                        $policyAvailable
                        && getenv('VALUE_VIDEO_PUBLICATION_ENABLED') === '1';

                    
                    // Read-only data scoped to the selected version.
                    $item['linked_products'] = self::query(
                        $db,
                        "SELECT CAST(p.id AS CHAR) AS id,
                                p.name,
                                p.status,
                                p.review_status,
                                p.published_at
                         FROM video_version_products vp
                         JOIN products p
                           ON p.merchant_id=vp.merchant_id
                          AND p.id=vp.product_id
                         WHERE vp.version_id=?
                         ORDER BY p.id LIMIT 101",
                        [$item['id']]
                    )->fetchAll();

                    $item['linked_products_truncated'] =
                        count($item['linked_products']) > 100;

                    $item['linked_products'] = array_slice(
                        $item['linked_products'], 0, 100
                    );

                    $item['publication_history'] = [];
                    $item['publication_history_available'] = false;

                    $eventsExist = (bool)self::query(
                        $db,
                        "SELECT 1 FROM information_schema.tables
                         WHERE table_schema=DATABASE()
                           AND table_name='video_publication_events'"
                    )->fetchColumn();

                    if ($eventsExist) {
                        $item['publication_history_available'] = true;

                        if ($item['review_id'] !== null) {
                            $item['publication_history'] =
                                self::query(
                                    $db,
                                    "SELECT CAST(e.id AS CHAR) AS id,
                                            u.public_id AS actor_public_id,
                                            e.action,
                                            e.previous_state,
                                            e.new_state,
                                            e.created_at
                                     FROM video_publication_events e
                                     JOIN users u
                                       ON u.id=e.actor_user_id
                                     WHERE e.review_id=?
                                     ORDER BY e.id DESC LIMIT 100",
                                    [$item['review_id']]
                                )->fetchAll();
                        }
                    }

                    $item['review_history'] = [];
                    $item['review_history_available'] = false;

                    $historyExists = (bool)self::query(
                        $db,
                        "SELECT 1 FROM information_schema.tables
                         WHERE table_schema=DATABASE()
                           AND table_name='video_review_decisions'"
                    )->fetchColumn();

                    if ($historyExists) {
                        $item['review_history_available'] = true;

                        if ($item['review_id'] !== null) {
                            $item['review_history'] = self::query(
                                $db,
                                "SELECT CAST(d.id AS CHAR) AS id,
                                        u.public_id AS reviewer_public_id,
                                        d.decision,d.reason,d.created_at
                                 FROM video_review_decisions d
                                 JOIN users u ON u.id=d.reviewer_user_id
                                 WHERE d.review_id=?
                                 ORDER BY d.id DESC LIMIT 100",
                                [$item['review_id']]
                            )->fetchAll();
                        }
                    }
                }
                
                if ($portal === 'merchant') {
                    $item['linked_products'] = self::query(
                        $db,
                        "SELECT CAST(p.id AS CHAR) AS id,
                                p.name,
                                p.status,
                                p.review_status
                         FROM video_version_products vp
                         JOIN products p
                           ON p.merchant_id=vp.merchant_id
                          AND p.id=vp.product_id
                         WHERE vp.merchant_id=?
                           AND vp.version_id=?
                         ORDER BY p.id LIMIT 101",
                        [$merchant,$item['id']]
                    )->fetchAll();

                    $item['linked_products_truncated'] =
                        count($item['linked_products'])>100;

                    $item['linked_products'] = array_slice(
                        $item['linked_products'],0,100
                    );

                    $item['review_history']=[];
                    $item['publication_history']=[];

                    $item['review_history_available'] =
                        (bool)self::query(
                            $db,
                            "SELECT 1
                             FROM information_schema.tables
                             WHERE table_schema=DATABASE()
                               AND table_name=
                                   'video_review_decisions'"
                        )->fetchColumn();

                    $item['publication_history_available'] =
                        (bool)self::query(
                            $db,
                            "SELECT 1
                             FROM information_schema.tables
                             WHERE table_schema=DATABASE()
                               AND table_name=
                                   'video_publication_events'"
                        )->fetchColumn();

                    if ($item['review_id']!==null) {
                        if ($item['review_history_available']) {
                            $item['review_history']=self::query(
                                $db,
                                "SELECT CAST(d.id AS CHAR) AS id,
                                        d.decision,
                                        d.reason,
                                        d.created_at
                                 FROM video_review_decisions d
                                 JOIN video_review_requests r
                                   ON r.id=d.review_id
                                 WHERE r.merchant_id=?
                                   AND r.version_id=?
                                   AND r.id=?
                                 ORDER BY d.id DESC LIMIT 100",
                                [
                                    $merchant,
                                    $item['id'],
                                    $item['review_id']
                                ]
                            )->fetchAll();
                        }

                        if ($item['publication_history_available']) {
                            $item['publication_history']=self::query(
                                $db,
                                "SELECT CAST(e.id AS CHAR) AS id,
                                        e.action,
                                        e.previous_state,
                                        e.new_state,
                                        e.created_at
                                 FROM video_publication_events e
                                 JOIN video_review_requests r
                                   ON r.id=e.review_id
                                 WHERE r.merchant_id=?
                                   AND r.version_id=?
                                   AND r.id=?
                                 ORDER BY e.id DESC LIMIT 100",
                                [
                                    $merchant,
                                    $item['id'],
                                    $item['review_id']
                                ]
                            )->fetchAll();
                        }
                    }
                }


                if ($portal==='merchant') {
                    $latest=self::query(
                        $db,
                        "SELECT CAST(id AS CHAR)
                         FROM video_versions
                         WHERE merchant_id=?
                           AND video_id=?
                         ORDER BY id DESC LIMIT 1",
                        [$merchant,$item['video_id']]
                    )->fetchColumn();

                    $item['is_latest_version']=
                        (string)$latest===(string)$item['id'];

                    $item['version_history']=self::query(
                        $db,
                        "SELECT CAST(vh.id AS CHAR) AS id,
                                vh.title,
                                vh.state AS version_state,
                                COALESCE(
                                    rh.state,'not_requested'
                                ) AS review_state,
                                vh.created_at,
                                rh.created_at AS submitted_at
                         FROM video_versions vh
                         LEFT JOIN video_review_requests rh
                           ON rh.merchant_id=vh.merchant_id
                          AND rh.version_id=vh.id
                         WHERE vh.merchant_id=?
                           AND vh.video_id=?
                         ORDER BY vh.id DESC LIMIT 101",
                        [$merchant,$item['video_id']]
                    )->fetchAll();

                    $item['version_history_truncated']=
                        count($item['version_history'])>100;

                    $item['version_history']=array_slice(
                        $item['version_history'],0,100
                    );
                }

return self::ok(['item' => $item]);
            }
            
            // VE_MERCHANT_REWARD_STATISTICS
            $rewardStatistics=null;

            if ($portal==='merchant') {
                $rewardStatistics=
                    \app\MerchantRewardMedia::statistics(
                        $db,(string)$merchant
                    );
            }

            return self::ok([
                'items' => $rows,
                'reward_statistics'=>$rewardStatistics,
                'limit' => $size,
                'page' => $page,
                'page_size' => $size,
                'total' => $total,
            ]);
        } catch (PDOException|\RuntimeException $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function videoPlatformPolicyEnabled(): bool
    {
        $ci =
            getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
            && getenv('VALUE_DB_NAME') === 'value_ecommerce_ci'
            && getenv('VALUE_CI_USE_V2') === '1';

        $configured =
            getenv('VALUE_VIDEO_PLATFORM_POLICY_ENABLED') === '1';

        return $ci || $configured;
    }

    public static function videoLifecycle(
        Request $request,
        string $action
    ): Response {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if (!in_array(
                $action,
                ['submit', 'decide', 'publish', 'unpublish'],
                true
            )) {
                return self::error('INVALID_REQUEST', 422);
            }
            $actor = (string)$session['user_id'];
            $merchant = $session['merchant_id'] === null
                ? null : (string)$session['merchant_id'];
            $isMerchant = $action === 'submit';
            if ($isMerchant) {
                if ($session['portal'] !== 'merchant'
                    || $merchant === null) {
                    return self::error('FORBIDDEN', 403);
                }
            } elseif ($session['portal'] !== 'admin'
                || $merchant !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $authenticate = static function (
                PDO $d
            ) use ($session, $isMerchant, $merchant): string {
                if ($isMerchant) {
                    $sql = "SELECT CAST(u.id AS CHAR)
                            FROM auth_sessions s
                            JOIN users u ON u.id=s.user_id
                            JOIN merchant_members mm
                              ON mm.user_id=u.id
                             AND mm.merchant_id=s.merchant_id
                            JOIN roles r ON r.id=mm.role_id
                            WHERE s.token_hash=?
                              AND s.portal='merchant'
                              AND s.merchant_id=?
                              AND s.revoked_at IS NULL
                              AND s.expires_at>UTC_TIMESTAMP()
                              AND u.status=1
                              AND r.scope='merchant'
                              AND r.code='merchant-owner'
                            FOR UPDATE";
                    $args = [
                        $session['token_hash'], $merchant
                    ];
                } else {
                    $sql = "SELECT CAST(u.id AS CHAR)
                            FROM auth_sessions s
                            JOIN users u ON u.id=s.user_id
                            JOIN user_roles ur ON ur.user_id=u.id
                            JOIN roles r ON r.id=ur.role_id
                            WHERE s.token_hash=?
                              AND s.portal='admin'
                              AND s.merchant_id IS NULL
                              AND s.revoked_at IS NULL
                              AND s.expires_at>UTC_TIMESTAMP()
                              AND u.status=1
                              AND r.scope='platform'
                              AND r.code='platform-admin'
                            FOR UPDATE";
                    $args = [$session['token_hash']];
                }
                $id = self::query(
                    $d, $sql, $args
                )->fetchColumn();
                return $id === false ? '' : (string)$id;
            };
            $db->beginTransaction();
            $authorized = $authenticate($db) === $actor;
            $db->commit();
            if (!$authorized) {
                return self::error('FORBIDDEN', 403);
            }
            $flag = match ($action) {
                'submit' => 'VALUE_VIDEO_REVIEW_SUBMIT_ENABLED',
                'decide' => 'VALUE_VIDEO_REVIEW_DECIDE_ENABLED',
                default => 'VALUE_VIDEO_PUBLICATION_ENABLED',
            };
            if (getenv($flag) !== '1') {
                return self::error('VIDEO_OPERATION_DISABLED', 503);
            }
            if ($request->get() !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            $type = $request->header('content-type', '');
            if (!is_string($type)
                || !preg_match(
                    '~\Aapplication/json(?:\s*;.*)?\z~iD',
                    $type
                )) {
                return self::error('INVALID_REQUEST', 422);
            }
            $raw = $request->getContent();
            if (!is_string($raw)
                || strlen($raw) > 8192) {
                return self::error('INVALID_REQUEST', 422);
            }
            $input = json_decode(
                $raw, true, 8, JSON_THROW_ON_ERROR
            );
            if (!is_array($input)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $keys = array_keys($input);
            sort($keys);
            $expected = match ($action) {
                'submit' => ['request_key', 'version_id'],
                'decide' => ['decision', 'reason', 'review_id'],
                default => ['review_id'],
            };
            if ($keys !== $expected) {
                return self::error('INVALID_REQUEST', 422);
            }
            foreach ($input as $value) {
                if (!is_string($value)) {
                    return self::error('INVALID_REQUEST', 422);
                }
            }
            if ($isMerchant) {
                require_once __DIR__ . '/VideoReviewSubmission.php';
                return self::ok(
                    VideoReviewSubmission::submit(
                        $db,
                        $actor,
                        $merchant,
                        $input['version_id'],
                        $input['request_key'],
                        $authenticate
                    )
                );
            }
            $reviewId = $input['review_id'];
            if (!preg_match(
                '/\A[1-9][0-9]{0,19}\z/D',
                $reviewId
            ) || (strlen($reviewId) === 20
                && strcmp(
                    $reviewId, '18446744073709551615'
                ) > 0)) {
                return self::error('INVALID_REQUEST', 422);
            }
            // Candidate policy is deliberately restricted to
            // disposable CI until production grants are confirmed.
            if (!self::videoPlatformPolicyEnabled()) {
                return self::error('VIDEO_POLICY_UNAVAILABLE', 503);
            }

            $permissions = self::permissions(
                $db,
                (int)$session['user_id'],
                'admin',
                null
            );

            if (!in_array(
                'admin-video-reviews',
                $permissions,
                true
            )) {
                return self::error('FORBIDDEN', 403);
            }
            if ($action === 'decide') {
                require_once __DIR__ . '/VideoReviewDecision.php';
                
                $reviewScope = self::query(
                    $db,
                    "SELECT
                        CAST(r.merchant_id AS CHAR) AS merchant_id,
                        CAST(r.version_id AS CHAR) AS version_id,
                        CAST(v.video_id AS CHAR) AS video_id,
                        v.content_hash AS content_sha256
                     FROM video_review_requests r
                     JOIN video_versions v
                       ON v.merchant_id=r.merchant_id
                      AND v.id=r.version_id
                     WHERE r.id=?",
                    [$reviewId]
                )->fetch(PDO::FETCH_ASSOC);

                if (!$reviewScope) {
                    return self::error('REVIEW_NOT_FOUND',404);
                }

                $authorize = static fn(array $scope): bool =>
                    ($scope['action'] ?? null)
                        === 'video_review_decision'
                    && ($scope['reviewer_user_id'] ?? null)
                        === $actor
                    && ($scope['review_id'] ?? null)
                        === $reviewId
                    && ($scope['decision'] ?? null)
                        === $input['decision']
                    && ($scope['merchant_id'] ?? null)
                        === $reviewScope['merchant_id']
                    && ($scope['version_id'] ?? null)
                        === $reviewScope['version_id']
                    && ($scope['video_id'] ?? null)
                        === $reviewScope['video_id']
                    && ($scope['content_sha256'] ?? null)
                        === $reviewScope['content_sha256'];
                return self::ok(
                    VideoReviewDecision::decide(
                        $db,
                        $actor,
                        $reviewId,
                        $input['decision'],
                        $input['reason'],
                        $authenticate,
                        $authorize
                    )
                );
            }
            require_once __DIR__ . '/VideoPublication.php';
            require_once __DIR__ . '/VideoMediaInspection.php';
            if ($action === 'publish') {
                $asset = self::query(
                    $db,
                    "SELECT a.object_key,a.content_sha256,
                            a.mime_type,a.size_bytes,
                            CAST(r.merchant_id AS CHAR) AS merchant_id,
                            CAST(r.version_id AS CHAR) AS version_id,
                            CAST(v.video_id AS CHAR) AS video_id
                     FROM video_review_requests r
                     JOIN video_review_decisions d
                       ON d.review_id=r.id
                     JOIN video_draft_assets a
                       ON a.merchant_id=r.merchant_id
                      AND a.version_id=r.version_id
                     JOIN video_versions v
                       ON v.merchant_id=r.merchant_id
                      AND v.id=r.version_id
                     WHERE r.id=?
                       AND BINARY r.state='approved'
                       AND BINARY d.decision='approved'
                       AND d.content_sha256=a.content_sha256
                       AND v.content_hash=a.content_sha256",
                    [$reviewId]
                )->fetch(PDO::FETCH_ASSOC);
                if (!$asset) {
                    return self::error('REVIEW_REQUIRED', 409);
                }
                $inspection = VideoMediaInspection::inspect($asset);
                $duration = $inspection['duration_ms'];
            } else {
                // Emergency withdrawal must not depend on draft storage
                // or external media inspection availability.
                $asset = self::query(
                    $db,
                    "SELECT CAST(r.merchant_id AS CHAR) AS merchant_id,
                            CAST(r.version_id AS CHAR) AS version_id,
                            CAST(v.video_id AS CHAR) AS video_id,
                            v.content_hash AS content_sha256,
                            p.duration_ms
                     FROM video_review_requests r
                     JOIN video_versions v
                       ON v.merchant_id=r.merchant_id
                      AND v.id=r.version_id
                     JOIN video_playback_assets p
                       ON p.merchant_id=v.merchant_id
                      AND p.version_id=v.id
                      AND p.video_id=v.video_id
                     WHERE r.id=?",
                    [$reviewId]
                )->fetch(PDO::FETCH_ASSOC);
                if (!$asset) {
                    return self::error('INVALID_STATE', 409);
                }
                $duration = (int)$asset['duration_ms'];
            }
            $authorize = static fn(array $scope): bool =>
                ($scope['action'] ?? null) === 'video_' . $action
                && ($scope['actor_user_id'] ?? null) === $actor
                && ($scope['review_id'] ?? null) === $reviewId
                && ($scope['merchant_id'] ?? null)
                    === $asset['merchant_id']
                && ($scope['version_id'] ?? null)
                    === $asset['version_id']
                && ($scope['video_id'] ?? null)
                    === $asset['video_id']
                && ($scope['content_sha256'] ?? null)
                    === $asset['content_sha256']
                && ($scope['duration_ms'] ?? null) === $duration;
            return self::ok(
                VideoPublication::execute(
                    $db,
                    $actor,
                    $reviewId,
                    $action,
                    $duration,
                    $authenticate,
                    $authorize
                )
            );
        } catch (\JsonException|\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'FORBIDDEN' => 403,
                'VERSION_NOT_FOUND',
                'REVIEW_NOT_FOUND',
                'NOT_FOUND' => 404,
                'INVALID_REQUEST',
                'INVALID_VIDEO' => 422,
                'MEDIA_REQUIRED',
                'REVIEW_REQUIRED',
                'INVALID_STATE',
                'REVIEW_ALREADY_REQUESTED',
                'IDEMPOTENCY_CONFLICT',
                'CONTENT_HASH_MISMATCH',
                'MEDIA_INTEGRITY_FAILED',
                'MEDIA_METADATA_MISMATCH',
                'OTHER_VERSION_PUBLISHED',
                'PLAYBACK_ASSET_CONFLICT',
                'MERCHANT_UNAVAILABLE' => 409,
                default => 503,
            };
            return self::error(
                $status === 503 ? 'SERVICE_UNAVAILABLE' : $code,
                $status
            );
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        } finally {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
        }
    }
    public static function createVideoDraft(
        Request $request
    ): Response {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($session['portal'] !== 'merchant'
                || $session['merchant_id'] === null) {
                return self::error('FORBIDDEN', 403);
            }
            $actor = (string)$session['user_id'];
            $merchant = (string)$session['merchant_id'];
            $authenticate = static function (
                PDO $d
            ) use ($session, $merchant): string {
                $id = self::query(
                    $d,
                    "SELECT CAST(u.id AS CHAR)
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id
                     JOIN merchant_members mm
                       ON mm.user_id=u.id
                      AND mm.merchant_id=s.merchant_id
                     JOIN roles r ON r.id=mm.role_id
                     WHERE s.token_hash=?
                       AND s.portal='merchant'
                       AND s.merchant_id=?
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND u.status=1
                       AND r.scope='merchant'
                       AND r.code='merchant-owner'
                     FOR UPDATE",
                    [$session['token_hash'], $merchant]
                )->fetchColumn();
                return $id === false ? '' : (string)$id;
            };

            if (getenv('VALUE_VIDEO_UPLOAD_ENABLED') !== '1') {
                return self::error(
                    'MEDIA_UPLOAD_DISABLED',503
                );
            }

            if ($request->get() !== []) {
                return self::error('INVALID_REQUEST',422);
            }

            $type=$request->header('content-type','');

            if (!is_string($type)
                || !preg_match(
                    '~\Aapplication/json(?:\s*;.*)?\z~iD',
                    $type
                )) {
                return self::error('INVALID_REQUEST',422);
            }

            $raw=$request->getContent();

            if (!is_string($raw)
                || strlen($raw)>16384) {
                return self::error('INVALID_REQUEST',422);
            }

            $input=json_decode(
                $raw,true,8,JSON_THROW_ON_ERROR
            );

            if (!is_array($input)) {
                return self::error('INVALID_REQUEST',422);
            }

            $keys=array_keys($input);
            sort($keys);

            
            $sourceVersion=$input['source_version_id']??null;

            if (array_key_exists('source_version_id',$input)) {
                if (!is_string($sourceVersion)
                    || !preg_match(
                        '/\A[1-9][0-9]{0,19}\z/D',
                        $sourceVersion
                    )
                    || (strlen($sourceVersion)===20
                        && strcmp(
                            $sourceVersion,
                            '18446744073709551615'
                        )>0)) {
                    return self::error('INVALID_REQUEST',422);
                }
            }

            if ($keys !== [
                'content_sha256',
                'product_ids',
                'request_key',
                'title'
            ] && $keys !== [
                'content_sha256',
                'product_ids',
                'request_key',
                'source_version_id',
                'title'
            ])
 {
                return self::error('INVALID_REQUEST',422);
            }

            if (!is_string($input['title'])
                || !is_string($input['request_key'])
                || !is_string($input['content_sha256'])
                || !is_array($input['product_ids'])
                || !array_is_list($input['product_ids'])
                || count($input['product_ids'])>50) {
                return self::error('INVALID_REQUEST',422);
            }

            $products=[];

            foreach ($input['product_ids'] as $id) {
                if (!is_string($id)
                    || !preg_match(
                        '/\A[1-9][0-9]{0,18}\z/D',$id
                    )
                    || (string)(int)$id!==$id) {
                    return self::error('INVALID_REQUEST',422);
                }

                $products[]=(int)$id;
            }

            if ((string)(int)$actor!==$actor
                || (string)(int)$merchant!==$merchant) {
                return self::error('INVALID_REQUEST',422);
            }

            require_once __DIR__.'/VideoDraftService.php';

            return self::ok(
                VideoDraftService::createMerchantDraft(
                    $db,
                    (int)$actor,
                    (int)$merchant,
                    $input['request_key'],
                    $input['title'],
                    $input['content_sha256'],
                    $products,
                    $authenticate,
                    $sourceVersion
                )
            );

        } catch (\JsonException $e) {
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            $code=$e->getMessage();

            $status=match($code){
                'FORBIDDEN'=>403,
                'PRODUCT_NOT_FOUND'=>404,
                'INVALID_STATE',
                'IDEMPOTENCY_CONFLICT'=>409,
                'INVALID_KEY',
                'INVALID_TITLE',
                'INVALID_HASH',
                'INVALID_PRODUCTS'=>422,
                default=>503
            };

            return self::error(
                $status===503?'SERVICE_UNAVAILABLE':$code,
                $status
            );

        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        } finally {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
        }
    }

    public static function saveVideoDraftMetadata(
        Request $request
    ): Response {
        $createdCover = null;
        $committed = false;
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($session['portal'] !== 'merchant'
                || $session['merchant_id'] === null) {
                return self::error('FORBIDDEN', 403);
            }
            $actor = (string)$session['user_id'];
            $merchant = (string)$session['merchant_id'];
            $authenticate = static function (
                PDO $d
            ) use ($session, $merchant): string {
                $id = self::query(
                    $d,
                    "SELECT CAST(u.id AS CHAR)
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id
                     JOIN merchant_members mm
                       ON mm.user_id=u.id
                      AND mm.merchant_id=s.merchant_id
                     JOIN roles r ON r.id=mm.role_id
                     WHERE s.token_hash=?
                       AND s.portal='merchant'
                       AND s.merchant_id=?
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND u.status=1
                       AND r.scope='merchant'
                       AND r.code='merchant-owner'
                     FOR UPDATE",
                    [$session['token_hash'], $merchant]
                )->fetchColumn();
                return $id === false ? '' : (string)$id;
            };

            if (getenv('VALUE_VIDEO_UPLOAD_ENABLED') !== '1') {
                return self::error('MEDIA_UPLOAD_DISABLED',503);
            }

            if ($request->get() !== []) {
                return self::error('INVALID_REQUEST',422);
            }

            $type=$request->header('content-type','');

            if (!is_string($type)
                || !preg_match(
                    '~\Amultipart/form-data\s*;~i',
                    $type
                )) {
                return self::error('INVALID_REQUEST',422);
            }

            // VE_VIDEO_DRAFT_CATEGORY
            
            // VE_VIDEO_PURPOSE_METADATA
            $videoPurpose=null;

            if (array_key_exists('video_purpose',$_POST)) {
                $videoPurpose=$_POST['video_purpose'];

                if (!is_string($videoPurpose)
                    || !in_array(
                        $videoPurpose,
                        ['ordinary','reward'],
                        true
                    )) {
                    return self::error(
                        'INVALID_REQUEST',422
                    );
                }
            }

            $categoryId=null;

            if (array_key_exists('category_id',$_POST)) {
                $categoryId=$_POST['category_id'];


                if (!is_string($categoryId)
                    || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$categoryId)
                    || (strlen($categoryId)===20
                        && strcmp($categoryId,'18446744073709551615')>0)) {
                    return self::error('INVALID_REQUEST',422);
                }
            }

            $keys=array_values(array_diff(
                array_keys($_POST),['category_id','video_purpose']
            ));
            sort($keys);

            if ($keys !== ['description','version_id']
                && $keys !== ['description','title','version_id']
                && $keys !== [
                    'description','product_ids','title','version_id'
                ]) {
                return self::error('INVALID_REQUEST',422);
            }

            $version=$_POST['version_id'];
            $description=$_POST['description'];
            $title=$_POST['title']??null;
            $productIds=null;

            if (array_key_exists('product_ids',$_POST)) {
                $rawProducts=$_POST['product_ids'];

                if (!is_string($rawProducts)
                    || strlen($rawProducts)>2048) {
                    return self::error('INVALID_REQUEST',422);
                }

                $productIds=json_decode($rawProducts,true);

                if (!is_array($productIds)
                    || !array_is_list($productIds)
                    || count($productIds)>50) {
                    return self::error('INVALID_REQUEST',422);
                }

                foreach ($productIds as $productId) {
                    if (!is_string($productId)
                        || !preg_match(
                            '/\A[1-9][0-9]{0,19}\z/D',
                            $productId
                        )
                        || (strlen($productId)===20
                            && strcmp(
                                $productId,
                                '18446744073709551615'
                            )>0)) {
                        return self::error(
                            'INVALID_REQUEST',422
                        );
                    }
                }

                if (count(array_unique($productIds))
                    !==count($productIds)) {
                    return self::error('INVALID_REQUEST',422);
                }

                sort($productIds,SORT_STRING);
            }

            if ($title!==null
                && (!is_string($title)
                    || !preg_match('/\A.{1,160}\z/usD',$title)
                    || trim($title)!==$title
                    || preg_match('/[\x00-\x1f\x7f]/',$title))) {
                return self::error('INVALID_REQUEST',422);
            }

            if (!is_string($version)
                || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$version)
                || !is_string($description)
                || !preg_match('/\A.{0,1000}\z/usD',$description)
                || preg_match(
                    '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',
                    $description
                )) {
                return self::error('INVALID_REQUEST',422);
            }

            if (array_keys($_FILES) !== []
                && array_keys($_FILES) !== ['cover']) {
                return self::error('INVALID_MEDIA',422);
            }

            $cover=null;
            $coverHash=null;
            $extension=null;

            if (isset($_FILES['cover'])) {
                $cover=$_FILES['cover'];

                if (!is_array($cover)
                    || ($cover['error']??null)!==UPLOAD_ERR_OK
                    || !is_string($cover['tmp_name']??null)
                    || !is_uploaded_file($cover['tmp_name'])
                    || !is_int($cover['size']??null)
                    || $cover['size']<1
                    || $cover['size']>5242880) {
                    return self::error('INVALID_COVER',422);
                }

                $info=@getimagesize($cover['tmp_name']);

                if (!$info
                    || $info[0]<1 || $info[1]<1
                    || $info[0]>4096 || $info[1]>4096
                    || $info[0]*$info[1]>16777216) {
                    return self::error('INVALID_COVER',422);
                }

                $mime=(new \finfo(FILEINFO_MIME_TYPE))
                    ->file($cover['tmp_name']);

                $allowed=[
                    'image/jpeg'=>'jpg',
                    'image/png'=>'png',
                    'image/webp'=>'webp'
                ];

                if (!isset($allowed[$mime])
                    || ($info['mime']??null)!==$mime) {
                    return self::error('INVALID_COVER',422);
                }

                $extension=$allowed[$mime];

                $coverHash=hash_file(
                    'sha256',$cover['tmp_name']
                );

                if (!is_string($coverHash)) {
                    return self::error('INVALID_COVER',422);
                }
            }

            $db->beginTransaction();

            if ($authenticate($db)!==$actor) {
                $db->rollBack();
                return self::error('FORBIDDEN',403);
            }

            $row=self::query(
                $db,
                "SELECT v.id,v.cover_key,v.title,v.category_id
                 FROM video_versions v
                 JOIN video_content c
                   ON c.merchant_id=v.merchant_id
                  AND c.id=v.video_id
                 JOIN merchants m ON m.id=v.merchant_id
                 WHERE v.merchant_id=?
                   AND v.id=?
                   AND m.status=1
                   AND v.state='draft'
                   AND c.state='draft'
               AND NOT EXISTS (
                   SELECT 1 FROM video_versions newer
                   WHERE newer.merchant_id=v.merchant_id
                     AND newer.video_id=v.video_id
                     AND newer.id>v.id
               )
                 FOR UPDATE",
                [$merchant,$version]
            )->fetch(\PDO::FETCH_ASSOC);

            if (!$row) {
                $db->rollBack();
                return self::error('NOT_FOUND',404);
            }

            $review=self::query(
                $db,
                "SELECT id FROM video_review_requests
                 WHERE merchant_id=? AND version_id=?
                 FOR UPDATE",
                [$merchant,$version]
            )->fetchColumn();

            if ($review!==false) {
                $db->rollBack();
                return self::error('INVALID_STATE',409);
            }

            if ($productIds!==null) {
                foreach ($productIds as $productId) {
                    if (!self::query(
                        $db,
                        "SELECT id FROM products
                         WHERE merchant_id=? AND id=?
                         FOR UPDATE",
                        [$merchant,$productId]
                    )->fetchColumn()) {
                        $db->rollBack();

                        return self::error(
                            'PRODUCT_NOT_FOUND',404
                        );
                    }
                }
            }

            if ($categoryId!==null) {
                $category=self::query(
                    $db,
                    'SELECT id FROM video_categories
                     WHERE id=? AND enabled=1 FOR UPDATE',
                    [$categoryId]
                )->fetchColumn();

                if ($category===false) {
                    $db->rollBack();
                    return self::error(
                        'CATEGORY_UNAVAILABLE',409
                    );
                }

                self::query(
                    $db,
                    'UPDATE video_versions
                     SET category_id=?
                     WHERE merchant_id=? AND id=?',
                    [$categoryId,$merchant,$version]
                );
            }

            $coverKey=$row['cover_key'];

            if ($cover!==null) {
                $root=getenv('VALUE_VIDEO_STORAGE_ROOT');

                if (!is_string($root)
                    || !is_dir($root)
                    || is_link($root)
                    || !is_writable($root)) {
                    throw new \RuntimeException(
                        'COVER_STORAGE_UNAVAILABLE'
                    );
                }

                $root=realpath($root);

                if ($root===false) {
                    throw new \RuntimeException(
                        'COVER_STORAGE_UNAVAILABLE'
                    );
                }

                $directory=$root.'/covers';

                if (!is_dir($directory)
                    && !@mkdir($directory,0700)
                    && !is_dir($directory)) {
                    throw new \RuntimeException(
                        'COVER_STORAGE_UNAVAILABLE'
                    );
                }

                if (is_link($directory)
                    || realpath($directory)!==$directory) {
                    throw new \RuntimeException(
                        'COVER_STORAGE_UNAVAILABLE'
                    );
                }

                $coverKey='covers/'.$merchant.'-'.
                    $version.'-'.$coverHash.'.'.$extension;

                $path=$root.'/'.$coverKey;

                if (is_link($path)) {
                    throw new \RuntimeException(
                        'COVER_STORAGE_UNAVAILABLE'
                    );
                }

                if (is_file($path)) {
                    if (!hash_equals(
                        $coverHash,
                        (string)hash_file('sha256',$path)
                    )) {
                        throw new \RuntimeException(
                            'COVER_INTEGRITY_FAILED'
                        );
                    }
                } else {
                    $temporary=tempnam($directory,'.cover-');

                    if ($temporary===false) {
                        throw new \RuntimeException(
                            'COVER_STORAGE_UNAVAILABLE'
                        );
                    }

                    try {
                        if (!move_uploaded_file(
                            $cover['tmp_name'],$temporary
                        )
                            || !chmod($temporary,0600)
                            || !hash_equals(
                                $coverHash,
                                (string)hash_file(
                                    'sha256',$temporary
                                )
                            )
                            || !rename($temporary,$path)) {
                            throw new \RuntimeException(
                                'COVER_STORAGE_UNAVAILABLE'
                            );
                        }

                        $createdCover=$path;

                    } finally {
                        if (is_file($temporary)) {
                            @unlink($temporary);
                        }
                    }
                }
            }

            self::query(
                $db,
                "UPDATE video_versions
                 SET description=?,cover_key=?,title=?
                 WHERE merchant_id=? AND id=?",
                [
                    trim($description),
                    $coverKey,
                    $title??$row['title'],
                    $merchant,
                    $version
                ]
            );

            if ($productIds!==null) {
                self::query(
                    $db,
                    "DELETE FROM video_version_products
                     WHERE merchant_id=? AND version_id=?",
                    [$merchant,$version]
                );

                foreach ($productIds as $productId) {
                    self::query(
                        $db,
                        "INSERT INTO video_version_products
                         (merchant_id,version_id,product_id)
                         VALUES (?,?,?)",
                        [$merchant,$version,$productId]
                    );
                }
            }

            
            if ($videoPurpose!==null) {
                self::query(
                    $db,
                    'UPDATE video_versions
                     SET video_purpose=?
                     WHERE merchant_id=? AND id=?',
                    [$videoPurpose,$merchant,$version]
                );
            }

            $savedPurpose=self::query(
                $db,
                'SELECT video_purpose
                 FROM video_versions
                 WHERE merchant_id=? AND id=?',
                [$merchant,$version]
            )->fetchColumn();

            if (!in_array(
                $savedPurpose,
                ['ordinary','reward'],
                true
            )) {
                throw new \RuntimeException(
                    'INVALID_VIDEO_PURPOSE'
                );
            }

            $db->commit();

            $committed=true;

            return self::ok([
                'id'=>$version,
                'video_purpose'=>$savedPurpose,
                'description'=>trim($description),
                'title'=>$title??$row['title'],
                'cover_saved'=>$coverKey!==null,
                'category_id'=>$categoryId??(
                    $row['category_id']===null
                    ?null:(string)$row['category_id']
                ),
                'product_ids'=>$productIds
            ]);

        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        } finally {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }

            // Unreferenced covers are retained for safe future cleanup.
        }
    }

    public static function uploadVideoDraftAsset(
        Request $request
    ): Response {
        $source = null;
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($session['portal'] !== 'merchant'
                || $session['merchant_id'] === null) {
                return self::error('FORBIDDEN', 403);
            }
            $actor = (string)$session['user_id'];
            $merchant = (string)$session['merchant_id'];
            $authenticate = static function (
                PDO $d
            ) use ($session, $merchant): string {
                $id = self::query(
                    $d,
                    "SELECT CAST(u.id AS CHAR)
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id
                     JOIN merchant_members mm
                       ON mm.user_id=u.id
                      AND mm.merchant_id=s.merchant_id
                     JOIN roles r ON r.id=mm.role_id
                     WHERE s.token_hash=?
                       AND s.portal='merchant'
                       AND s.merchant_id=?
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND u.status=1
                       AND r.scope='merchant'
                       AND r.code='merchant-owner'
                     FOR UPDATE",
                    [$session['token_hash'], $merchant]
                )->fetchColumn();
                return $id === false ? '' : (string)$id;
            };
            $db->beginTransaction();
            $authorized = $authenticate($db) === $actor;
            $db->commit();
            if (!$authorized) {
                return self::error('FORBIDDEN', 403);
            }
            if (getenv('VALUE_VIDEO_UPLOAD_ENABLED') !== '1') {
                return self::error('MEDIA_UPLOAD_DISABLED', 503);
            }
            $limit = getenv('VALUE_VIDEO_MAX_UPLOAD_BYTES');
            if (!is_string($limit)
                || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $limit)) {
                return self::error('MEDIA_UPLOAD_DISABLED', 503);
            }
            if ($request->get() !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            $type = $request->header('content-type', '');
            if (!is_string($type)
                || !preg_match(
                    '~\Amultipart/form-data\s*;~i',
                    $type
                )) {
                return self::error('INVALID_MEDIA', 422);
            }
            $fields = $_POST;
            $keys = array_keys($fields);
            sort($keys);
            if ($keys !== ['content_sha256', 'version_id']
                && $keys !== [
                    'content_sha256','replace','version_id'
                ]) {
                return self::error('INVALID_REQUEST', 422);
            }
            $version = $fields['version_id'];
            $replace=false;

            if (array_key_exists('replace',$fields)) {
                if ($fields['replace']!=='1') {
                    return self::error(
                        'INVALID_REQUEST',422
                    );
                }

                $replace=true;
            }
            $sha = $fields['content_sha256'];
            if (!is_string($version)
                || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $version)
                || !is_string($sha)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $sha)) {
                return self::error('INVALID_REQUEST', 422);
            }
            if (array_keys($_FILES) !== ['video']) {
                return self::error('INVALID_MEDIA', 422);
            }
            $file = $_FILES['video'];
            if (!is_array($file)
                || !isset($file['error'], $file['tmp_name'], $file['size'])
                || !is_int($file['error'])
                || !is_string($file['tmp_name'])
                || !is_int($file['size'])) {
                return self::error('INVALID_MEDIA', 422);
            }
            if (in_array(
                $file['error'],
                [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE],
                true
            )) {
                return self::error('MEDIA_TOO_LARGE', 413);
            }
            if ($file['error'] !== UPLOAD_ERR_OK
                || $file['size'] < 1
                || !is_uploaded_file($file['tmp_name'])) {
                return self::error('INVALID_MEDIA', 422);
            }
            if ($file['size'] > (int)$limit) {
                return self::error('MEDIA_TOO_LARGE', 413);
            }
            $source = @fopen($file['tmp_name'], 'rb');
            if ($source === false) {
                return self::error('MEDIA_UNAVAILABLE', 503);
            }
            require_once __DIR__ . '/VideoDraftAssetService.php';
            $result = VideoDraftAssetService::ingest(
                $db,
                $actor,
                $merchant,
                $version,
                $source,
                $sha,
                $authenticate,
                $replace
            );
            return self::ok($result);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'FORBIDDEN' => self::error('FORBIDDEN', 403),
                'VERSION_NOT_FOUND' => self::error('NOT_FOUND', 404),
                'INVALID_REQUEST' => self::error('INVALID_REQUEST', 422),
                'INVALID_MEDIA' => self::error('INVALID_MEDIA', 422),
                'MEDIA_TOO_LARGE' => self::error('MEDIA_TOO_LARGE', 413),
                'CONTENT_HASH_MISMATCH' =>
                    self::error('CONTENT_HASH_MISMATCH', 409),
                'MEDIA_INTEGRITY_FAILED' =>
                    self::error('MEDIA_INTEGRITY_FAILED', 409),
                'IDEMPOTENCY_CONFLICT' =>
                    self::error('IDEMPOTENCY_CONFLICT', 409),
                'MEDIA_UPLOAD_DISABLED' =>
                    self::error('MEDIA_UPLOAD_DISABLED', 503),
                default => self::error('MEDIA_UNAVAILABLE', 503),
            };
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        } finally {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }
    public static function previewVideo(Request $request): Response
    {
        try {
            $db = self::db();
            $session = self::session($db, $request);
            if (!$session) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($session['portal'] !== 'admin'
                || $session['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $videoId = $request->get('video_id');
            if (!is_string($videoId)
                || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $videoId)) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__ . '/VideoPlaybackResponse.php';
            $authenticate = static function (PDO $d) use ($session): string {
                $actor = self::query(
                    $d,
                    "SELECT CAST(u.id AS CHAR)
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id AND u.status=1
                     JOIN user_roles ur ON ur.user_id=u.id
                     JOIN roles r ON r.id=ur.role_id
                     WHERE s.token_hash=?
                       AND s.portal='admin'
                       AND s.merchant_id IS NULL
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND r.scope='platform'
                       AND r.code='platform-admin'
                     FOR UPDATE",
                    [$session['token_hash']]
                )->fetchColumn();
                return $actor === false ? '' : (string)$actor;
            };
            $authorize = static function (array $scope) use (
                $session,
                $videoId
            ): bool {
                return ($scope['action'] ?? null)
                    === 'video_playback_content'
                    && ($scope['actor_user_id'] ?? null)
                    === (string)$session['user_id']
                    && ($scope['video_id'] ?? null) === $videoId;
            };
            $range = $request->header('range', '');
            if (!is_string($range)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return VideoPlaybackResponse::content(
                $db,
                $videoId,
                $range === '' ? null : $range,
                $authenticate,
                $authorize
            );
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'UNAUTHENTICATED' => self::error('UNAUTHENTICATED', 401),
                'FORBIDDEN' => self::error('FORBIDDEN', 403),
                'INVALID_REQUEST' => self::error('INVALID_REQUEST', 422),
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                default => self::error('MEDIA_UNAVAILABLE', 503),
            };
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
    public static function readCatalogImage(Request $request,bool $content,bool $linked=false): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) { $db->rollBack(); return self::error('FORBIDDEN',403); }
            $data=$linked?CatalogImageUpload::readLinked($db,$request->get()):CatalogImageUpload::read($db,$request->get(),$content);
            $db->commit();
            if (!$content) return self::ok($data);
            // Fixed trusted MIME and no-store, no direct static URL or URL credentials.
            return Response::create($data['bytes'],'html',200)->header([
                'Content-Type'=>$data['mime_type'],
                'Content-Length'=>(string)strlen($data['bytes']),
                'Cache-Control'=>'no-store',
                'X-Content-Type-Options'=>'nosniff',
                'Content-Disposition'=>'inline',
                'Cross-Origin-Resource-Policy'=>'same-origin'
            ]);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_IMAGE',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return $e->getMessage()==='NOT_FOUND'?self::error('NOT_FOUND',404):self::error('SERVICE_UNAVAILABLE',503);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function uploadCatalogImage(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) { $db->rollBack(); return self::error('FORBIDDEN',403); }
            $mime=(string)$request->header('content-type','');
            $length=$request->header('content-length','');
            if ($length!==''&&(!ctype_digit((string)$length)||(float)$length>CatalogImageUpload::MAX_BYTES)) {$db->rollBack();return self::error('INVALID_IMAGE',422);}
            $data=CatalogImageUpload::store($db,$actor,$request->get(),$mime,$request->getContent());
            $db->commit();
            return self::ok($data);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_IMAGE',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'MEDIA_QUOTA_EXCEEDED'=>self::error('MEDIA_QUOTA_EXCEEDED',409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }


    public static function adminPlatformBrand(Request $request,string $action): Response
    {
        try {
            $db=self::db();
            $db->beginTransaction();

            $s=self::session($db,$request);

            if(!$s){
                $db->rollBack();
                return self::error('UNAUTHENTICATED',401);
            }

            if($s['portal']!=='admin'||$s['merchant_id']!==null){
                $db->rollBack();
                return self::error('FORBIDDEN',403);
            }

            $permissions=self::permissions(
                $db,(int)$s['user_id'],'admin',null
            );

            if(!in_array('admin-products',$permissions,true)){
                $db->rollBack();
                return self::error('FORBIDDEN',403);
            }

            require_once __DIR__.'/PlatformCatalogBrand.php';

            if($action==='list'){
                $data=PlatformCatalogBrand::listing(
                    $db,$request->get()
                );
            }else{
                if($request->get()!==[])
                    throw new \InvalidArgumentException('INVALID_REQUEST');

                $body=json_decode(
                    $request->getContent(),
                    true,32,JSON_THROW_ON_ERROR
                );

                if(!is_array($body))
                    throw new \InvalidArgumentException('INVALID_REQUEST');

                $data=match($action){
                    'save'=>PlatformCatalogBrand::save($db,$body,false),
                    'update'=>PlatformCatalogBrand::save($db,$body,true),
                    'status'=>PlatformCatalogBrand::status($db,$body),
                    default=>throw new \InvalidArgumentException('INVALID_REQUEST')
                };
            }

            $db->commit();
            return self::ok($data);

        }catch(\InvalidArgumentException|\JsonException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('INVALID_REQUEST',422);

        }catch(\DomainException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();

            return match($e->getMessage()){
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'BRAND_NAME_CONFLICT'=>self::error('BRAND_NAME_CONFLICT',409),
                'BRAND_IN_USE'=>self::error('BRAND_IN_USE',409),
                'MEDIA_NOT_AVAILABLE'=>self::error('MEDIA_NOT_AVAILABLE',422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };

        }catch(\PDOException $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();

            if(($e->errorInfo[1]??null)===1062)
                return self::error('BRAND_NAME_CONFLICT',409);

            return self::error('SERVICE_UNAVAILABLE',503);

        }catch(\Throwable $e){
            if(isset($db)&&$db->inTransaction())$db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function uploadPlatformCategoryImage(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) {$db->rollBack();return self::error('FORBIDDEN',403);}
            if ($request->get()!==[]) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
            $mime=strtolower(trim(explode(';',(string)$request->header('content-type',''),2)[0]));
            $length=$request->header('content-length','');
            if ($length!==''&&(!ctype_digit((string)$length)||(float)$length>CatalogImageUpload::MAX_BYTES)) {$db->rollBack();return self::error('IMAGE_INPUT_SIZE',422);}
            require_once __DIR__.'/CatalogImageUpload.php';
            $data=CatalogImageUpload::storePlatform($db,(string)$s['user_id'],$mime,$request->getContent());
            $db->commit();
            return self::ok($data);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $allowed=['IMAGE_INPUT_SIZE','IMAGE_UNSUPPORTED_TYPE','IMAGE_MIME_MISMATCH','IMAGE_DIMENSIONS','IMAGE_DECODE_FAILED','IMAGE_ENCODE_FAILED'];
            return self::error(in_array($code,$allowed,true)?$code:'INVALID_IMAGE',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'MEDIA_QUOTA_EXCEEDED'=>self::error('MEDIA_QUOTA_EXCEEDED',409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function readPlatformCategoryImage(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/CatalogImageUpload.php';
            if ($request->get()===['library'=>'1']) {
                $data=CatalogImageUpload::listPlatformAssets($db);
                $db->commit();
                return self::ok($data);
            }
            $data=CatalogImageUpload::readPlatform($db,$request->get());
            $db->commit();
            return Response::create($data['bytes'],'html',200)->header([
                'Content-Type'=>$data['mime_type'],
                'Content-Length'=>(string)strlen($data['bytes']),
                'Cache-Control'=>'no-store',
                'X-Content-Type-Options'=>'nosniff',
                'Content-Disposition'=>'inline',
                'Cross-Origin-Resource-Policy'=>'same-origin'
            ]);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_IMAGE',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return $e->getMessage()==='NOT_FOUND'?self::error('NOT_FOUND',404):self::error('SERVICE_UNAVAILABLE',503);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Read-only preparation of a publication request. Not an approval issuer
    // and not an execution endpoint. Hold the active admin session/role lock
    // for the same transaction as the latest draft and catalog scope.
    public static function executeCatalogPublication(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin'||$s['merchant_id']!==null||!self::permitted($db,(int)$s['user_id'],'admin',null)) return self::error('FORBIDDEN',403);
            if (!CatalogPublicationExecute::enabled()) return self::error('PUBLICATION_DISABLED',503);
            if ($request->get()!==[]) return self::error('INVALID_REQUEST',422);
            $result=CatalogPublicationExecute::execute($db,(string)$s['user_id'],$s['token_hash'],$request->getContent());
            return self::ok($result);
        } catch (\InvalidArgumentException|\JsonException $e) {
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            $status=match($code) {
                'UNAUTHENTICATED'=>401,'FORBIDDEN'=>403,'NOT_FOUND'=>404,
                'INVALID_REQUEST','INVALID_CATEGORY'=>422,
                'PUBLICATION_APPROVAL_REQUIRED','VERSION_CONFLICT','PUBLICATION_SCOPE_CONFLICT','IDEMPOTENCY_CONFLICT','CATALOG_ALREADY_CREATED','PUBLICATION_SKU_SCOPE_UNSUPPORTED','PUBLICATION_OPTION_SCOPE_UNSUPPORTED','PUBLICATION_PARAMETER_REMOVAL_UNSUPPORTED','PUBLICATION_DRAFT_INCOMPATIBLE','MEDIA_DRAFT_INCOMPATIBLE','MEDIA_NOT_AVAILABLE','PREFILL_INCOMPLETE','SKU_CODE_CONFLICT','SPU_CODE_CONFLICT'=>409,
                default=>503
            };
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function catalogPublicationPreflight(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $result=CatalogPublicationPreflight::inspect($db,$request->get());
            $db->commit();
            return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $status=match($code) {
                'NOT_FOUND'=>404,
                'INVALID_REQUEST','INVALID_CATEGORY'=>422,
                'VERSION_CONFLICT','PUBLICATION_DRAFT_INCOMPATIBLE','PUBLICATION_SKU_SCOPE_UNSUPPORTED','PREFILL_INCOMPLETE','MEDIA_NOT_AVAILABLE','SPU_CODE_CONFLICT','SKU_CODE_CONFLICT','CATALOG_ALREADY_CREATED'=>409,
                default=>503
            };
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Candidate transport only. Owner membership is rechecked under locks;
    // no grants to staff, platform sessions, or publication/approval endpoints.
    public static function merchantCatalogDraft(Request $request,string $action): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='merchant'||$s['merchant_id']===null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN merchant_members mm ON mm.user_id=u.id AND mm.merchant_id=s.merchant_id JOIN roles r ON r.id=mm.role_id AND r.scope='merchant' AND r.code='merchant-owner' JOIN merchants m ON m.id=mm.merchant_id AND m.status=1 WHERE s.token_hash=? AND s.portal='merchant' AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::draftsEnabled()) {$db->rollBack();return self::error('MERCHANT_DRAFTS_DISABLED',503);}
            $merchant=(string)$s['merchant_id'];
            if ($action==='save') {
                if ($request->get()!==[]) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
                self::query($db,'SELECT id FROM merchant_catalog_drafts LIMIT 0');
                $input=CatalogDraftInput::parse($request->getContent());
                $result=CatalogDraftService::save($db,$actor,$input,$merchant);
            } else {
                $result=CatalogDraftRead::read($db,$action,$request->get(),$merchant);
            }
            $db->commit();return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $status=match($code) {
                'NOT_FOUND'=>404,'INVALID_CATEGORY'=>422,
                'IDEMPOTENCY_CONFLICT','VERSION_CONFLICT','DRAFT_EXISTS','SKU_CODE_CONFLICT','ATTRIBUTES_REQUIRED','SPU_CODE_CONFLICT','SPECIFICATIONS_REQUIRED','PREFILL_INCOMPLETE','MEDIA_NOT_AVAILABLE','MEDIA_REQUIRED','SHIPPING_REQUIRED'=>409,
                default=>503
            };
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Merchant shop categories for the current owner. Does not publish products.
    public static function merchantCatalogCategory(Request $request,string $action): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='merchant'||$s['merchant_id']===null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN merchant_members mm ON mm.user_id=u.id AND mm.merchant_id=s.merchant_id JOIN roles r ON r.id=mm.role_id AND r.scope='merchant' AND r.code='merchant-owner' JOIN merchants m ON m.id=mm.merchant_id AND m.status=1 WHERE s.token_hash=? AND s.portal='merchant' AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/MerchantCategoryOps.php';
            $merchant=(string)$s['merchant_id'];
            if ($action==='save') {
                $db->rollBack();
                return self::error('CATEGORY_ADMIN_ONLY',403);
            }
            if ($request->get()!==[]) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
            $result=MerchantCategoryOps::list($db,$merchant);
            $db->commit();return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $status=match($code) {'NOT_FOUND'=>404,'CATEGORY_NAME_CONFLICT','CATEGORY_LIMIT'=>409,default=>503};
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Platform admin maintains categories. Merchants only select existing options.

    // VE_VIDEO_CATEGORY_MANAGEMENT
    public static function videoCategoryManagement(
        Request $request,string $action
    ): Response {
        try {
            $db=self::db();
            $db->beginTransaction();

            $session=self::session($db,$request);

            if (!$session) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED',401);
            }

            $merchant=$action==='merchant-list';

            if ($merchant) {
                if ($session['portal']!=='merchant'
                    || $session['merchant_id']===null) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }

                $permissions=self::permissions(
                    $db,(int)$session['user_id'],
                    'merchant',(int)$session['merchant_id']
                );

                if (!in_array(
                    'merchant-video-versions',$permissions,true
                )) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }
            } else {
                if ($session['portal']!=='admin'
                    || $session['merchant_id']!==null) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }

                $permissions=self::permissions(
                    $db,(int)$session['user_id'],'admin',null
                );

                if (!in_array(
                    'admin-video-content',$permissions,true
                )) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }
            }

            $write=in_array(
                $action,['save','delete','recommend'],true
            );

            if ($action!=='recommendation-list'
                && $request->get()!==[]) {
                throw new \InvalidArgumentException('INVALID_REQUEST');
            }

            if ($write) {
                // 暂时沿用现有视频审核发布的管理员写入门禁。
                $actor=self::query(
                    $db,
                    "SELECT CAST(u.id AS CHAR)
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id
                     JOIN user_roles ur ON ur.user_id=u.id
                     JOIN roles r ON r.id=ur.role_id
                     WHERE s.token_hash=?
                       AND s.portal='admin'
                       AND s.merchant_id IS NULL
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND u.status=1
                       AND r.scope='platform'
                       AND r.code='platform-admin'
                     FOR UPDATE",
                    [$session['token_hash']]
                )->fetchColumn();

                if ($actor===false
                    || (string)$actor!==(string)$session['user_id']) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }

                $type=$request->header('content-type','');

                if (!is_string($type)
                    || !preg_match(
                        '~\Aapplication/json(?:\s*;.*)?\z~iD',
                        $type
                    )) {
                    throw new \InvalidArgumentException('INVALID_REQUEST');
                }
            }

            require_once __DIR__.'/VideoCategoryOps.php';

            $result=match($action) {
                'admin-list'=>VideoCategoryOps::listing($db),
                'recommendation-list'=>
                    VideoCategoryOps::recommendationList(
                        $db,$request->get()
                    ),
                'merchant-list'=>VideoCategoryOps::listing($db,true),
                'save'=>VideoCategoryOps::save(
                    $db,$request->getContent()
                ),
                'delete'=>VideoCategoryOps::remove(
                    $db,$request->getContent()
                ),
                'recommend'=>VideoCategoryOps::recommend(
                    $db,(string)$session['user_id'],
                    $request->getContent()
                ),
                default=>throw new \InvalidArgumentException(
                    'INVALID_REQUEST'
                )
            };

            $db->commit();
            return self::ok($result);

        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();

            $code=$e->getMessage();

            $status=match($code) {
                'NOT_FOUND'=>404,
                'CATEGORY_IN_USE',
                'CATEGORY_NAME_CONFLICT',
                'VIDEO_NOT_PUBLISHED'=>409,
                default=>503
            };

            return self::error(
                $status===503?'SERVICE_UNAVAILABLE':$code,
                $status
            );

        } catch (\PDOException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();

            $driverCode=(int)($e->errorInfo[1]??0);

            if ($driverCode===1062) {
                return self::error('CATEGORY_NAME_CONFLICT',409);
            }

            if ($driverCode===1451) {
                return self::error('CATEGORY_IN_USE',409);
            }

            return self::error('SERVICE_UNAVAILABLE',503);

        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function adminCatalogCategory(Request $request,string $action): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/AdminCatalogCategoryOps.php';
            $query=$request->get();
            $write=in_array($action,['platform-save','platform-update','platform-delete','shop-save','shop-update','shop-delete'],true);
            if ($write) {
                if ($query!==[]) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
            } elseif ($action==='shop-list') {
                if (array_diff(array_keys($query),['merchant_public_id'])!==[]||!isset($query['merchant_public_id'])) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
            } elseif ($action==='platform-detail') {
                if (array_diff(array_keys($query),['id'])!==[]||!isset($query['id'])) {$db->rollBack();return self::error('INVALID_REQUEST',422);}
            } elseif ($query!==[]) {
                $db->rollBack();return self::error('INVALID_REQUEST',422);
            }
            $result=match($action) {
                'platform-list'=>AdminCatalogCategoryOps::listPlatform($db),
                'platform-detail'=>AdminCatalogCategoryOps::detailPlatform($db,$query['id']??null),
                'platform-save'=>AdminCatalogCategoryOps::savePlatform($db,$request->getContent()),
                'platform-update'=>AdminCatalogCategoryOps::updatePlatform($db,$request->getContent()),
                'platform-delete'=>AdminCatalogCategoryOps::deletePlatform($db,$request->getContent()),
                'merchants'=>AdminCatalogCategoryOps::listMerchants($db),
                'shop-list'=>AdminCatalogCategoryOps::listShop($db,$query['merchant_public_id']??null),
                'shop-save'=>AdminCatalogCategoryOps::saveShop($db,$request->getContent()),
                'shop-update'=>AdminCatalogCategoryOps::updateShop($db,$request->getContent()),
                'shop-delete'=>AdminCatalogCategoryOps::deleteShop($db,$request->getContent()),
                default=>throw new \InvalidArgumentException('action'),
            };
            $db->commit();return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $status=match($code) {'NOT_FOUND'=>404,'CATEGORY_NAME_CONFLICT','CATEGORY_LIMIT','CATEGORY_IN_USE','CATEGORY_HAS_CHILDREN','CATEGORY_DEPTH'=>409,default=>503};
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Independent merchant image candidate. Session and ownership are server-derived.
    // Same tenant registry as catalog drafts; no public static URL, delete or publication.
    public static function merchantCatalogImage(Request $request,string $action): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='merchant'||$s['merchant_id']===null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN merchant_members mm ON mm.user_id=u.id AND mm.merchant_id=s.merchant_id JOIN roles r ON r.id=mm.role_id AND r.scope='merchant' AND r.code='merchant-owner' JOIN merchants m ON m.id=mm.merchant_id AND m.status=1 WHERE s.token_hash=? AND s.portal='merchant' AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::imagesEnabled()) {$db->rollBack();return self::error('MERCHANT_IMAGES_DISABLED',503);}
            $merchant=(string)$s['merchant_id'];
            $public=self::query($db,'SELECT public_id FROM merchants WHERE id=? AND status=1',[$merchant])->fetchColumn();
            if (!is_string($public)) throw new \DomainException('NOT_FOUND');
            $query=$request->get();
            if ($action==='upload'||$action==='list') {
                if ($query!==[]) throw new \InvalidArgumentException('INVALID_IMAGE');
            } elseif ($action==='content') {
                if (array_diff(array_keys($query),['object_key','product_id'])!==[]||!isset($query['object_key'])||!is_string($query['object_key'])) throw new \InvalidArgumentException('INVALID_IMAGE');
            } else throw new \InvalidArgumentException('INVALID_IMAGE');
            $query=['merchant_public_id'=>$public]+$query;
            if ($action==='upload') {
                $mime=(string)$request->header('content-type','');
                $length=$request->header('content-length','');
                if ($length!==''&&(!ctype_digit((string)$length)||(float)$length>CatalogImageUpload::MAX_BYTES)) throw new \InvalidArgumentException('INVALID_IMAGE');
                $data=CatalogImageUpload::store($db,(string)$actor,$query,$mime,$request->getContent(),$merchant);
            } else $data=CatalogImageUpload::read($db,$query,$action==='content');
            $db->commit();
            if ($action!=='content') return self::ok($data);
            return Response::create($data['bytes'],'html',200)->header([
                'Content-Type'=>$data['mime_type'],
                'Content-Length'=>(string)strlen($data['bytes']),
                'Cache-Control'=>'no-store',
                'X-Content-Type-Options'=>'nosniff',
                'Content-Disposition'=>'inline',
                'Cross-Origin-Resource-Policy'=>'same-origin'
            ]);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_IMAGE',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'MEDIA_QUOTA_EXCEEDED'=>self::error('MEDIA_QUOTA_EXCEEDED',409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    // Review intake candidate only; no decision, receipt or catalog write.
    public static function merchantCatalogReview(Request $request,string $portal,string $action): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!==$portal||($portal==='merchant'&&$s['merchant_id']===null)||($portal==='admin'&&$s['merchant_id']!==null)) {$db->rollBack();return self::error('FORBIDDEN',403);}
            if ($portal==='merchant') {
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN merchant_members mm ON mm.user_id=u.id AND mm.merchant_id=s.merchant_id JOIN roles r ON r.id=mm.role_id AND r.scope='merchant' AND r.code='merchant-owner' JOIN merchants m ON m.id=mm.merchant_id AND m.status=1 WHERE s.token_hash=? AND s.portal='merchant' AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            } else {
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            }
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::reviewsEnabled()) {$db->rollBack();return self::error('MERCHANT_REVIEWS_DISABLED',503);}
            $merchant=$portal==='merchant'?(string)$s['merchant_id']:null;
            if ($action==='submit') {
                if ($merchant===null||$request->get()!==[]) throw new \InvalidArgumentException('INVALID_REQUEST');
                $data=MerchantCatalogReviewCandidate::submit($db,$merchant,(string)$actor,$request->getContent());
            } else $data=MerchantCatalogReviewCandidate::read($db,$request->get(),$merchant,$action==='detail');
            $db->commit();return self::ok($data);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'VERSION_CONFLICT','IDEMPOTENCY_CONFLICT','REVIEW_CANDIDATE_EXISTS'=>self::error($e->getMessage(),409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function saveCatalogDraft(Request $request): Response
    {
        try {
            $db=self::db();
            $db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) { $db->rollBack(); return self::error('UNAUTHENTICATED',401); }
            if ($s['portal']!=='admin' || $s['merchant_id']!==null) { $db->rollBack(); return self::error('FORBIDDEN',403); }
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) { $db->rollBack(); return self::error('FORBIDDEN',403); }
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) { $db->rollBack(); return self::error('INVALID_REQUEST',422); }
            self::query($db,'SELECT id FROM catalog_product_drafts LIMIT 0');
            $input=CatalogDraftInput::parse($request->getContent());
            $result=CatalogDraftService::save($db,$actor,$input);
            $db->commit();
            return self::ok($result);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            $status=match($code) {
                'NOT_FOUND'=>404,
                'INVALID_CATEGORY'=>422,
                'IDEMPOTENCY_CONFLICT','VERSION_CONFLICT','DRAFT_EXISTS','SKU_CODE_CONFLICT','ATTRIBUTES_REQUIRED','SPU_CODE_CONFLICT','SPECIFICATIONS_REQUIRED','PREFILL_INCOMPLETE','MEDIA_NOT_AVAILABLE','MEDIA_REQUIRED','SHIPPING_REQUIRED','CATALOG_ALREADY_CREATED'=>409,
                default=>503
            };
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Merchant-owner review of a submitted refund request. No channel refund or inventory change. */
    public static function reviewRefund(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='merchant' || $s['merchant_id']===null) return self::error('FORBIDDEN',403);
            $merchant=(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],'merchant',$merchant);
            if (!in_array('merchant-refund-requests',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['order_public_id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$body['order_public_id'])
                || !is_string($body['refund_id']??null) || !preg_match('/^[1-9][0-9]{0,19}$/D',$body['refund_id'])
                || !is_string($body['decision']??null) || !in_array($body['decision'],['approved','rejected'],true)
                || !is_string($body['reason_code']??null) || !preg_match('/^[a-z0-9_-]{1,64}$/D',$body['reason_code'])) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/OrderRefundIntake.php';
            $actor=(int)$s['user_id'];
            $tokenHash=$s['token_hash'];
            $auth=static function(PDO $d) use ($tokenHash,$merchant,$actor): string {
                $stmt=$d->prepare('SELECT user_id FROM auth_sessions WHERE token_hash=? AND portal=? AND merchant_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
                $stmt->execute([$tokenHash,'merchant',$merchant]);
                $ok=$stmt->fetchColumn();
                return $ok!==false&&(int)$ok===$actor?(string)$actor:'';
            };
            $authorize=static function(array $scope) use ($merchant,$actor,$body): bool {
                return ($scope['action']??null)==='refund_request_review'
                    && ($scope['merchant_id']??null)===(string)$merchant
                    && ($scope['actor_user_id']??null)===(string)$actor
                    && ($scope['refund_id']??null)===$body['refund_id']
                    && ($scope['decision']??null)===$body['decision'];
            };
            $result=OrderRefundIntake::review($db,$merchant,$actor,$body['order_public_id'],$body['refund_id'],$body['decision'],$body['reason_code'],$auth,$authorize);
            return self::ok($result);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            return match($code) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'REFUND_NOT_FOUND','ORDER_NOT_FOUND'=>self::error('NOT_FOUND',404),
                'REFUND_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                'INVALID_REVIEW','INVALID_STATE','INVALID_ACCOUNT','INVALID_MERCHANT','PAYMENT_NOT_VERIFIED','REVIEW_CONFLICT','REFUND_ITEMS_MISMATCH','EMPTY_ORDER'=>self::error($code,422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Merchant-owner whole-order express ship. No carrier API or invented delivery verification. */
    public static function shipOrder(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='merchant' || $s['merchant_id']===null) return self::error('FORBIDDEN',403);
            $merchant=(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],'merchant',$merchant);
            if (!in_array('merchant-shipments',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['order_public_id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$body['order_public_id'])
                || !is_string($body['shipment_key']??null) || !preg_match('/^[a-z0-9_-]{1,60}$/D',$body['shipment_key'])
                || !is_string($body['carrier_code']??null) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$body['carrier_code'])
                || !is_string($body['tracking_number']??null) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$body['tracking_number'])) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/OrderFulfillmentService.php';
            $actor=(int)$s['user_id'];
            $tokenHash=$s['token_hash'];
            $auth=static function(PDO $d) use ($tokenHash,$merchant,$actor): string {
                $stmt=$d->prepare('SELECT user_id FROM auth_sessions WHERE token_hash=? AND portal=? AND merchant_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
                $stmt->execute([$tokenHash,'merchant',$merchant]);
                $ok=$stmt->fetchColumn();
                return $ok!==false&&(int)$ok===$actor?(string)$actor:'';
            };
            $authorize=static function(array $scope) use ($merchant,$actor,$body): bool {
                return ($scope['action']??null)==='ship'
                    && ($scope['merchant_id']??null)===(string)$merchant
                    && ($scope['actor_user_id']??null)===(string)$actor
                    && ($scope['order_public_id']??null)===$body['order_public_id']
                    && ($scope['shipment_key']??null)===$body['shipment_key']
                    && ($scope['carrier_code']??null)===$body['carrier_code']
                    && ($scope['tracking_number']??null)===$body['tracking_number'];
            };
            $result=OrderFulfillmentService::ship($db,$merchant,$actor,$body['order_public_id'],$body['shipment_key'],$body['carrier_code'],$body['tracking_number'],$auth,$authorize);
            return self::ok($result);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            return match($code) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'ORDER_NOT_FOUND'=>self::error('NOT_FOUND',404),
                'FULFILLMENT_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                'INVALID_SHIPMENT','INVALID_STATE','INVALID_ACCOUNT','INVALID_MERCHANT','PAYMENT_NOT_VERIFIED','DELIVERY_REQUIRED','SHIPMENT_CONFLICT','EMPTY_ORDER','INVALID_ORDER_ITEM'=>self::error($code,422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Platform enable/disable provider record. No commission or settlement. */
    public static function setProviderStatus(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin' || $s['merchant_id']!==null) return self::error('FORBIDDEN',403);
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-providers',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['provider_id']??null) || !preg_match('/^[1-9][0-9]{0,19}$/D',$body['provider_id'])
                || !array_key_exists('status',$body) || !in_array($body['status'],[0,1,'0','1'],true)
                || !is_string($body['reason_code']??null) || !preg_match('/^[a-z0-9_-]{1,64}$/D',$body['reason_code'])) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/ProviderOps.php';
            $actor=(int)$s['user_id'];
            $tokenHash=$s['token_hash'];
            $status=(int)$body['status'];
            $auth=static function(PDO $d) use ($tokenHash,$actor): string {
                $stmt=$d->prepare('SELECT user_id FROM auth_sessions WHERE token_hash=? AND portal=? AND merchant_id IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
                $stmt->execute([$tokenHash,'admin']);
                $ok=$stmt->fetchColumn();
                return $ok!==false&&(int)$ok===$actor?(string)$actor:'';
            };
            $authorize=static function(array $scope) use ($actor,$body,$status): bool {
                return ($scope['action']??null)==='provider_status_set'
                    && ($scope['actor_user_id']??null)===(string)$actor
                    && ($scope['provider_id']??null)===$body['provider_id']
                    && ($scope['status']??null)===$status
                    && ($scope['reason_code']??null)===$body['reason_code'];
            };
            $result=ProviderOps::setStatus($db,$actor,$body['provider_id'],$status,$body['reason_code'],$auth,$authorize);
            return self::ok($result);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            return match($code) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'PROVIDER_OPS_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                'INVALID_STATUS','INVALID_ACCOUNT','STATUS_CONFLICT'=>self::error($code,422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Platform admin review of merchant onboarding. No settlement or fund movement. */
    public static function reviewMerchantOnboarding(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin' || $s['merchant_id']!==null) return self::error('FORBIDDEN',403);
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-merchant-onboarding-requests',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['request_id']??null) || !preg_match('/^[1-9][0-9]{0,19}$/D',$body['request_id'])
                || !is_string($body['decision']??null) || !in_array($body['decision'],['approved','rejected'],true)
                || !is_string($body['reason_code']??null) || !preg_match('/^[a-z0-9_-]{1,64}$/D',$body['reason_code'])) {
                return self::error('INVALID_REQUEST',422);
            }
            $reasonText=$body['review_reason']??null;
            if ($reasonText!==null && (!is_string($reasonText) || strlen($reasonText)<1 || strlen($reasonText)>500)) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/MerchantOnboardingOps.php';
            if (!MerchantOnboardingOps::available($db)) return self::error('SERVICE_UNAVAILABLE',503);
            $actor=(int)$s['user_id'];
            $tokenHash=$s['token_hash'];
            $auth=static function(PDO $d) use ($tokenHash,$actor): string {
                $stmt=$d->prepare('SELECT user_id FROM auth_sessions WHERE token_hash=? AND portal=? AND merchant_id IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
                $stmt->execute([$tokenHash,'admin']);
                $ok=$stmt->fetchColumn();
                return $ok!==false&&(int)$ok===$actor?(string)$actor:'';
            };
            $authorize=static function(array $scope) use ($actor,$body): bool {
                return ($scope['action']??null)==='merchant_onboarding_review'
                    && ($scope['actor_user_id']??null)===(string)$actor
                    && ($scope['request_id']??null)===$body['request_id']
                    && ($scope['decision']??null)===$body['decision']
                    && ($scope['reason_code']??null)===$body['reason_code'];
            };
            $result=MerchantOnboardingOps::review($db,$actor,$body['request_id'],$body['decision'],$body['reason_code'],$reasonText,$auth,$authorize);
            return self::ok($result);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            return match($code) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'ONBOARDING_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                'INVALID_REVIEW','INVALID_ACCOUNT','REVIEW_CONFLICT'=>self::error($code,422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Merchant-owner submits a draft onboarding request. */
    public static function submitMerchantOnboarding(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='merchant' || $s['merchant_id']===null) return self::error('FORBIDDEN',403);
            $merchant=(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],'merchant',$merchant);
            if (!in_array('merchant-onboarding-requests',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['request_id']??null) || !preg_match('/^[1-9][0-9]{0,19}$/D',$body['request_id'])
                || !is_string($body['idempotency_key']??null) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$body['idempotency_key'])) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/MerchantOnboardingOps.php';
            if (!MerchantOnboardingOps::available($db)) return self::error('SERVICE_UNAVAILABLE',503);
            $actor=(int)$s['user_id'];
            $tokenHash=$s['token_hash'];
            $auth=static function(PDO $d) use ($tokenHash,$merchant,$actor): string {
                $stmt=$d->prepare('SELECT user_id FROM auth_sessions WHERE token_hash=? AND portal=? AND merchant_id=? AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
                $stmt->execute([$tokenHash,'merchant',$merchant]);
                $ok=$stmt->fetchColumn();
                return $ok!==false&&(int)$ok===$actor?(string)$actor:'';
            };
            $authorize=static function(array $scope) use ($merchant,$actor,$body): bool {
                return ($scope['action']??null)==='merchant_onboarding_submit'
                    && ($scope['merchant_id']??null)===(string)$merchant
                    && ($scope['actor_user_id']??null)===(string)$actor
                    && ($scope['request_id']??null)===$body['request_id']
                    && ($scope['idempotency_key']??null)===$body['idempotency_key'];
            };
            $result=MerchantOnboardingOps::submit($db,$merchant,$actor,$body['request_id'],$body['idempotency_key'],$auth,$authorize);
            return self::ok($result);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            return match($code) {
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'ONBOARDING_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                'INVALID_SUBMIT','INVALID_STATE','INVALID_ACCOUNT','INVALID_MERCHANT','ALREADY_SUBMITTED','IDEMPOTENCY_CONFLICT'=>self::error($code,422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Read formal product status gates. Does not lift SALE_NOT_READY or invent stock. */
    public static function inspectCatalogProductStatus(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin' || $s['merchant_id']!==null) return self::error('FORBIDDEN',403);
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $productId=$request->get('product_id');
            if (!is_string($productId) || !preg_match('/^[1-9][0-9]{0,19}$/D',$productId) || (strlen($productId)===20 && strcmp($productId,'18446744073709551615')>0)) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/CatalogProductStatus.php';
            $db->beginTransaction();
            try {
                $merchant=self::query($db,'SELECT CAST(merchant_id AS CHAR) FROM products WHERE id=CAST(? AS UNSIGNED) FOR UPDATE',[$productId])->fetchColumn();
                if ($merchant===false) {
                    $db->rollBack();
                    return self::error('NOT_FOUND',404);
                }
                $state=CatalogProductStatus::inspect($db,(string)$merchant,$productId);
                $db->commit();
                return self::ok(CatalogProductStatus::project($state,(string)$merchant,$productId));
            } catch (\DomainException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $code=$e->getMessage();
                return match($code) {
                    'NOT_FOUND'=>self::error('NOT_FOUND',404),
                    'INVALID_REQUEST','PREFILL_INCOMPLETE','INVALID_CATEGORY'=>self::error($code,422),
                    default=>self::error('SERVICE_UNAVAILABLE',503)
                };
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /**
     * Platform formal approve / publish / unpublish.
     * Keeps CatalogProductStatus gates: approve does not publish; publish requires stock.
     */
    public static function transitionCatalogProductStatus(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin' || $s['merchant_id']!==null) return self::error('FORBIDDEN',403);
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) return self::error('FORBIDDEN',403);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['product_id']??null) || !preg_match('/^[1-9][0-9]{0,19}$/D',$body['product_id']) || (strlen($body['product_id'])===20 && strcmp($body['product_id'],'18446744073709551615')>0)
                || !is_string($body['action']??null) || !in_array($body['action'],['approve','publish','unpublish'],true)
                || !is_string($body['expected_fingerprint']??null) || !preg_match('/\A[0-9a-f]{64}\z/D',$body['expected_fingerprint'])
                || !is_string($body['request_key']??null) || !preg_match('/\A[0-9a-f]{32}\z/D',$body['request_key'])) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/CatalogProductStatus.php';
            $productId=$body['product_id'];
            $action=$body['action'];
            $expected=$body['expected_fingerprint'];
            $key=$body['request_key'];
            $db->beginTransaction();
            try {
                $merchant=self::query($db,'SELECT CAST(merchant_id AS CHAR) FROM products WHERE id=CAST(? AS UNSIGNED) FOR UPDATE',[$productId])->fetchColumn();
                if ($merchant===false) {
                    $db->rollBack();
                    return self::error('NOT_FOUND',404);
                }
                $merchant=(string)$merchant;
                $authorize=static function(array $context) use ($s,$merchant,$productId,$action,$expected,$key): bool {
                    return ($context['actor_user_id']??null)===(string)$s['user_id']
                        && ($context['merchant_id']??null)===$merchant
                        && ($context['product_id']??null)===$productId
                        && ($context['action']??null)===$action
                        && ($context['fingerprint']??null)===$expected
                        && ($context['request_key']??null)===$key;
                };
                $result=CatalogProductStatus::transition($db,$s['token_hash'],$merchant,$productId,$action,$expected,$key,$authorize);
                $db->commit();
                return self::ok([
                    'action'=>$result['action'],
                    'before'=>CatalogProductStatus::project($result['before'],$merchant,$productId),
                    'after'=>CatalogProductStatus::project($result['after'],$merchant,$productId),
                ]);
            } catch (\DomainException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $code=$e->getMessage();
                return match($code) {
                    'FORBIDDEN'=>self::error('FORBIDDEN',403),
                    'NOT_FOUND'=>self::error('NOT_FOUND',404),
                    'STATUS_TRANSITION_DISABLED'=>self::error('SERVICE_UNAVAILABLE',503),
                    'VERSION_CONFLICT','IDEMPOTENCY_CONFLICT'=>self::error($code,409),
                    'INVALID_REQUEST','STATUS_CONFLICT','SALE_NOT_READY','PREFILL_INCOMPLETE','INVALID_CATEGORY'=>self::error($code,422),
                    default=>self::error('SERVICE_UNAVAILABLE',503)
                };
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Platform audit-only catalog review decision. publication_allowed always false. */
    public static function decideMerchantCatalogReview(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            $actor=self::query($db,"SELECT CAST(u.id AS CHAR) FROM auth_sessions s JOIN users u ON u.id=s.user_id AND u.status=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.scope='platform' AND r.code='platform-admin' WHERE s.token_hash=? AND s.portal='admin' AND s.merchant_id IS NULL AND s.revoked_at IS NULL AND s.expires_at>UTC_TIMESTAMP() FOR UPDATE",[$s['token_hash']])->fetchColumn();
            if ($actor===false) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::reviewsEnabled()) {$db->rollBack();return self::error('MERCHANT_REVIEWS_DISABLED',503);}
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)
                || !is_string($body['merchant_id']??null)
                || !is_string($body['candidate_id']??null)
                || !is_string($body['revision']??null)
                || !is_string($body['decision']??null) || !in_array($body['decision'],['accept_candidate','reject_candidate'],true)
                || !is_string($body['idempotency_key']??null) || !preg_match('/\A[0-9a-f]{32}\z/D',$body['idempotency_key'])) {
                $db->rollBack();return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/MerchantCatalogReviewDecision.php';
            $policy=static fn(array $v):bool=>$v['actor_user_id']===(string)$actor
                && $v['merchant_id']===$body['merchant_id']
                && $v['candidate_id']===$body['candidate_id']
                && $v['decision']===$body['decision'];
            $data=MerchantCatalogReviewDecision::record($db,$s['token_hash'],$body['merchant_id'],$body['candidate_id'],$body['revision'],$body['decision'],$body['idempotency_key'],$policy);
            $db->commit();
            return self::ok($data);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'VERSION_CONFLICT','REVIEW_DECISION_CONFLICT','REVIEW_DISABLED'=>self::error($e->getMessage(),$e->getMessage()==='REVIEW_DISABLED'?503:409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function transferMerchantCatalogReview(Request $request): Response
    {
        try {
            $db=self::db();$db->beginTransaction();
            $s=self::session($db,$request);
            if (!$s) {$db->rollBack();return self::error('UNAUTHENTICATED',401);}
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) {$db->rollBack();return self::error('FORBIDDEN',403);}
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::reviewsEnabled()) {$db->rollBack();return self::error('MERCHANT_REVIEWS_DISABLED',503);}
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)||!is_string($body['merchant_id']??null)||!is_string($body['candidate_id']??null)||!is_string($body['revision']??null)) {
                $db->rollBack();return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/LocalCatalogOps.php';
            $data=LocalCatalogOps::transfer($db,$s['token_hash'],$body['merchant_id'],$body['candidate_id'],$body['revision']);
            $db->commit();
            return self::ok($data);
        } catch (\InvalidArgumentException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            $code=$e->getMessage();
            return match($code) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'FORBIDDEN'=>self::error('FORBIDDEN',403),
                'VERSION_CONFLICT','REVIEW_REQUIRED','TRANSFER_CONFLICT','TRANSFER_SCOPE_CONFLICT','TRANSFER_PAYLOAD_CONFLICT','TRANSFER_EDIT_UNSUPPORTED'=>self::error($code,409),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            if (isset($db)&&$db->inTransaction()) $db->rollBack();
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function createCatalogFromReviewedDraft(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin'||$s['merchant_id']!==null||!self::permitted($db,(int)$s['user_id'],'admin',null)) return self::error('FORBIDDEN',403);
            require_once __DIR__.'/LocalMerchantOps.php';
            if (!LocalMerchantOps::enabled() && !CatalogPublicationExecute::enabled()) return self::error('PUBLICATION_DISABLED',503);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)||!is_string($body['merchant_public_id']??null)||!is_string($body['draft_id']??null)||!is_string($body['revision']??null)) {
                return self::error('INVALID_REQUEST',422);
            }
            require_once __DIR__.'/LocalCatalogOps.php';
            $data=LocalCatalogOps::createFromDraft($db,(string)$s['user_id'],$s['token_hash'],$body['merchant_public_id'],$body['draft_id'],$body['revision']);
            return self::ok($data);
        } catch (\InvalidArgumentException|\JsonException $e) {
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            $code=$e->getMessage();
            $status=match($code) {
                'UNAUTHENTICATED'=>401,'FORBIDDEN'=>403,'NOT_FOUND'=>404,
                'INVALID_REQUEST','INVALID_CATEGORY'=>422,
                'PUBLICATION_APPROVAL_REQUIRED','VERSION_CONFLICT','PUBLICATION_SCOPE_CONFLICT','REVIEW_REQUIRED','CATALOG_ALREADY_CREATED'=>409,
                default=>503
            };
            return self::error($status===503?'SERVICE_UNAVAILABLE':$code,$status);
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function prepareCatalogSale(Request $request): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            if ($s['portal']!=='admin'||$s['merchant_id']!==null) return self::error('FORBIDDEN',403);
            $permissions=self::permissions($db,(int)$s['user_id'],'admin',null);
            if (!in_array('admin-products',$permissions,true)) return self::error('FORBIDDEN',403);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)||!is_string($body['product_id']??null)||!is_string($body['quantity']??null)) return self::error('INVALID_REQUEST',422);
            $merchant=self::query($db,'SELECT CAST(merchant_id AS CHAR) FROM products WHERE id=CAST(? AS UNSIGNED)',[$body['product_id']])->fetchColumn();
            if ($merchant===false) return self::error('NOT_FOUND',404);
            require_once __DIR__.'/LocalCatalogOps.php';
            return self::ok(LocalCatalogOps::prepareSale($db,(string)$merchant,$body['product_id'],$body['quantity']));
        } catch (\InvalidArgumentException|\JsonException $e) {
            return self::error('INVALID_REQUEST',422);
        } catch (\DomainException $e) {
            return match($e->getMessage()) {
                'NOT_FOUND'=>self::error('NOT_FOUND',404),
                'SALE_NOT_READY'=>self::error('SALE_NOT_READY',422),
                default=>self::error('SERVICE_UNAVAILABLE',503)
            };
        } catch (\Throwable $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Read saved concession / task / reward-video parameters. Never credits accounts. */

    // VE_ADMIN_DAILY_SIGNIN
    public static function dailySigninAdmin(
        Request $request,string $action
    ): Response {
        try {
            $db=self::db();
            $db->beginTransaction();

            $session=self::session($db,$request);

            if (!$session) {
                $db->rollBack();
                return self::error('UNAUTHENTICATED',401);
            }

            if ($session['portal']!=='admin'
                || $session['merchant_id']!==null) {
                $db->rollBack();
                return self::error('FORBIDDEN',403);
            }

            $actor=(int)$session['user_id'];

            $permissions=self::permissions(
                $db,$actor,'admin',null
            );

            if (!in_array(
                'admin-tasks',$permissions,true
            )) {
                $db->rollBack();
                return self::error('FORBIDDEN',403);
            }

            require_once __DIR__.'/AdminSigninOps.php';

            $query=$request->get(false);
            $raw=(string)$request->getContent();

            if (!is_array($query)) {
                throw new \InvalidArgumentException();
            }

            if ($action==='save') {
                $type=strtolower(trim(explode(
                    ';',
                    (string)$request->header(
                        'content-type',''
                    )
                )[0]));

                if ($query!==[]
                    || $type!=='application/json') {
                    throw new \InvalidArgumentException();
                }

                $active=self::query(
                    $db,
                    "SELECT u.id
                     FROM auth_sessions s
                     JOIN users u ON u.id=s.user_id
                     JOIN user_roles ur ON ur.user_id=u.id
                     JOIN roles r ON r.id=ur.role_id
                     WHERE s.token_hash=?
                       AND s.portal='admin'
                       AND s.merchant_id IS NULL
                       AND s.revoked_at IS NULL
                       AND s.expires_at>UTC_TIMESTAMP()
                       AND u.status=1
                       AND r.scope='platform'
                       AND r.code='platform-admin'
                     FOR UPDATE",
                    [$session['token_hash']]
                )->fetchColumn();

                if ((string)$active!==(string)$actor) {
                    $db->rollBack();
                    return self::error('FORBIDDEN',403);
                }

                $result=AdminSigninOps::save(
                    $db,$actor,$raw
                );

            } elseif ($action==='config') {
                if ($query!==[] || trim($raw)!=='') {
                    throw new \InvalidArgumentException();
                }

                $result=AdminSigninOps::config($db);

            } elseif ($action==='records') {
                if (trim($raw)!=='') {
                    throw new \InvalidArgumentException();
                }

                $result=AdminSigninOps::records(
                    $db,$query
                );

            } else {
                throw new \InvalidArgumentException();
            }

            $db->commit();

            return self::ok($result);

        } catch (\InvalidArgumentException|\JsonException) {
            if (isset($db)&&$db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('INVALID_REQUEST',422);

        } catch (\DomainException $e) {
            if (isset($db)&&$db->inTransaction()) {
                $db->rollBack();
            }

            return $e->getMessage()==='NOT_FOUND'
                ?self::error('NOT_FOUND',404)
                :self::error('SERVICE_UNAVAILABLE',503);

        } catch (\Throwable) {
            if (isset($db)&&$db->inTransaction()) {
                $db->rollBack();
            }
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function rewardCampaignPolicyAction(
        Request $request,string $action
    ):Response {
        try {
            $db=self::db();
            $s=self::session($db,$request);

            if (!$s) {
                return self::error(
                    'UNAUTHENTICATED',401
                );
            }

            if (
                $s['portal']!=='admin'
                ||$s['merchant_id']!==null
            ) {
                return self::error('FORBIDDEN',403);
            }

            $permissions=self::permissions(
                $db,(int)$s['user_id'],'admin',null
            );

            if (!in_array(
                'admin-ad-placements',
                $permissions,true
            )) {
                return self::error('FORBIDDEN',403);
            }

            require_once __DIR__.'/EngagementConfig.php';
            require_once __DIR__.'/RewardCampaignPolicy.php';

            if ($action==='read') {
                $query=$request->get();

                if (
                    !is_array($query)
                    ||array_keys($query)!==[
                        'merchant_public_id'
                    ]
                    ||!is_string(
                        $query['merchant_public_id']
                    )
                ) {
                    return self::error(
                        'INVALID_REQUEST',422
                    );
                }

                $public=$query['merchant_public_id'];

                $id=EngagementConfig::merchantIdByPublicId(
                    $db,$public
                );

                $policy=RewardCampaignPolicy::latest(
                    $db,(string)$id
                );

                return self::ok([
                    'merchant_public_id'=>$public,
                    'configured'=>$policy!==null,
                    'current'=>$policy,
                    'delivery_enabled'=>false
                ]);
            }

            if ($action!=='save') {
                return self::error('FORBIDDEN',403);
            }

            if ($request->get()!==[]) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            $raw=$request->getContent();

            if (
                !is_string($raw)
                ||strlen($raw)>16384
            ) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            $body=json_decode(
                $raw,true,32,JSON_THROW_ON_ERROR
            );

            $fields=[
                'merchant_public_id',
                'expected_revision',
                'policy'
            ];

            if (
                !is_array($body)
                ||array_diff(array_keys($body),$fields)
                ||array_diff($fields,array_keys($body))
                ||!is_string($body['merchant_public_id'])
                ||!is_int($body['expected_revision'])
                ||!is_array($body['policy'])
            ) {
                return self::error(
                    'INVALID_REQUEST',422
                );
            }

            $public=$body['merchant_public_id'];

            $id=EngagementConfig::merchantIdByPublicId(
                $db,$public
            );

            $saved=RewardCampaignPolicy::save(
                $db,
                (string)$id,
                (string)$s['user_id'],
                $body['expected_revision'],
                $body['policy']
            );

            return self::ok([
                'merchant_public_id'=>$public,
                'configured'=>true,
                'current'=>$saved,
                'delivery_enabled'=>false
            ]);

        } catch (\JsonException|\InvalidArgumentException $e) {
            return self::error(
                'INVALID_REQUEST',422
            );
        } catch (\DomainException $e) {
            return match($e->getMessage()) {
                'NOT_FOUND'=>
                    self::error('NOT_FOUND',404),
                'POLICY_REVISION_CONFLICT'=>
                    self::error(
                        'POLICY_REVISION_CONFLICT',409
                    ),
                default=>
                    self::error(
                        'SERVICE_UNAVAILABLE',503
                    )
            };
        } catch (\RuntimeException $e) {
            return $e->getMessage()==='NOT_FOUND'
                ?self::error('NOT_FOUND',404)
                :self::error(
                    'SERVICE_UNAVAILABLE',503
                );
        } catch (\Throwable $e) {
            return self::error(
                'SERVICE_UNAVAILABLE',503
            );
        }
    }

    public static function engagementConfigRead(Request $request, string $kind): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            require_once __DIR__.'/EngagementConfig.php';
            $merchant=$s['merchant_id']===null?null:(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],$s['portal'],$merchant);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $pageRaw=$request->get('page','1'); $sizeRaw=$request->get('page_size','10');
            if ((!is_string($pageRaw)&&!is_int($pageRaw))||(!is_string($sizeRaw)&&!is_int($sizeRaw))
                ||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)$pageRaw)||!preg_match('/^[1-9][0-9]{0,2}$/D',(string)$sizeRaw)
                ||(int)$pageRaw>10000||(int)$sizeRaw>100) {
                return self::error('INVALID_REQUEST',422);
            }
            $page=(int)$pageRaw; $size=(int)$sizeRaw;
            if ($kind==='admin-concession') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-merchants',$permissions,true)) return self::error('FORBIDDEN',403);
                $public=$request->get('merchant_public_id');
                if ($public!==null) {
                    if (!is_string($public)) return self::error('INVALID_REQUEST',422);
                    return self::ok(EngagementConfig::readConcession($db,EngagementConfig::merchantIdByPublicId($db,$public)));
                }
                return self::ok(EngagementConfig::listConcession($db,null,$page,$size));
            }
            if ($kind==='merchant-concession') {
                if ($s['portal']!=='merchant'||$merchant===null||!in_array('merchant-concession-drafts',$permissions,true)) return self::error('FORBIDDEN',403);
                return self::ok(EngagementConfig::readConcession($db,$merchant));
            }
            if ($kind==='admin-tasks') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-tasks',$permissions,true)) return self::error('FORBIDDEN',403);
                $taskId=$request->get('task_id');
                if ($taskId!==null) {
                    if (!is_string($taskId)&&!is_int($taskId)) return self::error('INVALID_REQUEST',422);
                    return self::ok(EngagementConfig::readTask($db,(string)$taskId));
                }
                return self::ok(EngagementConfig::listTasks($db,$page,$size));
            }
            if ($kind==='admin-reward-video') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-ad-placements',$permissions,true)) return self::error('FORBIDDEN',403);
                return self::ok(EngagementConfig::readRewardVideo($db));
            }
            if ($kind==='admin-gifts') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-tasks',$permissions,true)) return self::error('FORBIDDEN',403);
                $giftId=$request->get('gift_id');
                if ($giftId!==null) {
                    if (!is_string($giftId)&&!is_int($giftId)) return self::error('INVALID_REQUEST',422);
                    return self::ok(EngagementConfig::readGift($db,(string)$giftId));
                }
                return self::ok(EngagementConfig::listGifts($db,$page,$size));
            }
            return self::error('FORBIDDEN',403);
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST',422);
        } catch (\RuntimeException $e) {
            return $e->getMessage()==='NOT_FOUND'?self::error('NOT_FOUND',404):self::error('SERVICE_UNAVAILABLE',503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    /** Save operating parameters. Ledger posting follows EngagementCredit when enabled. */
    public static function engagementConfigSave(Request $request, string $kind): Response
    {
        try {
            $db=self::db();
            $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            require_once __DIR__.'/EngagementConfig.php';
            $merchant=$s['merchant_id']===null?null:(int)$s['merchant_id'];
            $permissions=self::permissions($db,(int)$s['user_id'],$s['portal'],$merchant);
            if ($request->get('merchant_id')!==null || $request->get('role')!==null) return self::error('INVALID_REQUEST',422);
            $body=json_decode($request->getContent(),true);
            if (!is_array($body)) return self::error('INVALID_REQUEST',422);
            $actor=(int)$s['user_id'];
            if ($kind==='admin-concession') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-merchants',$permissions,true)) return self::error('FORBIDDEN',403);
                if (!is_string($body['merchant_public_id']??null) || !array_key_exists('rate_percent',$body)) return self::error('INVALID_REQUEST',422);
                $id=EngagementConfig::merchantIdByPublicId($db,$body['merchant_public_id']);
                return self::ok(EngagementConfig::saveConcession($db,$actor,$id,EngagementConfig::parseRateBps($body['rate_percent'])));
            }
            if ($kind==='merchant-concession') {
                if ($s['portal']!=='merchant'||$merchant===null||!in_array('merchant-concession-drafts',$permissions,true)) return self::error('FORBIDDEN',403);
                if (!array_key_exists('rate_percent',$body) || array_key_exists('merchant_public_id',$body)) return self::error('INVALID_REQUEST',422);
                return self::ok(EngagementConfig::saveConcession($db,$actor,$merchant,EngagementConfig::parseRateBps($body['rate_percent'])));
            }
            if ($kind==='admin-tasks') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-tasks',$permissions,true)) return self::error('FORBIDDEN',403);
                $taskId=$body['task_id']??null;
                if (!is_string($taskId)&&!is_int($taskId)) return self::error('INVALID_REQUEST',422);
                if (!array_key_exists('reward_units',$body)) return self::error('INVALID_REQUEST',422);
                $allowed=['task_id','reward_units','target_count','specified_video_id','state'];
                if (array_diff(array_keys($body),$allowed)!==[]) return self::error('INVALID_REQUEST',422);
                require_once __DIR__.'/DailyTaskCompletion.php';
                $target=array_key_exists('target_count',$body)?DailyTaskCompletion::parseTarget($body['target_count']):null;
                $updateVideo=array_key_exists('specified_video_id',$body);
                $video=$updateVideo?DailyTaskCompletion::parseVideoId($body['specified_video_id']):null;
                $state=array_key_exists('state',$body)?DailyTaskCompletion::parseState($body['state']):null;
                return self::ok(EngagementConfig::saveTask(
                    $db,$actor,(string)$taskId,EngagementConfig::parseUnits($body['reward_units']),
                    $target,$video,$updateVideo,$state
                ));
            }
            if ($kind==='admin-reward-video') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-ad-placements',$permissions,true)) return self::error('FORBIDDEN',403);
                if (!array_key_exists('min_watch_seconds',$body)||!array_key_exists('reward_units',$body)||!array_key_exists('daily_cap_units',$body)) return self::error('INVALID_REQUEST',422);
                return self::ok(EngagementConfig::saveRewardVideo(
                    $db,$actor,
                    EngagementConfig::parseWatchSeconds($body['min_watch_seconds']),
                    EngagementConfig::parseUnits($body['reward_units']),
                    EngagementConfig::parseUnits($body['daily_cap_units'])
                ));
            }
            if ($kind==='admin-gifts') {
                if ($s['portal']!=='admin'||$merchant!==null||!in_array('admin-tasks',$permissions,true)) return self::error('FORBIDDEN',403);
                $giftId=$body['gift_id']??null;
                if ($giftId!==null && !is_string($giftId) && !is_int($giftId)) return self::error('INVALID_REQUEST',422);
                if (!array_key_exists('title',$body)
                    ||!array_key_exists('reward_kind',$body)||!array_key_exists('reward_units',$body)
                    ||!array_key_exists('state',$body)) {
                    return self::error('INVALID_REQUEST',422);
                }
                $creating=$giftId===null||$giftId==='';
                $giftKeyRaw=$body['gift_key']??null;
                if ($creating && ($giftKeyRaw===null || $giftKeyRaw==='')) {
                    $giftKey=EngagementConfig::newGiftKey();
                } else {
                    $giftKey=EngagementConfig::parseGiftKey($giftKeyRaw);
                }
                return self::ok(EngagementConfig::saveGift(
                    $db,
                    $actor,
                    $creating?null:(string)$giftId,
                    $giftKey,
                    EngagementConfig::parseGiftTitle($body['title']),
                    EngagementConfig::parseGiftDescription($body['description']??null),
                    EngagementConfig::parseGiftRewardKind($body['reward_kind']),
                    EngagementConfig::parseUnits($body['reward_units']),
                    EngagementConfig::parseGiftState($body['state']),
                    EngagementConfig::parseGiftCover($body['cover_object_key']??null)
                ));
            }
            return self::error('FORBIDDEN',403);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage()==='GIFT_PUBLISH_BLOCKED'?self::error('GIFT_PUBLISH_BLOCKED',422):self::error('INVALID_REQUEST',422);
        } catch (\RuntimeException $e) {
            return $e->getMessage()==='NOT_FOUND'?self::error('NOT_FOUND',404):self::error('SERVICE_UNAVAILABLE',503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE',503);
        }
    }

    public static function paymentChannelRead(Request $request): Response
    {
        try {
            $db = self::db();
            $s = self::session($db, $request);
            if (!$s) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
            if (!in_array('admin-orders', $permissions, true) && !in_array('admin-merchants', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            require_once __DIR__.'/PaymentChannelConfig.php';
            return self::ok(PaymentChannelConfig::read($db));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function paymentChannelSave(Request $request): Response
    {
        try {
            $db = self::db();
            $s = self::session($db, $request);
            if (!$s) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
            if (!in_array('admin-orders', $permissions, true) && !in_array('admin-merchants', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/PaymentChannelConfig.php';
            $db->beginTransaction();
            try {
                $data = PaymentChannelConfig::save($db, (int)$s['user_id'], $body);
                $db->commit();
                return self::ok($data);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function settlementAdminGuard(Request $request): array|Response
    {
        $db = self::db();
        $s = self::session($db, $request);
        if (!$s) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
        if (!in_array('admin-reconciliation-drafts', $permissions, true) && !in_array('admin-merchants', $permissions, true)) {
            return self::error('FORBIDDEN', 403);
        }
        require_once __DIR__.'/SettlementOps.php';
        return ['db' => $db, 'session' => $s];
    }

    public static function settlementConfigRead(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            return self::ok(SettlementOps::readConfig($ctx['db']));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementConfigSave(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SettlementOps::saveConfig($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementStatementsList(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $pageRaw = $request->get('page', '1');
            $sizeRaw = $request->get('page_size', '10');
            if ((!is_string($pageRaw) && !is_int($pageRaw)) || (!is_string($sizeRaw) && !is_int($sizeRaw))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$pageRaw) || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$sizeRaw)
                || (int)$pageRaw > 10000 || (int)$sizeRaw > 100) {
                return self::error('INVALID_REQUEST', 422);
            }
            $merchantPublic = $request->get('merchant_public_id');
            $merchantId = null;
            if ($merchantPublic !== null) {
                if (!is_string($merchantPublic) || !preg_match('/^[A-Za-z0-9_-]{1,36}$/D', $merchantPublic)) {
                    return self::error('INVALID_REQUEST', 422);
                }
                $st = $ctx['db']->prepare('SELECT id FROM merchants WHERE public_id=?');
                $st->execute([$merchantPublic]);
                $merchantId = (int)$st->fetchColumn();
                if ($merchantId < 1) {
                    return self::error('NOT_FOUND', 404);
                }
            }
            return self::ok(SettlementOps::listStatements($ctx['db'], (int)$pageRaw, (int)$sizeRaw, $merchantId));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementStatementDetail(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $id = $request->get('statement_id');
            if (!is_string($id) && !is_int($id)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SettlementOps::readStatement($ctx['db'], (string)$id));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementGenerate(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body) || !is_string($body['merchant_public_id'] ?? null)
                || !is_string($body['period_start'] ?? null) || !is_string($body['period_end'] ?? null)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $key = $body['statement_key'] ?? null;
            if ($key !== null && !is_string($key)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SettlementOps::generate(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                $body['merchant_public_id'],
                $body['period_start'],
                $body['period_end'],
                $key
            ));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            $code = $e->getMessage();
            if (in_array($code, ['SETTLEMENT_DISABLED', 'NO_ORDERS', 'DUPLICATE_STATEMENT'], true)) {
                return self::error($code, 422);
            }
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementConfirm(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body) || (!is_string($body['statement_id'] ?? null) && !is_int($body['statement_id'] ?? null))) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SettlementOps::confirm($ctx['db'], (int)$ctx['session']['user_id'], (string)$body['statement_id']));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            $code = $e->getMessage();
            if (in_array($code, ['PAYOUT_DISABLED', 'INVALID_STATE', 'PAYOUT_CREDENTIALS_MISSING', 'PAYOUT_DESTINATION_MISSING', 'PAYOUT_CHANNEL_FAILED'], true)) {
                return self::error($code, 422);
            }
            return self::error('INVALID_STATE', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function settlementMarkPaid(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body) || (!is_string($body['statement_id'] ?? null) && !is_int($body['statement_id'] ?? null))
                || !is_string($body['bank_reference'] ?? null)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SettlementOps::markBankPaid($ctx['db'], (int)$ctx['session']['user_id'], (string)$body['statement_id'], $body['bank_reference']));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return self::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function merchantPayoutAccountSave(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/SettlementPayout.php';
            return self::ok(SettlementPayout::saveMerchantAccount($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function merchantPayoutAccountRead(Request $request): Response
    {
        try {
            $ctx = self::settlementAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $id = $request->get('merchant_public_id');
            if (!is_string($id)) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/SettlementPayout.php';
            return self::ok(SettlementPayout::readMerchantAccount($ctx['db'], $id));
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function foodAdminGuard(Request $request): array|Response
    {
        $db = self::db();
        $s = self::session($db, $request);
        if (!$s) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
        if (!in_array('admin-merchants', $permissions, true) && !in_array('admin-stores', $permissions, true)) {
            return self::error('FORBIDDEN', 403);
        }
        require_once __DIR__.'/FoodBrandOps.php';
        return ['db' => $db, 'session' => $s];
    }


    public static function foodIntentList(
        Request $request
    ): Response {
        try {
            $ctx = self::foodAdminGuard($request);

            if ($ctx instanceof Response) {
                return $ctx;
            }

            $permissions = self::permissions(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                'admin',
                null
            );

            if (!in_array('admin-orders', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }

            $query = $request->get(false);

            if (!is_array($query)
                || array_diff(
                    array_keys($query),
                    ['page','page_size']
                ) !== []
                || trim((string)$request->getContent()) !== '') {
                return self::error('INVALID_REQUEST', 422);
            }

            $page = $query['page'] ?? '1';
            $size = $query['page_size'] ?? '20';

            if ((!is_string($page) && !is_int($page))
                || (!is_string($size) && !is_int($size))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$page)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$size)
                || (int)$page > 10000
                || (int)$size > 100) {
                return self::error('INVALID_REQUEST', 422);
            }

            return self::ok(
                FoodBrandOps::listAdminIntents(
                    $ctx['db'], (int)$page, (int)$size
                )
            );
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodConfigRead(Request $request): Response
    {
        try {
            $ctx = self::foodAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            return self::ok(FoodBrandOps::readConfig($ctx['db']));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodConfigSave(Request $request): Response
    {
        try {
            $ctx = self::foodAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(FoodBrandOps::saveConfig($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodCatalogList(Request $request): Response
    {
        try {
            $ctx = self::foodAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            return self::ok(FoodBrandOps::listCatalog($ctx['db']));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodBrandSave(Request $request): Response
    {
        try {
            $ctx = self::foodAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(FoodBrandOps::saveBrand($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function foodMenuSave(Request $request): Response
    {
        try {
            $ctx = self::foodAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(FoodBrandOps::saveMenuItem($ctx['db'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function supportAdminGuard(Request $request): array|Response
    {
        $db = self::db();
        $s = self::session($db, $request);
        if (!$s) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
        if (!in_array('admin-users', $permissions, true) && !in_array('admin-merchants', $permissions, true)) {
            return self::error('FORBIDDEN', 403);
        }
        require_once __DIR__.'/SupportInquiryService.php';
        return ['db' => $db, 'session' => $s];
    }

    public static function supportInquiriesList(Request $request): Response
    {
        try {
            $ctx = self::supportAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $page = max(1, (int)$request->get('page', 1));
            $size = min(50, max(1, (int)$request->get('page_size', 20)));
            return self::ok(SupportInquiryService::listAll($ctx['db'], $page, $size));
        } catch (\DomainException $e) {
            return self::error($e->getMessage() === 'SUPPORT_DISABLED' ? 'SERVICE_UNAVAILABLE' : 'INVALID_REQUEST', $e->getMessage() === 'SUPPORT_DISABLED' ? 503 : 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function supportInquiryDetail(Request $request): Response
    {
        try {
            $ctx = self::supportAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $id = $request->get('public_id');
            if (!is_string($id)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SupportInquiryService::adminDetail($ctx['db'], strtolower($id)));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function supportInquiryReply(Request $request): Response
    {
        try {
            $ctx = self::supportAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body) || !is_string($body['public_id'] ?? null)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(SupportInquiryService::reply($ctx['db'], (int)$ctx['session']['user_id'], strtolower($body['public_id']), $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function localLifeAdminGuard(Request $request): array|Response
    {
        $db = self::db();
        $s = self::session($db, $request);
        if (!$s) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
        if (!in_array('admin-merchants', $permissions, true) && !in_array('admin-stores', $permissions, true)) {
            return self::error('FORBIDDEN', 403);
        }
        require_once __DIR__.'/LocalLifeOps.php';
        return ['db' => $db, 'session' => $s];
    }


    public static function localLifeIntentList(
        Request $request
    ): Response {
        try {
            $ctx = self::localLifeAdminGuard($request);

            if ($ctx instanceof Response) {
                return $ctx;
            }

            $permissions = self::permissions(
                $ctx['db'],
                (int)$ctx['session']['user_id'],
                'admin',
                null
            );

            if (!in_array('admin-orders', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }

            $query = $request->get(false);

            if (!is_array($query)
                || array_diff(
                    array_keys($query),
                    ['page','page_size']
                ) !== []
                || trim((string)$request->getContent()) !== '') {
                return self::error('INVALID_REQUEST', 422);
            }

            $page = $query['page'] ?? '1';
            $size = $query['page_size'] ?? '20';

            if ((!is_string($page) && !is_int($page))
                || (!is_string($size) && !is_int($size))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$page)
                || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$size)
                || (int)$page > 10000
                || (int)$size > 100) {
                return self::error('INVALID_REQUEST', 422);
            }

            return self::ok(
                LocalLifeOps::listAdminIntents(
                    $ctx['db'], (int)$page, (int)$size
                )
            );
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function localLifeConfigRead(Request $request): Response
    {
        try {
            $ctx = self::localLifeAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            return self::ok(LocalLifeOps::readConfig($ctx['db']));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function localLifeConfigSave(Request $request): Response
    {
        try {
            $ctx = self::localLifeAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(LocalLifeOps::saveConfig($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function localLifeCatalogList(Request $request): Response
    {
        try {
            $ctx = self::localLifeAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $pageRaw = $request->get('page', '1');
            $sizeRaw = $request->get('page_size', '20');
            if ((!is_string($pageRaw) && !is_int($pageRaw)) || (!is_string($sizeRaw) && !is_int($sizeRaw))
                || !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$pageRaw) || !preg_match('/^[1-9][0-9]{0,2}$/D', (string)$sizeRaw)
                || (int)$pageRaw > 10000 || (int)$sizeRaw > 100) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(LocalLifeOps::listCatalog($ctx['db'], (int)$pageRaw, (int)$sizeRaw));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function localLifeCategorySave(Request $request): Response
    {
        try {
            $ctx = self::localLifeAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(LocalLifeOps::saveCategory($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function localLifeServiceSave(Request $request): Response
    {
        try {
            $ctx = self::localLifeAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(LocalLifeOps::saveService($ctx['db'], (int)$ctx['session']['user_id'], $body));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\RuntimeException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    /** Platform reward clips list (admin upload source; not third-party ad SDK). */
    public static function rewardVideoClipsList(Request $request): Response
    {
        try {
            $db = self::db();
            $s = self::session($db, $request);
            if (!$s) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
            if (!in_array('admin-ad-placements', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            require_once __DIR__.'/RewardVideoCatalog.php';
            
        // VE_REWARD_RECORDS_PAGE
        $recordsQuery=$request->get();

        if ($recordsQuery!==[]) {
            try {
                return self::ok([
                    'records_page'=>
                        \app\RewardVideoCatalog::recordsPage(
                            $db,$recordsQuery
                        )
                ]);
            } catch (\InvalidArgumentException $e) {
                return self::error('INVALID_REQUEST',422);
            } catch (\Throwable $e) {
                return self::error('SERVICE_UNAVAILABLE',503);
            }
        }

        return self::ok(RewardVideoCatalog::listAll($db));
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function rewardVideoClipsUpload(Request $request): Response
    {
        try {
            $db = self::db();
            $s = self::session($db, $request);
            if (!$s) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
            if (!in_array('admin-ad-placements', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            if ($request->get(false) !== []) {
                return self::error('INVALID_REQUEST', 422);
            }
            if (array_keys($_FILES) !== ['video'] || !isset($_POST['video_key'], $_POST['title'], $_POST['duration_seconds'])) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/RewardVideoCatalog.php';
            $db->beginTransaction();
            try {
                $row = RewardVideoCatalog::upload(
                    $db,
                    (int)$s['user_id'],
                    $_FILES['video'],
                    (string)$_POST['title'],
                    (string)$_POST['video_key'],
                    (int)$_POST['duration_seconds']
                );
                $db->commit();
                return self::ok($row);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'FILE_TOO_LARGE', 'UNSUPPORTED_MEDIA', 'STORAGE_UNAVAILABLE' => self::error($e->getMessage(), 422),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function rewardVideoClipsPublish(Request $request): Response
    {
        try {
            $db = self::db();
            $s = self::session($db, $request);
            if (!$s) {
                return self::error('UNAUTHENTICATED', 401);
            }
            if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
                return self::error('FORBIDDEN', 403);
            }
            $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
            if (!in_array('admin-ad-placements', $permissions, true)) {
                return self::error('FORBIDDEN', 403);
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body) || !is_string($body['video_key'] ?? null)) {
                return self::error('INVALID_REQUEST', 422);
            }
            require_once __DIR__.'/RewardVideoCatalog.php';
            $db->beginTransaction();
            try {
                $row = RewardVideoCatalog::publish($db, (int)$s['user_id'], $body['video_key']);
                $db->commit();
                return self::ok($row);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return match ($e->getMessage()) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'PLAYBACK_UNAVAILABLE' => self::error('PLAYBACK_UNAVAILABLE', 409),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    private static function legalAdminGuard(Request $request): array|Response
    {
        $db = self::db();
        $s = self::session($db, $request);
        if (!$s) {
            return self::error('UNAUTHENTICATED', 401);
        }
        if ($s['portal'] !== 'admin' || $s['merchant_id'] !== null) {
            return self::error('FORBIDDEN', 403);
        }
        $permissions = self::permissions($db, (int)$s['user_id'], $s['portal'], null);
        if (!in_array('admin-users', $permissions, true) && !in_array('admin-merchants', $permissions, true)) {
            return self::error('FORBIDDEN', 403);
        }
        require_once __DIR__.'/LegalDocumentOps.php';
        return ['db' => $db, 'session' => $s];
    }

    public static function legalDocumentsList(Request $request): Response
    {
        try {
            $ctx = self::legalAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            return self::ok(LegalDocumentOps::adminList($ctx['db']));
        } catch (\DomainException $e) {
            return self::error($e->getMessage() === 'LEGAL_DISABLED' ? 'SERVICE_UNAVAILABLE' : 'INVALID_REQUEST', $e->getMessage() === 'LEGAL_DISABLED' ? 503 : 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function legalDocumentDetail(Request $request): Response
    {
        try {
            $ctx = self::legalAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $key = $request->get('doc_key');
            if (!is_string($key)) {
                return self::error('INVALID_REQUEST', 422);
            }
            return self::ok(LegalDocumentOps::adminDetail($ctx['db'], $key));
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return $e->getMessage() === 'NOT_FOUND' ? self::error('NOT_FOUND', 404) : self::error('SERVICE_UNAVAILABLE', 503);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function legalDocumentSave(Request $request): Response
    {
        try {
            $ctx = self::legalAdminGuard($request);
            if ($ctx instanceof Response) {
                return $ctx;
            }
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return self::error('INVALID_REQUEST', 422);
            }
            $db = $ctx['db'];
            $db->beginTransaction();
            try {
                $saved = LegalDocumentOps::adminSave($db, (int)$ctx['session']['user_id'], $body);
                $db->commit();
                return self::ok($saved);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        } catch (\InvalidArgumentException $e) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\DomainException $e) {
            return $e->getMessage() === 'LEGAL_DISABLED' ? self::error('SERVICE_UNAVAILABLE', 503) : self::error('INVALID_REQUEST', 422);
        } catch (PDOException|\RuntimeException $e) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }

    public static function logout(Request $request): Response
    {
        try {
            $db=self::db(); $s=self::session($db,$request);
            if (!$s) return self::error('UNAUTHENTICATED',401);
            self::query($db,'UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash=?',[$s['token_hash']]);
            return self::ok(['revoked'=>true]);
        } catch (PDOException|\RuntimeException $e) { return self::error('SERVICE_UNAVAILABLE',503); }
    }
}
