-- Eshcol Recruit (5 Dec 2026): matching words for every requirement.
-- Claude reads a position once and writes, for each must-have and nice-to-have, the ways a CV in India really says it
-- ("GST returns (GSTR-1 and GSTR-3B)" = GST filing, GSTR-1, GSTR 3B, GST return filing, monthly GST...). Plain code
-- then matches CVs against those words: free, instant, the same answer every time, with the line it found shown.
-- Kept by the requirement's wording, so the same requirement on another position uses the same words.
-- Statements are separated by a line with ;;

CREATE TABLE requirement_terms (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phrase_key  VARCHAR(190) NOT NULL,
  phrase      VARCHAR(190) NOT NULL,
  terms       TEXT NOT NULL,
  source      VARCHAR(20) NOT NULL DEFAULT 'ai',
  role_id     INT UNSIGNED NULL,
  model       VARCHAR(60) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NULL,
  UNIQUE KEY uq_req_terms (phrase_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
