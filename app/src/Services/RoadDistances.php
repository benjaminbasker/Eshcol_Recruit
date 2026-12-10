<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * Road distances (10 Dec 2026, Benjamin: "Can't we measure the actual distance instead of straight line?").
 *
 * The distance by road and the travel time at 9 am on a weekday, from Google's Routes API (Compute Route Matrix, with
 * traffic). Each pair of map points (a person's area to a client's office) is asked once and kept, so everyone living
 * in the same area shares one lookup. Until a pair has been asked, the straight-line figure is shown as before.
 * Only the two map points are sent: never a name, phone number or CV.
 *
 * Asking happens in the scheduled job, never while a page loads, and at most DAILY_CAP lookups a day, so the free
 * monthly allowance (5,000 traffic-aware lookups in Dec 2026) is never used up by the catch-up of people on file.
 */
final class RoadDistances
{
    public const KEY = 'google_routes_key';
    public const DAILY_CAP = 150;
    /** Google takes at most 100 pairs in one traffic-aware request; we send fewer, one office at a time. */
    private const BATCH = 25;
    private const URL = 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix';

    /** @var array<string, array{status: string, m: ?int, s: ?int}>|null pair key => row, for this request */
    private static ?array $known = null;

    public function __construct(private readonly App $app)
    {
    }

    public static function enabled(App $app): bool
    {
        return Secrets::has($app, self::KEY) && $app->setting('road_enabled', '1') === '1';
    }

    public static function dailyCap(App $app): int
    {
        return max(0, min(1000, (int) $app->setting('road_daily_cap', (string) self::DAILY_CAP)));
    }

    /** "13.0827,80.2707>13.0418,80.2341", rounded as the table keeps them (about 10 m). Pure. */
    public static function pairKey(array $from, array $to): string
    {
        return sprintf('%.4f,%.4f>%.4f,%.4f', $from['lat'], $from['lng'], $to['lat'], $to['lng']);
    }

    /**
     * The road distance in whole km and the 9 am travel time in minutes, when Google has answered for this pair.
     * A pair not seen before is put on the waiting list for the scheduled job. Never calls Google itself.
     * @return array{km: int, min: ?int}|null
     */
    public static function lookup(array $from, array $to): ?array
    {
        if (self::$known === null) {
            self::$known = [];
            try {
                foreach (App::get()->db->all('SELECT o_lat, o_lng, d_lat, d_lng, status, road_m, rush_s FROM road_routes') as $r) {
                    self::$known[self::pairKey(['lat' => (float) $r['o_lat'], 'lng' => (float) $r['o_lng']], ['lat' => (float) $r['d_lat'], 'lng' => (float) $r['d_lng']])]
                        = ['status' => (string) $r['status'], 'm' => $r['road_m'] !== null ? (int) $r['road_m'] : null, 's' => $r['rush_s'] !== null ? (int) $r['rush_s'] : null];
                }
            } catch (\Throwable $e) {
                App::logError('road distances (read)', $e);
                return null;
            }
        }
        $k = self::pairKey($from, $to);
        $row = self::$known[$k] ?? null;
        if ($row === null) {
            self::$known[$k] = ['status' => 'waiting', 'm' => null, 's' => null];
            try {
                App::get()->db->run('INSERT IGNORE INTO road_routes (o_lat, o_lng, d_lat, d_lng) VALUES (?, ?, ?, ?)',
                    [round($from['lat'], 4), round($from['lng'], 4), round($to['lat'], 4), round($to['lng'], 4)]);
            } catch (\Throwable $e) {
                App::logError('road distances (queue)', $e);
            }
            return null;
        }
        if ($row['status'] !== 'done' || $row['m'] === null) {
            return null;
        }
        return ['km' => max(1, (int) round($row['m'] / 1000)), 'min' => $row['s'] !== null ? max(1, (int) round($row['s'] / 60)) : null];
    }

