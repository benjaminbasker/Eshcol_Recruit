-- 12 Dec 2026, Benjamin: the approved WhatsApp welcome message and keyword replies (v2, 4 Dec), sent by Recruit itself
-- (WABridge's Auto Reply never appeared). One row per incoming message Recruit looked at and what it sent.
CREATE TABLE wa_auto_replies (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  from_number   VARCHAR(20) NOT NULL,
  candidate_id  INT UNSIGNED NULL,
  inbox_id      INT UNSIGNED NULL,
  keyword       VARCHAR(20) NOT NULL,
  status        ENUM('sent','failed') NOT NULL,
  error         VARCHAR(300) NULL,
  their_text    VARCHAR(500) NULL,
  reply_message_id INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_war_number (from_number, created_at),
  KEY ix_war_kw (keyword, created_at),
  KEY ix_war_cand (candidate_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (k, v) VALUES ('wa_auto_reply', '1');
