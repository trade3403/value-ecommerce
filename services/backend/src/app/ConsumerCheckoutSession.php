<?php
declare(strict_types=1);
namespace app;

require_once __DIR__ . '/consumer/ConsumerCapability.php';

use PDO;
use DomainException;

/** Adapter for C's consumer bearer-session contract. No HTTP route or session issuance.
 * This resolves identity only; checkout still requires an independent resource policy.
 */
final class ConsumerCheckoutSession
{
    public static function authenticator(string $bearer): callable
    {
        if (!\app\consumer\ConsumerCapability::enabledUnlessOff('CONSUMER_AUTH_ENABLED')) throw new DomainException('CHECKOUT_DISABLED');
        if (!preg_match('/^[0-9a-f]{64}$/D',$bearer)) throw new DomainException('FORBIDDEN');
        $hash=hash('sha256',$bearer);
        return static function(PDO $db)use($hash):?string {
            if (!$db->inTransaction()) throw new \LogicException('Transaction required');
            if (!\app\consumer\ConsumerCapability::enabledUnlessOff('CONSUMER_AUTH_ENABLED')) return null;
            $s=$db->prepare("SELECT a.user_id FROM auth_sessions a JOIN users u ON u.id=a.user_id WHERE a.token_hash=? AND a.portal='consumer' AND a.merchant_id IS NULL AND a.revoked_at IS NULL AND a.expires_at>UTC_TIMESTAMP() AND u.status=1 FOR UPDATE");
            $s->execute([$hash]);$id=$s->fetchColumn();
            return $id===false?null:(string)$id;
        };
    }
}
