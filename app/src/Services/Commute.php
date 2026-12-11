<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * How far a candidate lives from a client's office, roughly, without a maps service.
 *
 * Pune localities carry a zone (West, North, Central, South-West, South, East). Two places
 * in the same zone are Near; neighbouring zones are Moderate; opposite sides of the city
 * are Far. Elsewhere: same locality is Near, same city is "Same city", another city is
 * "Different city". It is a guide for the recruiter, not a promise of travel time.
 */
final class Commute
{
    /** Zones next to each other in Pune. Anything not listed (and not the same zone) is Far. */
    private const PUNE_NEIGHBOURS = [
        'West' => ['North', 'Central', 'South-West'],
        'North' => ['West', 'Central', 'East'],
        'Central' => ['West', 'North', 'South-West', 'South', 'East'],
        'South-West' => ['West', 'Central', 'South'],
        'South' => ['Central', 'South-West', 'East'],
        'East' => ['North', 'Central', 'South'],
    ];

    public function __construct(private readonly Skills $skills)
    {
    }

    /**
     * The locality named in an address ("Office 301, Archway, Sopan Baug, Balewadi High Street…"), if known.
     * $mapsUrl: the client's Google Maps link; when it carries the office's own coordinates, they are the office's
     * map point (more exact than the locality's), for the distance in km.
     */
    public function localityIn(?string $address, ?string $mapsUrl = null): ?array
    {
        if (!$address) {
            return null;
        }
        // The locality named last (16 Nov 2026): in "…Sopan Baug, Balewadi High Street, Balewadi, Pune" that is the
        // wider area people know (Balewadi), just before the city.
        foreach (array_reverse(array_keys($this->skills->find($address, 'locality'))) as $loc) {
            if ($info = $this->skills->localityOf($loc)) {
                // The office's PIN in its address settles a name used in more than one place (11 Dec 2026).
                $pin = preg_match('/\b([1-9]\d{5})\b/', $address, $pm) ? $pm[1] : null;
                return $info + ['point' => self::pointFromMapsUrl($mapsUrl) ?? $this->areaPoint($info['locality'], $info['city'] ? self::pointOf($info['city']) : null, $pin)];
            }
        }
        // A place we don't know (30 Nov 2026: HINE at Papparambakkam): the Maps link's own coordinates are enough for
        // the km. No city or zone, so the guide goes by distance alone.
        if ($pt = self::pointFromMapsUrl($mapsUrl)) {
            return ['locality' => self::placeIn($address), 'city' => null, 'town' => null, 'zone' => null, 'point' => $pt];
        }
        return null;
    }

    /** The village or area named in an address: the last part that isn't a road, plus code, PIN or state. Pure. */
    public static function placeIn(string $address): string
    {
        $parts = array_map('trim', preg_split('/[,\n]+/', $address) ?: []);
        foreach (array_reverse($parts) as $p) {
            $p = trim(preg_replace('/\b\d{6}\b/', '', $p));
            if ($p === '' || preg_match('/^[A-Z0-9]{4}\+[A-Z0-9]{2,3}$/i', $p) || preg_match('/\b(road|street|st|nagar main|highway|floor|no\.|plot|india|pvt|ltd|limited)\b/i', $p)
                || preg_match('/^(tamil nadu|maharashtra|karnataka|kerala|andhra pradesh|telangana|puducherry|delhi|gujarat)$/i', $p)) {
                continue;
            }
            return $p;
        }
        return 'the office';
    }

    /** "Near" under 10 km, "Moderate" under 25, else "Far": the guide when there are no zones to go by. Pure. */
    private static function byKm(array $d, string $to): array
    {
        // By road when Google has answered for this pair, else the straight line (Benjamin, 10 Dec 2026: rules on distance).
        $level = $d['km'] < 10 ? 'near' : ($d['straight'] < 25 ? 'moderate' : 'far');
        return ['level' => $level, 'label' => ucfirst($level) . ': ' . self::text($d) . " from $to", 'tone' => ['near' => 'yes', 'moderate' => 'sand', 'far' => 'bad'][$level]] + self::kmPart($d);
    }

