-- Eshcol Recruit (4 Dec 2026).
--  1. One log of every Claude call: what it was for, the model, tokens, time taken, batch or not, and whether it
--     worked. The Reports page shows every cost from it, including the ones it used to leave out.
--  2. The screening checklist (Apna-style): each point a candidate meets or misses is shown in green or red. One
--     point missed no longer moves anyone to Not suitable on its own; two or more still do. Your thumbs up / down
--     on a checklist is kept, so you can see where the screening is wrong (it doubles as the pilot's labels).
-- Statements are separated by a line with ;;

CREATE TABLE ai_calls (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task        VARCHAR(40) NOT NULL,
  model       VARCHAR(60) NULL,
  tokens_in   INT UNSIGNED NULL,
  tokens_out  INT UNSIGNED NULL,
  cache_read  INT UNSIGNED NULL,
  cache_write INT UNSIGNED NULL,
  cost_usd    DECIMAL(10,5) NULL,
  ms          INT UNSIGNED NULL,
  batch       TINYINT(1) NOT NULL DEFAULT 0,
  ok          TINYINT(1) NOT NULL DEFAULT 1,
  error       VARCHAR(200) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ai_calls_when (created_at),
  KEY ix_ai_calls_task (task, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
CREATE TABLE screening_feedback (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  application_id INT UNSIGNED NOT NULL,
  user_id        INT UNSIGNED NULL,
  verdict        ENUM('up','down') NOT NULL,
  note           VARCHAR(300) NULL,
  snapshot       TEXT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL,
  UNIQUE KEY uq_sf_app_user (application_id, user_id),
  KEY ix_sf_when (created_at),
  CONSTRAINT fk_sf_app FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
INSERT IGNORE INTO settings (k, v) VALUES ('screening_model', 'checklist');
