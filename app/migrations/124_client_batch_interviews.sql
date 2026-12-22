-- Interviews in a batch (Benjamin, 22 Dec 2026): for a client that sees several candidates at one reporting time
-- (HINE: one round at the plant), many may be booked at the same time; others keep the one-at-a-time check.
ALTER TABLE clients ADD COLUMN IF NOT EXISTS batch_interviews TINYINT(1) NOT NULL DEFAULT 0 AFTER interview_note;
UPDATE clients SET batch_interviews = 1 WHERE id = 5 AND name LIKE 'HINE%';
