-- Credit posting ledger and historical review name snapshots.
-- Real posting remains closed until a verified source is confirmed.

CREATE TABLE reward_campaign_funding_credit_postings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    credit_id BIGINT UNSIGNED NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    funded_after BIGINT UNSIGNED NOT NULL,
    available_after BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcfcp_credit(credit_id),
    KEY idx_rcfcp_account(account_id,id),
    CONSTRAINT fk_rcfcp_account
        FOREIGN KEY(account_id)
        REFERENCES reward_campaign_funding_accounts(id),
    CONSTRAINT fk_rcfcp_credit
        FOREIGN KEY(credit_id)
        REFERENCES reward_campaign_funding_credits(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

ALTER TABLE reward_campaign_reviews
    ADD COLUMN campaign_name_snapshot VARCHAR(120) NULL
        AFTER config_revision;
