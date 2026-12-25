<?php
declare(strict_types=1);

namespace app;

/** Local 8181 merchant catalog ops. CI keeps its original fail-closed gates. */
final class LocalMerchantOps
{
    public static function enabled(): bool
    {
        return getenv('VALUE_LOCAL_MERCHANT_OPS') === '1';
    }

    public static function draftsEnabled(): bool
    {
        return self::enabled()
            || (getenv('VALUE_CI_MERCHANT_DRAFTS') === '1'
                && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
                && getenv('VALUE_DB_NAME') === 'value_ecommerce_ci'
                && getenv('VALUE_CI_USE_V2') === '1');
    }

    public static function reviewsEnabled(): bool
    {
        return self::enabled()
            || (getenv('VALUE_CI_MERCHANT_REVIEWS') === '1'
                && getenv('VALUE_CI_MERCHANT_DRAFTS') === '1'
                && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
                && getenv('VALUE_DB_NAME') === 'value_ecommerce_ci'
                && getenv('VALUE_CI_USE_V2') === '1');
    }

    public static function imagesEnabled(): bool
    {
        return self::enabled()
            || (getenv('VALUE_CI_MERCHANT_IMAGES') === '1'
                && getenv('VALUE_CI_MERCHANT_DRAFTS') === '1'
                && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
                && getenv('VALUE_DB_NAME') === 'value_ecommerce_ci'
                && getenv('VALUE_CI_USE_V2') === '1');
    }
}
