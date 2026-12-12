-- 12 Dec 2026, Benjamin: "connect to the individual job description and the terms of every client" (Stage 1 of
-- Eshcol_WhatsApp_Answers_Architecture_12Dec2026.md). What a candidate may be told about a position or a client,
-- one line per fact, filled from the job description by Claude (with an Undo) or typed by Benjamin.
CREATE TABLE fact_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope       ENUM('role','client') NOT NULL,
  scope_id    INT UNSIGNED NOT NULL,
  fact_key    VARCHAR(30) NOT NULL,
  body        VARCHAR(600) NOT NULL,
  source      ENUM('jd','you','answer') NOT NULL DEFAULT 'you',
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_fi_scope (scope, scope_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

-- The job description the facts were last filled from, so a changed description is read again and an unchanged one never.
ALTER TABLE roles ADD COLUMN facts_jd_hash CHAR(40) NULL, ADD COLUMN facts_filled_at DATETIME NULL;
;;

-- Questions Recruit could not answer from the facts (the learning loop, shown on the position page in Stage 4).
CREATE TABLE answer_gaps (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id       INT UNSIGNED NULL,
  client_id     INT UNSIGNED NULL,
  missing       VARCHAR(300) NOT NULL,
  asked         VARCHAR(500) NULL,
  times         SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  resolved_fact INT UNSIGNED NULL,
  resolved_at   DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_ag_role (role_id, resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

-- Candidate FAQ and services write-up entries (content comes in Stage 2).
CREATE TABLE kb_entries (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  section     ENUM('candidate','services') NOT NULL,
  title       VARCHAR(160) NOT NULL,
  asked_as    VARCHAR(1000) NULL,
  answer      TEXT NOT NULL,
  sort        SMALLINT NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  updated_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_kb_section (section, active, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

-- Each answer keeps the facts it used, the fact it was missing, and which check stopped it.
ALTER TABLE auto_answers
  ADD COLUMN facts_used VARCHAR(600) NULL AFTER why,
  ADD COLUMN missing_fact VARCHAR(300) NULL AFTER facts_used,
  ADD COLUMN stopped_by VARCHAR(60) NULL AFTER missing_fact;
;;

-- At most this many answers a day (decision 6, 12 Dec 2026).
INSERT IGNORE INTO settings (k, v) VALUES ('auto_answers_daily_max', '150');
