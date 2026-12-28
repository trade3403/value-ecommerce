-- 2026-12-28: consumption gift-zone catalog links and ordinary-member gift foundations.
-- Additive MySQL 5.7 only. Does not grant rewards. Safe to re-run.

CREATE TABLE IF NOT EXISTS gift_zone_products (
  product_id BIGINT UNSIGNED NOT NULL,
  listed TINYINT UNSIGNED NOT NULL DEFAULT 0,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  actor_user_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (product_id),
  KEY ix_gzp_listed (listed, sort_order, product_id),
  CONSTRAINT fk_gzp_product FOREIGN KEY (product_id) REFERENCES products(id),
  CONSTRAINT fk_gzp_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gift_pack_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  gift_product_id BIGINT UNSIGNED NOT NULL,
  component_sku_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_gpi_gift_sku (gift_product_id, component_sku_id),
  KEY ix_gpi_sku (component_sku_id),
  CONSTRAINT fk_gpi_gift FOREIGN KEY (gift_product_id) REFERENCES products(id),
  CONSTRAINT fk_gpi_sku FOREIGN KEY (component_sku_id) REFERENCES product_skus(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gift_zone_reward_config (
  id TINYINT UNSIGNED NOT NULL,
  contribution_ratio_bps INT UNSIGNED NULL,
  grant_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  qualify_on VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  refund_policy VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  actor_user_id BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO gift_zone_reward_config (id, contribution_ratio_bps, grant_enabled, qualify_on, refund_policy)
SELECT 1, NULL, 0, 'pending', 'pending' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM gift_zone_reward_config WHERE id=1);

CREATE TABLE IF NOT EXISTS identity_verifications (
  user_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'unverified',
  collection_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  submitted_at DATETIME NULL,
  reviewed_at DATETIME NULL,
  reviewer_user_id BIGINT UNSIGNED NULL,
  review_note VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY ix_iv_status (status, updated_at),
  CONSTRAINT fk_iv_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invite_codes (
  user_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_invite_code (code),
  CONSTRAINT fk_invite_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_bindings (
  invitee_user_id BIGINT UNSIGNED NOT NULL,
  inviter_user_id BIGINT UNSIGNED NOT NULL,
  invite_code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (invitee_user_id),
  KEY ix_rb_inviter (inviter_user_id, invitee_user_id),
  CONSTRAINT fk_rb_invitee FOREIGN KEY (invitee_user_id) REFERENCES users(id),
  CONSTRAINT fk_rb_inviter FOREIGN KEY (inviter_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS member_gift_configs (
  id TINYINT UNSIGNED NOT NULL,
  reward_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'contribution',
  reward_units BIGINT UNSIGNED NULL,
  enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  grant_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  qualify_on VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  refund_policy VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  actor_user_id BIGINT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO member_gift_configs (id, reward_kind, reward_units, enabled, grant_enabled, qualify_on, refund_policy)
SELECT 1, 'contribution', NULL, 0, 0, 'pending', 'pending' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM member_gift_configs WHERE id=1);
