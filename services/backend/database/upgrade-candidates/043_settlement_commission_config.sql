-- Temporary product decision (2026-12-21): settlement/commission parameters are admin-configurable
-- (same approach as payment channel). No invented fixed payout ratios in code; operators set bps.
-- payout_mode=local_record records confirmation only; no bank channel I/O.

CREATE TABLE IF NOT EXISTS settlement_ops_config (
 id TINYINT UNSIGNED NOT NULL,
 settlement_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
 commission_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
 cycle_days INT UNSIGNED NOT NULL DEFAULT 7,
 freeze_days INT UNSIGNED NOT NULL DEFAULT 0,
 service_fee_bps INT UNSIGNED NOT NULL DEFAULT 0,
 provider_commission_bps INT UNSIGNED NOT NULL DEFAULT 0,
 commission_base VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'order_paid',
 payout_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'local_record',
 actor_user_id BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settlement_ops_config(
 id, settlement_enabled, commission_enabled, cycle_days, freeze_days,
 service_fee_bps, provider_commission_bps, commission_base, payout_mode
) VALUES (1,1,1,7,0,0,0,'order_paid','local_record');

CREATE TABLE IF NOT EXISTS settlement_statements (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 merchant_id BIGINT UNSIGNED NOT NULL,
 statement_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 period_start DATETIME NOT NULL,
 period_end DATETIME NOT NULL,
 currency_code CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'CNY',
 order_count INT UNSIGNED NOT NULL DEFAULT 0,
 gross_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 service_fee_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 provider_commission_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 net_merchant_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
 service_fee_bps INT UNSIGNED NOT NULL DEFAULT 0,
 provider_commission_bps INT UNSIGNED NOT NULL DEFAULT 0,
 commission_base VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'order_paid',
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
 payout_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'local_record',
 actor_user_id BIGINT UNSIGNED NOT NULL,
 confirmed_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_ss_key (merchant_id, statement_key),
 KEY ix_ss_merchant_state (merchant_id, state),
 KEY ix_ss_period (period_start, period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_statement_orders (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 statement_id BIGINT UNSIGNED NOT NULL,
 merchant_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NOT NULL,
 order_amount_cents BIGINT UNSIGNED NOT NULL,
 currency_code CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'CNY',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_sso_order (order_id),
 UNIQUE KEY uq_sso_stmt_order (statement_id, order_id),
 KEY ix_sso_merchant (merchant_id),
 CONSTRAINT fk_sso_stmt FOREIGN KEY (statement_id) REFERENCES settlement_statements(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
