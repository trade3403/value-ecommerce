<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;

require_once __DIR__.'/RewardCampaignPaymentVerification.php';
require_once __DIR__.'/RewardCampaignIsolatedTestFunding.php';

/**
 * Unified posting/delivery gates.
 * Real payment channel is unconfirmed, so official posting and
 * delivery stay closed even if environment flags are set to 1.
 */
final class RewardCampaignGates
{
    public static function postingFlagOn():bool
    {
        return getenv(
            'VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED'
        )==='1';
    }

    public static function deliveryFlagOn():bool
    {
        return getenv(
            'VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED'
        )==='1';
    }

    public static function postingAllowed(PDO $db):bool
    {
        if (RewardCampaignIsolatedTestFunding::allowed($db)) {
            return true;
        }

        return self::postingFlagOn()
            &&RewardCampaignPaymentVerification::channelAvailable();
    }

    public static function deliveryAllowed(PDO $db):bool
    {
        if (RewardCampaignIsolatedTestFunding::allowed($db)) {
            return true;
        }

        return self::deliveryFlagOn()
            &&self::postingFlagOn()
            &&RewardCampaignPaymentVerification::channelAvailable();
    }

    public static function assertDelivery(PDO $db):void
    {
        if (!self::deliveryAllowed($db)) {
            if (
                !RewardCampaignIsolatedTestFunding::allowed($db)
                &&(
                    !self::deliveryFlagOn()
                    ||!self::postingFlagOn()
                )
            ) {
                throw new DomainException(
                    self::deliveryFlagOn()
                        ?'FUNDING_SOURCE_UNAVAILABLE'
                        :'CAMPAIGN_DELIVERY_DISABLED'
                );
            }

            throw new DomainException(
                'FUNDING_SOURCE_UNAVAILABLE'
            );
        }
    }

    public static function assertPosting(PDO $db):void
    {
        if (self::postingAllowed($db)) {
            return;
        }

        if (
            !RewardCampaignIsolatedTestFunding::allowed($db)
            &&!self::postingFlagOn()
        ) {
            throw new DomainException(
                'FUNDING_POSTING_DISABLED'
            );
        }

        throw new DomainException(
            'FUNDING_PAYMENT_CHANNEL_UNAVAILABLE'
        );
    }
}
