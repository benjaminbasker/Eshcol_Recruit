<?php
/**
 * Km on every position (update 086, 30 Nov 2026). A client office in a place Recruit doesn't know (HINE at
 * Papparambakkam) is placed by its Google Maps link, and candidates get "about N km" from it; an area typed by the
 * candidate that the dictionary doesn't know ("West Saidapet") gets km once it has a map point; the nightly job looks
 * up the areas of candidates on open positions (never pool-only ones), keeps good answers, drops a same-name place in
 * another state and doesn't ask again for a miss; the Chennai map points from update 086 are in. Nominatim is stood
 * in for. LOCAL ONLY: throwaway "Zz Place" records. Run: php tests/place-points-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Commute;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\PlacePoints;
use Eshcol\Ats\Services\Skills;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$cleanup = function () use ($db): void {
    $db->run("DELETE FROM candidates WHERE full_name LIKE 'Zz Place%'");
    $db->run("DELETE FROM roles WHERE title LIKE 'Zz Place%'");
    $db->run("DELETE FROM clients WHERE name LIKE 'Zz Place%'");
    $db->run("DELETE FROM place_points WHERE place LIKE 'Zzplace%'");
    $db->run("DELETE FROM place_misses WHERE place LIKE 'Zzplace%'");
};
$cleanup();
$C = new Commute(new Skills($db));
$hine = 'HINE Hydraulics India Pvt Ltd, 3X76+CFP, Aranvoyal Main Road, Papparambakkam, Tamil Nadu 602025';

try {
    echo "An office in a place Recruit doesn't know\n";
    $check('the village is read from the address (not the company, road, plus code, state or PIN)', Commute::placeIn($hine) === 'Papparambakkam');
    $check('without a Maps point, it can\'t be placed (as before)', $C->localityIn($hine, null) === null);
    $office = $C->localityIn($hine, 'https://maps.google.com/?q=13.1240,79.9200');
    $check('with the Maps link\'s point, it is placed', $office && $office['locality'] === 'Papparambakkam' && $office['city'] === null && abs($office['point']['lat'] - 13.124) < 0.001);
    $porur = $C->between('Porur', 'Chennai', $office);
    $check('a candidate in Porur gets km from it, by distance alone (' . ($porur['label'] ?? '') . ')', $porur && isset($porur['km']) && $porur['km'] > 20 && $porur['km'] < 35 && str_contains($porur['label'], 'from Papparambakkam'));
    $tvl = $C->between('Tiruvallur', 'Chennai', $office);
    $check('one in Tiruvallur is Near', $tvl && $tvl['level'] === 'near');
    $far = $C->between(null, 'Madurai', $office);
    $check('one in another town gets the km from their town', $far && $far['level'] === 'far' && $far['km'] > 300);
    $check('nobody with no place at all gets a made-up distance', $C->between(null, null, $office) === null);

    echo "Chennai map points (update 086)\n";
    foreach (['Tambaram', 'Avadi', 'Villivakkam', 'Kundrathur', 'Saidapet', 'Ambattur'] as $p) {
        $pt = Commute::pointOf($p);
        $check("$p is on the map, near Chennai", $pt && Commute::km($pt, ['lat' => 13.0827, 'lng' => 80.2707]) < 45);
    }
    $tn = $C->localityIn('2nd Floor, No. 42 (Old 51), Thirumalai Pillai Road, T. Nagar, Chennai - 600017');
    $t = $C->between('Tambaram', 'Chennai', $tn);
    $check('so a Tambaram candidate for a T. Nagar office now gets km (' . ($t['label'] ?? '') . ')', $t && isset($t['km']) && $t['km'] > 12 && $t['km'] < 25);

    echo "An area the dictionary doesn't know\n";
    $check('"west saidapet." is tidied to "West Saidapet"', PlacePoints::clean('west saidapet.') === 'West Saidapet' && PlacePoints::clean('Kundrathur, Chennai') === 'Kundrathur' && PlacePoints::clean('600017') === '');
    $u = $C->between('Zzplace Nagar', 'Chennai', $tn);
    $check('with no map point: "locality not known", as before', $u && $u['level'] === 'same_city' && !isset($u['km']));
    $db->run("INSERT INTO place_points (place, city, lat, lng) VALUES ('Zzplace Nagar', 'Chennai', 13.0210, 80.2230)");
    Commute::forgetPoints();
    $u = $C->between('zzplace nagar', 'Chennai', $tn);
    $check('once on the map: km (' . ($u['label'] ?? '') . ')', $u && isset($u['km']) && $u['level'] === 'near');

    echo "The nightly job\n";
    $cl = $db->insert('clients', ['name' => 'Zz Place Client']);
    $role = $db->insert('roles', ['client_id' => $cl, 'title' => 'Zz Place Role', 'status' => 'open']);
    $pool = $db->insert('roles', ['client_id' => $cl, 'title' => 'Zz Place Pool', 'status' => 'open', 'is_pool' => 1]);
    $stage = (int) $db->col('SELECT MIN(id) FROM stages');
    $mk = function (string $name, string $loc, string $city, int $rid) use ($db, $stage): void {
        $c = $db->insert('candidates', ['full_name' => $name, 'locality' => $loc, 'location' => $city]);
        $db->insert('applications', ['candidate_id' => $c, 'role_id' => $rid, 'stage_id' => $stage]);
    };
    $mk('Zz Place One', 'Zzplacepuram', 'Chennai', $role);
    $mk('Zz Place Two', 'Zzplacegiri', 'Chennai', $role);
    $mk('Zz Place Three', 'Zzplacekottai', 'Chennai', $role);
    $mk('Zz Place Pooled', 'Zzplacepool', 'Chennai', $pool);
    $mk('Zz Place Known', 'Porur', 'Chennai', $role);
    $want = array_column((new PlacePoints($app))->wanted(), 0);
    $check('it wants the new areas on open positions', in_array('Zzplacepuram', $want, true) && in_array('Zzplacegiri', $want, true));
    $check('not one only in the talent pool, nor one already on the map', !in_array('Zzplacepool', $want, true) && !in_array('Porur', $want, true));
    $asked = [];
    PlacePoints::$gap = 0;
    PlacePoints::$transport = function (string $url) use (&$asked): ?array {
        $asked[] = $url;
        return match (true) {
            str_contains($url, 'Zzplacepuram') => [['lat' => '13.0500', 'lon' => '80.2100']],
            str_contains($url, 'Zzplacegiri') => [['lat' => '28.6100', 'lon' => '77.2000']], // the same name near Delhi
            default => [],
        };
    };
    $out = (new PlacePoints($app))->run();
    $check('a good answer is kept (' . $out . ')', (bool) $db->col("SELECT 1 FROM place_points WHERE place = 'Zzplacepuram'"));
    $check('the same name in another state is dropped', !$db->col("SELECT 1 FROM place_points WHERE place = 'Zzplacegiri'"));
    $check('only place names are sent, nobody\'s details', !array_filter($asked, fn ($u) => str_contains($u, 'Zz Place')));
    $check('misses are remembered', (int) $db->col("SELECT COUNT(*) FROM place_misses WHERE place IN ('Zzplacegiri', 'Zzplacekottai')") === 2);
    $asked = [];
    (new PlacePoints($app))->run();
    $check('and not asked again the next night', !array_filter($asked, fn ($u) => str_contains($u, 'Zzplacegiri') || str_contains($u, 'Zzplacekottai')));
    $check('the candidate now gets km on their page', isset($C->between('Zzplacepuram', 'Chennai', $tn)['km']));
} finally {
    PlacePoints::$transport = null;
    PlacePoints::$gap = 1.1;
    $cleanup();
    Commute::forgetPoints();
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
