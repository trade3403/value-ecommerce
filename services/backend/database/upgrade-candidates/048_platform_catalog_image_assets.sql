-- 2026-12-22: platform category images reuse icon_key and the private catalog image root.
-- Bytes stay outside the database. Merchant catalog_image_assets remain merchant-scoped.

CREATE TABLE platform_catalog_image_assets (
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
 UNIQUE KEY uq_platform_catalog_asset_key(object_key),
 UNIQUE KEY uq_platform_catalog_asset_content(content_sha256),
 CONSTRAINT fk_platform_catalog_asset_actor FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
