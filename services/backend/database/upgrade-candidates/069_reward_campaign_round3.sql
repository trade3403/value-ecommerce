-- Round 3: request key length, heartbeat idempotency payload.

ALTER TABLE reward_campaign_watch_sessions
    MODIFY COLUMN start_request_key VARCHAR(80)
        CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN last_request_state VARCHAR(16)
        CHARACTER SET ascii COLLATE ascii_bin NULL
        AFTER last_sequence;
