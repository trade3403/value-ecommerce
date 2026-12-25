-- Platform-managed reward video clips (admin upload + consumer playback). No third-party ad SDK.
CREATE TABLE IF NOT EXISTS reward_video_clips (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  video_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title VARCHAR(120) NOT NULL,
  duration_seconds INT UNSIGNED NOT NULL,
  storage_key VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mime_type VARCHAR(64) NOT NULL DEFAULT 'video/mp4',
  byte_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state VARCHAR(16) NOT NULL DEFAULT 'draft',
  actor_user_id BIGINT UNSIGNED NOT NULL,
  published_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rvc_key (video_key),
  KEY ix_rvc_state (state, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
