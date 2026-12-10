-- Eshcol Recruit, 10 Dec 2026 (plan 9.3): interview scorecards. Each position has 3 to 5 criteria (filled in from its
-- requirements, changeable); each interview is scored 1 to 5 on each, by Eshcol and by the client in the portal.
-- Statements are separated by a line with ;;

CREATE TABLE IF NOT EXISTS role_score_criteria (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  role_id INT UNSIGNED NOT NULL,
  label VARCHAR(80) NOT NULL,
  sort TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rsc_role (role_id, sort),
  CONSTRAINT fk_rsc_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;;
CREATE TABLE IF NOT EXISTS interview_scores (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  interview_id INT UNSIGNED NOT NULL,
  criterion_id INT UNSIGNED NOT NULL,
  by_type ENUM('eshcol','client') NOT NULL,
  by_id INT UNSIGNED NOT NULL,
  score TINYINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_iscore (interview_id, criterion_id, by_type, by_id),
  CONSTRAINT fk_iscore_iv FOREIGN KEY (interview_id) REFERENCES interviews (id) ON DELETE CASCADE,
  CONSTRAINT fk_iscore_crit FOREIGN KEY (criterion_id) REFERENCES role_score_criteria (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
