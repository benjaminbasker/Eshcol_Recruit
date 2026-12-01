-- Eshcol Recruit (1 Dec 2026): after "Offer made".
--  - The offer can be marked accepted (with its date) before they join.
--  - A discount on our fee, as a percentage off the client's terms, with the reason.
--  - Every change of the expected joining date is kept (old date, new date, who, when).
--  - The evening-before WhatsApp and the joining-day email are remembered, so each goes once.
-- Positions are archived (status "filled") once every opening is filled; "Bring back" reopens them.
-- Statements are separated by a line with ;;

ALTER TABLE placements
  ADD COLUMN accepted_on DATE NULL AFTER offer_date,
  ADD COLUMN discount_pct DECIMAL(5,2) NULL AFTER fee_overridden,
  ADD COLUMN discount_reason VARCHAR(255) NULL AFTER discount_pct,
  ADD COLUMN eve_reminder_at DATETIME NULL AFTER checkin60_at,
  ADD COLUMN welcome_sent_at DATETIME NULL AFTER eve_reminder_at;
;;
ALTER TABLE joinings ADD COLUMN welcome_sent_at DATETIME NULL AFTER downloaded_at;
;;
CREATE TABLE placement_dates (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  placement_id  INT UNSIGNED NOT NULL,
  old_date      DATE NULL,
  new_date      DATE NULL,
  changed_by    INT UNSIGNED NULL,
  changed_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pd (placement_id),
  CONSTRAINT fk_pd_pl FOREIGN KEY (placement_id) REFERENCES placements(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
