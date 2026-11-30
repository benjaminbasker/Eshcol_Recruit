<?php
/**
 * 30 Nov 2026 (Accounts Executive, be positive 24, T. Nagar): the database search on a position that takes local
 * candidates only leaves out people who live elsewhere, and still finds the local ones when there are hundreds of
 * matching people elsewhere. A position open to other cities is unchanged. LOCAL ONLY.
 * Run: php tests/matcher-local-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\DatabaseSweep;
use Eshcol\Ats\Services\Matcher;
use Eshcol\Ats\Services\Retention;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$tag = bin2hex(random_bytes(3));
$routingWas = $app->setting('routing_enabled', '1');
$db->run("UPDATE settings SET v = '0' WHERE k = 'routing_enabled'");
$client = $db->insert('clients', ['name' => "Zz Local Client $tag"]);
$mk = fn (string $t, string $scope) => $db->insert('roles', ['client_id' => $client, 'title' => "$t $tag", 'location' => 'T. Nagar, Chennai', 'location_scope' => $scope,
    'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0, 'exp_min' => 3, 'exp_max' => 5]);
$local = $mk('Zz Accounts Executive', 'local');
$open = $mk('Zz Accounts Executive Open', 'open');
foreach ([$local, $open] as $r) {
    foreach (['Tally', 'GST returns', 'TDS returns', 'Bank reconciliation'] as $m) {
        $db->insert('role_criteria', ['role_id' => $r, 'kind' => 'must', 'value' => $m]);
    }
}
$made = [];
$tmp = $app->storage("uploads-tmp/zz-local-$tag.txt");
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
register_shutdown_function(function () use ($app, $db, &$made, $client, $local, $open, $routingWas, $tmp, $maxEmail, &$ok, &$bad) {
    foreach (array_unique($made) as $id) {
        (new Retention($app))->delete($id, 'manual', false);
    }
    $db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
    $db->run("DELETE FROM settings WHERE k IN (?, ?, ?, ?)", ["role_sweep_$local", "role_sweep_$open", "role_sweep_last_$local", "role_sweep_last_$open"]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    $db->run('UPDATE settings SET v = ? WHERE k = \'routing_enabled\'', [$routingWas]);
    @unlink($tmp);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$imp = new CandidateImporter($app);
$person = function (string $name, string $city) use ($imp, $tmp, $uid, $tag, &$made): int {
    $email = strtolower(str_replace(' ', '.', $name)) . ".$tag@candidates.test";
    file_put_contents($tmp, "$name\n$email | +91 98765 4" . random_int(1000, 9999) . "\n$city\nAccounts Executive. 4 years of experience in Tally, GST returns (GSTR-1, GSTR-3B), TDS returns and bank reconciliation. B.Com.");
    $r = $imp->import($tmp, str_replace(' ', '_', $name) . '.txt', null, $uid);
    $made[] = (int) $r['candidate_id'];
    $db = \Eshcol\Ats\App::get()->db;
    $db->run('UPDATE candidates SET location = ?, exp_months = 48, exp_as_of = NULL WHERE id = ?', [$city, $r['candidate_id']]);
    return (int) $r['candidate_id'];
};
$chennai = $person('Kavya Localtest', 'Chennai');
$pune = $person('Rohan Faraway', 'Pune');

$ids = fn (array $rows) => array_map(fn ($m) => (int) $m['cand']['id'], $rows);
echo "Local candidates only\n";
$found = $ids((new Matcher($app))->forRole($db->one('SELECT * FROM roles WHERE id = ?', [$local]), 5000));
$check('the Chennai accountant is found', in_array($chennai, $found, true));
$check('the Pune accountant is left out', !in_array($pune, $found, true));
// Live check, 30 Nov: someone in Pune WITHOUT a B.Com was still listed, because the B.Com rule came first and hid the city.
$puneNoBcom = $person('Sunil Nobcom', 'Pune');
$db->run("UPDATE candidates SET qualifications = 'B.A.' WHERE id = ?", [$puneNoBcom]);
$db->insert('role_criteria', ['role_id' => $local, 'kind' => 'qualification', 'value' => 'B.Com']);
$found = $ids((new Matcher($app))->forRole($db->one('SELECT * FROM roles WHERE id = ?', [$local]), 5000));
$check('a Pune person who also lacks the B.Com is left out too', !in_array($puneNoBcom, $found, true));
$check('the Chennai accountant is still found', in_array($chennai, $found, true));
// No city on file: left out when they applied only to a position in another city; kept when they applied to nothing.
$puneRole = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Pune Accounts", 'location' => 'Pune', 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0]);
$noCity = $person('Asha Nocity', '');
$noCityLocal = $person('Mala Nocity', '');
$db->run("UPDATE candidates SET location = NULL, locality = NULL WHERE id IN (?, ?)", [$noCity, $noCityLocal]);
(new CandidateImporter($app))->attach($noCity, $puneRole, $uid, 'database');
$found = $ids((new Matcher($app))->forRole($db->one('SELECT * FROM roles WHERE id = ?', [$local]), 5000));
$check('no city, applied only to a Pune job: left out', !in_array($noCity, $found, true));
$check('no city, applied to nothing yet: kept', in_array($noCityLocal, $found, true));

echo "\nOpen to other cities (unchanged)\n";
$found = $ids((new Matcher($app))->forRole($db->one('SELECT * FROM roles WHERE id = ?', [$open]), 5000));
$check('both are found', in_array($chennai, $found, true) && in_array($pune, $found, true));

echo "\nAdd all relevant on the local position\n";
$added = (new DatabaseSweep($app))->addRelevant($db->one('SELECT * FROM roles WHERE id = ?', [$local]), $uid, 'test');
$check('adds the Chennai accountant', isset($added[$chennai]));
$check('does not add the Pune accountant', !isset($added[$pune]));
$check('nobody emailed', (int) $db->col('SELECT COUNT(*) FROM email_queue WHERE id > ? AND candidate_id IN (?, ?) AND subject NOT LIKE ?', [$maxEmail, $chennai, $pune, '%received%']) === 0);
