<?php
declare(strict_types=1);

namespace app;

use PDO;
use DomainException;

/**
 * Trusted payment receipt verification.
 * No real payment channel is confirmed, so posting stays closed
 * even when the environment flag is enabled.
 */
final class RewardCampaignPaymentVerification
{
    public static function channelAvailable():bool
    {
        return false;
    }

    public static function assertVerified(
        PDO $db,array $credit
    ):array {
        if (!self::channelAvailable()) {
            throw new DomainException(
                'FUNDING_PAYMENT_CHANNEL_UNAVAILABLE'
            );
        }

        $st=$db->prepare(
            "SELECT
                CAST(id AS CHAR) AS id,
                CAST(account_id AS CHAR) AS account_id,
                CAST(merchant_id AS CHAR) AS merchant_id,
                funding_party,budget_unit,
                CAST(amount AS CHAR) AS amount,
                currency,payee_account,payment_state,
                payment_txn
             FROM reward_campaign_payment_receipts
             WHERE payment_txn=?
             FOR UPDATE"
        );
        $st->execute([$credit['source_ref']]);
        $row=$st->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new DomainException(
                'FUNDING_SOURCE_UNVERIFIED'
            );
        }

        if ($row['payment_state']!=='paid') {
            throw new DomainException(
                'FUNDING_PAYMENT_NOT_PAID'
            );
        }

        if (
            $row['account_id']!==$credit['account_id']
            ||(string)$row['amount']!==(string)$credit['amount']
            ||$row['budget_unit']!==$credit['budget_unit']
            ||$row['funding_party']!==$credit['funding_party']
        ) {
            throw new DomainException(
                'FUNDING_PAYMENT_MISMATCH'
            );
        }

        $used=$db->prepare(
            "SELECT CAST(id AS CHAR) AS id
             FROM reward_campaign_funding_credits
             WHERE source_ref=? AND state='posted'
               AND id<>?
             FOR UPDATE"
        );
        $used->execute([
            $credit['source_ref'],$credit['id']
        ]);

        if ($used->fetchColumn()!==false) {
            throw new DomainException(
                'CREDIT_SOURCE_DUPLICATE'
            );
        }

        return $row;
    }
}
