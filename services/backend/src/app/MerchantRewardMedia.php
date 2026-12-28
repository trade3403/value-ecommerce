<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

final class MerchantRewardMedia
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function validId(string $id):bool
    {
        return preg_match(
            '/^[1-9][0-9]{0,19}$/D',$id
        )===1
        && (
            strlen($id)<20
            || strcmp($id,'18446744073709551615')<=0
        );
    }

    /**
     * Internal read-only binding resolver.
     * Caller must authenticate and authorize the merchant.
     * Never exposes storage keys through public APIs.
     */
    public static function resolve(
        PDO $db,string $merchantId,string $versionId
    ):array {
        if (
            !self::validId($merchantId)
            || !self::validId($versionId)
        ) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $row=self::q(
            $db,
            "SELECT
                CAST(v.id AS CHAR) AS version_id,
                CAST(v.video_id AS CHAR) AS video_id,
                CAST(v.merchant_id AS CHAR) AS merchant_id,
                v.title,
                v.video_purpose,
                v.state AS version_state,
                c.state AS content_state,
                v.content_hash,
                CAST(r.id AS CHAR) AS review_id,
                r.state AS review_state,
                d.decision,
                d.content_sha256 AS reviewed_sha,
                CAST(a.id AS CHAR) AS asset_id,
                a.object_key,
                a.content_sha256,
                a.mime_type,
                CAST(a.size_bytes AS CHAR) AS size_bytes
             FROM video_versions v
             JOIN video_content c
               ON c.id=v.video_id
              AND c.merchant_id=v.merchant_id
             JOIN merchants m
               ON m.id=v.merchant_id
             LEFT JOIN video_review_requests r
               ON r.version_id=v.id
              AND r.merchant_id=v.merchant_id
             LEFT JOIN video_review_decisions d
               ON d.review_id=r.id
             LEFT JOIN video_draft_assets a
               ON a.version_id=v.id
              AND a.merchant_id=v.merchant_id
             WHERE v.merchant_id=?
               AND v.id=?
               AND m.status=1
               AND BINARY m.review_status='approved'
               AND m.approved_at IS NOT NULL
               AND m.approved_at<=UTC_TIMESTAMP()
               AND m.closed_at IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM video_versions n
                   WHERE n.merchant_id=v.merchant_id
                     AND n.video_id=v.video_id
                     AND n.id>v.id
               )",
            [$merchantId,$versionId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        if ($row['video_purpose']!=='reward') {
            throw new DomainException(
                'INVALID_VIDEO_PURPOSE'
            );
        }

        if (
            $row['version_state']!=='draft'
            || $row['content_state']!=='draft'
        ) {
            throw new DomainException('INVALID_STATE');
        }

        if (
            $row['review_state']!=='approved'
            || $row['decision']!=='approved'
        ) {
            throw new DomainException(
                'REVIEW_REQUIRED'
            );
        }

        if ($row['asset_id']===null) {
            throw new DomainException('MEDIA_REQUIRED');
        }

        foreach ([
            'content_hash',
            'reviewed_sha',
            'content_sha256'
        ] as $field) {
            if (
                !is_string($row[$field])
                || !preg_match(
                    '/^[a-f0-9]{64}$/D',$row[$field]
                )
            ) {
                throw new DomainException(
                    'CONTENT_HASH_MISMATCH'
                );
            }
        }

        if (
            !hash_equals(
                $row['reviewed_sha'],
                $row['content_sha256']
            )
            || !hash_equals(
                $row['content_hash'],
                $row['content_sha256']
            )
        ) {
            throw new DomainException(
                'CONTENT_HASH_MISMATCH'
            );
        }

        return $row;
    }

    public static function statistics(
        PDO $db,string $merchantId
    ):array {
        if (!self::validId($merchantId)) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $rows=self::q(
            $db,
            "SELECT
                v.video_purpose,
                v.state AS version_state,
                c.state AS content_state,
                COALESCE(r.state,'not_requested')
                    AS review_state,
                COUNT(*) AS total,
                SUM(CASE WHEN a.id IS NOT NULL
                    THEN 1 ELSE 0 END) AS uploaded
             FROM video_versions v
             JOIN video_content c
               ON c.id=v.video_id
              AND c.merchant_id=v.merchant_id
             LEFT JOIN video_review_requests r
               ON r.version_id=v.id
              AND r.merchant_id=v.merchant_id
             LEFT JOIN video_draft_assets a
               ON a.version_id=v.id
              AND a.merchant_id=v.merchant_id
             WHERE v.merchant_id=?
               AND BINARY v.video_purpose='reward'
               AND NOT EXISTS (
                   SELECT 1 FROM video_versions n
                   WHERE n.merchant_id=v.merchant_id
                     AND n.video_id=v.video_id
                     AND n.id>v.id
               )
             GROUP BY
                v.video_purpose,v.state,c.state,
                COALESCE(r.state,'not_requested')",
            [$merchantId]
        )->fetchAll(PDO::FETCH_ASSOC);

        $counts=[
            'total'=>0,
            'uploaded'=>0,
            'draft'=>0,
            'pending_review'=>0,
            'rejected'=>0,
            'awaiting_configuration'=>0,
            'unavailable'=>0
        ];

        foreach ($rows as $row) {
            $total=(int)$row['total'];

            $counts['total']+=$total;
            $counts['uploaded']+=(int)$row['uploaded'];

            $status=self::deliveryStatus($row);

            $state=$status['delivery_state'];

            if (!in_array($state,[
                'draft','pending_review','rejected',
                'awaiting_configuration','unavailable'
            ],true)) {
                throw new \RuntimeException(
                    'INVALID_DELIVERY_STATE'
                );
            }

            $counts[$state]+=$total;
        }

        return array_merge($counts,[
            'scope'=>'latest_reward_versions',
            'delivery_enabled'=>false,
            'reward_enabled'=>false,
            'delivery_statistics_available'=>false,
            'view_count'=>null,
            'reward_units'=>null,
            'budget_used'=>null,
            'note'=>'商家奖励投放尚未开放，当前仅统计素材及审核准备状态。'
        ]);
    }

    public static function deliveryStatus(array $row):array
    {
        if (($row['video_purpose']??null)!=='reward') {
            return [
                'delivery_state'=>'not_applicable',
                'delivery_label'=>'普通短视频',
                'delivery_enabled'=>false,
                'reward_enabled'=>false
            ];
        }

        $review=$row['review_state']??'not_requested';

        $state=match($review) {
            'approved'=>'awaiting_configuration',
            'pending_review'=>'pending_review',
            'rejected'=>'rejected',
            default=>'draft'
        };

        if (
            $review==='approved'
            && (
                ($row['version_state']??null)!=='draft'
                || ($row['content_state']??null)!=='draft'
            )
        ) {
            $state='unavailable';
        }

        $label=match($state) {
            'awaiting_configuration'=>'审核通过，待配置投放',
            'pending_review'=>'待审核',
            'rejected'=>'审核未通过',
            'unavailable'=>'当前不可投放',
            default=>'待提交审核'
        };

        return [
            'delivery_state'=>$state,
            'delivery_label'=>$label,
            'delivery_enabled'=>false,
            'reward_enabled'=>false
        ];
    }

    public static function inspect(
        PDO $db,string $merchantId,string $versionId
    ):array {
        $asset=self::resolve(
            $db,$merchantId,$versionId
        );

        require_once __DIR__.'/VideoPrivateStorage.php';
        require_once __DIR__.'/VideoMediaInspection.php';

        $inspection=VideoMediaInspection::inspect($asset);

        $opened=VideoPrivateStorage::open($asset);

        try {
            if (
                (string)$opened['size']
                !==$asset['size_bytes']
            ) {
                throw new DomainException(
                    'MEDIA_INTEGRITY_FAILED'
                );
            }
        } finally {
            fclose($opened['handle']);
        }


        if (
            ($inspection['inspection_verified']??false)!==true
            || ($inspection['content_sha256']??null)
                !==$asset['content_sha256']
            || !is_int($inspection['duration_ms']??null)
            || $inspection['duration_ms']<1
        ) {
            throw new DomainException(
                'MEDIA_INTEGRITY_FAILED'
            );
        }

        return [
            'merchant_id'=>$asset['merchant_id'],
            'video_id'=>$asset['video_id'],
            'version_id'=>$asset['version_id'],
            'review_id'=>$asset['review_id'],
            'asset_id'=>$asset['asset_id'],
            'title'=>$asset['title'],
            'duration_ms'=>$inspection['duration_ms'],
            'mime_type'=>$asset['mime_type'],
            'media_verified'=>true,
            'delivery_state'=>'awaiting_configuration',
            'delivery_enabled'=>false,
            'reward_enabled'=>false
        ];
    }
}
