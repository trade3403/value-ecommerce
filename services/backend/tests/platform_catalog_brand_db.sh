#!/usr/bin/env bash
set -Eeuo pipefail

: "${DB_CONTAINER:?isolated CI container required}"

db(){
    docker exec -i "$DB_CONTAINER" \
        mysql -uroot -N -B \
        --default-character-set=utf8mb4 \
        value_ecommerce_ci "$@"
}

test "$(db -e 'SELECT DATABASE()')" = value_ecommerce_ci

db -e 'SELECT VERSION()' | grep '^5[.]7[.]'

echo '===== 检查平台品牌迁移前状态 ====='

test "$(db -e "
SELECT COUNT(*)
FROM information_schema.tables
WHERE table_schema=DATABASE()
AND table_name='platform_catalog_brands'
")" = 0

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT

db -e '
SELECT merchant_id,product_id,brand_id,
       platform_category_id,updated_at
FROM product_catalog_links
ORDER BY merchant_id,product_id
' > "$TMP/links.before"

db -e '
SELECT * FROM catalog_brands ORDER BY id
' > "$TMP/brands.before"

echo '===== 执行隔离数据库迁移 ====='

db < services/backend/database/upgrade-candidates/platform_catalog_brands_v1.sql

db -e '
SELECT merchant_id,product_id,brand_id,
       platform_category_id,updated_at
FROM product_catalog_links
ORDER BY merchant_id,product_id
' > "$TMP/links.after"

db -e '
SELECT * FROM catalog_brands ORDER BY id
' > "$TMP/brands.after"

cmp "$TMP/links.before" "$TMP/links.after"
cmp "$TMP/brands.before" "$TMP/brands.after"

echo 'PASS: 原商品关联及品牌数据保持不变'

echo '===== 平台品牌专项测试 ====='

db <<'SQL'
INSERT INTO platform_catalog_brands
(id,brand_code,brand_name,status)
VALUES
(910001,'ci-platform-brand-a','CI Brand A','active'),
(910002,'ci-platform-brand-b','CI Brand B','disabled'),
(910003,'ci-platform-brand-c','CI Brand C','draft');
SQL

test "$(db -e "
SELECT COUNT(*) FROM platform_catalog_brands
WHERE status='active'
")" = 1

echo 'PASS: 仅启用品牌进入可选范围'

reject(){
    local result

    if result=$(db -e "$1" 2>&1); then
        echo 'FAIL: 非法数据库写入被接受'
        exit 1
    fi

    grep -q "ERROR $2" <<< "$result"
}

reject "
INSERT INTO platform_catalog_brands
(brand_code,brand_name)
VALUES ('ci-duplicate','CI Brand A')
" 1062

reject "
INSERT INTO platform_catalog_brands
(brand_code,brand_name)
VALUES ('ci-platform-brand-a','CI Brand D')
" 1062

echo 'PASS: 品牌名称及编码唯一约束'

reject "
UPDATE product_catalog_links
SET platform_brand_id=999999999
WHERE merchant_id=1 AND product_id=1
" 1452

echo 'PASS: 不存在的品牌不能关联商品'

db <<'SQL'
INSERT INTO product_catalog_links
(merchant_id,product_id,platform_brand_id)
VALUES
(1,1,910001),
(2,2,910001)
ON DUPLICATE KEY UPDATE
platform_brand_id=VALUES(platform_brand_id);
SQL

test "$(db -e "
SELECT COUNT(DISTINCT merchant_id)
FROM product_catalog_links
WHERE platform_brand_id=910001
")" = 2

echo 'PASS: 两个商家可关联同一平台品牌'

reject "
DELETE FROM platform_catalog_brands
WHERE id=910001
" 1451

echo 'PASS: 已关联商品的品牌不能物理删除'

db -e "
UPDATE platform_catalog_brands
SET status='disabled'
WHERE id=910001
"

test "$(db -e "
SELECT COUNT(*)
FROM product_catalog_links
WHERE platform_brand_id=910001
")" = 2

echo 'PASS: 停用品牌保留已有商品关联'

echo '平台品牌数据库专项测试全部通过'
