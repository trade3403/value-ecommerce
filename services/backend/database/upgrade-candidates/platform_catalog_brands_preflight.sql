-- Read-only preflight. All legacy reference counts must be zero
-- before enabling the new platform-brand API contract.
SELECT COUNT(*) AS legacy_brands FROM catalog_brands;

SELECT COUNT(*) AS legacy_product_brand_links
FROM product_catalog_links WHERE brand_id IS NOT NULL;

SELECT COUNT(*) AS legacy_platform_draft_brand_refs
FROM catalog_product_draft_revisions
WHERE JSON_TYPE(JSON_EXTRACT(payload,'$.brand_id'))
NOT IN ('NULL');

SELECT COUNT(*) AS legacy_merchant_draft_brand_refs
FROM merchant_catalog_draft_revisions
WHERE JSON_TYPE(JSON_EXTRACT(payload,'$.brand_id'))
NOT IN ('NULL');

SELECT COUNT(*) AS existing_platform_brand_table
FROM information_schema.tables
WHERE table_schema=DATABASE()
AND table_name='platform_catalog_brands';

SELECT COUNT(*) AS existing_platform_brand_column
FROM information_schema.columns
WHERE table_schema=DATABASE()
AND table_name='product_catalog_links'
AND column_name='platform_brand_id';
