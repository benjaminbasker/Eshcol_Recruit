-- WhatsApp to a list (Benjamin, 1 Jan 2027): an Excel list of names and numbers, messaged once each with a Meta-approved
-- template, in small batches he approves. Numbers that reply STOP or "Not interested" are never messaged from a list again.
-- Statements are separated by a line with ;;

CREATE TABLE wa_lists (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  role_id       INT UNSIGNED NULL,
  template      VARCHAR(80) NOT NULL,
  source        VARCHAR(160) NOT NULL,
  reply_text    VARCHAR(900) NOT NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_wal_role (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

CREATE TABLE wa_list_people (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  list_id       INT UNSIGNED NOT NULL,
  name          VARCHAR(120) NOT NULL,
  number        VARCHAR(20) NOT NULL,
  area          VARCHAR(120) NULL,
  skip_reason   VARCHAR(160) NULL,
  queue_id      INT UNSIGNED NULL,
  queued_at     DATETIME NULL,
  answer        ENUM('interested','not_interested','stop','replied') NULL,
  answered_at   DATETIME NULL,
  KEY ix_walp_list (list_id),
  KEY ix_walp_number (number),
  CONSTRAINT fk_walp_list FOREIGN KEY (list_id) REFERENCES wa_lists (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;

-- Kept as a fingerprint, not the number, so a STOP still holds after someone's details are deleted.
CREATE TABLE wa_number_off (
  number_hash   CHAR(64) NOT NULL PRIMARY KEY,
  reason        VARCHAR(40) NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
