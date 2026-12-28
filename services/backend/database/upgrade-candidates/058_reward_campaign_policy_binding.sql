ALTER TABLE reward_campaign_config_versions
    ADD COLUMN policy_revision INT UNSIGNED NOT NULL
        AFTER revision,
    ADD KEY idx_rcc_policy(merchant_id,policy_revision),
    ADD CONSTRAINT fk_rcc_policy
        FOREIGN KEY(merchant_id,policy_revision)
        REFERENCES reward_campaign_policy_versions(
            merchant_id,revision
        );
