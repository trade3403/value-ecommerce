-- Consumer feedback inbox. Does not create tickets, send messages, or award rewards.
CREATE TABLE IF NOT EXISTS consumer_feedback (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  type_code VARCHAR(32) NOT NULL,
  content VARCHAR(500) NOT NULL,
  contact VARCHAR(40) NULL,
  state VARCHAR(32) NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_consumer_feedback_public (public_id),
  KEY idx_consumer_feedback_user (user_id, id),
  CONSTRAINT fk_consumer_feedback_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
