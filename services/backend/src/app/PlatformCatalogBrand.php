<?php
declare(strict_types=1);

namespace app;

use PDO;
use InvalidArgumentException;

final class PlatformCatalogBrand
{
    private static function q(PDO $db,string $sql,array $args=[]): \PDOStatement
    {
        $stmt=$db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    private static function number($value,int $min,int $max): int
    {
        if(!is_int($value)&&!is_string($value))
            throw new InvalidArgumentException('INVALID_REQUEST');
        $value=filter_var($value,FILTER_VALIDATE_INT);
        if($value===false||$value<$min||$value>$max)
            throw new InvalidArgumentException('INVALID_REQUEST');
        return $value;
    }

    public static function listing(PDO $db,array $query): array
    {
        if(array_diff(array_keys($query),[
            'keyword','page','page_size'
        ])!==[])
            throw new InvalidArgumentException('INVALID_REQUEST');

        $page=self::number($query['page']??1,1,10000);
        $size=self::number($query['page_size']??20,1,100);
        $keyword=$query['keyword']??'';

        if(!is_string($keyword)||mb_strlen($keyword)>160)
            throw new InvalidArgumentException('INVALID_REQUEST');

        $keyword=trim($keyword);
        $where=' WHERE 1=1';
        $args=[];

        if($keyword!==''){
            $where.=' AND (LOCATE(?,brand_name)>0 OR LOCATE(?,brand_code)>0)';
            $args=[$keyword,$keyword];
        }

        $total=(int)self::q(
            $db,
            'SELECT COUNT(*) FROM platform_catalog_brands'.$where,
            $args
        )->fetchColumn();

        $offset=($page-1)*$size;

        $items=self::q(
            $db,
            'SELECT CAST(id AS CHAR) AS id,brand_code,brand_name,
             logo_key,description,status,sort_order,created_at,updated_at,
             CAST((SELECT COUNT(*) FROM product_catalog_links l
              WHERE l.platform_brand_id=platform_catalog_brands.id)
              AS CHAR) AS product_count
             FROM platform_catalog_brands'.$where.
             ' ORDER BY sort_order ASC,id DESC LIMIT '.$size.
             ' OFFSET '.$offset,
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'total'=>$total,
            'page'=>$page,
            'page_size'=>$size
        ];
    }

    private static function identifier($value): string
    {
        if(!is_string($value)||
           !preg_match('/\A[1-9][0-9]{0,19}\z/D',$value)||
           (strlen($value)===20&&
            strcmp($value,'18446744073709551615')>0))
            throw new InvalidArgumentException('INVALID_REQUEST');

        return $value;
    }

    private static function name($value,int $max): string
    {
        if(!is_string($value))
            throw new InvalidArgumentException('INVALID_REQUEST');

        $value=trim($value);

        if($value===''||mb_strlen($value)>$max||
           preg_match('/[\p{C}<>]/u',$value)!==0)
            throw new InvalidArgumentException('INVALID_REQUEST');

        return $value;
    }

    public static function save(PDO $db,array $body,bool $update): array
    {
        if(!$db->inTransaction())
            throw new \LogicException('Transaction required');

        $allowed=[
            'brand_name','description','sort_order','logo_key'
        ];

        if($update)$allowed[]='id';

        if(array_diff(array_keys($body),$allowed)!==[])
            throw new InvalidArgumentException('INVALID_REQUEST');

        $name=self::name($body['brand_name']??null,160);

        $description=$body['description']??null;

        if($description!==null&&
           (!is_string($description)||mb_strlen($description)>2000))
            throw new InvalidArgumentException('INVALID_REQUEST');

        $sort=self::number($body['sort_order']??0,0,999999);
        $logo=$body['logo_key']??null;

        if($logo!==null){
            if(!is_string($logo)||strlen($logo)>255)
                throw new InvalidArgumentException('INVALID_REQUEST');

            $asset=self::q(
                $db,
                'SELECT object_key FROM platform_catalog_image_assets
                 WHERE BINARY object_key=? FOR UPDATE',
                [$logo]
            )->fetchColumn();

            if($asset===false)
                throw new \DomainException('MEDIA_NOT_AVAILABLE');
        }

        $id=$update?self::identifier($body['id']??null):null;

        if($update){
            $current=self::q(
                $db,
                'SELECT id FROM platform_catalog_brands
                 WHERE id=? FOR UPDATE',
                [$id]
            )->fetchColumn();

            if($current===false)
                throw new \DomainException('NOT_FOUND');
        }

        $sql='SELECT id FROM platform_catalog_brands WHERE brand_name=?';
        $args=[$name];

        if($update){
            $sql.=' AND id<>?';
            $args[]=$id;
        }

        if(self::q($db,$sql.' FOR UPDATE',$args)->fetchColumn()!==false)
            throw new \DomainException('BRAND_NAME_CONFLICT');

        if($update){
            self::q(
                $db,
                'UPDATE platform_catalog_brands
                 SET brand_name=?,description=?,logo_key=?,
                     sort_order=?,updated_at=UTC_TIMESTAMP()
                 WHERE id=?',
                [$name,$description,$logo,$sort,$id]
            );
        }else{
            $code='BR-'.bin2hex(random_bytes(12));

            self::q(
                $db,
                'INSERT INTO platform_catalog_brands
                 (brand_code,brand_name,description,logo_key,sort_order)
                 VALUES (?,?,?,?,?)',
                [$code,$name,$description,$logo,$sort]
            );

            $id=$db->lastInsertId();
        }

        return ['id'=>(string)$id];
    }

    public static function status(PDO $db,array $body): array
    {
        if(!$db->inTransaction())
            throw new \LogicException('Transaction required');

        if(array_diff(array_keys($body),['id','status'])!==[])
            throw new InvalidArgumentException('INVALID_REQUEST');

        $id=self::identifier($body['id']??null);
        $status=$body['status']??null;

        if(!in_array($status,['active','disabled'],true))
            throw new InvalidArgumentException('INVALID_REQUEST');

        if(self::q(
            $db,
            'SELECT id FROM platform_catalog_brands
             WHERE id=? FOR UPDATE',
            [$id]
        )->fetchColumn()===false)
            throw new \DomainException('NOT_FOUND');

        if($status==='disabled'){
            if(self::q(
                $db,
                'SELECT product_id FROM product_catalog_links
                 WHERE platform_brand_id=? LIMIT 1 FOR UPDATE',
                [$id]
            )->fetchColumn()!==false)
                throw new \DomainException('BRAND_IN_USE');

            foreach([
                ['catalog_product_drafts',
                 'catalog_product_draft_revisions'],
                ['merchant_catalog_drafts',
                 'merchant_catalog_draft_revisions']
            ] as [$drafts,$revisions]){
                $sql="SELECT d.id FROM $drafts d
                      JOIN $revisions r
                      ON r.merchant_id=d.merchant_id
                      AND r.draft_id=d.id
                      AND r.revision=d.revision
                      WHERE JSON_UNQUOTE(
                        JSON_EXTRACT(r.payload,'$.brand_id')
                      )=?
                      LIMIT 1 FOR UPDATE";

                if(self::q($db,$sql,[$id])->fetchColumn()!==false)
                    throw new \DomainException('BRAND_IN_USE');
            }

        }

        self::q(
            $db,
            'UPDATE platform_catalog_brands
             SET status=?,updated_at=UTC_TIMESTAMP()
             WHERE id=?',
            [$status,$id]
        );

        return ['id'=>$id,'status'=>$status];
    }

}