    /**
     * From one map point to another: by road when Google has answered for this pair (RoadDistances, 10 Dec 2026), else
     * the straight line. @return array{km: int, straight: int, road: bool}
     */
    public static function distance(array $from, array $to): array
    {
        $straight = (int) round(self::km($from, $to));
        $r = RoadDistances::lookup($from, $to);
        return $r ? ['km' => $r['km'], 'straight' => $straight, 'road' => true] : ['km' => $straight, 'straight' => $straight, 'road' => false];
    }

    /** The fields a distance adds to a result: km, and road when by road. Pure. */
    private static function kmPart(array $d): array
    {
        return ['km' => $d['km']] + ($d['road'] ? ['road' => true] : []);
    }

    /** "about 21 km by road", or the straight-line wording. Pure. */
    public static function text(array $d): string
    {
        return self::kmLabel((int) $d['km'], !empty($d['road']));
    }

    /** After the nightly job adds points (PlacePoints). */
    public static function forgetPoints(): void
    {
        self::$points = null;
    }

    /**
     * @return array{level: string, label: string, tone: string, km?: int}|null  level: near|moderate|far|same_city|other_city
     * The area guide as before; when both map points are known (16 Nov 2026), "· about N km" in a straight line.
     */
    public function between(?string $candLocality, ?string $candCity, ?array $office, ?string $pin = null): ?array
    {
        if (!$office) {
            return null;
        }
        $cand = $candLocality ? $this->skills->localityOf($candLocality) : null;
        $city = $cand['city'] ?? ($candCity ? $this->skills->canonical($candCity, 'location') : null);
        $cityPoint = $city ? self::pointOf($city) : null;
        // Their area as they typed it: the localities list (11 Dec 2026), else the nightly job's point ("West Saidapet").
        $rawPoint = !$cand && $candLocality ? $this->areaPoint($candLocality, $cityPoint, $pin) : null;
        // An office known only by its Maps point: the guide goes by km.
        if (($office['city'] ?? null) === null) {
            $candPoint = ($cand ? $this->areaPoint($cand['locality'], $cityPoint, $pin) : null) ?? $rawPoint ?? $cityPoint;
            return $candPoint && !empty($office['point']) ? self::byKm(self::distance($candPoint, $office['point']), (string) $office['locality']) : null;
        }
        if (!$city) {
            return null;
        }
        if ($city !== $office['city']) {
            // Another town (17 Nov 2026, Satara for a Pune role): the straight-line km when both places have a map point
            // (their locality, else their town: district headquarters have points since update 069).
            $officePoint = $office['point'] ?? self::pointOf((string) $office['locality']);
            $candPoint = ($cand ? $this->areaPoint($cand['locality'], $cityPoint, $pin) : null) ?? $cityPoint;
            $d = $officePoint && $candPoint ? self::distance($candPoint, $officePoint) : null;
            return ['level' => 'other_city', 'label' => "Lives in $city" . ($d ? ' · ' . self::text($d) : ''), 'tone' => 'bad'] + ($d ? self::kmPart($d) : []);
        }
        if (!$cand) {
            $officePoint = $office['point'] ?? self::pointOf((string) $office['locality']);
            if ($rawPoint && $officePoint) {
                return self::byKm(self::distance($rawPoint, $officePoint), (string) $office['locality']);
            }
            return ['level' => 'same_city', 'label' => "Same city; locality not known", 'tone' => ''];
        }
        $officePoint = $office['point'] ?? self::pointOf((string) $office['locality']);
        $candPoint = $this->areaPoint($cand['locality'], $cityPoint, $pin);
        $d = $officePoint && $candPoint ? self::distance($candPoint, $officePoint) : null;
        $with = fn (array $r): array => $d === null ? $r : ['label' => $r['label'] . ' · ' . self::text($d)] + self::kmPart($d) + $r;
        if ($cand['locality'] === $office['locality']) {
            return $with(['level' => 'near', 'label' => 'Near: same locality', 'tone' => 'yes']);
        }
        if ($cand['zone'] && $office['zone']) {
            if ($cand['zone'] === $office['zone']) {
                return $with(['level' => 'near', 'label' => "Near: both in {$cand['zone']} " . $office['city'], 'tone' => 'yes']);
            }
            if (in_array($cand['zone'], self::PUNE_NEIGHBOURS[$office['zone']] ?? [], true)) {
                return $with(['level' => 'moderate', 'label' => "Moderate: {$cand['zone']} to {$office['zone']} " . $office['city'], 'tone' => 'sand']);
            }
            return $with(['level' => 'far', 'label' => "Far: {$cand['zone']} to {$office['zone']} " . $office['city'], 'tone' => 'bad']);
        }
        return $with(['level' => 'same_city', 'label' => 'Same city', 'tone' => '']);
    }

