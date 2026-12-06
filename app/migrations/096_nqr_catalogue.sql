-- Eshcol Recruit (5 Dec 2026): a local copy of the National Qualifications Register's catalogue (Benjamin: "keep the
-- catalogue copy locally"). Every sector and every qualification's name, NSQF level and sector, read from nqr.gov.in
-- a few sectors per scheduled run and refreshed once a month. Choosing a field's qualifications then never depends on
-- the register being up, and Settings › Skills inventory can search the whole catalogue. The qualification files (PDF)
-- are still downloaded only when a field needs them, and kept for good (nqr_files, update 095).
-- Statements are separated by a line with ;;

CREATE TABLE nqr_sectors (
  id              INT UNSIGNED NOT NULL PRIMARY KEY,
  name            VARCHAR(120) NOT NULL,
  qualifications  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  listed_at       DATETIME NOT NULL,
  refreshed_at    DATETIME NULL,
  error           VARCHAR(255) NULL
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
CREATE TABLE nqr_catalogue (
  nqr_id          INT UNSIGNED NOT NULL,
  sector_id       INT UNSIGNED NOT NULL,
  title           VARCHAR(255) NOT NULL,
  level           VARCHAR(20) NULL,
  seen_at         DATETIME NOT NULL,
  PRIMARY KEY (nqr_id, sector_id),
  KEY idx_sector (sector_id),
  KEY idx_title (title)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
