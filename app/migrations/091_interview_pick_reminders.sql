-- Eshcol Recruit (5 Dec 2026): "hasn't picked an interview time" is followed up by Recruit (audit item B4):
-- the invitation again at 24 and 48 hours; only after both does it come to you.
-- Statements are separated by a line with ;;

ALTER TABLE interviews
  ADD COLUMN pick_reminders TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN pick_reminded_at DATETIME NULL;
