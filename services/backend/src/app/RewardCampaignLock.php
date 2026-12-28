<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use RuntimeException;

/**
 * Unified campaign lock order:
 * user -> merchant -> campaign -> watch sessions
 * -> reservations -> funding credit -> funding account -> hold.
 */
final class RewardCampaignLock
{
    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function requireTransaction(PDO $db):void
    {
        if (!$db->inTransaction()) {
            throw new RuntimeException(
                'TRANSACTION_REQUIRED'
            );
        }
    }

    public static function user(PDO $db,int $uid):void
    {
        self::requireTransaction($db);

        $id=self::q(
            $db,
            'SELECT id FROM users
             WHERE id=? AND status=1
             FOR UPDATE',
            [$uid]
        )->fetchColumn();

        if ($id===false) {
            throw new DomainException('FORBIDDEN');
        }
    }

    public static function merchant(
        PDO $db,string $merchant
    ):void {
        self::requireTransaction($db);

        $id=self::q(
            $db,
            'SELECT id FROM merchants
             WHERE id=?
             FOR UPDATE',
            [$merchant]
        )->fetchColumn();

        if ($id===false) {
            throw new DomainException('NOT_FOUND');
        }
    }

    public static function campaign(
        PDO $db,string $merchant,string $campaign
    ):array {
        self::requireTransaction($db);
        self::merchant($db,$merchant);

        $row=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                CAST(version_id AS CHAR) AS version_id,
                state
             FROM reward_campaigns
             WHERE merchant_id=? AND id=?
             FOR UPDATE",
            [$merchant,$campaign]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    public static function userOpenSessions(
        PDO $db,int $uid
    ):array {
        self::requireTransaction($db);

        return self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                CAST(campaign_id AS CHAR) AS campaign_id,
                session_key,start_request_key,
                reservation_key,state,
                playback_token_hash,auth_token_hash,
                expires_at<=UTC_TIMESTAMP(3) AS expired
             FROM reward_campaign_watch_sessions
             WHERE user_id=?
               AND state IN (
                    'created','watching','paused','ready'
               )
             ORDER BY id
             FOR UPDATE",
            [$uid]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function campaignOpenSessions(
        PDO $db,string $merchant,string $campaign
    ):void {
        self::requireTransaction($db);

        self::q(
            $db,
            "SELECT id FROM reward_campaign_watch_sessions
             WHERE merchant_id=? AND campaign_id=?
               AND state IN (
                    'created','watching','paused','ready'
               )
             ORDER BY id
             FOR UPDATE",
            [$merchant,$campaign]
        );
    }

    public static function sessionByKey(
        PDO $db,int $uid,string $sessionKey
    ):array {
        self::requireTransaction($db);

        $row=self::q(
            $db,
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                CAST(campaign_id AS CHAR) AS campaign_id,
                CAST(version_id AS CHAR) AS version_id,
                CAST(reservation_id AS CHAR)
                    AS reservation_id,
                session_key,start_request_key,
                reservation_key,min_watch_seconds,
                media_duration_ms,reward_units,
                valid_watch_ms,last_position_ms,
                last_sequence,last_request_state,
                last_heartbeat_at,state,
                expires_at,
                media_accessed_at,claim_id,
                playback_token_hash,auth_token_hash,
                expires_at<=UTC_TIMESTAMP(3) AS expired
             FROM reward_campaign_watch_sessions
             WHERE user_id=? AND session_key=?
             FOR UPDATE",
            [$uid,$sessionKey]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }
}
