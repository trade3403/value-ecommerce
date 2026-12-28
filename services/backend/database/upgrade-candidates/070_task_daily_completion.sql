-- Daily task completion for published browse/video/follow tasks.
-- Rewards reuse task_reward_configs. Business day is Asia/Shanghai.
-- Thresholds and specified video are admin-configurable.

CREATE TABLE IF NOT EXISTS task_completion_rules (
    task_id BIGINT UNSIGNED NOT NULL,
    target_count INT UNSIGNED NOT NULL DEFAULT 1,
    specified_video_id BIGINT UNSIGNED NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (task_id),
    CONSTRAINT fk_tcr_task FOREIGN KEY (task_id) REFERENCES task_definitions(id),
    CONSTRAINT fk_tcr_actor FOREIGN KEY (actor_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_daily_completions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    task_id BIGINT UNSIGNED NOT NULL,
    business_date DATE NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    contribution_entry_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_task_daily_user_task_date (user_id, task_id, business_date),
    UNIQUE KEY uq_task_daily_entry (contribution_entry_id),
    KEY idx_task_daily_date (business_date, id),
    KEY idx_task_daily_task (task_id, business_date),
    CONSTRAINT fk_tdc_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_tdc_task FOREIGN KEY (task_id) REFERENCES task_definitions(id),
    CONSTRAINT fk_tdc_entry FOREIGN KEY (contribution_entry_id) REFERENCES contribution_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
