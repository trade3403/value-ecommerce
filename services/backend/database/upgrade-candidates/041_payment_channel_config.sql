-- Admin-configurable payment channels. Credentials filled later; local_test remains usable.
CREATE TABLE IF NOT EXISTS payment_channel_config (
  id TINYINT UNSIGNED NOT NULL,
  checkout_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
  scan_enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
  active_channel VARCHAR(24) NOT NULL DEFAULT 'local_test',
  wechat_mch_id VARCHAR(32) NULL,
  wechat_app_id VARCHAR(32) NULL,
  wechat_serial_no VARCHAR(64) NULL,
  wechat_notify_url VARCHAR(255) NULL,
  wechat_api_v3_key_cipher TEXT NULL,
  wechat_private_key_pem TEXT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO payment_channel_config(id, checkout_enabled, scan_enabled, active_channel)
VALUES (1, 1, 1, 'local_test')
ON DUPLICATE KEY UPDATE id=id;
