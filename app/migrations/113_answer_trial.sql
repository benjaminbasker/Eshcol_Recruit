-- 12 Dec 2026, Benjamin: Stage 4 of the WhatsApp answers plan. The trial: the last 30 days of messages read again by
-- Claude as if new, nothing sent, nothing changed; he marks each result. Go-live bar: no wrong fact, and at least 9 in
-- 10 of the answers it would give marked right.
CREATE TABLE answer_trial_runs (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  started_by   INT UNSIGNED NULL,
  days         SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  total        INT UNSIGNED NOT NULL DEFAULT 0,
  finished_at  DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

CREATE TABLE answer_trials (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  run_id        INT UNSIGNED NOT NULL,
  kind          ENUM('candidate','stranger') NOT NULL,
  source_id     INT UNSIGNED NOT NULL,
  candidate_id  INT UNSIGNED NULL,
  from_number   VARCHAR(15) NULL,
  channel       VARCHAR(10) NOT NULL DEFAULT 'whatsapp',
  received_at   DATETIME NULL,
  status        ENUM('waiting','done','failed') NOT NULL DEFAULT 'waiting',
  their_text    VARCHAR(1500) NULL,
  sender        VARCHAR(12) NULL,
  outcome       VARCHAR(10) NULL,
  reply         TEXT NULL,
  why           VARCHAR(300) NULL,
  facts_used    VARCHAR(600) NULL,
  missing_fact  VARCHAR(300) NULL,
  stopped_by    VARCHAR(60) NULL,
  cost_usd      DECIMAL(8,5) NULL,
  mark          ENUM('right','wrong_fact','poor','leave','could_answer') NULL,
  note          VARCHAR(500) NULL,
  marked_at     DATETIME NULL,
  done_at       DATETIME NULL,
  UNIQUE KEY uq_at (run_id, kind, source_id),
  KEY ix_at_status (run_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
