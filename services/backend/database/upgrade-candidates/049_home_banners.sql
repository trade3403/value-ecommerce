-- 2026-12-22: consumer homepage carousel, admin-configurable.
-- Image bytes stay in the private catalog image root.

CREATE TABLE IF NOT EXISTS home_banner_image_assets (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 object_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 mime_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 width_px INT UNSIGNED NOT NULL,
 height_px INT UNSIGNED NOT NULL,
 byte_size INT UNSIGNED NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_home_banner_asset_key(object_key),
 UNIQUE KEY uq_home_banner_asset_content(content_sha256),
 CONSTRAINT fk_home_banner_asset_actor FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS home_banners (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 title VARCHAR(80) NOT NULL,
 image_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sort_order INT UNSIGNED NOT NULL DEFAULT 0,
 published TINYINT UNSIGNED NOT NULL DEFAULT 0,
 actor_user_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_home_banners_admin(updated_at, id),
 KEY idx_home_banners_public(published, sort_order, id),
 CONSTRAINT fk_home_banners_actor FOREIGN KEY(actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
