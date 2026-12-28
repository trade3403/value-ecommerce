-- 2026-12-21: general support inquiries, food catalog publish, settlement payout credentials.
-- No fake bank/WeChat success; channel I/O only runs when credentials and destination are present.

CREATE TABLE IF NOT EXISTS consumer_support_inquiries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 buyer_id BIGINT UNSIGNED NOT NULL,
 public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 inquiry_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 category_code VARCHAR(64) NOT NULL,
 subject VARCHAR(200) NOT NULL,
 body_text TEXT NULL,
 order_public_id VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'submitted',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_csi_public (public_id),
 UNIQUE KEY uq_csi_key (buyer_id, inquiry_key),
 KEY ix_csi_buyer (buyer_id, id),
 CONSTRAINT fk_csi_buyer FOREIGN KEY (buyer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consumer_support_inquiry_posts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 inquiry_id BIGINT UNSIGNED NOT NULL,
 sender_user_id BIGINT UNSIGNED NOT NULL,
 message_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 body_text TEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_csip_msg (inquiry_id, message_key),
 CONSTRAINT fk_csip_inquiry FOREIGN KEY (inquiry_id) REFERENCES consumer_support_inquiries(id),
 CONSTRAINT fk_csip_sender FOREIGN KEY (sender_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_ops_config (
 id TINYINT UNSIGNED NOT NULL,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
 trade_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'order',
 actor_user_id BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO food_ops_config(id,enabled,trade_mode) VALUES (1,1,'order');

CREATE TABLE IF NOT EXISTS food_brands (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 public_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 category_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(160) NOT NULL,
 description VARCHAR(500) NULL,
 cover_object_key VARCHAR(255) NULL,
 merchant_id BIGINT UNSIGNED NULL,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'published',
 published_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_food_brand_public (public_id),
 KEY ix_food_brand_cat (category_code, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_menu_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 brand_id BIGINT UNSIGNED NOT NULL,
 public_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(160) NOT NULL,
 price_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'published',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_food_menu_public (public_id),
 KEY ix_food_menu_brand (brand_id, state),
 CONSTRAINT fk_food_menu_brand FOREIGN KEY (brand_id) REFERENCES food_brands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS food_order_intents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 brand_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 item_public_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
 quantity INT UNSIGNED NOT NULL DEFAULT 1,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'submitted',
 note VARCHAR(255) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_foi_event (user_id, event_key),
 CONSTRAINT fk_foi_brand FOREIGN KEY (brand_id) REFERENCES food_brands(id),
 CONSTRAINT fk_foi_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS merchant_payout_accounts (
 merchant_id BIGINT UNSIGNED NOT NULL,
 wechat_openid VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 bank_account_name VARCHAR(120) NULL,
 bank_account_no VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 bank_name VARCHAR(120) NULL,
 actor_user_id BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (merchant_id),
 CONSTRAINT fk_mpa_merchant FOREIGN KEY (merchant_id) REFERENCES merchants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_payouts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 statement_id BIGINT UNSIGNED NOT NULL,
 payout_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'queued',
 destination_snapshot VARCHAR(255) NULL,
 provider_reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 amount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 error_note VARCHAR(255) NULL,
 funds_moved TINYINT UNSIGNED NOT NULL DEFAULT 0,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_sp_statement (statement_id),
 CONSTRAINT fk_sp_statement FOREIGN KEY (statement_id) REFERENCES settlement_statements(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
