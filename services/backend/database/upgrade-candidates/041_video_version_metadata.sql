ALTER TABLE video_versions
    ADD COLUMN description TEXT NULL,
    ADD COLUMN cover_key VARCHAR(255) NULL;
