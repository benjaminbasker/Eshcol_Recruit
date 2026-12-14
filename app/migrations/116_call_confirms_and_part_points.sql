-- 116 (14 Dec 2026, candidate page redesign): after the call Benjamin confirms each must-have the CV did not show
-- ("Has it" / "Doesn't"), and can move each part of the score to his own points instead of one whole number.
-- must_confirmed: {"GST returns (GSTR-1, GSTR-3B)": 1, "Petty cash": 0}; the score counts these over the CV.
-- override_parts: {"experience": 9, "must": 33.5}; the parts not named keep Recruit's points, and override_score
-- is their total, worked out again whenever the application is scored.
ALTER TABLE applications
  ADD COLUMN must_confirmed JSON NULL,
  ADD COLUMN override_parts JSON NULL
