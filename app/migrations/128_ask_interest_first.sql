-- "Ask them first" (Benjamin, 30 Dec 2026): old CVs uploaded for one position, held until he approves who is asked.
-- Nobody held is added to a position or contacted by itself. See src/Services/Interest.php.
CREATE TABLE IF NOT EXISTS interest_campaigns (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id       INT UNSIGNED NOT NULL,
  label         VARCHAR(120) NULL,
  status        ENUM('draft','sending','paused') NOT NULL DEFAULT 'draft',
  points        TEXT NULL,
  place         VARCHAR(160) NULL,
  job_url       VARCHAR(255) NULL,
  first_day     SMALLINT UNSIGNED NOT NULL DEFAULT 20,
  daily_cap     SMALLINT UNSIGNED NOT NULL DEFAULT 100,
  pause_reason  VARCHAR(255) NULL,
  bounces_ok    TINYINT(1) NOT NULL DEFAULT 0,
  approved_by   INT UNSIGNED NULL,
  approved_at   DATETIME NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ic_role (role_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS interest_people (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  campaign_id   INT UNSIGNED NOT NULL,
  candidate_id  INT UNSIGNED NOT NULL,
  status        ENUM('pending','working','done','failed') NOT NULL DEFAULT 'pending',
  attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind          ENUM('A','B','C','X') NULL,
  place         ENUM('local','willing','elsewhere','unknown') NULL,
  send_grp      ENUM('A','B','out') NULL,
  moved_by      INT UNSIGNED NULL,
  hired_for     VARCHAR(255) NULL,
  reason        VARCHAR(500) NULL,
  cost_usd      DECIMAL(10,5) NOT NULL DEFAULT 0,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ip (campaign_id, candidate_id),
  KEY ix_ip_cand (candidate_id),
  KEY ix_ip_status (status),
  CONSTRAINT fk_ip_camp FOREIGN KEY (campaign_id) REFERENCES interest_campaigns(id) ON DELETE CASCADE,
  CONSTRAINT fk_ip_cand FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE candidates ADD COLUMN IF NOT EXISTS hold_campaign_id INT UNSIGNED NULL;
ALTER TABLE upload_batches ADD COLUMN IF NOT EXISTS campaign_id INT UNSIGNED NULL;
ALTER TABLE cv_requests ADD COLUMN IF NOT EXISTS campaign_id INT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS hired_for VARCHAR(500) NULL, ADD KEY IF NOT EXISTS ix_cvr_campaign (campaign_id, status);
-- The Goodrich Recruiter position: what the email says (no client name, no salary). He can change it on the page.
INSERT INTO settings (k, v) SELECT 'interest_defaults_419', '{"place":"Vepery, Chennai","job_url":"https://www.eshcolglobal.com/jobs/recruiter/","points":["Full-time, permanent job at our client\'s office in Vepery, Chennai","Our client makes industrial engineering products","You would hire for engineering, sales, plant and office roles","3 to 5 years of recruitment experience is ideal; more is also welcome","Competitive salary, as per industry standards"]}'
  FROM roles WHERE id = 419 AND client_id = 6 ON DUPLICATE KEY UPDATE v = settings.v;
