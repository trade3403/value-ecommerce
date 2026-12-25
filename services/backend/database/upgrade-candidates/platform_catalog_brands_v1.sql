-- Platform-owned brand master.
-- Migration candidate only; do not apply automatically.
CREATE TABLE platform_catalog_brands (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 brand_code VARCHAR(64) NOT NULL,
 brand_name VARCHAR(160) NOT NULL,
 logo_key VARCHAR(255) NULL,
 description TEXT NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'draft',
 sort_order INT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uk_platform_brand_code (brand_code),
 UNIQUE KEY uk_platform_brand_name (brand_name),
 KEY idx_platform_brand_status_sort (status,sort_order,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
 COLLATE=utf8mb4_unicode_ci;

-- Preserve legacy tenant brand relations.
ALTER TABLE product_catalog_links
 ADD COLUMN platform_brand_id BIGINT UNSIGNED NULL,
 ADD KEY idx_platform_brand_id (platform_brand_id),
 ADD CONSTRAINT fk_catalog_link_platform_brand
 FOREIGN KEY (platform_brand_id)
 REFERENCES platform_catalog_brands(id);
