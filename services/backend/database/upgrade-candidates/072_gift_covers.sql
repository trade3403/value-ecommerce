-- 2026-12-28: gift cover images and longer customer description. MySQL 5.7 compatible.
-- Safe to re-run: create table / add column only when missing; widen description if still 255.

CREATE TABLE IF NOT EXISTS gift_image_assets (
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
 UNIQUE KEY uq_gift_asset_key(object_key),
 UNIQUE KEY uq_gift_asset_content(content_sha256),
 CONSTRAINT fk_gift_asset_actor FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @gift_cover_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'gift_packages'
    AND COLUMN_NAME = 'cover_object_key'
);
SET @gift_cover_sql := IF(
  @gift_cover_exists = 0,
  'ALTER TABLE gift_packages ADD COLUMN cover_object_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER description',
  'SELECT 1'
);
PREPARE gift_cover_stmt FROM @gift_cover_sql;
EXECUTE gift_cover_stmt;
DEALLOCATE PREPARE gift_cover_stmt;

SET @gift_desc_len := (
  SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'gift_packages'
    AND COLUMN_NAME = 'description'
);
SET @gift_desc_sql := IF(
  @gift_desc_len IS NOT NULL AND @gift_desc_len < 1000,
  'ALTER TABLE gift_packages MODIFY COLUMN description VARCHAR(1000) NULL',
  'SELECT 1'
);
PREPARE gift_desc_stmt FROM @gift_desc_sql;
EXECUTE gift_desc_stmt;
DEALLOCATE PREPARE gift_desc_stmt;
