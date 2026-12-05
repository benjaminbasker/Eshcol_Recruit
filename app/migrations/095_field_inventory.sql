-- Eshcol Recruit (5 Dec 2026): a skills inventory for every field (Benjamin: "Why only accounts? Can we do it for all
-- existing and future positions?", and "Can we have NQR files inside Recruit?").
-- For each field a position is in (Accounts, Tax & Audit; Admin & Office; Manufacturing...), Recruit by itself:
--  1. finds the official NSQF qualification files on the National Qualifications Register (nqr.gov.in) and keeps them;
--  2. has Claude read those files and 30 of our own CVs in the field, and list the skills with the ways CVs write them;
--  3. keeps a wording only if plain code finds it in 3 or more of our CVs in the field, or it is in the official file.
-- New positions then take their matching words from their field's inventory first (free), Claude only for the rest.
-- Statements are separated by a line with ;;

CREATE TABLE nqr_files (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nqr_id          INT UNSIGNED NOT NULL,
  sector          VARCHAR(120) NULL,
  title           VARCHAR(255) NOT NULL,
  level           VARCHAR(20) NULL,
  page_url        VARCHAR(255) NULL,
  pdf_url         VARCHAR(500) NULL,
  file_path       VARCHAR(255) NULL,
  pages_text      MEDIUMTEXT NULL,
  function_codes  VARCHAR(60) NULL,
  status          ENUM('listed','fetched','failed') NOT NULL DEFAULT 'listed',
  error           VARCHAR(255) NULL,
  fetched_at      DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_nqr_id (nqr_id)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
CREATE TABLE field_skills (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  function_code   CHAR(3) NOT NULL,
  skill_key       VARCHAR(190) NOT NULL,
  skill           VARCHAR(190) NOT NULL,
  parts           JSON NULL,
  terms           JSON NULL,
  dropped         JSON NULL,
  cv_hits         JSON NULL,
  level_hint      VARCHAR(255) NULL,
  sources         VARCHAR(40) NULL,
  taken_out       JSON NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NULL,
  UNIQUE KEY uq_field_skill (function_code, skill_key)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
CREATE TABLE field_inventory_runs (
  function_code   CHAR(3) NOT NULL PRIMARY KEY,
  status          ENUM('done','failed','no_cvs') NOT NULL,
  nqr_files       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  skills          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  terms           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  cvs_checked     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  cvs_in_field    INT UNSIGNED NOT NULL DEFAULT 0,
  message         VARCHAR(500) NULL,
  last_run_at     DATETIME NOT NULL
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
