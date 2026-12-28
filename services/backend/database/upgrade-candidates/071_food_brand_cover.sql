-- 2026-12-27: optional published cover for food brands. MySQL 5.7 compatible.
-- Safe to re-run: add column only when missing.

SET @food_cover_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'food_brands'
    AND COLUMN_NAME = 'cover_object_key'
);
SET @food_cover_sql := IF(
  @food_cover_exists = 0,
  'ALTER TABLE food_brands ADD COLUMN cover_object_key VARCHAR(255) NULL AFTER description',
  'SELECT 1'
);
PREPARE food_cover_stmt FROM @food_cover_sql;
EXECUTE food_cover_stmt;
DEALLOCATE PREPARE food_cover_stmt;
