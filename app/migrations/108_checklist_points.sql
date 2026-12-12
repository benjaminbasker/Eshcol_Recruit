-- 12 Dec 2026, Benjamin: 👍 / 👎 and a comment on each checklist point, not one for the whole list.
CREATE TABLE screening_point_feedback (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  application_id INT UNSIGNED NOT NULL,
  user_id        INT UNSIGNED NULL,
  point          VARCHAR(20) NOT NULL,
  verdict        ENUM('up','down') NULL,
  note           VARCHAR(300) NULL,
  state          VARCHAR(10) NULL,
  line_text      VARCHAR(400) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL,
  UNIQUE KEY uq_spf (application_id, user_id, point),
  KEY ix_spf_when (created_at),
  CONSTRAINT fk_spf_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
