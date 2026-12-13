<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Db;

/**
 * The localities of India with their map points (11 Dec 2026, Benjamin: "OpenStreetMap as the prime and PIN as a
 * backup"). A candidate's area, or a client office's, is matched here first; the nightly one-at-a-time lookups
 * (PlacePoints) stay for anything not on the list.
 *
 * Matching is strict (his rule: "Egattur" and "Pattur", "Retteri" and "Otteri" are different areas): only spellings
 * that fold to the same letters match (Kolathur = Kolattur, Thiruvanmiyur = Tiruvanmiyur), never "close enough".
 * The same name in different places (four Kolathurs around Chennai) is settled by the PIN code when we have it, else
 * by the town they live in; when it still can't be told apart, no point is given rather than a wrong one.
 *
 * Data (c) OpenStreetMap contributors, ODbL 1.0; India Post directory, Government Open Data Licence - India.
 */
final class Localities
{
    public const FILE = 'resources/localities-in.csv.gz';
    /** Rows per scheduled run while loading (the whole list is a few hundred thousand). */
    private const CHUNK = 40000;
    /** Places with the same name this close together are one area (Mogappair East and West). */
    private const SAME_AREA_KM = 5.0;
    /** How far from the town they live in an area may be and still be theirs. */
    private const TOWN_KM = 60.0;

    /** @var array<string, ?array> lookups already made in this request */
    private static array $memo = [];
    private static ?bool $ready = null;

    public function __construct(private readonly App $app)
    {
    }

    /** The name folded for matching: lower case, letters only, the usual spelling variations made the same. Pure. */
    public static function key(string $name): string
    {
        $s = mb_strtolower(trim($name));
        // "Kolattūr" is Kolattur: accents off before anything else.
        $s = strtr($s, ['ā' => 'a', 'á' => 'a', 'à' => 'a', 'ī' => 'i', 'í' => 'i', 'ū' => 'u', 'ú' => 'u', 'ē' => 'e', 'é' => 'e', 'ō' => 'o', 'ó' => 'o',
            'ṭ' => 't', 'ḍ' => 'd', 'ṇ' => 'n', 'ñ' => 'n', 'ṅ' => 'n', 'ḷ' => 'l', 'ḻ' => 'l', 'ṛ' => 'r', 'ṟ' => 'r', 'ṣ' => 's', 'ś' => 's', 'ṃ' => 'm', 'ḥ' => 'h']);
        $s = preg_replace('/\b[bsh]\.?\s?o\.?$/', '', $s) ?? $s; // "Mylapore S.O" (post offices)
        $s = preg_replace('/[^a-z]/', '', $s) ?? '';
        $s = strtr($s, ['th' => 't', 'dh' => 'd', 'zh' => 'l', 'ph' => 'f', 'oo' => 'u', 'ee' => 'i', 'iy' => 'y', 'aa' => 'a', 'w' => 'v']);
        return (string) preg_replace('/(.)\1+/', '$1', $s);
    }

