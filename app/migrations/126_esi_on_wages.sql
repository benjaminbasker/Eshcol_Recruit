-- Benjamin, 24 Dec 2026 ("Yes, apply ESI"): the ₹21,000 ESI limit and the contribution go by wages (basic and DA),
-- not gross pay, under the Code on Social Security, 2020. Only the old words are changed.
UPDATE statutory_rates SET note = 'On wages (basic and DA), not gross pay, for people whose wages are up to the ESI ceiling.'
 WHERE k = 'esi_employer_pct' AND note = 'On gross pay, only for people earning up to the ESI ceiling.';
UPDATE statutory_rates SET label = 'ESI: wage ceiling per month'
 WHERE k = 'esi_ceiling' AND label = 'ESI: gross pay ceiling per month';
