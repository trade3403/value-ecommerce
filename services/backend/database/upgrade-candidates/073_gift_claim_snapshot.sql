-- 2026-12-28: snapshot claimed gift title and reward kind. MySQL 5.7 compatible.
-- Safe to re-run.

SET @gift_claim_kind_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'gift_claims'
    AND COLUMN_NAME = 'reward_kind'
);
SET @gift_claim_kind_sql := IF(
  @gift_claim_kind_exists = 0,
  'ALTER TABLE gift_claims ADD COLUMN reward_kind VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER reward_units',
  'SELECT 1'
);
PREPARE gift_claim_kind_stmt FROM @gift_claim_kind_sql;
EXECUTE gift_claim_kind_stmt;
DEALLOCATE PREPARE gift_claim_kind_stmt;

SET @gift_claim_title_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'gift_claims'
    AND COLUMN_NAME = 'title_snapshot'
);
SET @gift_claim_title_sql := IF(
  @gift_claim_title_exists = 0,
  'ALTER TABLE gift_claims ADD COLUMN title_snapshot VARCHAR(160) NULL AFTER reward_kind',
  'SELECT 1'
);
PREPARE gift_claim_title_stmt FROM @gift_claim_title_sql;
EXECUTE gift_claim_title_stmt;
DEALLOCATE PREPARE gift_claim_title_stmt;

UPDATE gift_claims c
  JOIN gift_packages g ON g.id = c.gift_id
   SET c.reward_kind = CASE
         WHEN c.reward_kind IN ('contribution','voucher') THEN c.reward_kind
         WHEN g.reward_kind IN ('contribution','voucher') THEN g.reward_kind
         ELSE 'contribution'
       END,
       c.title_snapshot = CASE
         WHEN c.title_snapshot IS NOT NULL AND c.title_snapshot <> '' THEN c.title_snapshot
         ELSE g.title
       END
 WHERE c.reward_kind IS NULL
    OR c.reward_kind NOT IN ('contribution','voucher')
    OR c.title_snapshot IS NULL
    OR c.title_snapshot = '';
