-- 2026-12-22: consumer avatar bytes stay in a private directory; users.avatar_key stores the object key.

CREATE TABLE IF NOT EXISTS consumer_avatar_assets (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NOT NULL,
 object_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 mime_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 width_px INT UNSIGNED NOT NULL,
 height_px INT UNSIGNED NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_consumer_avatar_key(object_key),
 KEY idx_consumer_avatar_user(user_id, id),
 CONSTRAINT fk_consumer_avatar_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
