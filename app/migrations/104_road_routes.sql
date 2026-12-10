-- Road distances (10 Dec 2026, Benjamin): the distance by road and the travel time at 9 am on a weekday, from Google's
-- Routes API, kept per pair of map points (a person's area to a client's office), so one lookup serves everyone living
-- in that area. Only the two points are ever sent; never a name, phone or CV.
CREATE TABLE IF NOT EXISTS road_routes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  o_lat DECIMAL(7,4) NOT NULL,
  o_lng DECIMAL(8,4) NOT NULL,
  d_lat DECIMAL(7,4) NOT NULL,
  d_lng DECIMAL(8,4) NOT NULL,
  status ENUM('waiting','done','no_route','failed') NOT NULL DEFAULT 'waiting',
  road_m INT UNSIGNED NULL,
  rush_s INT UNSIGNED NULL,
  tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(255) NULL,
  asked_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY road_pair (o_lat, o_lng, d_lat, d_lng),
  KEY road_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
;;
