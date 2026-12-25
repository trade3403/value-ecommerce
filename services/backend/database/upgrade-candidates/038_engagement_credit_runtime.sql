-- Runtime tables for 消费值 grants and gift claims. Crediting is controlled by application services.
-- Foreign keys added separately for MySQL 5.7 compatibility with preview schema.
CREATE TABLE gift_packages (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 gift_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(160) NOT NULL,
 reward_units BIGINT UNSIGNED NOT NULL,
 state VARCHAR(16) NOT NULL DEFAULT 'published',
 actor_user_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_gp_key (gift_key),
 KEY ix_gp_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gift_claims (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 gift_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reward_units BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_gc_event (gift_id, user_id, event_key),
 UNIQUE KEY uq_gc_once (gift_id, user_id),
 KEY ix_gc_user (user_id),
 KEY ix_gc_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_video_claims (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 user_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 video_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 watch_seconds INT UNSIGNED NOT NULL,
 reward_units BIGINT UNSIGNED NOT NULL,
 claim_day CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_rvc_event (user_id, event_key),
 KEY ix_rvc_day (user_id, claim_day),
 KEY ix_rvc_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE voucher_redeem_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 account_id BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 event_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 units BIGINT UNSIGNED NOT NULL,
 before_units BIGINT UNSIGNED NOT NULL,
 after_units BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_vre_event (account_id, event_key),
 KEY ix_vre_actor (actor_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE gift_packages ADD CONSTRAINT fk_gp_actor FOREIGN KEY (actor_user_id) REFERENCES users(id);
ALTER TABLE gift_claims ADD CONSTRAINT fk_gc_gift FOREIGN KEY (gift_id) REFERENCES gift_packages(id);
ALTER TABLE gift_claims ADD CONSTRAINT fk_gc_user FOREIGN KEY (user_id) REFERENCES users(id);
ALTER TABLE gift_claims ADD CONSTRAINT fk_gc_actor FOREIGN KEY (actor_user_id) REFERENCES users(id);
ALTER TABLE reward_video_claims ADD CONSTRAINT fk_rvc_user FOREIGN KEY (user_id) REFERENCES users(id);
ALTER TABLE reward_video_claims ADD CONSTRAINT fk_rvc_actor FOREIGN KEY (actor_user_id) REFERENCES users(id);
ALTER TABLE voucher_redeem_events ADD CONSTRAINT fk_vre_account FOREIGN KEY (account_id) REFERENCES voucher_accounts(id);
ALTER TABLE voucher_redeem_events ADD CONSTRAINT fk_vre_actor FOREIGN KEY (actor_user_id) REFERENCES users(id);
