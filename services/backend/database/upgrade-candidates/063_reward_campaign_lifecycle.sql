-- Campaign delivery lifecycle audit. Approval does not start delivery.

CREATE TABLE reward_campaign_lifecycle_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    request_key VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    action VARCHAR(16) NOT NULL,
    from_state VARCHAR(24) NOT NULL,
    to_state VARCHAR(24) NOT NULL,
    reason VARCHAR(500) NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcle_request(merchant_id,request_key),
    KEY idx_rcle_campaign(merchant_id,campaign_id,id),
    CONSTRAINT fk_rcle_campaign
        FOREIGN KEY(merchant_id,campaign_id)
        REFERENCES reward_campaigns(merchant_id,id),
    CONSTRAINT fk_rcle_actor
        FOREIGN KEY(actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
