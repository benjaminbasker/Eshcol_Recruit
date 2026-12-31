-- Eshcol Recruit (30 Dec 2026): the other words for a requirement choose themselves, are checked, and keep learning.
--  rules    words that count when they stand near each other ("led" near "sales engineers")
--  dropped  words left out by the check against CVs from other fields (too common), shown on the position page
--  removed  words you undid: never added again by themselves
--  ver      1 = written the old way; Recruit writes these again by itself for open positions
-- Statements are separated by a line with ;;

ALTER TABLE requirement_terms
  ADD COLUMN rules TEXT NULL AFTER terms,
  ADD COLUMN dropped TEXT NULL AFTER rules,
  ADD COLUMN removed TEXT NULL AFTER dropped,
  ADD COLUMN ver TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER source;
