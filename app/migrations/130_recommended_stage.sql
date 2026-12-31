-- "Recommended by Recruit" (Benjamin, 31 Dec 2026): Recruit's best people on a position wait here for you to look at;
-- you move them to Shortlisted, and only then to the client. Between Under Eshcol review (and Awaiting candidate's reply) and Shortlisted.
INSERT INTO stages (name, code, sort, kind, is_active)
SELECT 'Recommended by Recruit', 'recommended', 27, 'active', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM stages WHERE code = 'recommended');