    /** "about 8 km", or "under 2 km". Pure. */
    public static function kmLabel(int $km, bool $road = false): string
    {
        if ($road) { // by road (Google, 10 Dec 2026); no travel time: it depends on bike, bus or metro
            return $km < 2 ? 'under 2 km by road' : "about $km km by road";
        }
        return $km < 2 ? 'under 2 km' : "about $km km in a straight line"; // "in a straight line" (10 Dec 2026, plan 8.4): not by road
    }

    /**
     * Where an area is (11 Dec 2026): the localities list first (OpenStreetMap, then India Post), with its other
     * spellings from our dictionary, the town they live in and their PIN to tell same-named places apart; else the
     * point the nightly job found for it, as before.
     */
    public function areaPoint(string $area, ?array $near = null, ?string $pin = null): ?array
    {
        $area = trim($area);
        if ($area === '') {
            return null;
        }
        $canon = $this->skills->canonical($area, 'locality');
        if ($hit = Localities::find(array_merge([$area, $canon], $this->skills->termsFor($canon)), $near, $pin)) {
            return ['lat' => $hit['lat'], 'lng' => $hit['lng']];
        }
        return self::pointOf($canon) ?? self::pointOf(PlacePoints::clean($area));
    }

    /** @var array<string, array{lat: float, lng: float}>|null */
    private static ?array $points = null;

    /** A locality's map point (database update 056, from OpenStreetMap), if known. */
    public static function pointOf(string $locality): ?array
    {
        if (self::$points === null) {
            self::$points = [];
            try {
                foreach (\Eshcol\Ats\App::get()->db->all('SELECT place, lat, lng FROM place_points') as $p) {
                    self::$points[mb_strtolower((string) $p['place'])] = ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng']];
                }
            } catch (\Throwable) {
                // before update 056: no distances, the area guide only
            }
        }
        return self::$points[mb_strtolower($locality)] ?? null;
    }

    /** The coordinates in a Google Maps link ("…/@18.574688,73.7725158,17z", "…!3d18.57!4d73.77", "?q=18.57,73.77"). Pure. */
    public static function pointFromMapsUrl(?string $url): ?array
    {
        $u = rawurldecode((string) $url);
        if ($u === '') {
            return null;
        }
        if (preg_match('/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/', $u, $m) || preg_match('/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/', $u, $m)
            || preg_match('/[?&](?:q|query|ll|destination)=(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', $u, $m)) {
            return ['lat' => (float) $m[1], 'lng' => (float) $m[2]];
        }
        return null;
    }

    /** Straight-line distance in km between two map points. Pure. */
    public static function km(array $a, array $b): float
    {
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        return 2 * 6371.0 * asin(min(1.0, sqrt($h)));
    }

    /** "Hinjewadi, Pune" or just the city. */
    public static function place(?string $locality, ?string $city): string
    {
        $locality = trim((string) $locality);
        $city = trim((string) $city);
        return $locality !== '' && $city !== '' ? "$locality, $city" : ($locality !== '' ? $locality : $city);
    }
}
