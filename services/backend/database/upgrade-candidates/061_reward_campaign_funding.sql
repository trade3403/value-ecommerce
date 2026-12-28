CREATE TABLE reward_campaign_funding_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_key VARCHAR(40)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    merchant_id BIGINT UNSIGNED NULL,
    funding_party VARCHAR(16) NOT NULL,
    budget_unit VARCHAR(24) NOT NULL,
    funded_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
    available_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reserved_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
    spent_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcfa_owner_unit(owner_key,budget_unit),
    CONSTRAINT fk_rcfa_merchant
        FOREIGN KEY(merchant_id) REFERENCES merchants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_funding_holds (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    reservation_id BIGINT UNSIGNED NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'reserved',
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    settled_at DATETIME(3) NULL,
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcfh_reservation(reservation_id),
    KEY idx_rcfh_account(account_id,state),
    CONSTRAINT fk_rcfh_account
        FOREIGN KEY(account_id)
        REFERENCES reward_campaign_funding_accounts(id),
    CONSTRAINT fk_rcfh_reservation
        FOREIGN KEY(reservation_id)
        REFERENCES reward_campaign_reservations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reward_campaign_funding_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    hold_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(16) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    available_after BIGINT UNSIGNED NOT NULL,
    reserved_after BIGINT UNSIGNED NOT NULL,
    spent_after BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY(id),
    UNIQUE KEY uq_rcfe_event(hold_id,event_type),
    KEY idx_rcfe_account(account_id,id),
    CONSTRAINT fk_rcfe_account
        FOREIGN KEY(account_id)
        REFERENCES reward_campaign_funding_accounts(id),
    CONSTRAINT fk_rcfe_hold
        FOREIGN KEY(hold_id)
        REFERENCES reward_campaign_funding_holds(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
