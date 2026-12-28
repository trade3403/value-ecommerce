<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/EngagementConfig.php';
require_once __DIR__.'/EngagementCredit.php';
require_once __DIR__.'/ContributionLedger.php';
require_once __DIR__.'/RewardVideoCatalog.php';
require_once __DIR__.'/BeijingTime.php';

final class RewardVideoWatch
{
    private const SESSION_SECONDS = 1800;
    private const MIN_HEARTBEAT_MS = 800;
    private const MAX_HEARTBEAT_MS = 6000;
    private const POSITION_TOLERANCE_MS = 500;

    private static function q(
        PDO $db,string $sql,array $args=[]
    ): \PDOStatement {
        $q=$db->prepare($sql);
        $q->execute($args);
        return $q;
    }

    private static function lockUser(
        PDO $db,int $uid
    ): void {
        if (!$db->inTransaction()) {
            throw new \LogicException(
                'Transaction required'
            );
        }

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

    private static function rule(PDO $db): array
    {
        if (!EngagementCredit::enabled()) {
            throw new DomainException(
                'CREDIT_DISABLED'
            );
        }

        $row=self::q(
            $db,
            'SELECT min_watch_seconds,
                    reward_units,daily_cap_units
             FROM reward_video_rules
             WHERE id=1 FOR UPDATE'
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row
            || (int)$row['min_watch_seconds']<1
            || (int)$row['reward_units']<1
            || (int)$row['daily_cap_units']<
               (int)$row['reward_units']) {
            throw new DomainException(
                'RULE_NOT_CONFIGURED'
            );
        }

        return $row;
    }

    private static function used(
        PDO $db,int $uid,string $day
    ): int {
        return (int)self::q(
            $db,
            'SELECT COALESCE(SUM(reward_units),0)
             FROM reward_video_claims
             WHERE user_id=? AND claim_day=?',
            [$uid,$day]
        )->fetchColumn();
    }

    private static function clip(
        PDO $db,string $key
    ): array {
        if (!preg_match(
            '/^[a-z0-9_-]{1,80}$/D',$key
        )) {
            throw new InvalidArgumentException(
                'INVALID_REQUEST'
            );
        }

        $row=self::q(
            $db,
            "SELECT id,video_key,title,
                    duration_seconds,content_sha256
             FROM reward_video_clips
             WHERE video_key=?
               AND state='published'
             FOR UPDATE",
            [$key]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    private static function session(
        PDO $db,int $uid,string $key
    ): array {
        if (!preg_match(
            '/^[a-f0-9]{64}$/D',$key
        )) {
            throw new InvalidArgumentException(
                'INVALID_SESSION'
            );
        }

        $row=self::q(
            $db,
            'SELECT *,
                expires_at<=UTC_TIMESTAMP(3)
                    AS expired,
                TIMESTAMPDIFF(
                    MICROSECOND,
                    last_heartbeat_at,
                    UTC_TIMESTAMP(3)
                ) DIV 1000 AS elapsed_ms
             FROM reward_video_watch_sessions
             WHERE session_key=? AND user_id=?
             FOR UPDATE',
            [$key,$uid]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('NOT_FOUND');
        }

        return $row;
    }

    private static function shape(array $row): array
    {
        return [
            'session_key'=>$row['session_key'],
            'state'=>$row['state'],
            'valid_watch_ms'=>
                (int)$row['valid_watch_ms'],
            'required_watch_ms'=>
                (int)$row['min_watch_seconds']*1000,
            'last_position_ms'=>
                (int)$row['last_position_ms'],
            'last_sequence'=>
                (int)$row['last_sequence'],
            'reward_units'=>
                (string)$row['reward_units'],
            'daily_cap_units'=>
                (string)$row['daily_cap_units'],
            'expires_at'=>$row['expires_at'],
            'can_claim'=>
                $row['state']==='ready'
                && !(bool)$row['expired']
        ];
    }

    private static function checkClip(
        PDO $db,array $session
    ): array {
        $clip=self::q(
            $db,
            "SELECT id,video_key,content_sha256,
                    duration_seconds
             FROM reward_video_clips
             WHERE id=? AND state='published'
             FOR UPDATE",
            [$session['clip_id']]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$clip
            || !hash_equals(
                $session['clip_sha256'],
                $clip['content_sha256']
            )
            || (int)$clip['duration_seconds']!==
               (int)$session['duration_seconds']) {
            throw new DomainException(
                'CLIP_CHANGED'
            );
        }

        return $clip;
    }

    public static function create(
        PDO $db,int $uid,string $videoKey,string $authHash
    ): array {
        self::lockUser($db,$uid);

        if (!preg_match('/^[a-f0-9]{64}$/D',$authHash)) {
            throw new InvalidArgumentException('INVALID_REQUEST');
        }

        $rule=self::rule($db);
        $clip=self::clip($db,$videoKey);

        if ((int)$clip['duration_seconds']<
            (int)$rule['min_watch_seconds']) {
            throw new DomainException(
                'CLIP_TOO_SHORT'
            );
        }

        $day=BeijingTime::today();

        $used=self::used($db,$uid,$day);

        if ($used+(int)$rule['reward_units']>
            (int)$rule['daily_cap_units']) {
            throw new DomainException('DAILY_CAP');
        }

        // Only one active session per account.
        self::q(
            $db,
            "UPDATE reward_video_watch_sessions
             SET state='cancelled'
             WHERE user_id=?
               AND state IN (
                   'created','playing','paused','ready'
               )",
            [$uid]
        );

        $key=bin2hex(random_bytes(32));
        $playbackToken=bin2hex(random_bytes(32));

        self::q(
            $db,
            "INSERT INTO reward_video_watch_sessions
             (session_key,playback_token_hash,auth_token_hash,user_id,clip_id,
              clip_sha256,min_watch_seconds,
              duration_seconds,reward_units,
              daily_cap_units,state,expires_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,'created',
                DATE_ADD(
                    UTC_TIMESTAMP(3),
                    INTERVAL 1800 SECOND
                )
             )",
            [
                $key,hash('sha256',$playbackToken),$authHash,$uid,$clip['id'],
                $clip['content_sha256'],
                $rule['min_watch_seconds'],
                $clip['duration_seconds'],
                $rule['reward_units'],
                $rule['daily_cap_units']
            ]
        );

        $result=self::shape(
            self::session($db,$uid,$key)
        );

        $result['play_path']=
            '/api/app/v1/reward-videos/'.
            rawurlencode($videoKey).
            '/content?playback_token='.$playbackToken;

        return $result;
    }

    public static function progress(
        PDO $db,int $uid,string $key,
        int $sequence,int $positionMs,
        string $action
    ): array {
        self::lockUser($db,$uid);

        $row=self::session($db,$uid,$key);

        if ((bool)$row['expired']) {
            throw new DomainException(
                'SESSION_EXPIRED'
            );
        }

        if (!in_array(
            $row['state'],
            ['created','playing','paused','ready'],
            true
        )) {
            throw new DomainException(
                'SESSION_UNAVAILABLE'
            );
        }

        self::checkClip($db,$row);

        if ($row['media_accessed_at']===null) {
            throw new DomainException('MEDIA_REQUIRED');
        }

        if (!in_array(
            $action,
            ['play','heartbeat','pause','ended'],
            true
        )
            || $positionMs<0
            || $positionMs>
               (int)$row['duration_seconds']*1000
            || $sequence<1
            || $sequence>1000000) {
            throw new InvalidArgumentException(
                'INVALID_PROGRESS'
            );
        }

        if ($sequence<=(int)$row['last_sequence']) {
            return self::shape($row);
        }

        if ($sequence!==
            (int)$row['last_sequence']+1) {
            throw new DomainException(
                'SEQUENCE_CONFLICT'
            );
        }

        if ($row['state']==='ready') {
            return self::shape($row);
        }

        $valid=(int)$row['valid_watch_ms'];
        $previous=(int)$row['last_position_ms'];
        $elapsed=(int)$row['elapsed_ms'];
        $delta=$positionMs-$previous;
        $state=$row['state'];

        if ($action==='play') {
            if ($state==='playing'
                || abs($delta)>
                   self::POSITION_TOLERANCE_MS) {
                throw new DomainException(
                    'INVALID_PLAY_POSITION'
                );
            }

            $state='playing';

        } elseif ($state==='playing') {

            if ($delta<0
                || $delta>
                   $elapsed+
                   self::POSITION_TOLERANCE_MS
                || $elapsed>
                   self::MAX_HEARTBEAT_MS) {

                // Invalid playback requires a fresh session.
                $state='cancelled';

            } elseif (
                $elapsed>=self::MIN_HEARTBEAT_MS
                && $delta>0
            ) {
                $valid+=min($delta,$elapsed);
            }

            if ($state!=='cancelled' && in_array(
                $action,['pause','ended'],true
            )) {
                $state='paused';
            }

        } else {
            throw new DomainException(
                'PLAY_REQUIRED'
            );
        }

        $required=(int)$row['min_watch_seconds']*1000;

        $valid=min($valid,$required);

        if ($state!=='cancelled' && $valid>=$required) {
            $state='ready';
        }

        self::q(
            $db,
            'UPDATE reward_video_watch_sessions
             SET state=?,
                 valid_watch_ms=?,
                 last_position_ms=?,
                 last_sequence=?,
                 started_at=COALESCE(
                    started_at,UTC_TIMESTAMP(3)
                 ),
                 last_heartbeat_at=UTC_TIMESTAMP(3)
             WHERE id=?',
            [
                $state,$valid,$positionMs,
                $sequence,$row['id']
            ]
        );

        return self::shape(
            self::session($db,$uid,$key)
        );
    }

    public static function claim(
        PDO $db,int $uid,string $key
    ): array {
        self::lockUser($db,$uid);

        $row=self::session($db,$uid,$key);

        if ($row['state']==='claimed') {
            return [
                'credited'=>true,
                'replayed'=>true,
                'reward_units'=>
                    (string)$row['reward_units'],
                'claim_id'=>
                    (string)$row['claim_id'],
                'contribution_entry_id'=>
                    (string)$row['contribution_entry_id']
            ];
        }

        if ((bool)$row['expired']) {
            throw new DomainException(
                'SESSION_EXPIRED'
            );
        }

        if ($row['state']!=='ready'
            || (int)$row['valid_watch_ms']<
               (int)$row['min_watch_seconds']*1000) {
            throw new DomainException(
                'WATCH_TOO_SHORT'
            );
        }

        $rule=self::rule($db);
        $clip=self::checkClip($db,$row);

        // Do not silently change the promised reward.
        foreach ([
            'min_watch_seconds',
            'reward_units',
            'daily_cap_units'
        ] as $field) {
            if ((string)$rule[$field]!==
                (string)$row[$field]) {
                throw new DomainException(
                    'RULE_CHANGED'
                );
            }
        }

        $reward=(int)$row['reward_units'];
        $cap=(int)$rule['daily_cap_units'];

        $day=BeijingTime::today();

        $used=self::used($db,$uid,$day);

        if ($used+$reward>$cap) {
            throw new DomainException('DAILY_CAP');
        }

        // Use a server-issued event, never a client event key.
        $event='watch_'.$key;
        $ledgerEvent='rv_'.$event;

        EngagementCredit::ensureUserAccount(
            $db,$uid
        );

        $entry=ContributionLedger::postWithinTransaction(
            $db,'user',$uid,$uid,
            $ledgerEvent,$reward
        );

        if ($entry['replayed']) {
            throw new DomainException(
                'LEDGER_CONFLICT'
            );
        }

        $entryId=self::q(
            $db,
            'SELECT e.id
             FROM contribution_entries e
             JOIN contribution_accounts a
               ON a.id=e.account_id
             WHERE a.user_id=?
               AND a.merchant_id IS NULL
               AND e.event_key=?
               AND e.revision=?
               AND e.delta_units=?',
            [
                $uid,$ledgerEvent,
                $entry['revision'],$reward
            ]
        )->fetchColumn();

        if ($entryId===false) {
            throw new \RuntimeException(
                'LEDGER_ENTRY_MISSING'
            );
        }

        self::q(
            $db,
            'INSERT INTO reward_video_claims
             (user_id,actor_user_id,video_key,
              event_key,watch_seconds,
              reward_units,claim_day)
             VALUES (?,?,?,?,?,?,?)',
            [
                $uid,$uid,$clip['video_key'],
                $event,
                intdiv(
                    (int)$row['valid_watch_ms'],1000
                ),
                $reward,$day
            ]
        );

        $claimId=$db->lastInsertId();

        self::q(
            $db,
            "UPDATE reward_video_watch_sessions
             SET state='claimed',
                 claim_id=?,
                 contribution_entry_id=?
             WHERE id=?",
            [$claimId,$entryId,$row['id']]
        );

        return [
            'credited'=>true,
            'replayed'=>false,
            'reward_units'=>(string)$reward,
            'claim_id'=>(string)$claimId,
            'contribution_entry_id'=>(string)$entryId,
            'daily_used'=>(string)($used+$reward),
            'daily_cap_units'=>(string)$cap,
            'entry'=>$entry
        ];
    }
}
