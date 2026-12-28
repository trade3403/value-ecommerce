-- Auditable funding credit applications.
-- Real posting stays closed until a verified source is confirmed.

CREATE TABLE reward_campaign_funding_credits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    merchant_id BIGINT UNSIGNED NULL,
    funding_party VARCHAR(16) NOT NULL,
    budget_unit VARCHAR(24) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    source_kind VARCHAR(32) NOT NULL,
    source_ref VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evidence_note VARCHAR(500) NOT NULL,
    state VARCHAR(24) NOT NULL DEFAULT 'pending_review',
    applicant_user_id BIGINT UNSIGNED NOT NULL,
    reviewer_user_id BIGINT UNSIGNED NULL,
    review_reason VARCHAR(500) NULL,
    posted_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    reviewed_at DATETIME(3) NULL,
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcfc_source(source_kind,source_ref),
    KEY idx_rcfc_account(account_id,state,id),
    KEY idx_rcfc_merchant(merchant_id,id),
    CONSTRAINT fk_rcfc_account
        FOREIGN KEY(account_id)
        REFERENCES reward_campaign_funding_accounts(id),
    CONSTRAINT fk_rcfc_merchant
        FOREIGN KEY(merchant_id) REFERENCES merchants(id),
    CONSTRAINT fk_rcfc_applicant
        FOREIGN KEY(applicant_user_id) REFERENCES users(id),
    CONSTRAINT fk_rcfc_reviewer
        FOREIGN KEY(reviewer_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_funding_credit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    credit_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(32) NOT NULL,
    from_state VARCHAR(24) NULL,
    to_state VARCHAR(24) NOT NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    KEY idx_rcfce_credit(credit_id,id),
    CONSTRAINT fk_rcfce_credit
        FOREIGN KEY(credit_id)
        REFERENCES reward_campaign_funding_credits(id),
    CONSTRAINT fk_rcfce_actor
        FOREIGN KEY(actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
