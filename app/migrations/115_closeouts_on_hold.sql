-- 115 (13 Dec 2026): Benjamin: hold the close-out emails. Nothing is sent; any that fall due are set aside
-- ("Close-out emails on hold"), so none pile up. To resume later, set this back to '1'.
INSERT INTO settings (k, v) VALUES ('closeouts', '0') ON DUPLICATE KEY UPDATE v = '0'
