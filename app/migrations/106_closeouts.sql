-- Plan 2.1 (11 Dec 2026): a polite close-out email 3 days after Recruit's own rules take someone off a position and
-- they are not put on another one. One row per application; it waits 3 days so a move Benjamin reverses sends nothing.
CREATE TABLE IF NOT EXISTS closeouts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id INT UNSIGNED NOT NULL,
    candidate_id INT UNSIGNED NOT NULL,
    role_id INT UNSIGNED NOT NULL,
    due_at DATETIME NOT NULL,
    status ENUM('waiting','sent','skipped') NOT NULL DEFAULT 'waiting',
    skip_reason VARCHAR(120) NULL,
    email_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_at DATETIME NULL,
    UNIQUE KEY closeout_app (application_id),
    KEY closeout_due (status, due_at),
    KEY closeout_cand (candidate_id),
    CONSTRAINT closeout_cand_fk FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
