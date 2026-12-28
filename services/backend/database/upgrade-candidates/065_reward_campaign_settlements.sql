-- Atomic campaign reward settlement links.

CREATE TABLE reward_campaign_claims (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    merchant_id BIGINT UNSIGNED NOT NULL,
    campaign_id BIGINT UNSIGNED NOT NULL,
    reservation_id BIGINT UNSIGNED NOT NULL,
    hold_id BIGINT UNSIGNED NOT NULL,
    contribution_entry_id BIGINT UNSIGNED NOT NULL,
    reward_units BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rccl_session(session_id),
    UNIQUE KEY uq_rccl_reservation(reservation_id),
    UNIQUE KEY uq_rccl_hold(hold_id),
    UNIQUE KEY uq_rccl_entry(contribution_entry_id),
    KEY idx_rccl_user(user_id,id),
    KEY idx_rccl_campaign(merchant_id,campaign_id,id),
    CONSTRAINT fk_rccl_session
        FOREIGN KEY(session_id)
        REFERENCES reward_campaign_watch_sessions(id),
    CONSTRAINT fk_rccl_user
        FOREIGN KEY(user_id) REFERENCES users(id),
    CONSTRAINT fk_rccl_campaign
        FOREIGN KEY(merchant_id,campaign_id)
        REFERENCES reward_campaigns(merchant_id,id),
    CONSTRAINT fk_rccl_reservation
        FOREIGN KEY(reservation_id)
        REFERENCES reward_campaign_reservations(id),
    CONSTRAINT fk_rccl_hold
        FOREIGN KEY(hold_id)
        REFERENCES reward_campaign_funding_holds(id),
    CONSTRAINT fk_rccl_entry
        FOREIGN KEY(contribution_entry_id)
        REFERENCES contribution_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

ALTER TABLE reward_campaign_watch_sessions
    ADD CONSTRAINT fk_rcws_claim
        FOREIGN KEY(claim_id)
        REFERENCES reward_campaign_claims(id);
