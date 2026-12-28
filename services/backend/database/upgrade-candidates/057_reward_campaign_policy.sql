-- Versioned platform authorization for merchant campaigns.
-- No balance mutation or delivery activation.

CREATE TABLE reward_campaign_policy_versions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
    policy_json JSON NOT NULL,
    policy_sha256 CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcpv_revision(
        merchant_id,revision
    ),
    CONSTRAINT fk_rcpv_merchant
        FOREIGN KEY(merchant_id)
        REFERENCES merchants(id),
    CONSTRAINT fk_rcpv_actor
        FOREIGN KEY(actor_user_id)
        REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
