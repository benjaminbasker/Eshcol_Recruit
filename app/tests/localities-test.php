<?php
/**
 * The localities of India (11 Dec 2026): strict matching (Egattur is not Pattur), same-named places told apart by the
 * PIN, then by the town, else no point at all; the list loads from the zip's file in chunks and is swapped in whole.
 * LOCAL ONLY. Run: php tests/localities-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Commute;
use Eshcol\Ats\Services\Localities as L;
use Eshcol\Ats\Services\Skills;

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

echo "Names: strict, spelling only\n";
$check('Kolathur = Kolattur', L::key('Kolathur') === L::key('Kolattur'));
$check('Thiruvanmiyur = Tiruvanmiyur', L::key('Thiruvanmiyur') === L::key('Tiruvanmiyur'));
$check('Thyagaraya Nagar = Thiyagaraya Nagar', L::key('Thyagaraya Nagar') === L::key('Thiyagaraya Nagar'));
$check('K.K. Nagar = KK Nagar', L::key('K.K. Nagar') === L::key('KK Nagar'));
$check('Kolattūr = Kolathur', L::key('Kolattūr') === L::key('Kolathur'));
$check('Egattur is not Pattur', L::key('Egattur') !== L::key('Pattur'));
$check('Retteri is not Otteri', L::key('Retteri') !== L::key('Otteri'));
$check('a post office name loses its S.O', L::key('Mylapore S.O') === L::key('Mylapore'));
$check('Mogappair East shares the base of Mogappair', L::baseKey('Mogappair East') === L::key('Mogappair'));

echo "Same names in different places\n";
$p = fn (string $n, float $lat, float $lng, int $rnk = 1, ?string $pin = null) => ['name' => $n, 'lat' => $lat, 'lng' => $lng, 'rnk' => $rnk, 'pin' => $pin];
$chennai = ['lat' => 13.0827, 'lng' => 80.2707];
$kolathurs = [$p('Kolathur', 13.1240, 80.2120), $p('Kolathur', 12.8500, 80.0600, 2), $p('Kolathur', 13.3200, 80.0500, 2)];
$hit = L::choose($kolathurs, $chennai, null);
$check('four Kolathurs, town Chennai: the suburb in Chennai', $hit && abs($hit['lat'] - 13.124) < 0.001, json_encode($hit));
$hit = L::choose($kolathurs, $chennai, '603001', [['lat' => 12.86, 'lng' => 80.07]]);
$check('…but their PIN points to the one near Chengalpattu', $hit && abs($hit['lat'] - 12.85) < 0.001, json_encode($hit));
$two = [$p('KK Nagar', 13.0410, 80.1990), $p('KK Nagar', 13.0300, 80.1100)];
$check('two equal places at similar distances: no point (no wrong km)', L::choose($two, ['lat' => 13.05, 'lng' => 80.155], null) === null);
$check('…the PIN settles it', ($h = L::choose([$p('KK Nagar', 13.0410, 80.1990, 1, '600078'), $p('KK Nagar', 13.0300, 80.1100, 1, '600056')], null, '600078')) && abs($h['lat'] - 13.041) < 0.001);
$check('East and West of one area: their middle', ($h = L::choose([$p('Mogappair East', 13.0820, 80.1810), $p('Mogappair West', 13.0870, 80.1680)], $chennai, null)) && abs($h['lng'] - 80.1745) < 0.001);
$check('a place far from their town is not theirs', L::choose([$p('Navalur', 9.90, 78.10)], $chennai, null) === null);

echo "Loading the list and finding a place\n";
$tmp = sys_get_temp_dir() . '/localities-test-' . bin2hex(random_bytes(3)) . '.csv.gz';
$gz = gzopen($tmp, 'w');
gzwrite($gz, "name,rnk,district,state,pin,lat,lng,src\n\"Zqvalur\",1,Zq District,Testland,,1.3001,2.4001,osm\n\"Zqvalur East\",2,Zq District,Testland,,1.3101,2.4051,osm\n\"Xqkolam\",1,Near District,Testland,,1.5000,2.6000,osm\n\"Xqkolam\",1,Far District,Testland,,1.9000,2.9000,osm\n\"Xqkolam S.O\",4,Far District,Testland,999001,1.9010,2.9010,post\n");
gzclose($gz);
// The real list, if loaded here, is set aside and put back afterwards.
$hadRows = 0;
$db->run('DROP TABLE IF EXISTS localities_keep');
$db->run('RENAME TABLE localities TO localities_keep');
$db->run('CREATE TABLE localities LIKE localities_keep');
L::forget();
$oldVersion = $app->setting('localities_version');
try {
    if ($hadRows === 0) {
        $line = (new L($app))->loadDue($tmp);
        L::forget();
        $check('the list loads and is swapped in', str_contains($line, '5 places loaded') && (int) $db->col('SELECT COUNT(*) FROM localities') === 5, $line);
        $check('…and is not loaded twice', (new L($app))->loadDue($tmp) === '');
        // After a restore the list is empty but the version setting matches (backups copy its structure only).
        $db->run('DELETE FROM localities');
        $again = (new L($app))->loadDue($tmp);
        L::forget();
        $check('an empty list after a restore loads again', str_contains($again, '5 places loaded') && (int) $db->col('SELECT COUNT(*) FROM localities') === 5, $again);
        $check('a name as typed is found', ($h = L::find(['zqvalur'])) && abs($h['lat'] - 1.3) < 0.02, json_encode($h ?? null));
        $check('the same name in two places, nothing else known: no point', L::find(['Xqkolam']) === null);
        $check('…with their PIN, the one at that post office', ($h = L::find(['Xqkolam'], null, '999001')) && abs($h['lat'] - 1.9) < 0.01, json_encode($h ?? null));
        $check('…with their town, the one in it', ($h = L::find(['Xqkolam'], ['lat' => 1.51, 'lng' => 2.61])) && abs($h['lat'] - 1.5) < 0.01);
        // One letter off, near their town (13 Dec 2026: "madhavram" for Madhavaram).
        $check('one letter off, near their town: found', ($h = L::find(['Zqvlur'], ['lat' => 1.35, 'lng' => 2.45])) && abs($h['lat'] - 1.3) < 0.02, json_encode($h ?? null));
        L::forget();
        $check('…but not without their town, nor far from it, nor two letters off', L::find(['Zqvlur']) === null && L::find(['Zqvlur'], ['lat' => 5.0, 'lng' => 5.0]) === null
            && L::find(['Zqvlr'], ['lat' => 1.35, 'lng' => 2.45]) === null);
        $s = L::suggest('xqko', ['lat' => 1.9, 'lng' => 2.9]);
        $check('suggestions: one per place, the nearest first, with its PIN', count($s) === 2 && $s[0]['district'] === 'Far District' && $s[0]['pin'] === '999001' && $s[1]['pin'] === null, json_encode($s));
        $check('…nothing for one letter', L::suggest('x') === []);
        $cm = new Commute(new Skills($db));
        $check('Commute uses the list for an area', ($pt = $cm->areaPoint('Zqvalur')) && abs($pt['lat'] - 1.3) < 0.02);
    } else {
        echo "  (the real list is loaded here: loading checks skipped)\n";
    }
} finally {
    $db->run('DROP TABLE IF EXISTS localities');
    $db->run('RENAME TABLE localities_keep TO localities');
    $db->run("UPDATE settings SET v = ? WHERE k = 'localities_version'", [$oldVersion ?? '']);
    @unlink($tmp);
    L::forget();
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
