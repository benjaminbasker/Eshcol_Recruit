-- Eshcol Recruit (5 Dec 2026): the Recruitment Service Agreement v2 (Oct 2026), filled from the client's terms and
-- sent from Recruit. The client accepts online (a personal link) or signs on paper and you upload the signed copy.
-- Every agreement sent is kept as it was sent, so a later change to the client's fee never rewrites it.
-- Statements are separated by a line with ;;

ALTER TABLE clients ADD COLUMN fee_protection_months TINYINT UNSIGNED NULL AFTER replacement_days,
  ADD COLUMN replacement_timeline VARCHAR(160) NULL AFTER fee_protection_months;
;;
CREATE TABLE client_agreements (
  id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id             INT UNSIGNED NOT NULL,
  version               VARCHAR(40) NOT NULL,
  status                ENUM('sent','accepted','signed','replaced') NOT NULL DEFAULT 'sent',
  contact_id            INT UNSIGNED NULL,
  signatory_name        VARCHAR(160) NULL,
  signatory_designation VARCHAR(160) NULL,
  signatory_email       VARCHAR(190) NULL,
  terms                 JSON NULL,
  body_html             MEDIUMTEXT NULL,
  token_hash            CHAR(64) NULL,
  sent_at               DATETIME NULL,
  sent_by               INT UNSIGNED NULL,
  opened_at             DATETIME NULL,
  accepted_at           DATETIME NULL,
  accepted_name         VARCHAR(160) NULL,
  accepted_designation  VARCHAR(160) NULL,
  accepted_ip           VARCHAR(45) NULL,
  accepted_ua           VARCHAR(255) NULL,
  text_hash             CHAR(64) NULL,
  file_path             VARCHAR(255) NULL,
  file_name             VARCHAR(190) NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ca_client (client_id, status),
  UNIQUE KEY uq_ca_token (token_hash),
  CONSTRAINT fk_ca_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_ca_contact FOREIGN KEY (contact_id) REFERENCES client_contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_ca_user FOREIGN KEY (sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
