<?php
declare(strict_types=1);

namespace app;

use PDO;

require_once __DIR__.'/MemberGiftFoundation.php';

/** Read-only ordinary-member gift qualification. Never grants rewards. */
final class OrdinaryMemberGiftGate
{
    public static function evaluate(PDO $db, int $userId): array
    {
        return MemberGiftFoundation::evaluate($db, $userId);
    }
}
