-- Campaign quota reservations, not monetary assets.
CREATE TABLE reward_campaign_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    config_revision INT UNSIGNED NOT NULL,
    reservation_key CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    budget_unit VARCHAR(24) NOT NULL,
    budget_day DATE NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'reserved',
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    settled_at DATETIME(3) NULL,
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcr_key(merchant_id,reservation_key),
    KEY idx_rcr_budget(
        merchant_id,campaign_id,budget_day,state
    ),
    CONSTRAINT fk_rcr_config
        FOREIGN KEY(
            merchant_id,campaign_id,config_revision
        )
        REFERENCES reward_campaign_config_versions(
            merchant_id,campaign_id,revision
        )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
