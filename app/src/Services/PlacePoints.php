<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Keeps the km on every position (Benjamin, 30 Nov 2026: "a regular feature whenever we have a new position").
 *
 * Each night it finds the places where candidates on open positions live that have no map point yet (a known
 * locality, or the area as they typed it) and looks them up on OpenStreetMap (Nominatim): place names only, never a
 * person's details, one a second as Nominatim asks, at most MAX a night. A result far from the candidate's city is
 * dropped as a wrong match; a place not found is not asked again for 30 days. It also lists positions whose client
 * office can't be placed, for the position page to say so.
 *
 * Data (c) OpenStreetMap contributors, ODbL 1.0.
 */
final class PlacePoints
{
    public const MAX = 40;
    public const HOUR = 3;
    /** A result further than this from the candidate's city is a wrong match ("Padi" found in another state). */
    private const CITY_KM = 80;

    /** @var null|callable(string $url): ?array for tests: the decoded Nominatim answer */
    public static $transport = null;
    /** Seconds between lookups (Nominatim's limit is one a second). Tests set 0. */
    public static float $gap = 1.1;

    public function __construct(private readonly App $app)
    {
    }

    /** Places on open positions with no map point and not recently missed: [name => city]. */
    public function wanted(): array
    {
        $db = $this->app->db;
        $skills = new Skills($db);
        $missed = array_change_key_case(array_flip(array_column($db->all('SELECT place FROM place_misses WHERE tried_at > NOW() - INTERVAL 30 DAY'), 'place')));
        $want = [];
        foreach ($db->all("SELECT DISTINCT c.locality, c.location FROM candidates c JOIN applications a ON a.candidate_id = c.id JOIN roles r ON r.id = a.role_id
                WHERE r.is_pool = 0 AND r.status IN ('open','on_hold') AND c.locality IS NOT NULL AND c.locality <> ''") as $r) {
            $name = self::clean((string) $r['locality']);
            if ($name === '') {
                continue;
            }
            $known = $skills->localityOf($name);
            $place = $known['locality'] ?? $name;
            $city = $known['town'] ?? trim((string) $r['location']);
            $k = mb_strtolower($place);
            if (isset($want[$k]) || isset($missed[$k]) || Commute::pointOf($place)) {
                continue;
            }
            $want[$k] = [$place, $city];
        }
        return array_values($want);
    }

    /** The nightly run. Returns a line for the job log. */
    public function run(int $max = self::MAX): string
    {
        $db = $this->app->db;
        $found = $missed = 0;
        foreach (array_slice($this->wanted(), 0, $max) as $i => [$place, $city]) {
            if ($i > 0 && self::$gap > 0) {
                usleep((int) (self::$gap * 1e6));
            }
            $p = $this->lookup($place, $city);
            if ($p) {
                $db->run('INSERT INTO place_points (place, city, lat, lng) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE lat = VALUES(lat), lng = VALUES(lng)',
                    [mb_substr($place, 0, 120), mb_substr($city !== '' ? $city : '?', 0, 80), round($p['lat'], 6), round($p['lng'], 6)]);
                $found++;
            } else {
                $db->run('INSERT INTO place_misses (place, tried_at) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE tried_at = NOW()', [mb_substr($place, 0, 120)]);
                $missed++;
            }
        }
        Commute::forgetPoints();
        return "$found places added to the map" . ($missed ? ", $missed not found" : '');
    }

    /** A place's map point, checked against its city's own point when that is known. */
    public function lookup(string $place, string $city): ?array
    {
        $cityPoint = $city !== '' ? Commute::pointOf((new Skills($this->app->db))->canonical($city, 'location')) ?? Commute::pointOf($city) : null;
        foreach (array_unique(array_filter([$city !== '' ? "$place, $city, India" : null, "$place, India"])) as $q) {
            $j = $this->ask('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&countrycodes=in&q=' . rawurlencode($q));
            if (!isset($j[0]['lat'], $j[0]['lon'])) {
                continue;
            }
            $p = ['lat' => (float) $j[0]['lat'], 'lng' => (float) $j[0]['lon']];
            if ($cityPoint && Commute::km($p, $cityPoint) > self::CITY_KM) {
                continue; // the same name somewhere else
            }
            return $p;
        }
        return null;
    }

    private function ask(string $url): ?array
    {
        if (self::$transport) {
            return (self::$transport)($url);
        }
        $ctx = stream_context_create(['http' => ['header' => "User-Agent: RecruitPlaces/1.0\r\nAccept-Language: en\r\n", 'timeout' => 15, 'ignore_errors' => true]]);
        $j = json_decode((string) @file_get_contents($url, false, $ctx), true);
        return is_array($j) ? $j : null;
    }

    /** "Kundrathur, Chennai" / "west saidapet." -> "Kundrathur" / "West Saidapet": the area alone, tidy. Pure. */
    public static function clean(string $locality): string
    {
        $s = trim(preg_replace('/\s+/', ' ', strtok($locality, ',') ?: ''), " .-");
        if ($s === '' || preg_match('/\d{3}/', $s) || mb_strlen($s) > 60) {
            return '';
        }
        return mb_convert_case($s, MB_CASE_TITLE);
    }
}
