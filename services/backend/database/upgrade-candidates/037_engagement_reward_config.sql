-- Saved operating parameters only. Does not credit 消费值, settle orders, or grant rewards.
CREATE TABLE merchant_concession_rates (
 merchant_id BIGINT UNSIGNED NOT NULL,
 rate_bps SMALLINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (merchant_id),
 CONSTRAINT fk_mcr_merchant FOREIGN KEY (merchant_id) REFERENCES merchants(id),
 CONSTRAINT fk_mcr_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE task_reward_configs (
 task_id BIGINT UNSIGNED NOT NULL,
 reward_units BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (task_id),
 CONSTRAINT fk_trc_task FOREIGN KEY (task_id) REFERENCES task_definitions(id),
 CONSTRAINT fk_trc_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_video_rules (
 id TINYINT UNSIGNED NOT NULL,
 min_watch_seconds INT UNSIGNED NOT NULL,
 reward_units BIGINT UNSIGNED NOT NULL,
 daily_cap_units BIGINT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 CONSTRAINT fk_rvr_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