    /**
     * One letter off, near their town (13 Dec 2026: "madhavram" typed for Madhavaram showed "locality not known").
     * Only places within about 50 km of their town, starting with the same three letters, at most one letter
     * added, dropped or changed, and only for names of 6 letters or more, so short names are never confused.
     */
    private static function nearSpelling(Db $db, array $keys, array $near): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (strlen($k) < 6) {
                continue;
            }
            $rows = $db->all('SELECT name, rnk, pin, lat, lng, src, nkey FROM localities WHERE nkey LIKE ? AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ? LIMIT 2000',
                [substr($k, 0, 3) . '%', $near['lat'] - 0.45, $near['lat'] + 0.45, $near['lng'] - 0.45, $near['lng'] + 0.45]);
            foreach ($rows as $r) {
                if (abs(strlen((string) $r['nkey']) - strlen($k)) <= 1 && levenshtein($k, (string) $r['nkey']) <= 1) {
                    unset($r['nkey']);
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /** The key without the words that split one area in parts (East, West, Cantonment…). Pure. */
    public static function baseKey(string $name): string
    {
        $s = preg_replace('/\b(east|west|north|south|cantonment|cantt|extension|extn|ext|part|phase|sector|stage)\b\.?|\b\d+(st|nd|rd|th)?\b/i', ' ', $name) ?? $name;
        return self::key($s);
    }

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool) App::get()->db->col('SELECT 1 FROM localities LIMIT 1');
            } catch (\Throwable) {
                self::$ready = false; // before update 105, or still loading the first time
            }
        }
        return self::$ready;
    }

    public static function forget(): void
    {
        self::$memo = [];
        self::$ready = null;
    }

    /**
     * Where an area is. $names: the name as typed and its other spellings we know (T Nagar, Thyagaraya Nagar);
     * $near: the town they live in, as a point; $pin: their PIN code.
     * @return array{lat: float, lng: float, name: string}|null
     */
    public static function find(array $names, ?array $near = null, ?string $pin = null): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $keys = array_values(array_unique(array_filter(array_map([self::class, 'key'], $names), fn ($k) => strlen($k) >= 3)));
        if (!$keys) {
            return null;
        }
        $pin = preg_match('/^[1-9]\d{5}$/', (string) $pin) ? (string) $pin : null;
        $memoKey = implode('|', $keys) . '#' . ($near ? round($near['lat'], 2) . ',' . round($near['lng'], 2) : '') . '#' . $pin;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }
        $db = App::get()->db;
        $in = implode(',', array_fill(0, count($keys), '?'));
        try {
            $rows = $db->all("SELECT name, rnk, pin, lat, lng, src FROM localities WHERE nkey IN ($in)", $keys);
            if (!$rows) {
                $bases = array_values(array_unique(array_filter(array_map([self::class, 'baseKey'], $names), fn ($k) => strlen($k) >= 3)));
                $rows = $bases ? $db->all('SELECT name, rnk, pin, lat, lng, src FROM localities WHERE bkey IN (' . implode(',', array_fill(0, count($bases), '?')) . ')', $bases) : [];
            }
            if (!$rows && $near) {
                $rows = self::nearSpelling($db, $keys, $near);
            }
            $pinPoints = $pin ? $db->all("SELECT lat, lng FROM localities WHERE pin = ? AND src = 'post'", [$pin]) : [];
        } catch (\Throwable $e) {
            App::logError('localities (find)', $e);
            return self::$memo[$memoKey] = null;
        }
        // Post offices stand in only where the map has no place of that name (some are plotted roughly).
        if (array_filter($rows, fn ($r) => $r['src'] === 'osm')) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['src'] === 'osm'));
        }
        $pts = array_map(fn ($r) => ['lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'name' => (string) $r['name'], 'rnk' => (int) $r['rnk'], 'pin' => $r['pin']], $rows);
        return self::$memo[$memoKey] = self::choose($pts, $near, $pin, array_map(fn ($r) => ['lat' => (float) $r['lat'], 'lng' => (float) $r['lng']], $pinPoints));
    }

    /**
     * Of the places with that name, the one meant. Pure.
     * @param list<array{lat: float, lng: float, name: string, rnk: int, pin: ?string}> $pts
     * @param list<array{lat: float, lng: float}> $pinPoints the post offices of their PIN
     */
    public static function choose(array $pts, ?array $near, ?string $pin, array $pinPoints = []): ?array
    {
        if (!$pts) {
            return null;
        }
        // 1. Their PIN: a place listed under that PIN, else the one near that PIN's post offices.
        if ($pin) {
            $byPin = array_values(array_filter($pts, fn ($p) => $p['pin'] === $pin));
            if (!$byPin && $pinPoints) {
                $byPin = array_values(array_filter($pts, function ($p) use ($pinPoints) {
                    foreach ($pinPoints as $q) {
                        if (Commute::km($p, $q) <= 8) {
                            return true;
                        }
                    }
                    return false;
                }));
            }
            if ($byPin && ($one = self::oneArea($byPin))) {
                return $one;
            }
        }
        // 2. The town they live in: only places within reach of it.
        if ($near) {
            $pts = array_values(array_filter($pts, fn ($p) => Commute::km($p, $near) <= self::TOWN_KM));
            if (!$pts) {
                return null;
            }
        }
        if ($one = self::oneArea($pts)) {
            return $one;
        }
        // 3. Still more than one area: the main kind of place if only one is (a suburb over a hamlet of that name)…
        $best = min(array_column($pts, 'rnk'));
        $top = array_values(array_filter($pts, fn ($p) => $p['rnk'] === $best));
        if ($one = self::oneArea($top)) {
            return $one;
        }
        // …else the one clearly nearest their town (the next is at least twice as far), else none: no wrong km.
        if ($near) {
            usort($top, fn ($a, $b) => Commute::km($a, $near) <=> Commute::km($b, $near));
            $d0 = Commute::km($top[0], $near);
            $d1 = Commute::km($top[1], $near);
            if ($d1 >= 2 * max($d0, 1.0)) {
                return ['lat' => $top[0]['lat'], 'lng' => $top[0]['lng'], 'name' => $top[0]['name']];
            }
        }
        return null;
    }

    /** One area when every place is within SAME_AREA_KM of the first: its middle. Pure. */
    private static function oneArea(array $pts): ?array
    {
        foreach ($pts as $p) {
            if (Commute::km($p, $pts[0]) > self::SAME_AREA_KM) {
                return null;
            }
        }
        $first = $pts[0];
        usort($pts, fn ($a, $b) => $a['rnk'] <=> $b['rnk']);
        return ['lat' => array_sum(array_column($pts, 'lat')) / count($pts), 'lng' => array_sum(array_column($pts, 'lng')) / count($pts), 'name' => $pts[0]['name'] ?? $first['name']];
    }

    /**
     * The scheduled job: when the list in the zip is new (or not yet loaded), load it into localities_next a chunk at
     * a time, then swap it in. Returns a line for the job log.
     */
    public function loadDue(?string $file = null): string
    {
        $file ??= dirname(__DIR__, 2) . '/' . self::FILE;
        if (!is_file($file)) {
            return '';
        }
        $version = sha1_file($file);
        // An empty list also reloads (11 Dec 2026): backups copy this table's structure only, so a restore leaves it
        // empty while the version setting still matches.
        if ($this->app->setting('localities_version') === $version
            && $this->app->db->col('SELECT 1 FROM localities LIMIT 1') !== false) {
            return '';
        }
        $db = $this->app->db;
        $done = (int) $this->app->setting('localities_loading_rows', '0');
        if ($this->app->setting('localities_loading') !== $version || $done === 0) {
            $db->run('DROP TABLE IF EXISTS localities_next');
            $db->run('CREATE TABLE localities_next LIKE localities');
            $this->set('localities_loading', $version);
            $done = 0;
        }
        $fh = gzopen($file, 'r');
        if (!$fh) {
            return 'Localities: the list could not be opened';
        }
        $head = fgetcsv($fh, null, ',', '"', '');
        $n = 0;
        $batch = [];
        $added = 0;
        while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($n++ < $done) {
                continue;
            }
            $r = array_combine($head, $row);
            if (!$r || !isset($r['name'], $r['lat'], $r['lng'])) {
                continue;
            }
            $batch[] = [mb_substr($r['name'], 0, 120), self::key($r['name']), self::baseKey($r['name']), (int) $r['rnk'], ($r['district'] ?? '') !== '' ? mb_substr($r['district'], 0, 60) : null, mb_substr($r['state'], 0, 40),
                preg_match('/^\d{6}$/', (string) ($r['pin'] ?? '')) ? $r['pin'] : null, (float) $r['lat'], (float) $r['lng'], ($r['src'] ?? 'osm') === 'post' ? 'post' : 'osm'];
            if (count($batch) === 1000) {
                $this->insert($batch);
                $added += 1000;
                $batch = [];
            }
            if ($added >= self::CHUNK) {
                break;
            }
        }
        $finished = feof($fh);
        gzclose($fh);
        if ($batch) {
            $this->insert($batch);
            $added += count($batch);
        }
        $this->set('localities_loading_rows', (string) ($done + $added));
        if (!$finished) {
            return "Localities: $added more loaded (" . ($done + $added) . ' so far)';
        }
        $db->run('DROP TABLE IF EXISTS localities_old');
        $db->run('RENAME TABLE localities TO localities_old, localities_next TO localities');
        $db->run('DROP TABLE localities_old');
        $this->set('localities_version', $version);
        $this->set('localities_loading_rows', '0');
        self::forget();
        return 'Localities: list of ' . ($done + $added) . ' places loaded';
    }

    /**
     * Places whose name starts with what they have typed, for the area box on the details form (11 Dec 2026): those near
     * the city they live in first, then the main kinds of place. Each once per name and district.
     * @return list<array{name: string, district: ?string, state: string, pin: ?string}>
     */
    public static function suggest(string $typed, ?array $near = null, int $max = 8): array
    {
        $k = self::key($typed);
        if (strlen($k) < 2 || !self::ready()) {
            return [];
        }
        try {
            $rows = App::get()->db->all('SELECT name, district, state, pin, rnk, lat, lng FROM localities WHERE nkey LIKE ? ORDER BY rnk, LENGTH(nkey) LIMIT 400', [$k . '%']);
        } catch (\Throwable $e) {
            App::logError('localities (suggest)', $e);
            return [];
        }
        foreach ($rows as &$r) {
            $d = $near ? Commute::km(['lat' => (float) $r['lat'], 'lng' => (float) $r['lng']], $near) : 9999;
            // Near their city counts most; an exact name next; then the main kinds of place.
            $r['_s'] = ($d <= 40 ? 0 : ($d <= 150 ? 1 : 2)) * 100 + (self::key($r['name']) === $k ? 0 : 10) + (int) $r['rnk'];
            $r['_d'] = $d;
        }
        unset($r);
        usort($rows, fn ($a, $b) => [$a['_s'], $a['_d'], $a['name']] <=> [$b['_s'], $b['_d'], $b['name']]);
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $id = self::key($r['name']) . '|' . mb_strtolower((string) $r['district']) . '|' . ($r['district'] ? '' : $r['state']);
            if (isset($seen[$id])) {
                // The same place listed twice (map and post office): keep a PIN if the other one has it.
                if ($r['pin'] && !$out[$seen[$id]]['pin']) {
                    $out[$seen[$id]]['pin'] = $r['pin'];
                }
                continue;
            }
            $seen[$id] = count($out);
            $out[] = ['name' => (string) $r['name'], 'district' => $r['district'] !== null ? (string) $r['district'] : null, 'state' => (string) $r['state'], 'pin' => $r['pin'] !== null ? (string) $r['pin'] : null];
            if (count($out) === $max) {
                break;
            }
        }
        return $out;
    }

    private function insert(array $batch): void
    {
        $this->app->db->run('INSERT INTO localities_next (name, nkey, bkey, rnk, district, state, pin, lat, lng, src) VALUES '
            . implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,?,?,?,?)')), array_merge(...$batch));
    }

    private function set(string $k, string $v): void
    {
        $this->app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
    }
}
