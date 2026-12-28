-- Daily sign-in: server-verified completion.
-- Rewards reuse task_reward_configs and contribution_entries.
-- Business day: Asia/Shanghai.
-- No automatic reward configuration or historical backfill.

CREATE TABLE daily_signin_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    signin_date DATE NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    contribution_entry_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),

    UNIQUE KEY uq_daily_signin_user_date
        (user_id, signin_date),

    UNIQUE KEY uq_daily_signin_entry
        (contribution_entry_id),

    KEY idx_daily_signin_date
        (signin_date, id),

    KEY idx_daily_signin_task
        (task_id, signin_date),

    CONSTRAINT fk_daily_signin_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_daily_signin_task
        FOREIGN KEY (task_id)
        REFERENCES task_definitions(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_daily_signin_entry
        FOREIGN KEY (contribution_entry_id)
        REFERENCES contribution_entries(id)
        ON DELETE RESTRICT

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
