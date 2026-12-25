-- Temporary product decision (2026-12-21): gifts are digital only (消费值 / 消费券).
-- Concrete package contents are published by admin; no physical fulfillment.
ALTER TABLE gift_packages
  ADD COLUMN reward_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'contribution' AFTER reward_units,
  ADD COLUMN description VARCHAR(255) NULL AFTER title;

UPDATE gift_packages
   SET product_sku_id = NULL,
       fulfillment_note = NULL,
       reward_kind = CASE
         WHEN reward_kind IN ('contribution','voucher') THEN reward_kind
         ELSE 'contribution'
       END;
