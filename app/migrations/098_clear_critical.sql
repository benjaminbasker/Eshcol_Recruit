-- Eshcol Recruit, 9 Dec 2026 (test report S4): no requirement is critical any more (one list since 7 Dec 2026).
-- Clears any old critical tick left on the earlier requirements table, so nothing can knock a candidate out.
UPDATE role_requirements SET critical = 0 WHERE critical <> 0
