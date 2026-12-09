-- Eshcol Recruit, 9 Dec 2026.
-- Stage 3: the website's job forms ask whether they can work at the job's location. The answer is kept per person and
-- place, so the details form doesn't ask it again. (Pay, notice and area go straight onto the person's record.)
-- Stage 5 (test report S5): an authenticator code signs in once. The 30-second step of the last code used is kept.
-- Statements are separated by a line with ;;

CREATE TABLE web_answers (
  candidate_id INT UNSIGNED NOT NULL,
  role_id      INT UNSIGNED NOT NULL DEFAULT 0,
  place        VARCHAR(120) NOT NULL DEFAULT '',
  can_work     TINYINT(1) NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (candidate_id, role_id),
  KEY ix_wa_place (candidate_id, place),
  CONSTRAINT fk_web_answers_cand FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;;
ALTER TABLE users ADD COLUMN totp_last_step BIGINT NULL
