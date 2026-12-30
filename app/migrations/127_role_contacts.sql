-- Benjamin, 30 Dec 2026.
-- 1. Who at the client gets a position's emails: one person, and copies (RoleContacts).
ALTER TABLE roles ADD COLUMN IF NOT EXISTS client_contact_id INT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS client_cc_ids VARCHAR(120) NULL;
-- Goodrich: Sales Head to Arun with a copy to Karthik; Recruiter to Karthik with a copy to Arun; HR Head to Arun alone.
UPDATE roles r SET r.client_contact_id = (SELECT MIN(id) FROM client_contacts WHERE client_id = 6 AND email = 'arun@flosil.com'),
    r.client_cc_ids = (SELECT MIN(id) FROM client_contacts WHERE client_id = 6 AND email = 'hrm@flosil.com') WHERE r.id = 417 AND r.client_id = 6;
UPDATE roles r SET r.client_contact_id = (SELECT MIN(id) FROM client_contacts WHERE client_id = 6 AND email = 'arun@flosil.com'), r.client_cc_ids = NULL WHERE r.id = 418 AND r.client_id = 6;
UPDATE roles r SET r.client_contact_id = (SELECT MIN(id) FROM client_contacts WHERE client_id = 6 AND email = 'hrm@flosil.com'),
    r.client_cc_ids = (SELECT MIN(id) FROM client_contacts WHERE client_id = 6 AND email = 'arun@flosil.com') WHERE r.id = 419 AND r.client_id = 6;
