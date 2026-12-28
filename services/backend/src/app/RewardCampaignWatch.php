<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;
use InvalidArgumentException;

require_once __DIR__.'/RewardCampaignDraft.php';
require_once __DIR__.'/RewardCampaignLifecycle.php';
require_once __DIR__.'/RewardCampaignFundingTransaction.php';
require_once __DIR__.'/RewardCampaignStats.php';
require_once __DIR__.'/MerchantRewardMedia.php';
require_once __DIR__.'/RewardCampaignLock.php';
require_once __DIR__.'/RewardCampaignReservation.php';
require_once __DIR__.'/RewardCampaignFunding.php';
require_once __DIR__.'/RewardCampaignBudget.php';
require_once __DIR__.'/RewardCampaignPolicy.php';
require_once __DIR__.'/RewardCampaignGates.php';
require_once __DIR__.'/BeijingTime.php';

final class RewardCampaignWatch
{
    private const SESSION_SECONDS=1800;
    private const MIN_HEARTBEAT_MS=800;
    private const MAX_HEARTBEAT_MS=6000;
    private const POSITION_SLACK_MS=750;

    private static function q(
        PDO $db,string $sql,array $args=[]
    ):\PDOStatement {
        $st=$db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public static function catalog(PDO $db):array
    {
        if (!RewardCampaignGates::deliveryAllowed($db)) {
            return ['items'=>[],'delivery_enabled'=>false];
        }

        $rows=self::q(
            $db,
            "SELECT
                CAST(c.id AS CHAR) AS campaign_id,
                CAST(c.merchant_id AS CHAR) AS merchant_id,
                CAST(c.version_id AS CHAR) AS version_id,
                c.campaign_name,
                v.reward_units,v.min_watch_seconds,
                v.starts_at,v.ends_at,v.budget_unit,
                v.funding_party,v.total_budget_units,
                v.daily_budget_units,v.revision,
                v.policy_revision
             FROM reward_campaigns c
             JOIN reward_campaign_config_versions v
               ON v.merchant_id=c.merchant_id
              AND v.campaign_id=c.id
             JOIN (
                SELECT merchant_id,campaign_id,
                       MAX(revision) AS revision
                FROM reward_campaign_config_versions
                GROUP BY merchant_id,campaign_id
             ) latest
               ON latest.merchant_id=v.merchant_id
              AND latest.campaign_id=v.campaign_id
              AND latest.revision=v.revision
             WHERE c.state='active'
               AND v.starts_at<=UTC_TIMESTAMP()
               AND v.ends_at>UTC_TIMESTAMP()
             ORDER BY c.id DESC
             LIMIT 50"
        )->fetchAll(PDO::FETCH_ASSOC);

        $items=[];

        foreach ($rows as $row) {
            if (!self::catalogDeliverable($db,$row)) {
                continue;
            }

            $items[]=[
                'campaign_id'=>$row['campaign_id'],
                'merchant_id'=>$row['merchant_id'],
                'title'=>$row['campaign_name'],
                'source'=>'merchant_campaign',
                'reward_units'=>(string)$row['reward_units'],
                'min_watch_seconds'=>
                    (int)$row['min_watch_seconds'],
                'budget_unit'=>$row['budget_unit']
            ];
        }

        return [
            'items'=>$items,
            'delivery_enabled'=>true
        ];
    }

    private static function catalogDeliverable(
        PDO $db,array $row
    ):bool {
        try {
            $merchant=self::q(
                $db,
                "SELECT status,review_status,closed_at
                 FROM merchants WHERE id=?",
                [$row['merchant_id']]
            )->fetch(PDO::FETCH_ASSOC);

            if (
                !$merchant
                ||(int)$merchant['status']!==1
                ||$merchant['review_status']!=='approved'
                ||$merchant['closed_at']!==null
            ) {
                return false;
            }

            $current=RewardCampaignDraft::read(
                $db,$row['merchant_id'],$row['campaign_id']
            );

            $policy=RewardCampaignPolicy::latest(
                $db,$row['merchant_id']
            );

            RewardCampaignPolicy::authorize(
                $policy['policy']??null,$current['config']
            );

            if (
                $policy['revision']
                !==$current['policy_revision']
            ) {
                return false;
            }

            MerchantRewardMedia::inspect(
                $db,$row['merchant_id'],$row['version_id']
            );

            $day=$db->query('SELECT UTC_DATE()')->fetchColumn();
            $opened=$db->inTransaction();

            if (!$opened) {
                $db->beginTransaction();
            }

            try {
                RewardCampaignLock::campaign(
                    $db,$row['merchant_id'],$row['campaign_id']
                );
                $budget=RewardCampaignReservation::balance(
                    $db,$row['merchant_id'],$row['campaign_id'],
                    $current['config'],(string)$day
                );
            } finally {
                if (!$opened&&$db->inTransaction()) {
                    $db->rollBack();
                }
            }

            $need=RewardCampaignBudget::cost(
                $row['budget_unit'],
                (int)$row['reward_units']
            );

            if ((int)$budget['available']<$need) {
                return false;
            }

            $party=$row['funding_party'];
            $owner=$party==='platform'
                ?'platform'
                :'merchant:'.$row['merchant_id'];
            $account=self::q(
                $db,
                "SELECT available_units
                 FROM reward_campaign_funding_accounts
                 WHERE owner_key=? AND budget_unit=?",
                [$owner,$row['budget_unit']]
            )->fetch(PDO::FETCH_ASSOC);

            return $account
                &&(int)$account['available_units']>=$need;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function start(
        PDO $db,int $uid,string $authToken,
        string $merchant,string $campaign,
        string $requestKey
    ):array {
        if (!preg_match(
            '/\A[a-z0-9_-]{8,80}\z/D',$requestKey
        )) {
            throw new InvalidArgumentException(
                'INVALID_KEY'
            );
        }

        try {
        $started=RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$uid,$authToken,$merchant,
                $campaign,$requestKey
            ) {
                RewardCampaignLock::user($db,$uid);

                $openPreview=self::q(
                    $db,
                    "SELECT
                        CAST(merchant_id AS CHAR) AS merchant_id,
                        CAST(campaign_id AS CHAR) AS campaign_id
                     FROM reward_campaign_watch_sessions
                     WHERE user_id=?
                       AND state IN (
                            'created','watching','paused','ready'
                       )",
                    [$uid]
                )->fetchAll(PDO::FETCH_ASSOC);

                $locks=[[$merchant,$campaign]];

                foreach ($openPreview as $item) {
                    $locks[]=[
                        $item['merchant_id'],
                        $item['campaign_id']
                    ];
                }

                usort(
                    $locks,
                    static function(array $a,array $b):int {
                        $m=strcmp($a[0],$b[0]);
                        return $m!==0?$m:strcmp($a[1],$b[1]);
                    }
                );

                $seen=[];

                foreach ($locks as [$lockMerchant,$lockCampaign]) {
                    $key=$lockMerchant.'|'.$lockCampaign;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key]=true;
                    RewardCampaignLock::campaign(
                        $db,$lockMerchant,$lockCampaign
                    );
                }

                $replay=self::q(
                    $db,
                    "SELECT
                        CAST(id AS CHAR) AS id,
                        CAST(campaign_id AS CHAR)
                            AS campaign_id,
                        CAST(merchant_id AS CHAR)
                            AS merchant_id,
                        session_key,state,min_watch_seconds,
                        reward_units,reservation_key,
                        expires_at<=UTC_TIMESTAMP(3) AS expired
                     FROM reward_campaign_watch_sessions
                     WHERE user_id=? AND start_request_key=?
                     FOR UPDATE",
                    [$uid,$requestKey]
                )->fetch(PDO::FETCH_ASSOC);

                if ($replay) {
                    if (
                        $replay['merchant_id']!==$merchant
                        ||$replay['campaign_id']!==$campaign
                    ) {
                        throw new DomainException(
                            'IDEMPOTENCY_CONFLICT'
                        );
                    }

                    if (
                        in_array(
                            $replay['state'],
                            [
                                'created','watching',
                                'paused','ready'
                            ],
                            true
                        )
                        &&!(bool)$replay['expired']
                    ) {
                        return self::resumeExisting(
                            $db,$uid,$replay,$authToken
                        );
                    }

                    throw new DomainException(
                        'WATCH_REQUEST_CLOSED'
                    );
                }

                $open=RewardCampaignLock::userOpenSessions(
                    $db,$uid
                );

                foreach ($open as $session) {
                    if ((bool)$session['expired']) {
                        self::closeSessionWithin(
                            $db,$uid,$session,'expired'
                        );
                        continue;
                    }

                    if (
                        $session['merchant_id']===$merchant
                        &&$session['campaign_id']===$campaign
                    ) {
                        return self::resumeExisting(
                            $db,$uid,$session,$authToken
                        );
                    }

                    self::closeSessionWithin(
                        $db,$uid,$session,'cancelled'
                    );
                }

                $current=RewardCampaignDraft::read(
                    $db,$merchant,$campaign
                );

                if ($current['state']!=='active') {
                    throw new DomainException(
                        'CAMPAIGN_NOT_ACTIVE'
                    );
                }

                RewardCampaignLifecycle::assertStartable(
                    $db,$merchant,$campaign,$current
                );

                self::assertWatchQuota(
                    $db,$uid,$campaign,$current
                );

                $media=MerchantRewardMedia::inspect(
                    $db,$merchant,$current['version_id']
                );

                $sessionKey=hash(
                    'sha256',
                    $uid.'|'.$campaign.'|'.bin2hex(
                        random_bytes(16)
                    )
                );
                $playback=bin2hex(random_bytes(32));
                $reservationKey=hash(
                    'sha256','watch|'.$sessionKey
                );

                $held=RewardCampaignFundingTransaction::reserveWithin(
                    $db,$merchant,$campaign,$reservationKey
                );

                self::q(
                    $db,
                    'INSERT INTO reward_campaign_watch_sessions
                     (
                        session_key,start_request_key,
                        playback_token_hash,
                        auth_token_hash,user_id,merchant_id,
                        campaign_id,version_id,reservation_id,
                        reservation_key,min_watch_seconds,
                        media_duration_ms,reward_units,
                        expires_at
                     )
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,
                        DATE_ADD(
                            UTC_TIMESTAMP(3),
                            INTERVAL '.self::SESSION_SECONDS.' SECOND
                        )
                     )',
                    [
                        $sessionKey,$requestKey,
                        hash('sha256',$playback),
                        hash('sha256',$authToken),
                        $uid,$merchant,$campaign,
                        $current['version_id'],
                        $held['reservation']['id'],
                        $reservationKey,
                        $current['config']['min_watch_seconds'],
                        $media['duration_ms'],
                        $current['config']['reward_units']
                    ]
                );

                $sessionId=(string)$db->lastInsertId();

                RewardCampaignStats::recordWithin(
                    $db,$merchant,$campaign,(string)$uid,
                    $sessionId,'play_start',
                    'play:'.$sessionId
                );

                $created=self::q(
                    $db,
                    "SELECT expires_at
                     FROM reward_campaign_watch_sessions
                     WHERE id=?",
                    [$sessionId]
                )->fetch(PDO::FETCH_ASSOC);

                return [
                    'session_key'=>$sessionKey,
                    'playback_token'=>$playback,
                    'source'=>'merchant_campaign',
                    'merchant_id'=>$merchant,
                    'campaign_id'=>$campaign,
                    'min_watch_seconds'=>
                        $current['config']['min_watch_seconds'],
                    'reward_units'=>
                        (string)$current['config']['reward_units'],
                    'state'=>'created',
                    'valid_watch_ms'=>0,
                    'last_sequence'=>0,
                    'last_position_ms'=>0,
                    'expires_at'=>$created['expires_at']??null,
                    'can_claim'=>false,
                    'replayed'=>false
                ];
            }
        );
        if (isset($started['_denied'])) {
            throw new DomainException(
                (string)$started['_denied']
            );
        }

        return $started;
        } catch (DomainException $e) {
            self::recordShortfall(
                $db,$uid,$merchant,$campaign,
                $requestKey,$e->getMessage()
            );
            throw $e;
        }
    }

    public static function progress(
        PDO $db,int $uid,string $authToken,
        string $sessionKey,string $playbackToken,
        int $positionMs,int $sequence,string $state
    ):array {
        if (!in_array(
            $state,['watching','paused','ended'],true
        )) {
            throw new InvalidArgumentException(
                'INVALID_WATCH_STATE'
            );
        }

        if ($positionMs<0||$sequence<1) {
            throw new InvalidArgumentException(
                'INVALID_WATCH_PROGRESS'
            );
        }

        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$uid,$authToken,$sessionKey,
                $playbackToken,$positionMs,$sequence,$state
            ) {
                RewardCampaignLock::user($db,$uid);
                $preview=self::q(
                    $db,
                    "SELECT
                        CAST(merchant_id AS CHAR)
                            AS merchant_id,
                        CAST(campaign_id AS CHAR)
                            AS campaign_id
                     FROM reward_campaign_watch_sessions
                     WHERE user_id=? AND session_key=?",
                    [$uid,$sessionKey]
                )->fetch(PDO::FETCH_ASSOC);

                if (!$preview) {
                    throw new DomainException('NOT_FOUND');
                }

                RewardCampaignLock::campaign(
                    $db,$preview['merchant_id'],
                    $preview['campaign_id']
                );

                $row=self::session(
                    $db,$uid,$sessionKey,
                    $authToken,$playbackToken
                );

                if (in_array(
                    $row['state'],
                    ['cancelled','expired','claimed'],
                    true
                )) {
                    throw new DomainException(
                        'SESSION_CLOSED'
                    );
                }

                if ((bool)$row['expired']) {
                    throw new DomainException(
                        'SESSION_EXPIRED'
                    );
                }

                self::assertExistingSession($db,$row);

                $last=(int)$row['last_sequence'];

                if ($sequence===$last&&$last>0) {
                    $samePosition=
                        $positionMs===(int)$row['last_position_ms'];
                    $sameState=
                        (string)($row['last_request_state']??'')
                        ===$state;

                    if ($samePosition&&$sameState) {
                        return self::progressSnapshot(
                            $sessionKey,$row
                        );
                    }

                    throw new DomainException(
                        'WATCH_SEQUENCE_CONFLICT'
                    );
                }

                if ($row['state']==='ready') {
                    return self::progressSnapshot(
                        $sessionKey,$row
                    );
                }

                if ($row['media_accessed_at']===null) {
                    throw new DomainException(
                        'MEDIA_ACCESS_REQUIRED'
                    );
                }

                if ($sequence<$last) {
                    throw new DomainException(
                        'WATCH_SEQUENCE_REPLAY'
                    );
                }

                if ($last>0&&$sequence!==$last+1) {
                    throw new DomainException(
                        'WATCH_SEQUENCE_GAP'
                    );
                }

                $duration=(int)($row['media_duration_ms']??0);

                if (
                    $duration>0
                    &&$positionMs>$duration+1000
                ) {
                    throw new DomainException(
                        'WATCH_POSITION_INVALID'
                    );
                }

                if (
                    $positionMs<(int)$row['last_position_ms']
                ) {
                    throw new DomainException(
                        'WATCH_POSITION_REGRESS'
                    );
                }

                $nowMs=self::nowMs();
                $valid=(int)$row['valid_watch_ms'];
                $delta=null;

                if ($row['last_heartbeat_at']!==null) {
                    $delta=$nowMs-self::stampMs(
                        $row['last_heartbeat_at']
                    );
                }

                $wasWatching=in_array(
                    $row['state'],['watching'],true
                );
                $accumulating=$wasWatching
                    &&in_array($state,['watching','ended'],true);

                if (
                    $accumulating
                    &&$delta!==null
                    &&$delta>=self::MIN_HEARTBEAT_MS
                    &&$delta<=self::MAX_HEARTBEAT_MS
                ) {
                    $moved=$positionMs
                        -(int)$row['last_position_ms'];

                    if (
                        $moved>$delta+self::POSITION_SLACK_MS
                    ) {
                        throw new DomainException(
                            'WATCH_POSITION_JUMP'
                        );
                    }

                    $valid+=min($delta,max(0,$moved));
                }

                $next=$state==='paused'
                    ?'paused'
                    :'watching';

                if (
                    $state==='ended'
                    &&$valid
                        >=(int)$row['min_watch_seconds']*1000
                ) {
                    $next='ready';
                }

                self::q(
                    $db,
                    'UPDATE reward_campaign_watch_sessions
                     SET state=?,valid_watch_ms=?,
                         last_position_ms=?,
                         last_sequence=?,
                         last_request_state=?,
                         started_at=COALESCE(
                            started_at,UTC_TIMESTAMP(3)
                         ),
                         last_heartbeat_at=UTC_TIMESTAMP(3),
                         updated_at=UTC_TIMESTAMP(3)
                     WHERE id=?',
                    [
                        $next,$valid,$positionMs,
                        $sequence,$state,$row['id']
                    ]
                );

                if (
                    $next==='ready'
                    &&$row['state']!=='ready'
                ) {
                    RewardCampaignStats::recordWithin(
                        $db,$row['merchant_id'],
                        $row['campaign_id'],(string)$uid,
                        $row['id'],'valid_watch',
                        'watch:'.$row['id']
                    );
                }

                $row['state']=$next;
                $row['valid_watch_ms']=$valid;
                $row['last_position_ms']=$positionMs;
                $row['last_sequence']=$sequence;
                $row['last_request_state']=$state;

                return self::progressSnapshot(
                    $sessionKey,$row
                );
            }
        );
    }

    public static function cancel(
        PDO $db,int $uid,string $authToken,
        string $sessionKey
    ):array {
        return RewardCampaignFundingTransaction::run(
            $db,
            function() use (
                $db,$uid,$authToken,$sessionKey
            ) {
                RewardCampaignLock::user($db,$uid);
                $preview=self::q(
                    $db,
                    "SELECT
                        CAST(merchant_id AS CHAR)
                            AS merchant_id,
                        CAST(campaign_id AS CHAR)
                            AS campaign_id
                     FROM reward_campaign_watch_sessions
                     WHERE user_id=? AND session_key=?",
                    [$uid,$sessionKey]
                )->fetch(PDO::FETCH_ASSOC);

                if (!$preview) {
                    throw new DomainException('NOT_FOUND');
                }

                RewardCampaignLock::campaign(
                    $db,$preview['merchant_id'],
                    $preview['campaign_id']
                );

                $row=self::session(
                    $db,$uid,$sessionKey,$authToken,null
                );

                if ($row['state']==='cancelled') {
                    return [
                        'state'=>'cancelled',
                        'replayed'=>true
                    ];
                }

                if (in_array(
                    $row['state'],
                    ['claimed','expired'],
                    true
                )) {
                    throw new DomainException(
                        'SESSION_CLOSED'
                    );
                }

                self::q(
                    $db,
                    "UPDATE reward_campaign_watch_sessions
                     SET state='cancelled',
                         updated_at=UTC_TIMESTAMP(3)
                     WHERE id=?",
                    [$row['id']]
                );

                RewardCampaignFundingTransaction::settleWithin(
                    $db,$row['merchant_id'],
                    $row['campaign_id'],
                    $row['reservation_key'],
                    'released'
                );

                return [
                    'state'=>'cancelled',
                    'replayed'=>false
                ];
            }
        );
    }

    public static function authorizeMedia(
        PDO $db,string $playbackToken
    ):array {
        $row=self::q(
            $db,
            "SELECT
                CAST(w.id AS CHAR) AS id,
                CAST(w.user_id AS CHAR) AS user_id,
                CAST(w.merchant_id AS CHAR) AS merchant_id,
                CAST(w.campaign_id AS CHAR) AS campaign_id,
                CAST(w.version_id AS CHAR) AS version_id,
                w.reservation_key,w.state,
                w.expires_at<=UTC_TIMESTAMP(3) AS expired
             FROM reward_campaign_watch_sessions w
             JOIN users u ON u.id=w.user_id
             JOIN auth_sessions a
               ON a.token_hash=w.auth_token_hash
              AND a.user_id=w.user_id
              AND a.portal='consumer'
              AND a.merchant_id IS NULL
              AND a.revoked_at IS NULL
              AND a.expires_at>UTC_TIMESTAMP()
             WHERE w.playback_token_hash=?
               AND u.status=1
             LIMIT 1",
            [hash('sha256',$playbackToken)]
        )->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException('UNAUTHENTICATED');
        }

        if ((bool)$row['expired']) {
            throw new DomainException('SESSION_EXPIRED');
        }

        if (in_array(
            $row['state'],
            ['cancelled','expired','claimed'],
            true
        )) {
            throw new DomainException('SESSION_CLOSED');
        }

        self::assertExistingSession($db,$row,false);

        return $row;
    }

    public static function recordMediaAccess(
        PDO $db,string $playbackToken
    ):array {
        $session=self::authorizeMedia($db,$playbackToken);

        RewardCampaignLock::user(
            $db,(int)$session['user_id']
        );
        RewardCampaignLock::campaign(
            $db,$session['merchant_id'],
            $session['campaign_id']
        );

        $row=self::authorizeMedia($db,$playbackToken);

        self::q(
            $db,
            'UPDATE reward_campaign_watch_sessions
             SET media_accessed_at=COALESCE(
                    media_accessed_at,UTC_TIMESTAMP(3)
                 ),
                 updated_at=UTC_TIMESTAMP(3)
             WHERE id=?',
            [$row['id']]
        );

        RewardCampaignStats::recordWithin(
            $db,$row['merchant_id'],$row['campaign_id'],
            $row['user_id'],$row['id'],'media_access',
            'media:'.$row['id']
        );

        return $row;
    }

    public static function markMedia(
        PDO $db,string $playbackToken,?int $uid=null
    ):array {
        $row=self::recordMediaAccess($db,$playbackToken);

        if (
            $uid!==null
            &&(int)$row['user_id']!==$uid
        ) {
            throw new DomainException('FORBIDDEN');
        }

        return $row;
    }

    private static function resumeExisting(
        PDO $db,int $uid,array $session,string $authToken
    ):array {
        try {
            self::assertExistingSession($db,$session);
            return self::reissue($db,$session,$authToken);
        } catch (DomainException $e) {
            self::closeSessionWithin(
                $db,$uid,$session,'cancelled'
            );

            return ['_denied'=>$e->getMessage()];
        }
    }

    private static function assertExistingSession(
        PDO $db,array $session,bool $lockHold=true
    ):void {
        $current=RewardCampaignDraft::read(
            $db,$session['merchant_id'],
            $session['campaign_id']
        );

        RewardCampaignLifecycle::assertExistingWatch(
            $db,$session['merchant_id'],
            $session['campaign_id'],$current,
            (string)$session['reservation_key'],
            $lockHold
        );
    }

    private static function reissue(
        PDO $db,array $session,string $authToken
    ):array {
        $playback=bin2hex(random_bytes(32));

        self::q(
            $db,
            'UPDATE reward_campaign_watch_sessions
             SET playback_token_hash=?,
                 auth_token_hash=?,
                 updated_at=UTC_TIMESTAMP(3)
             WHERE id=?',
            [
                hash('sha256',$playback),
                hash('sha256',$authToken),
                $session['id']
            ]
        );

        $full=self::q(
            $db,
            "SELECT session_key,min_watch_seconds,
                    reward_units,state,valid_watch_ms,
                    last_sequence,last_position_ms,
                    expires_at,media_accessed_at,
                    CAST(campaign_id AS CHAR) AS campaign_id,
                    CAST(merchant_id AS CHAR) AS merchant_id
             FROM reward_campaign_watch_sessions
             WHERE id=?",
            [$session['id']]
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'session_key'=>$full['session_key'],
            'playback_token'=>$playback,
            'source'=>'merchant_campaign',
            'merchant_id'=>$full['merchant_id'],
            'campaign_id'=>$full['campaign_id'],
            'min_watch_seconds'=>(int)$full['min_watch_seconds'],
            'reward_units'=>(string)$full['reward_units'],
            'state'=>$full['state'],
            'valid_watch_ms'=>(int)$full['valid_watch_ms'],
            'last_sequence'=>(int)$full['last_sequence'],
            'last_position_ms'=>(int)$full['last_position_ms'],
            'expires_at'=>$full['expires_at'],
            'can_claim'=>$full['state']==='ready'
                &&$full['media_accessed_at']!==null,
            'replayed'=>true
        ];
    }

    private static function progressSnapshot(
        string $sessionKey,array $row
    ):array {
        return [
            'session_key'=>$sessionKey,
            'state'=>$row['state'],
            'valid_watch_ms'=>(int)$row['valid_watch_ms'],
            'min_watch_seconds'=>(int)$row['min_watch_seconds'],
            'last_sequence'=>(int)$row['last_sequence'],
            'last_position_ms'=>(int)$row['last_position_ms'],
            'can_claim'=>$row['state']==='ready'
        ];
    }

    private static function recordShortfall(
        PDO $db,int $uid,string $merchant,
        string $campaign,string $requestKey,string $code
    ):void {
        $kind=null;

        if ($code==='INSUFFICIENT_FUNDS') {
            $kind='funding_shortfall';
        } elseif ($code==='INSUFFICIENT_CAMPAIGN_BUDGET') {
            $kind='budget_shortfall';
        }

        if ($kind===null) {
            return;
        }

        try {
            RewardCampaignFundingTransaction::run(
                $db,
                function() use (
                    $db,$uid,$merchant,$campaign,
                    $requestKey,$kind
                ) {
                    RewardCampaignStats::recordWithin(
                        $db,$merchant,$campaign,(string)$uid,
                        null,$kind,
                        $kind.':'.$uid.':'.$campaign.':'
                            .$requestKey
                    );
                }
            );
        } catch (\Throwable $e) {
            // Statistics must not change the original business error.
        }
    }

    private static function closeSessionWithin(
        PDO $db,int $uid,array $session,string $state
    ):void {
        RewardCampaignLock::campaign(
            $db,$session['merchant_id'],
            $session['campaign_id']
        );

        self::q(
            $db,
            'UPDATE reward_campaign_watch_sessions
             SET state=?,updated_at=UTC_TIMESTAMP(3)
             WHERE id=? AND user_id=?',
            [$state,$session['id'],$uid]
        );

        RewardCampaignFundingTransaction::settleWithin(
            $db,$session['merchant_id'],
            $session['campaign_id'],
            $session['reservation_key'],
            'released'
        );
    }

    private static function assertWatchQuota(
        PDO $db,int $uid,string $campaign,array $current
    ):void {
        $today=(int)self::q(
            $db,
            "SELECT COUNT(*)
             FROM reward_campaign_claims
             WHERE user_id=?
               AND campaign_id=?
               AND created_at>=?
               AND created_at<?",
            [
                $uid,
                $campaign,
                BeijingTime::utcStartOfDay(BeijingTime::today()),
                BeijingTime::utcStartOfNextDay(BeijingTime::today())
            ]
        )->fetchColumn();

        if (
            $today
            >=(int)$current['config']['daily_claim_limit']
        ) {
            throw new DomainException(
                'DAILY_CLAIM_LIMIT'
            );
        }

        if (
            !$current['config']['repeat_reward_enabled']
            &&$today>0
        ) {
            throw new DomainException(
                'REPEAT_REWARD_DISABLED'
            );
        }
    }

    private static function session(
        PDO $db,int $uid,string $sessionKey,
        string $authToken,?string $playbackToken
    ):array {
        $row=RewardCampaignLock::sessionByKey(
            $db,$uid,$sessionKey
        );

        if (!hash_equals(
            $row['auth_token_hash'],
            hash('sha256',$authToken)
        )) {
            throw new DomainException('FORBIDDEN');
        }

        if (
            $playbackToken!==null
            &&!hash_equals(
                $row['playback_token_hash'],
                hash('sha256',$playbackToken)
            )
        ) {
            throw new DomainException('FORBIDDEN');
        }

        return $row;
    }

    private static function nowMs():int
    {
        return (int)floor(microtime(true)*1000);
    }

    private static function stampMs(string $stamp):int
    {
        $utc=new \DateTimeZone('UTC');
        $dt=\DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.v',$stamp,$utc
        );

        if (!$dt) {
            $dt=\DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',$stamp,$utc
            );
        }

        if (!$dt) {
            $dt=new \DateTimeImmutable($stamp,$utc);
        }

        return ((int)$dt->format('U'))*1000
            +(int)$dt->format('v');
    }
}
