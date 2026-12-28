-- 视频分类及平台推荐管理
-- 不自动分类或推荐历史视频。

CREATE TABLE video_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(60) NOT NULL,
    icon_key VARCHAR(255) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_video_category_name (name),
    KEY idx_video_category_order (enabled,sort_order,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

ALTER TABLE video_versions
    ADD COLUMN category_id BIGINT UNSIGNED NULL,
    ADD KEY idx_video_version_category (category_id),
    ADD CONSTRAINT fk_video_version_category
        FOREIGN KEY (category_id)
        REFERENCES video_categories(id)
        ON DELETE RESTRICT;

ALTER TABLE video_content
    ADD COLUMN is_recommended TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN recommend_sort INT NOT NULL DEFAULT 0,
    ADD KEY idx_video_recommendation
        (is_recommended,state,recommend_sort,id);

CREATE TABLE video_recommendation_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    video_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    old_recommended TINYINT UNSIGNED NOT NULL,
    new_recommended TINYINT UNSIGNED NOT NULL,
    old_sort INT NOT NULL,
    new_sort INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_video_recommendation_history (video_id,id),
    CONSTRAINT fk_ve052_recommendation_video FOREIGN KEY (video_id)
        REFERENCES video_content(id),
    CONSTRAINT fk_ve052_recommendation_actor FOREIGN KEY (actor_user_id)
        REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
