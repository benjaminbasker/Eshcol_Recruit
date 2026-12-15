-- 15 Dec 2026 (Benjamin): a position can count its must-haves as "any one of" (HINE: experience in Assembly, Quality,
-- Testing or Warehouse; any one is enough). Switched on for HINE's open positions.
ALTER TABLE roles ADD COLUMN must_any TINYINT(1) NOT NULL DEFAULT 0;
UPDATE roles r JOIN clients c ON c.id = r.client_id SET r.must_any = 1 WHERE c.name LIKE 'HINE%' AND r.is_pool = 0;
