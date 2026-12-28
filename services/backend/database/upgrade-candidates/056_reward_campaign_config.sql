-- Reward campaign configuration only.
-- No budget debit, reward credit or automatic activation.

CREATE TABLE reward_campaigns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    version_id BIGINT UNSIGNED NOT NULL,
    campaign_name VARCHAR(160) NOT NULL,
    state VARCHAR(24) NOT NULL DEFAULT 'draft',
    actor_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rc_tenant(merchant_id,id),
    KEY idx_rc_merchant_state(merchant_id,state),
    KEY idx_rc_video(merchant_id,version_id),
    CONSTRAINT fk_rc_video
        FOREIGN KEY(merchant_id,version_id)
        REFERENCES video_versions(merchant_id,id),
    CONSTRAINT fk_rc_actor
        FOREIGN KEY(actor_user_id)
        REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_config_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    funding_party VARCHAR(16) NOT NULL,
    budget_unit VARCHAR(24) NOT NULL,
    total_budget_units BIGINT UNSIGNED NOT NULL,
    daily_budget_units BIGINT UNSIGNED NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    min_watch_seconds INT UNSIGNED NOT NULL,
    daily_claim_limit INT UNSIGNED NOT NULL,
    repeat_reward_enabled TINYINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    config_json JSON NOT NULL,
    config_sha256 CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcc_revision(
        merchant_id,campaign_id,revision
    ),
    CONSTRAINT fk_rcc_campaign
        FOREIGN KEY(merchant_id,campaign_id)
        REFERENCES reward_campaigns(merchant_id,id),
    CONSTRAINT fk_rcc_actor
        FOREIGN KEY(actor_user_id)
        REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
