<?php
declare(strict_types=1);

namespace app\consumer;

use app\VideoPlaybackService;
use DomainException;
use think\Request;
use think\Response;

/**
 * Consumer playback descriptor for published+approved video versions.
 * signed_url stays null; never claims media channel or reward success.
 */
final class ConsumerVideoPlaybackController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function gateEnabled(): bool
    {
        return getenv('CONSUMER_VIDEO_PLAYBACK_ENABLED') === '1';
    }

    public static function playback(Request $request): Response
    {
        if (!self::gateEnabled()) {
            return self::error('CAPABILITY_DISABLED', 503);
        }
        if ($request->get(false) !== [] || trim((string) $request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        $videoId = $request->route('id');
        if (!is_string($videoId) || !preg_match('/^[1-9][0-9]{0,19}$/D', $videoId)) {
            return self::error('NOT_FOUND', 404);
        }
        try {
            $host = getenv('VALUE_DB_HOST');
            $name = getenv('VALUE_DB_NAME');
            $user = getenv('VALUE_DB_USER');
            $password = getenv('VALUE_DB_PASSWORD');
            $port = getenv('VALUE_DB_PORT') ?: '3306';
            if (!$host || !$name || !$user || $password === false) {
                throw new \RuntimeException('Database unavailable');
            }
            $db = new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $password,
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_TIMEOUT => 3,
                ]
            );
            $db->exec("SET time_zone='+00:00'");
            
            $data = VideoPlaybackService::resolve($db, $videoId);

            require_once dirname(__DIR__)
                . '/VideoPrivateStorage.php';

            $verified=\app\VideoPrivateStorage::open($data);

            fclose($verified['handle']);

            unset(
                $data['object_key'],
                $data['content_sha256']
            );

            $data['playback_kind']='http_range';

            $data['media_url']=
                '/api/app/v1/videos/'.
                rawurlencode($videoId).
                '/playback/media';

            $data['media_channel_verified']=true;

            $data['cover_url']=
                self::coverKey($db,$data)!==null
                    ?'/api/app/v1/videos/'.
                        rawurlencode($videoId).'/cover'
                    :null;


            $data['reward_eligible']=false;
            $data['reward_verified']=false;

            return self::reply(['data' => $data]);

        } catch (DomainException $e) {
            $code = $e->getMessage();
            return match ($code) {
                'NOT_FOUND' => self::error('NOT_FOUND', 404),
                'INVALID_REQUEST' => self::error('INVALID_REQUEST', 422),
                'PLAYBACK_UNAVAILABLE' => self::error('PLAYBACK_UNAVAILABLE', 409),
                'PLAYBACK_DISABLED' => self::error('CAPABILITY_DISABLED', 503),
                default => self::error('SERVICE_UNAVAILABLE', 503),
            };
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }


    public static function media(
        Request $request
    ): Response {
        if (!self::gateEnabled()) {
            return self::error(
                'CAPABILITY_DISABLED',503
            );
        }

        if ($request->get(false)!==[]
            || trim((string)$request->getContent())!=='') {
            return self::error(
                'INVALID_REQUEST',422
            );
        }

        $videoId=$request->route('id');

        if (!is_string($videoId)
            || !preg_match(
                '/\A[1-9][0-9]{0,19}\z/D',
                $videoId
            )
            || (strlen($videoId)===20
                && strcmp(
                    $videoId,
                    '18446744073709551615'
                )>0)) {
            return self::error('NOT_FOUND',404);
        }

        $handle=null;

        try {
            $host = getenv('VALUE_DB_HOST');
            $name = getenv('VALUE_DB_NAME');
            $user = getenv('VALUE_DB_USER');
            $password = getenv('VALUE_DB_PASSWORD');
            $port = getenv('VALUE_DB_PORT') ?: '3306';
            if (!$host || !$name || !$user || $password === false) {
                throw new \RuntimeException('Database unavailable');
            }
            $db = new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $password,
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_TIMEOUT => 3,
                ]
            );
            $db->exec("SET time_zone='+00:00'");
            
            

            $asset=VideoPlaybackService::resolve(
                $db,$videoId
            );

            require_once dirname(__DIR__)
                . '/VideoPrivateStorage.php';

            require_once dirname(__DIR__)
                . '/VideoStreamResponse.php';

            $verified=\app\VideoPrivateStorage::open(
                $asset
            );

            $handle=$verified['handle'];
            $size=$verified['size'];

            $rangeHeader=$request->header('range','');

            try {
                $range=\app\VideoPrivateStorage::range(
                    $size,
                    $rangeHeader
                );
            } catch (DomainException $e) {
                if ($e->getMessage()!==
                    'RANGE_NOT_SATISFIABLE') {
                    throw $e;
                }

                return self::error(
                    'RANGE_NOT_SATISFIABLE',416
                )->header([
                    'Content-Range'=>'bytes */'.$size,
                    'Accept-Ranges'=>'bytes',
                    'Cache-Control'=>'no-store'
                ]);
            }

            // Recheck publication after file verification.
            $current=VideoPlaybackService::resolve(
                $db,$videoId
            );

            if ($current['version_id']!==
                    $asset['version_id']
                || $current['object_key']!==
                    $asset['object_key']
                || !hash_equals(
                    $current['content_sha256'],
                    $asset['content_sha256']
                )) {
                return self::error(
                    'PLAYBACK_UNAVAILABLE',409
                );
            }

            $headers=[
                'Content-Type'=>$verified['mime_type'],
                'Content-Length'=>
                    (string)$range['length'],
                'Accept-Ranges'=>'bytes',
                'Cache-Control'=>'private, no-store',
                'Content-Disposition'=>'inline',
                'X-Content-Type-Options'=>'nosniff'
            ];

            if ($range['status']===206) {
                $headers['Content-Range']=
                    'bytes '.$range['start'].
                    '-'.$range['end'].'/'.$size;
            }

            $response=new \app\VideoStreamResponse(
                $handle,
                $range['status'],
                $range['start'],
                $range['length'],
                $headers
            );

            // Ownership transferred to the response.
            $handle=null;

            return $response;

        } catch (DomainException $e) {
            return match($e->getMessage()) {
                'NOT_FOUND'=>
                    self::error('NOT_FOUND',404),

                'INVALID_REQUEST'=>
                    self::error('INVALID_REQUEST',422),

                'PLAYBACK_UNAVAILABLE',
                'MEDIA_UNAVAILABLE',
                'MEDIA_INTEGRITY_FAILED',
                'INVALID_MEDIA'=>
                    self::error(
                        'PLAYBACK_UNAVAILABLE',409
                    ),

                default=>
                    self::error(
                        'SERVICE_UNAVAILABLE',503
                    )
            };

        } catch (\Throwable $e) {
            return self::error(
                'SERVICE_UNAVAILABLE',503
            );

        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }



    private static function coverKey(
        \PDO $db,array $asset
    ): ?string {
        $q=$db->prepare(
            "SELECT v.cover_key,
                    CAST(v.merchant_id AS CHAR) AS merchant_id
             FROM video_versions v
             JOIN video_content c
               ON c.id=v.video_id
              AND c.merchant_id=v.merchant_id
             WHERE v.id=? AND c.id=?
               AND v.state='published'
               AND c.state='published'"
        );

        $q->execute([
            $asset['version_id'],
            $asset['video_id']
        ]);

        $row=$q->fetch(\PDO::FETCH_ASSOC);

        if (!$row || !is_string($row['cover_key'])) {
            return null;
        }

        $prefix='covers/'.$row['merchant_id'].'-'.
            $asset['version_id'].'-';

        $pattern='~\A'.preg_quote($prefix,'~').
            '[a-f0-9]{64}\.(jpg|png|webp)\z~D';

        return preg_match($pattern,$row['cover_key'])
            ?$row['cover_key']:null;
    }

    public static function cover(
        Request $request
    ): Response {
        if (!self::gateEnabled()) {
            return self::error(
                'CAPABILITY_DISABLED',503
            );
        }

        if ($request->get(false)!==[]
            || trim((string)$request->getContent())!=='') {
            return self::error('INVALID_REQUEST',422);
        }

        $videoId=$request->route('id');

        if (!is_string($videoId)
            || !preg_match(
                '/\A[1-9][0-9]{0,19}\z/D',$videoId
            )
            || (strlen($videoId)===20
                && strcmp(
                    $videoId,'18446744073709551615'
                )>0)) {
            return self::error('NOT_FOUND',404);
        }

        try {
            $host = getenv('VALUE_DB_HOST');
            $name = getenv('VALUE_DB_NAME');
            $user = getenv('VALUE_DB_USER');
            $password = getenv('VALUE_DB_PASSWORD');
            $port = getenv('VALUE_DB_PORT') ?: '3306';
            if (!$host || !$name || !$user || $password === false) {
                throw new \RuntimeException('Database unavailable');
            }
            $db = new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $password,
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_TIMEOUT => 3,
                ]
            );
            $db->exec("SET time_zone='+00:00'");
            
            

            $asset=VideoPlaybackService::resolve(
                $db,$videoId
            );

            $key=self::coverKey($db,$asset);

            if ($key===null) {
                return self::error('NOT_FOUND',404);
            }

            $configured=getenv('VALUE_VIDEO_STORAGE_ROOT');

            if (!is_string($configured)
                || $configured==='') {
                return self::error(
                    'SERVICE_UNAVAILABLE',503
                );
            }

            $root=realpath($configured);

            $public=realpath(
                dirname(__DIR__,2).'/public'
            );

            if ($root===false || $public===false
                || $root===$public
                || str_starts_with($root,$public.'/')
                || str_starts_with($public,$root.'/')) {
                return self::error(
                    'SERVICE_UNAVAILABLE',503
                );
            }

            $directory=$root.'/covers';
            $path=$root.'/'.$key;

            if (is_link($directory)
                || is_link($path)
                || realpath($directory)!==$directory
                || realpath($path)!==$path
                || !is_file($path)
                || !is_readable($path)) {
                return self::error('NOT_FOUND',404);
            }

            $size=filesize($path);

            if ($size===false
                || $size<1 || $size>5242880) {
                return self::error('NOT_FOUND',404);
            }

            $bytes=file_get_contents(
                $path,false,null,0,5242881
            );

            if (!is_string($bytes)
                || strlen($bytes)!==$size) {
                return self::error('NOT_FOUND',404);
            }

            if (!preg_match(
                '/-([a-f0-9]{64})\.(jpg|png|webp)$/D',
                $key,$match
            ) || !hash_equals(
                $match[1],hash('sha256',$bytes)
            )) {
                return self::error('NOT_FOUND',404);
            }

            $mime=match($match[2]){
                'jpg'=>'image/jpeg',
                'png'=>'image/png',
                'webp'=>'image/webp'
            };

            $actual=(new \finfo(FILEINFO_MIME_TYPE))
                ->buffer($bytes);

            if ($actual!==$mime) {
                return self::error('NOT_FOUND',404);
            }

            // Recheck publication before returning bytes.
            $current=VideoPlaybackService::resolve(
                $db,$videoId
            );

            if ($current['version_id']!==$asset['version_id']
                || self::coverKey($db,$current)!==$key) {
                return self::error('NOT_FOUND',404);
            }

            return Response::create(
                $bytes,'html',200
            )->header([
                'Content-Type'=>$mime,
                'Content-Length'=>(string)strlen($bytes),
                'Cache-Control'=>'no-store',
                'X-Content-Type-Options'=>'nosniff'
            ]);

        } catch (DomainException $e) {
            if (in_array(
                $e->getMessage(),
                ['NOT_FOUND','PLAYBACK_UNAVAILABLE'],
                true
            )) {
                return self::error('NOT_FOUND',404);
            }

            return self::error(
                'SERVICE_UNAVAILABLE',503
            );

        } catch (\Throwable $e) {
            return self::error(
                'SERVICE_UNAVAILABLE',503
            );
        }
    }

}
