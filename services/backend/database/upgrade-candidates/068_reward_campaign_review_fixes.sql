-- Independent review repairs: session idempotency, watch duration,
-- unique payment evidence, and idempotent delivery statistics.

ALTER TABLE reward_campaign_watch_sessions
    ADD COLUMN start_request_key CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER session_key,
    ADD COLUMN media_duration_ms INT UNSIGNED NULL
        AFTER min_watch_seconds,
    ADD UNIQUE KEY uq_rcws_user_request (user_id, start_request_key);

ALTER TABLE reward_campaign_funding_credits
    ADD UNIQUE KEY uq_rcfc_source_ref (source_ref);

ALTER TABLE reward_campaign_stat_events
    ADD COLUMN event_key VARCHAR(160)
        CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER event_kind,
    ADD UNIQUE KEY uq_rcse_event_key (event_key);

CREATE TABLE reward_campaign_payment_receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_txn VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    merchant_id BIGINT UNSIGNED NULL,
    funding_party VARCHAR(16) NOT NULL,
    budget_unit VARCHAR(24) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    currency VARCHAR(16) NOT NULL,
    payee_account VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payment_state VARCHAR(24) NOT NULL,
    verified_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcpr_txn (payment_txn),
    KEY idx_rcpr_account (account_id, id),
    CONSTRAINT fk_rcpr_account
        FOREIGN KEY(account_id)
        REFERENCES reward_campaign_funding_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
