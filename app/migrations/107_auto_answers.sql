-- A9 (11 Dec 2026, Benjamin: "Build A1 to A9"): simple candidate questions answered by Claude, and the other
-- automatic changes (A1-A4) each kept with an Undo.

CREATE TABLE auto_answers (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id    INT UNSIGNED NOT NULL,
  candidate_id  INT UNSIGNED NOT NULL,
  channel       VARCHAR(12) NOT NULL,
  outcome       ENUM('answered','no_reply','for_you','failed') NOT NULL,
  topic         VARCHAR(40) NULL,
  reply         TEXT NULL,
  why           VARCHAR(300) NULL,
  reply_id      INT UNSIGNED NULL,
  cost_usd      DECIMAL(8,5) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_aa_msg (message_id),
  KEY ix_aa_when (created_at),
  CONSTRAINT fk_aa_cand FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What Recruit changed by itself (new words, wordings, CV corrections, rule changes), each with what Undo puts back.
CREATE TABLE auto_changes (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(30) NOT NULL,
  summary     VARCHAR(400) NOT NULL,
  undo_data   TEXT NULL,
  role_id     INT UNSIGNED NULL,
  candidate_id INT UNSIGNED NULL,
  undone_at   DATETIME NULL,
  undone_by   INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ac_when (created_at),
  KEY ix_ac_kind (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
