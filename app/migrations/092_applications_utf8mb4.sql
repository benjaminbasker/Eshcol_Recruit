-- 5 Dec 2026: on live, applications.fit_note was stored as latin1, and the database search ("Add all relevant", the hourly
-- sweep) failed with "Illegal mix of collations" when the note had a character outside latin1. Converts the whole table
-- to utf8mb4 like the rest of Recruit. Harmless where it already is. Settings › System › Recent errors lists any other
-- column still not in utf8mb4.
ALTER TABLE applications CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
