-- Benjamin, 15 Dec 2026: "Under review" reads "Under Eshcol review" (our review, not the client's).
UPDATE stages SET name = 'Under Eshcol review' WHERE code = 'review';
-- The client has paused on someone: still with that client, so an active stage after the interviews and before the offer.
-- Active, not hold: best fit keeps the person's other positions at that client as backups while the client decides.
INSERT INTO stages (name, code, sort, kind, is_active)
SELECT 'On hold by client', 'client_hold', 55, 'active', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM stages WHERE code = 'client_hold');
