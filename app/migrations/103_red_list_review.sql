-- Plan 2.3 (10 Dec 2026): a red list mark is reviewed after 12 months, then the person can be put forward again
-- with a "red-listed before" badge. A "Permanent" tick keeps them off for good.
ALTER TABLE candidates
  ADD COLUMN red_list_permanent TINYINT(1) NOT NULL DEFAULT 0 AFTER red_listed_by,
  ADD COLUMN red_listed_before VARCHAR(400) NULL AFTER red_list_permanent
;;
