-- Benjamin, 21 Dec 2026: the Trainee Technicians full-details email goes by itself (TraineeDetailsEmail), once to each
-- person on an open Trainee Technicians position who passed screening. Prathas P (1681) and Sarpudin S (1676) are left out.
INSERT INTO settings (k, v) VALUES ('trainee_details_auto', '1') ON DUPLICATE KEY UPDATE v = v;
INSERT INTO settings (k, v) VALUES ('trainee_details_skip', '1681,1676') ON DUPLICATE KEY UPDATE v = v;
-- The experienced trainees' pay, confirmed the same day.
UPDATE roles SET jd_text = REPLACE(jd_text, 'Pay: to be confirmed by the client.', 'Pay: ₹23,200 a month gross (about ₹21,200 in hand; annual CTC about ₹3,27,000).')
WHERE id = 270 AND title LIKE 'Trainee Technicians%';
