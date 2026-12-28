CREATE TABLE IF NOT EXISTS order_gift_snapshots (
    merchant_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    gift_sku_id BIGINT UNSIGNED NOT NULL,
    gift_product_id BIGINT UNSIGNED NOT NULL,
    gift_quantity INT UNSIGNED NOT NULL,
    inventory_mode VARCHAR(24) NOT NULL,
    composition_json JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (merchant_id, order_id, gift_sku_id),
    KEY ix_ogs_product (gift_product_id, order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
