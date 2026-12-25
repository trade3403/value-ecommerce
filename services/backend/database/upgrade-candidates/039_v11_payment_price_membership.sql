-- V1.1 local payment support: daily voucher price, scan pays, membership seed, gift fulfillment link.
CREATE TABLE IF NOT EXISTS voucher_daily_prices (
 day_key CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 price_bps BIGINT UNSIGNED NOT NULL COMMENT 'price * 10000, 1.00 => 10000',
 network_gmv_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 voucher_units_issued BIGINT UNSIGNED NOT NULL DEFAULT 0,
 actor_user_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (day_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS scan_payment_intents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 merchant_id BIGINT UNSIGNED NOT NULL,
 buyer_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount DECIMAL(14,2) UNSIGNED NOT NULL,
 currency_code CHAR(3) NOT NULL DEFAULT 'CNY',
 state VARCHAR(24) NOT NULL DEFAULT 'draft',
 voucher_units_destroyed BIGINT UNSIGNED NOT NULL DEFAULT 0,
 concession_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 provider_reference VARCHAR(128) NULL,
 verified_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_spi_public (public_id),
 UNIQUE KEY uq_spi_event (buyer_id, event_key),
 KEY ix_spi_merchant (merchant_id, id),
 KEY ix_spi_buyer (buyer_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS engagement_reversal_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 owner_type VARCHAR(16) NOT NULL,
 owner_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 source_kind VARCHAR(32) NOT NULL,
 source_ref VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 units BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_ere_event (owner_type, owner_id, event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE gift_packages
  ADD COLUMN product_sku_id BIGINT UNSIGNED NULL AFTER reward_units,
  ADD COLUMN fulfillment_note VARCHAR(255) NULL AFTER product_sku_id;
