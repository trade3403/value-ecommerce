-- Merchant campaign watch sessions, isolated from platform reward clips.

CREATE TABLE reward_campaign_watch_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_key CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    playback_token_hash CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    auth_token_hash CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    version_id BIGINT UNSIGNED NOT NULL,
    reservation_id BIGINT UNSIGNED NOT NULL,
    reservation_key CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    min_watch_seconds INT UNSIGNED NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    valid_watch_ms INT UNSIGNED NOT NULL DEFAULT 0,
    last_position_ms INT UNSIGNED NOT NULL DEFAULT 0,
    last_sequence INT UNSIGNED NOT NULL DEFAULT 0,
    last_heartbeat_at DATETIME(3) NULL,
    media_accessed_at DATETIME(3) NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'created',
    started_at DATETIME(3) NULL,
    expires_at DATETIME(3) NOT NULL,
    claim_id BIGINT UNSIGNED NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcws_session(session_key),
    UNIQUE KEY uq_rcws_playback(playback_token_hash),
    UNIQUE KEY uq_rcws_reservation(reservation_id),
    UNIQUE KEY uq_rcws_claim(claim_id),
    KEY idx_rcws_user(user_id,state,expires_at),
    KEY idx_rcws_campaign(merchant_id,campaign_id,state),
    CONSTRAINT fk_rcws_user
        FOREIGN KEY(user_id) REFERENCES users(id),
    CONSTRAINT fk_rcws_campaign
        FOREIGN KEY(merchant_id,campaign_id)
        REFERENCES reward_campaigns(merchant_id,id),
    CONSTRAINT fk_rcws_reservation
        FOREIGN KEY(reservation_id)
        REFERENCES reward_campaign_reservations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