    /**
     * Once a day: everyone on an open or on-hold position gets their pair on the waiting list (people on file, whose
     * pages nobody has opened since), so the scheduled job fills them in over the following days. Nothing is sent here.
     */
    public function queueOpenPositions(int $limit = 5000): int
    {
        $fr = new FunctionRouting($this->app);
        $before = (int) $this->app->db->col('SELECT COUNT(*) FROM road_routes');
        $roles = [];
        foreach ($this->app->db->all("SELECT a.role_id, c.* FROM applications a JOIN roles r ON r.id = a.role_id JOIN candidates c ON c.id = a.candidate_id
                WHERE r.is_pool = 0 AND r.status IN ('open','on_hold') ORDER BY a.id DESC LIMIT " . (int) $limit) as $cand) {
            $rid = (int) $cand['role_id'];
            $roles[$rid] ??= $this->app->db->one('SELECT * FROM roles WHERE id = ?', [$rid]) ?: [];
            if ($roles[$rid]) {
                $fr->distanceToOffice($roles[$rid], $cand);
            }
        }
        return (int) $this->app->db->col('SELECT COUNT(*) FROM road_routes') - $before;
    }

    /** After the job has filled some in, or in tests. */
    public static function forget(): void
    {
        self::$known = null;
    }

    /** Lookups asked today (they count against the free allowance and the daily cap). */
    public function usedToday(): int
    {
        return (int) $this->app->db->col("SELECT COUNT(*) FROM road_routes WHERE asked_at >= CURDATE() AND status IN ('done','no_route')");
    }

    public function usedThisMonth(): int
    {
        return (int) $this->app->db->col("SELECT COUNT(*) FROM road_routes WHERE asked_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND status IN ('done','no_route')");
    }

    /** @return array{waiting: int, done: int, failed: int} */
    public function counts(): array
    {
        $c = array_column($this->app->db->all('SELECT status, COUNT(*) AS n FROM road_routes GROUP BY status'), 'n', 'status');
        return ['waiting' => (int) ($c['waiting'] ?? 0), 'done' => (int) ($c['done'] ?? 0), 'failed' => (int) ($c['failed'] ?? 0) + (int) ($c['no_route'] ?? 0)];
    }

    /**
     * The scheduled job: asks Google for waiting pairs, one office at a time, up to what is left of today's cap.
     * @param callable|null $post for tests: fn(array $body): array{0: int, 1: string} (HTTP code, response body)
     */
    public function run(int $max = 50, ?callable $post = null): string
    {
        if (!self::enabled($this->app) && $post === null) {
            return '';
        }
        $left = min($max, self::dailyCap($this->app) - $this->usedToday());
        if ($left <= 0) {
            return '';
        }
        $db = $this->app->db;
        $rows = $db->all("SELECT * FROM road_routes WHERE status = 'waiting' OR (status = 'failed' AND tries < 3 AND asked_at < NOW() - INTERVAL 1 DAY) ORDER BY id LIMIT " . (int) $left);
        $byOffice = [];
        foreach ($rows as $r) {
            $byOffice[$r['d_lat'] . ',' . $r['d_lng']][] = $r;
        }
        $done = 0;
        $failed = 0;
        foreach ($byOffice as $group) {
            foreach (array_chunk($group, self::BATCH) as $chunk) {
                [$ok, $bad] = $this->ask($chunk, $post);
                $done += $ok;
                $failed += $bad;
            }
        }
        self::forget();
        return $rows ? "Road distances: $done found, $failed not found" : '';
    }

    /** One request: these origins to their one office. @return array{0: int, 1: int} found, not found */
    private function ask(array $chunk, ?callable $post): array
    {
        $db = $this->app->db;
        $point = fn ($lat, $lng) => ['waypoint' => ['location' => ['latLng' => ['latitude' => (float) $lat, 'longitude' => (float) $lng]]]];
        $body = [
            'origins' => array_map(fn ($r) => $point($r['o_lat'], $r['o_lng']), $chunk),
            'destinations' => [$point($chunk[0]['d_lat'], $chunk[0]['d_lng'])],
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_AWARE',
            'departureTime' => self::nextNineAm(),
        ];
        try {
            [$code, $resp] = $post ? $post($body) : $this->post($body);
        } catch (\Throwable $e) {
            [$code, $resp] = [0, $e->getMessage()];
        }
        $ids = array_map(fn ($r) => (int) $r['id'], $chunk);
        $in = implode(',', $ids);
        if ($code !== 200) {
            $msg = mb_substr('Google answered ' . $code . ': ' . self::errorText((string) $resp), 0, 250);
            $db->run("UPDATE road_routes SET status = 'failed', tries = tries + 1, error = ?, asked_at = NOW() WHERE id IN ($in)", [$msg]);
            return [0, count($ids)];
        }
        $elements = json_decode((string) $resp, true);
        $found = 0;
        $seen = [];
        foreach (is_array($elements) ? $elements : [] as $el) {
            $i = (int) ($el['originIndex'] ?? -1);
            if (!isset($ids[$i])) {
                continue;
            }
            $seen[$i] = true;
            $m = isset($el['distanceMeters']) ? (int) $el['distanceMeters'] : null;
            $s = isset($el['duration']) ? (int) rtrim((string) $el['duration'], 's') : null;
            if (($el['condition'] ?? '') === 'ROUTE_EXISTS' && $m !== null) {
                $db->run("UPDATE road_routes SET status = 'done', road_m = ?, rush_s = ?, error = NULL, asked_at = NOW() WHERE id = ?", [$m, $s, $ids[$i]]);
                $found++;
            } else {
                $db->run("UPDATE road_routes SET status = 'no_route', error = ?, asked_at = NOW() WHERE id = ?", [mb_substr((string) ($el['condition'] ?? 'no answer'), 0, 250), $ids[$i]]);
            }
        }
        foreach ($ids as $i => $id) {
            if (!isset($seen[$i])) {
                $db->run("UPDATE road_routes SET status = 'failed', tries = tries + 1, error = 'No answer for this pair', asked_at = NOW() WHERE id = ?", [$id]);
            }
        }
        return [$found, count($ids) - $found];
    }

    /** The "Test" button in Settings: Chennai Central to T. Nagar. @return array{0: bool, 1: string} */
    public function test(): array
    {
        if (!Secrets::has($this->app, self::KEY)) {
            return [false, 'No key saved yet.'];
        }
        $p = fn ($lat, $lng) => ['waypoint' => ['location' => ['latLng' => ['latitude' => $lat, 'longitude' => $lng]]]];
        try {
            [$code, $resp] = $this->post(['origins' => [$p(13.0827, 80.2752)], 'destinations' => [$p(13.0418, 80.2341)], 'travelMode' => 'DRIVE',
                'routingPreference' => 'TRAFFIC_AWARE', 'departureTime' => self::nextNineAm()]);
        } catch (\Throwable $e) {
            return [false, 'Could not reach Google: ' . $e->getMessage()];
        }
        $el = json_decode((string) $resp, true)[0] ?? null;
        if ($code === 200 && isset($el['distanceMeters'])) {
            Audit::log('road_key_tested');
            return [true, sprintf('It works. Chennai Central to T. Nagar: about %d km by road, about %d min at 9 am.',
                (int) round($el['distanceMeters'] / 1000), (int) round(((int) rtrim((string) ($el['duration'] ?? '0s'), 's')) / 60))];
        }
        return [false, 'Google answered ' . $code . ': ' . self::errorText((string) $resp)];
    }

    /** The next weekday 9:00 am in India, as Google wants it (UTC, RFC 3339). Pure apart from the clock. */
    public static function nextNineAm(?int $now = null): string
    {
        $tz = new \DateTimeZone('Asia/Kolkata');
        $t = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz)->modify('+1 day')->setTime(9, 0);
        while ((int) $t->format('N') >= 6) {
            $t = $t->modify('+1 day');
        }
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** Google's own words for a refusal (a wrong key, the Routes API not switched on, the server's address not allowed). */
    private static function errorText(string $resp): string
    {
        $j = json_decode($resp, true);
        $m = is_array($j) ? (string) ($j['error']['message'] ?? $j[0]['error']['message'] ?? '') : '';
        return mb_substr($m !== '' ? $m : trim(strip_tags($resp)), 0, 200) ?: 'no reason given';
    }

    /** @return array{0: int, 1: string} */
    private function post(array $body): array
    {
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . (string) Secrets::get($this->app, self::KEY),
                'X-Goog-FieldMask: originIndex,destinationIndex,distanceMeters,duration,condition,status',
            ],
            CURLOPT_POSTFIELDS => json_encode($body),
        ]);
        $resp = curl_exec($ch);
        if ($resp === false) {
            throw new \RuntimeException(curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) $resp];
    }
}
