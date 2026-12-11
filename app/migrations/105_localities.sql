-- Localities of India with their map points (11 Dec 2026, Benjamin: "OpenStreetMap as the prime and PIN as a backup").
-- Every town, suburb, neighbourhood and locality in India, and villages in the southern states, from OpenStreetMap;
-- India Post's post offices (with their PIN) fill gaps. Loaded from resources/localities-in.csv.gz by the scheduled
-- job into localities_next, then swapped in, so lookups never see a half-loaded list.
-- nkey: the name folded for matching (Kolathur = Kolattur); bkey: the same without East/West/North/South and the like.
-- rnk: 1 city/town/suburb, 2 neighbourhood/village/quarter, 3 locality/hamlet, 4 post office.
CREATE TABLE IF NOT EXISTS localities (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  nkey VARCHAR(120) NOT NULL,
  bkey VARCHAR(120) NOT NULL,
  rnk TINYINT UNSIGNED NOT NULL,
  district VARCHAR(60) NULL,
  state VARCHAR(40) NOT NULL,
  pin CHAR(6) NULL,
  lat DECIMAL(9,6) NOT NULL,
  lng DECIMAL(9,6) NOT NULL,
  src ENUM('osm','post') NOT NULL DEFAULT 'osm',
  KEY loc_nkey (nkey),
  KEY loc_bkey (bkey),
  KEY loc_pin (pin),
  KEY loc_nkey_rnk (nkey(12), rnk)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;;
