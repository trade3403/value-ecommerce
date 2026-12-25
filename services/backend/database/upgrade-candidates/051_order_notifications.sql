-- 051: additive order notification classification.
-- MySQL 5.7 compatible. Apply once through approved upgrade process.

ALTER TABLE app_notifications
 ADD COLUMN category VARCHAR(16)
 NOT NULL DEFAULT 'system',
 ADD COLUMN order_public_id CHAR(32)
 CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD COLUMN source_event_key CHAR(64)
 CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD UNIQUE KEY uq_app_notice_source_event(source_event_key),
 ADD KEY ix_app_notice_category(category,id);
