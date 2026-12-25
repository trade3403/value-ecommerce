<?php
declare(strict_types=1);

namespace app\consumer;

use app\LegalDocumentOps;
use DomainException;
use think\Request;
use think\Response;

final class ConsumerLegalController
{
    private static function reply(array $data, int $status = 200): Response
    {
        return json($data, $status)->header(['Cache-Control' => 'no-store']);
    }

    private static function error(string $code, int $status): Response
    {
        return self::reply(['code' => $code, 'message' => $code], $status);
    }

    private static function db(): \PDO
    {
        $host = getenv('VALUE_DB_HOST');
        $name = getenv('VALUE_DB_NAME');
        $user = getenv('VALUE_DB_USER');
        $password = getenv('VALUE_DB_PASSWORD');
        $port = getenv('VALUE_DB_PORT') ?: '3306';
        if (!$host || !$name || !$user || $password === false) {
            throw new \RuntimeException('Database unavailable');
        }
        $pdo = new \PDO(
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
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    public static function show(Request $request, string $docKey): Response
    {
        $query = $request->get(false);
        if (!is_array($query) || trim((string)$request->getContent()) !== '') {
            return self::error('INVALID_REQUEST', 422);
        }
        foreach (['empty', 'query_failed', 'unavailable', 'unauthorized', 'partial', 'long'] as $flag) {
            unset($query[$flag]);
        }
        if ($query !== []) {
            return self::error('INVALID_REQUEST', 422);
        }
        try {
            require_once dirname(__DIR__).'/LegalDocumentOps.php';
            return self::reply(['data' => LegalDocumentOps::publicRead(self::db(), $docKey)]);
        } catch (DomainException $e) {
            return self::error($e->getMessage() === 'LEGAL_DISABLED' ? 'SERVICE_UNAVAILABLE' : 'INVALID_REQUEST', $e->getMessage() === 'LEGAL_DISABLED' ? 503 : 422);
        } catch (\InvalidArgumentException) {
            return self::error('INVALID_REQUEST', 422);
        } catch (\Throwable) {
            return self::error('SERVICE_UNAVAILABLE', 503);
        }
    }
}
