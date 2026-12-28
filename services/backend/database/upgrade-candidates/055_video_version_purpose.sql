-- Merchant reward video purpose.
-- Existing videos remain ordinary short videos.
-- Purpose belongs to the reviewed video version.
-- No merchant budget debit or reward funding rule.

ALTER TABLE video_versions
    ADD COLUMN video_purpose VARCHAR(16)
        NOT NULL DEFAULT 'ordinary',
    ADD KEY idx_ve055_video_purpose
        (video_purpose,state);
