CREATE TABLE reward_campaign_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    config_revision INT UNSIGNED NOT NULL,
    applicant_user_id BIGINT UNSIGNED NOT NULL,
    reviewer_user_id BIGINT UNSIGNED NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'pending_review',
    reason VARCHAR(500) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    reviewed_at DATETIME(3) NULL,
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcrv_revision(
        merchant_id,campaign_id,config_revision
    ),
    KEY idx_rcrv_state(state,created_at),
    CONSTRAINT fk_rcrv_config
        FOREIGN KEY(
            merchant_id,campaign_id,config_revision
        )
        REFERENCES reward_campaign_config_versions(
            merchant_id,campaign_id,revision
        ),
    CONSTRAINT fk_rcrv_applicant
        FOREIGN KEY(applicant_user_id)
        REFERENCES users(id),
    CONSTRAINT fk_rcrv_reviewer
        FOREIGN KEY(reviewer_user_id)
        REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
