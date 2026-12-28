<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

final class VideoCategoryOps
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private static function id(mixed $value): string
    {
        if (!is_string($value)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$value)
            || (strlen($value)===20
                && strcmp($value,'18446744073709551615')>0)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return $value;
    }

    private static function integer(
        mixed $value,int $min,int $max
    ): int {
        if (!is_int($value)
            || $value<$min || $value>$max) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }
        return $value;
    }

    private static function body(
        string $raw,array $required,array $optional=[]
    ): array {
        if (strlen($raw)>8192) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $value=json_decode($raw);

        if (!$value instanceof \stdClass) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $data=(array)$value;

        if (array_diff($required,array_keys($data))
            || array_diff(
                array_keys($data),
                array_merge($required,$optional)
            )) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        return $data;
    }

    public static function listing(
        PDO $db,bool $merchant=false
    ): array {
        $fields='CAST(c.id AS CHAR) AS id,
                 c.name,c.sort_order,c.enabled';

        if (!$merchant) {
            $fields.=',c.created_at,c.updated_at,
                (SELECT COUNT(DISTINCT v.video_id)
                 FROM video_versions v
                 WHERE v.category_id=c.id) AS video_count';
        }

        $items=self::q(
            $db,
            'SELECT '.$fields.'
             FROM video_categories c'.
            ($merchant?' WHERE c.enabled=1':'').
            ' ORDER BY c.sort_order ASC,c.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);

        return ['items'=>$items];
    }

    public static function save(
        PDO $db,string $raw
    ): array {
        $data=self::body(
            $raw,
            ['name','sort_order','enabled'],
            ['id']
        );

        if (!is_string($data['name'])) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $name=trim($data['name']);

        if ($name===''
            || mb_strlen($name,'UTF-8')>60
            || $name==='推荐'
            || preg_match('/[\x00-\x1f\x7f]/',$name)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $sort=self::integer(
            $data['sort_order'],0,999999
        );

        $enabled=self::integer(
            $data['enabled'],0,1
        );

        $id=array_key_exists('id',$data)
            ?self::id($data['id']):null;

        if ($id!==null) {
            $exists=self::q(
                $db,
                'SELECT id FROM video_categories
                 WHERE id=? FOR UPDATE',
                [$id]
            )->fetchColumn();

            if ($exists===false) {
                throw new DomainException('NOT_FOUND');
            }
        }

        $duplicate=self::q(
            $db,
            'SELECT id FROM video_categories
             WHERE name=?'.
            ($id!==null?' AND id<>?':''),
            $id!==null?[$name,$id]:[$name]
        )->fetchColumn();

        if ($duplicate!==false) {
            throw new DomainException('CATEGORY_NAME_CONFLICT');
        }

        if ($id===null) {
            self::q(
                $db,
                'INSERT INTO video_categories
                 (name,sort_order,enabled)
                 VALUES (?,?,?)',
                [$name,$sort,$enabled]
            );

            $id=(string)$db->lastInsertId();
        } else {
            self::q(
                $db,
                'UPDATE video_categories
                 SET name=?,sort_order=?,enabled=?
                 WHERE id=?',
                [$name,$sort,$enabled,$id]
            );
        }

        return ['id'=>$id];
    }

    public static function remove(
        PDO $db,string $raw
    ): array {
        $data=self::body($raw,['id']);
        $id=self::id($data['id']);

        $exists=self::q(
            $db,
            'SELECT id FROM video_categories
             WHERE id=? FOR UPDATE',
            [$id]
        )->fetchColumn();

        if ($exists===false) {
            throw new DomainException('NOT_FOUND');
        }

        $used=self::q(
            $db,
            'SELECT id FROM video_versions
             WHERE category_id=? LIMIT 1',
            [$id]
        )->fetchColumn();

        if ($used!==false) {
            throw new DomainException('CATEGORY_IN_USE');
        }

        self::q(
            $db,
            'DELETE FROM video_categories WHERE id=?',
            [$id]
        );

        return ['id'=>$id,'deleted'=>true];
    }


    public static function recommendationList(
        PDO $db,array $query
    ): array {
        if (array_diff(
            array_keys($query),['page','page_size']
        )) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $page=$query['page']??'1';
        $size=$query['page_size']??'10';

        foreach ([$page,$size] as $value) {
            if (!is_string($value)
                || !preg_match('/\A[1-9][0-9]{0,4}\z/D',$value)) {
                throw new InvalidArgumentException('INVALID_REQUEST');
            }
        }

        $page=(int)$page;
        $size=(int)$size;

        if ($page>10000 || $size>100) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $published="BINARY c.state='published'
            AND BINARY v.state='published'
            AND BINARY v.video_purpose='ordinary'
            AND m.status=1
            AND BINARY m.review_status='approved'
            AND m.approved_at IS NOT NULL
            AND m.approved_at<=UTC_TIMESTAMP()
            AND m.closed_at IS NULL
            AND EXISTS (
                SELECT 1 FROM video_review_requests r
                WHERE r.merchant_id=v.merchant_id
                  AND r.version_id=v.id
                  AND BINARY r.state='approved'
            )";

        $scope=" FROM video_content c
            JOIN merchants m ON m.id=c.merchant_id
            JOIN video_versions v
              ON v.merchant_id=c.merchant_id
             AND v.video_id=c.id
             AND v.id=COALESCE(
                 (
                    SELECT MAX(p.id)
                    FROM video_versions p
                    WHERE p.merchant_id=c.merchant_id
                      AND p.video_id=c.id
                      AND BINARY p.state='published'
                      AND EXISTS (
                          SELECT 1
                          FROM video_review_requests rr
                          WHERE rr.merchant_id=p.merchant_id
                            AND rr.version_id=p.id
                            AND BINARY rr.state='approved'
                      )
                 ),
                 (
                    SELECT MAX(n.id)
                    FROM video_versions n
                    WHERE n.merchant_id=c.merchant_id
                      AND n.video_id=c.id
                 )
             )
            LEFT JOIN video_categories vc
              ON vc.id=v.category_id
            WHERE (($published) OR c.is_recommended=1)";

        $total=(int)self::q(
            $db,'SELECT COUNT(*)'.$scope
        )->fetchColumn();

        $items=self::q(
            $db,
            "SELECT CAST(c.id AS CHAR) AS video_id,
                    CAST(v.id AS CHAR) AS version_id,
                    v.title,
                    v.video_purpose,
                    m.name AS merchant_name,
                    vc.name AS category_name,
                    c.state AS content_state,
                    c.is_recommended,
                    c.recommend_sort,
                    CASE WHEN ($published)
                         THEN 1 ELSE 0 END AS can_recommend".
            $scope.
            ' ORDER BY c.is_recommended DESC,
                       c.recommend_sort DESC,c.id DESC
              LIMIT '.$size.' OFFSET '.(($page-1)*$size)
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items'=>$items,
            'total'=>$total,
            'page'=>$page,
            'page_size'=>$size
        ];
    }

    public static function recommend(
        PDO $db,string $actor,string $raw
    ): array {
        $data=self::body(
            $raw,
            ['video_id','is_recommended','recommend_sort']
        );

        $id=self::id($data['video_id']);
        $enabled=self::integer(
            $data['is_recommended'],0,1
        );

        $sort=self::integer(
            $data['recommend_sort'],0,999999
        );

        $row=self::q(
            $db,
            'SELECT state,is_recommended,recommend_sort
             FROM video_content WHERE id=? FOR UPDATE',
            [$id]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        if ($enabled===1) {
            $published=self::q(
                $db,
                "SELECT v.video_purpose
                 FROM video_versions v
                 JOIN video_content c
                   ON c.id=v.video_id
                   AND c.merchant_id=v.merchant_id
                 JOIN merchants m ON m.id=c.merchant_id
                 WHERE c.id=?
                   AND BINARY c.state='published'
                   AND BINARY v.state='published'
                   AND m.status=1
                   AND BINARY m.review_status='approved'
                   AND m.approved_at IS NOT NULL
                   AND m.approved_at<=UTC_TIMESTAMP()
                   AND m.closed_at IS NULL
                   AND EXISTS (
                     SELECT 1 FROM video_review_requests rr
                     WHERE rr.merchant_id=v.merchant_id
                       AND rr.version_id=v.id
                       AND BINARY rr.state='approved'
                   )
                 ORDER BY v.id DESC LIMIT 1 FOR UPDATE",
                [$id]
            )->fetchColumn();

            if ($published!=='ordinary') {
                throw new DomainException('VIDEO_NOT_PUBLISHED');
            }
        }

        $old=(int)$row['is_recommended'];
        $oldSort=(int)$row['recommend_sort'];

        if ($old!==$enabled || $oldSort!==$sort) {
            self::q(
                $db,
                'UPDATE video_content
                 SET is_recommended=?,recommend_sort=?
                 WHERE id=?',
                [$enabled,$sort,$id]
            );

            self::q(
                $db,
                'INSERT INTO video_recommendation_events
                 (video_id,actor_user_id,
                  old_recommended,new_recommended,
                  old_sort,new_sort)
                 VALUES (?,?,?,?,?,?)',
                [$id,$actor,$old,$enabled,$oldSort,$sort]
            );
        }

        return [
            'video_id'=>$id,
            'is_recommended'=>$enabled,
            'recommend_sort'=>$sort
        ];
    }
}
