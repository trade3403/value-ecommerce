-- Reward video server-side watch sessions.
-- No advertising budget debit is implemented here.
-- Existing reward records remain unchanged.

CREATE TABLE reward_video_watch_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_key CHAR(64) CHARACTER SET ascii
        COLLATE ascii_bin NOT NULL,
    playback_token_hash CHAR(64) CHARACTER SET ascii
        COLLATE ascii_bin NOT NULL,
    auth_token_hash CHAR(64) CHARACTER SET ascii
        COLLATE ascii_bin NOT NULL,
    media_accessed_at DATETIME(3) NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    clip_id BIGINT UNSIGNED NOT NULL,
    clip_sha256 CHAR(64) NOT NULL,
    min_watch_seconds INT UNSIGNED NOT NULL,
    duration_seconds INT UNSIGNED NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    daily_cap_units BIGINT UNSIGNED NOT NULL,
    valid_watch_ms INT UNSIGNED NOT NULL DEFAULT 0,
    last_position_ms INT UNSIGNED NOT NULL DEFAULT 0,
    last_sequence INT UNSIGNED NOT NULL DEFAULT 0,
    last_heartbeat_at DATETIME(3) NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'created',
    started_at DATETIME(3) NULL,
    expires_at DATETIME(3) NOT NULL,
    claim_id BIGINT UNSIGNED NULL,
    contribution_entry_id BIGINT UNSIGNED NULL,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
        ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_rv_session_key (session_key),
    UNIQUE KEY uq_rv_playback_token (playback_token_hash),
    UNIQUE KEY uq_rv_session_claim (claim_id),
    UNIQUE KEY uq_rv_session_entry (contribution_entry_id),
    KEY idx_rv_session_user_state (user_id,state,expires_at),
    KEY idx_rv_session_clip (clip_id,created_at),
    CONSTRAINT fk_rv_session_user
        FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_rv_session_clip
        FOREIGN KEY (clip_id) REFERENCES reward_video_clips(id),
    CONSTRAINT fk_rv_session_claim
        FOREIGN KEY (claim_id) REFERENCES reward_video_claims(id),
    CONSTRAINT fk_rv_session_entry
        FOREIGN KEY (contribution_entry_id)
        REFERENCES contribution_entries(id)
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
