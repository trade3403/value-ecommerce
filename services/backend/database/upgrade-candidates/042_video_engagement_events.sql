CREATE TABLE IF NOT EXISTS video_engagement_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    video_id BIGINT UNSIGNED NOT NULL,
    version_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    event_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_type VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    product_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_user_event (user_id,event_key),
    KEY idx_merchant_time (merchant_id,created_at,event_type),
    KEY idx_video_time (merchant_id,video_id,created_at),
    KEY idx_version (version_id),
    KEY idx_product (merchant_id,product_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
