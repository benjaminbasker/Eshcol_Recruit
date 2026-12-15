-- One active position per client, the best fit (Benjamin, 15 Dec 2026): the other positions at that client wait here.
-- After Future requirement in the list, so "the first hold stage" stays Future requirement everywhere.
INSERT INTO stages (name, code, sort, kind, is_active)
SELECT 'Also fits (backup)', 'backup', 86, 'hold', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM stages WHERE code = 'backup');
