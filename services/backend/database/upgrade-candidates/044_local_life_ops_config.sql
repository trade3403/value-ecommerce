-- Temporary product decision (2026-12-21): local-life display is confirmed;
-- trade mode (browse/purchase/book) is admin-configurable like payment/settlement.
-- Location distance remains optional/off until operators enable; no fake km.

CREATE TABLE IF NOT EXISTS local_life_ops_config (
 id TINYINT UNSIGNED NOT NULL,
 enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
 trade_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'purchase',
 location_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'off',
 actor_user_id BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO local_life_ops_config(id,enabled,trade_mode,location_mode)
VALUES (1,1,'purchase','off');

ALTER TABLE local_life_services
  ADD COLUMN price_cents BIGINT UNSIGNED NULL AFTER description,
  ADD COLUMN trade_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER price_cents;

CREATE TABLE IF NOT EXISTS local_life_booking_intents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 service_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 trade_mode VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'submitted',
 note VARCHAR(255) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_llb_event (user_id, event_key),
 KEY ix_llb_service (service_id),
 CONSTRAINT fk_llb_service FOREIGN KEY (service_id) REFERENCES local_life_services(id),
 CONSTRAINT fk_llb_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
