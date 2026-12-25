-- 2026-12-22: products no longer require a merchant shop category.
-- Existing category_id values stay; new products may store NULL.
-- MySQL 5.7. Composite FK still applies when category_id is not NULL.

ALTER TABLE products
 MODIFY category_id BIGINT UNSIGNED NULL;
