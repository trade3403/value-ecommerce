-- Cleanup jobs, retryable exceptions and delivery statistics events.

CREATE TABLE reward_campaign_cleanup_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_key VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    job_kind VARCHAR(32) NOT NULL,
    merchant_id BIGINT UNSIGNED NULL,
    campaign_id BIGINT UNSIGNED NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(120) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rccj_key(job_key),
    KEY idx_rccj_state(state,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_ops_exceptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NULL,
    campaign_id BIGINT UNSIGNED NULL,
    reservation_id BIGINT UNSIGNED NULL,
    session_id BIGINT UNSIGNED NULL,
    exception_code VARCHAR(64) NOT NULL,
    detail VARCHAR(500) NULL,
    retryable TINYINT UNSIGNED NOT NULL DEFAULT 1,
    resolved_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    KEY idx_rcoe_open(resolved_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_stat_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    session_id BIGINT UNSIGNED NULL,
    event_kind VARCHAR(24) NOT NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    KEY idx_rcse_campaign(merchant_id,campaign_id,event_kind,id),
    KEY idx_rcse_day(created_at,event_kind),
    CONSTRAINT fk_rcse_campaign
        FOREIGN KEY(merchant_id,campaign_id)
        REFERENCES reward_campaigns(merchant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
