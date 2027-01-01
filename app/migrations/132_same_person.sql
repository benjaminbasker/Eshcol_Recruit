-- One person, one profile (Benjamin, 1 Jan 2027: "Why are there 3 versions of his profile?"). A CV sent as a picture has no
-- text, so the check for the same email or mobile found nothing and a second profile was made.
-- Statements are separated by a line with ;;

-- Two profiles that look like the same person, waiting for an answer, or answered "different people" (never asked again).
CREATE TABLE same_person (
  candidate_a  INT UNSIGNED NOT NULL,
  candidate_b  INT UNSIGNED NOT NULL,
  why          VARCHAR(160) NOT NULL,
  status       ENUM('ask','different') NOT NULL DEFAULT 'ask',
  decided_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (candidate_a, candidate_b),
  KEY ix_sp_b (candidate_b),
  CONSTRAINT fk_sp_a FOREIGN KEY (candidate_a) REFERENCES candidates (id) ON DELETE CASCADE,
  CONSTRAINT fk_sp_b FOREIGN KEY (candidate_b) REFERENCES candidates (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

-- A joined profile's old number still opens the right person. Numbers only, no personal details.
CREATE TABLE candidate_joined (
  old_id      INT UNSIGNED NOT NULL PRIMARY KEY,
  new_id      INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cj_new (new_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
