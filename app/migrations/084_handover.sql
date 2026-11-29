-- Eshcol Recruit (29 Nov 2026): shared sign-in with the HRMS. A signed, 60-second, single-use pass carries a
-- signed-in person from one app to the other; each pass's random number is remembered here (a day) so it can't be
-- used twice. Statements are separated by a line with ;;

CREATE TABLE handover_used (
  nonce     CHAR(32) NOT NULL PRIMARY KEY,
  used_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_hu (used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
