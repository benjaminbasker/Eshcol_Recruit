<?php
/**
 * Road distances (10 Dec 2026): a new pair of map points waits for the scheduled job; Google's answer is kept and then
 * shown as "about N km by road, about M min at 9 am"; failures are kept with Google's reason; the daily limit holds.
 * Google is never called: a stand-in answers. LOCAL ONLY. Run: php tests/road-distances-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Commute;
use Eshcol\Ats\Services\RoadDistances as RD;
use Eshcol\Ats\Services\Shortlists;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
// Points in the sea off Africa: no real area or office is ever here.
$office = ['lat' => 1.2345, 'lng' => 2.3456];
$a = ['lat' => 1.3001, 'lng' => 2.4001];
$b = ['lat' => 1.3002, 'lng' => 2.4002];
$c = ['lat' => 1.3003, 'lng' => 2.4003];
$clean = fn () => $db->run('DELETE FROM road_routes WHERE d_lat BETWEEN 1.2 AND 1.4 AND d_lng BETWEEN 2.2 AND 2.5');
$oldCap = $app->setting('road_daily_cap');
$setCap = fn (?string $v) => $v === null ? $db->run("DELETE FROM settings WHERE k = 'road_daily_cap'") : $db->run("INSERT INTO settings (k, v) VALUES ('road_daily_cap', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$v]);
$clean();
RD::forget();
// Pairs other tests left waiting are set aside, so the job here sees only this test's pairs; put back at the end.
$aside = array_map('intval', array_column($db->all("SELECT id FROM road_routes WHERE status IN ('waiting','failed')"), 'id'));
$aside && $db->run("UPDATE road_routes SET status = 'no_route', error = 'zz-aside' WHERE id IN (" . implode(',', $aside) . ')');
try {
    echo "Pure parts\n";
    $check('9 am in India is 3:30 am UTC, on the next weekday (Friday evening → Monday)',
        RD::nextNineAm(strtotime('2026-12-11 18:00:00 Asia/Kolkata')) === '2026-12-14T03:30:00Z', RD::nextNineAm(strtotime('2026-12-11 18:00:00 Asia/Kolkata')));
    $check('…and from a Wednesday, Thursday', RD::nextNineAm(strtotime('2026-12-09 10:00:00 Asia/Kolkata')) === '2026-12-10T03:30:00Z');
    $check('by-road wording with the time', Commute::kmLabel(21, true, 55) === 'about 21 km by road, about 55 min at 9 am');
    $check('straight-line wording unchanged', Commute::kmLabel(15) === 'about 15 km in a straight line');

    echo "A new pair waits; Google's answer is kept\n";
    $d = Commute::distance($a, $office);
    $check('before any lookup: the straight line', $d['road'] === false && $d['km'] === $d['straight']);
    $check('…and the pair is on the waiting list', $db->col("SELECT status FROM road_routes WHERE o_lat = 1.3001 AND d_lat = 1.2345") === 'waiting');
    Commute::distance($b, $office);
    Commute::distance($c, $office);
    $sent = [];
    $out = (new RD($app))->run(10, function (array $body) use (&$sent) {
        $sent[] = $body;
        return [200, json_encode([
            ['originIndex' => 0, 'destinationIndex' => 0, 'distanceMeters' => 21400, 'duration' => '3290s', 'condition' => 'ROUTE_EXISTS'],
            ['originIndex' => 1, 'destinationIndex' => 0, 'condition' => 'ROUTE_NOT_FOUND'],
            ['originIndex' => 2, 'destinationIndex' => 0, 'distanceMeters' => 900, 'duration' => '300s', 'condition' => 'ROUTE_EXISTS'],
        ])];
    });
    $check('one request for the one office, with traffic, at 9 am', count($sent) === 1 && count($sent[0]['origins']) === 3 && $sent[0]['routingPreference'] === 'TRAFFIC_AWARE'
        && str_ends_with($sent[0]['departureTime'], '03:30:00Z'), json_encode($sent[0] ?? null));
    $check('only map points are sent, nothing else', !preg_match('/name|phone|email|cv/i', json_encode($sent[0])));
    $check('the job reports what it found', str_contains($out, '2 found, 1 not found'), $out);
    $d = Commute::distance($a, $office);
    $check('afterwards: by road, 21 km, 55 min at 9 am', $d['road'] === true && $d['km'] === 21 && $d['min'] === 55, json_encode($d));
    $check('…shown as "about 21 km by road, about 55 min at 9 am"', Commute::text($d) === 'about 21 km by road, about 55 min at 9 am');
    $check('a pair with no road keeps the straight line', Commute::distance($b, $office)['road'] === false);
    $check('under 2 km by road', str_starts_with(Commute::text(Commute::distance($c, $office)), 'under 2 km by road'));
    $how = ['level' => 'moderate', 'km' => 21, 'road' => true, 'min' => 55];
    $check('the client reads it by road too', Shortlists::distanceLine($how, 'T Nagar') === 'About 21 km by road, about 55 min at 9 am from your T Nagar office');

    echo "Refusals and the daily limit\n";
    $clean();
    RD::forget();
    Commute::distance($a, $office);
    (new RD($app))->run(10, fn () => [403, json_encode(['error' => ['message' => 'Routes API has not been used in project 1 before or it is disabled.']])]);
    $row = $db->one("SELECT status, error, tries FROM road_routes WHERE o_lat = 1.3001 AND d_lat = 1.2345");
    $check('a refusal is kept with Google\'s reason', ($row['status'] ?? '') === 'failed' && str_contains((string) $row['error'], 'Routes API has not been used') && (int) $row['tries'] === 1, json_encode($row));
    $clean();
    RD::forget();
    Commute::distance($a, $office);
    Commute::distance($b, $office);
    $setCap((string) ((new RD($app))->usedToday() + 1)); // one more than already used today
    $n = 0;
    (new RD($app))->run(10, function (array $body) use (&$n) {
        $n += count($body['origins']);
        return [200, json_encode([['originIndex' => 0, 'distanceMeters' => 5000, 'duration' => '600s', 'condition' => 'ROUTE_EXISTS']])];
    });
    $check('the daily limit holds (1 a day: one asked, one still waiting)', $n === 1 && (int) $db->col("SELECT COUNT(*) FROM road_routes WHERE status = 'waiting' AND d_lat = 1.2345") === 1);
    $n2 = 0;
    (new RD($app))->run(10, function (array $body) use (&$n2) {
        $n2 += count($body['origins']);
        return [200, '[]'];
    });
    $check('…and nothing more is asked today', $n2 === 0);
} finally {
    $aside && $db->run("UPDATE road_routes SET status = 'waiting', error = NULL WHERE error = 'zz-aside'");
    $setCap($oldCap);
    $clean();
    RD::forget();
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
