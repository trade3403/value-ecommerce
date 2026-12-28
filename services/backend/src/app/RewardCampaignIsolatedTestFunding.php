<?php
declare(strict_types=1);

namespace app;

use PDO;

/**
 * Isolated test-only funding adapter.
 * Never activates unless the connected database name matches
 * the isolated test pattern AND the explicit test flag is set.
 * Production/preview databases cannot enable this adapter.
 */
final class RewardCampaignIsolatedTestFunding
{
    public static function allowed(PDO $db):bool
    {
        if (
            getenv(
                'VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING'
            )!=='1'
        ) {
            return false;
        }

        $name=(string)$db->query(
            'SELECT DATABASE()'
        )->fetchColumn();

        return preg_match(
            '/\Ave_budget_reserve_test_[0-9]+_[0-9]+\z/D',
            $name
        )===1;
    }
}
