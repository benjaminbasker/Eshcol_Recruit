-- Moves Benjamin makes himself are marked (15 Dec 2026), so Recruit can tell his own Not suitable (closes that
-- client to the person) from one its rules set (does not).
ALTER TABLE stage_history ADD COLUMN by_hand TINYINT(1) NOT NULL DEFAULT 0;
INSERT INTO settings (k, v) VALUES ('by_hand_since', NOW()) ON DUPLICATE KEY UPDATE v = v;
