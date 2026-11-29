-- Eshcol Recruit (29 Nov 2026): My day sections he has put away with their "x". One row per person and section:
-- the day it was put away and how many things it held then. It stays away that day only, and comes back sooner if
-- the section holds more than it did (something new arrived). Only what My day shows; no other data changes.
-- Statements are separated by a line with ;;

CREATE TABLE day_hidden (
  user_id    INT UNSIGNED NOT NULL,
  section    VARCHAR(40)  NOT NULL,
  hidden_on  DATE         NOT NULL,
  count_at   INT UNSIGNED NOT NULL DEFAULT 0,
  hidden_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
;;
