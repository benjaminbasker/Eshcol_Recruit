<?php
/**
 * 9 Dec 2026 (Benjamin: "Why should it wait for my action?"): people Recruit's rules take off a position go to another
 * open position that suits them, else Future requirement; a filled position moves everyone else on it the same way;
 * a talent pool is never offered or messaged; the candidate page shows one main position. LOCAL ONLY.
 * Run: php tests/future-moves-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Controllers\CandidateController;
use Eshcol\Ats\Services\FutureMoves;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\StageMover;
use Eshcol\Ats\Services\Stages;
use Eshcol\Ats\Services\WaMessages;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};
$tag = substr(bin2hex(random_bytes(3)), 0, 6);
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$future = (int) Stages::id($app, Stages::FUTURE);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");

echo "The main position on the candidate page (pure)\n";
$rows = [
    ['id' => 1, 'is_pool' => 1, 'stage_kind' => 'active', 'stage_sort' => 10, 'role_status' => 'open', 'applied_at' => '2026-12-01'],
    ['id' => 2, 'is_pool' => 0, 'stage_kind' => 'fail', 'stage_sort' => 80, 'role_status' => 'open', 'applied_at' => '2026-12-08'],
    ['id' => 3, 'is_pool' => 0, 'stage_kind' => 'active', 'stage_sort' => 60, 'role_status' => 'open', 'applied_at' => '2026-11-20'],
    ['id' => 4, 'is_pool' => 0, 'stage_kind' => 'active', 'stage_sort' => 10, 'role_status' => 'open', 'applied_at' => '2026-12-09'],
    ['id' => 5, 'is_pool' => 0, 'stage_kind' => 'hold', 'stage_sort' => 85, 'role_status' => 'open', 'applied_at' => '2026-12-09'],
];
$order = array_column(CandidateController::mainFirst($rows), 'id');
$check('a position at Offer made comes first, then one at Applied, then Future requirement, the talent pool, Not suitable', $order === [3, 4, 5, 1, 2], json_encode($order));
$check('Joined beats everything', CandidateController::mainFirst([$rows[3], ['id' => 9, 'is_pool' => 0, 'stage_kind' => 'success', 'stage_sort' => 70, 'role_status' => 'filled', 'applied_at' => '2026-10-01']])[0]['id'] === 9);
$check('only a talent pool: it is the main one', CandidateController::mainFirst([$rows[1], $rows[0]])[0]['id'] === 1);

echo "\nWithin another position's salary and notice (pure)\n";
$check('within budget and notice', FutureMoves::affordable(['ctc_expected_lpa' => 4, 'ctc_min_lpa' => 4, 'notice_days' => 15], ['ctc_max_lpa' => 5, 'notice_max_days' => 30]));
$check('lowest acceptable far over budget: not moved there', !FutureMoves::affordable(['ctc_expected_lpa' => 9, 'ctc_min_lpa' => 8, 'notice_days' => 15], ['ctc_max_lpa' => 5, 'notice_max_days' => 30]));
$check('notice far too long: not moved there', !FutureMoves::affordable(['ctc_min_lpa' => 4, 'notice_days' => 90], ['ctc_max_lpa' => 5, 'notice_max_days' => 30]));
$check('no budget or notice set: anyone', FutureMoves::affordable(['ctc_min_lpa' => 40, 'notice_days' => 180], ['ctc_max_lpa' => null, 'notice_max_days' => null]));

// Fixtures: two Accounts positions at a throwaway client; other positions kept out of the way while testing.
$others = array_column($db->all('SELECT id FROM roles WHERE accepts_routed = 1'), 'id');
$db->run('UPDATE roles SET accepts_routed = 0 WHERE accepts_routed = 1');
$savedRouting = $app->setting('routing_enabled', '1');
$db->run("INSERT INTO settings (k, v) VALUES ('routing_enabled', '1') ON DUPLICATE KEY UPDATE v = '1'");
$client = $db->insert('clients', ['name' => "Zz Future Client $tag"]);
$mkRole = fn (string $t, int $positions = 1, int $pool = 0) => $db->insert('roles', ['client_id' => $client, 'title' => "Zz $t $tag", 'location' => 'Chennai', 'location_scope' => 'open',
    'status' => 'open', 'accepts_routed' => 1, 'is_pool' => $pool, 'positions' => $positions, 'score_threshold' => 0, 'function_codes' => 'ACC', 'ctc_max_lpa' => 5, 'notice_max_days' => 30]);
$roleA = $mkRole('Accounts Executive');
$roleB = $mkRole('Accounts Assistant');
$pool = $mkRole('Accounts pool', 1, 1);
$cands = [];
$person = function (string $name, array $f) use ($db, $tag, &$cands): int {
    $phone = '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $id = $db->insert('candidates', $f + ['full_name' => "Zz $name $tag", 'email' => strtolower($name) . ".$tag@candidates.test", 'email_norm' => strtolower($name) . ".$tag@candidates.test",
        'phone' => $phone, 'phone_norm' => $phone, 'source' => 'manual', 'location' => 'Chennai', 'exp_months' => 36, 'exp_as_of' => date('Y-m-d')]);
    $db->insert('candidate_categories', ['candidate_id' => $id, 'function_code' => 'ACC', 'current_city' => 'Chennai', 'is_current' => 1]);
    $cands[] = $id;
    return $id;
};
$apply = fn (int $cid, int $rid) => $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rid, 'stage_id' => $first, 'source' => 'upload']);
$stageOf = fn (int $a) => (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$a]);
$onRole = fn (int $cid, int $rid) => $db->one('SELECT * FROM applications WHERE candidate_id = ? AND role_id = ?', [$cid, $rid]);

try {
    echo "\nA talent pool is not a job\n";
    $pp = $person('Pooled', ['ctc_min_lpa' => 4, 'notice_days' => 0]);
    $aPool = $apply($pp, $pool);
    $mover = new StageMover($app);
    $check('moving a talent pool application to Offer made is refused, saying why', str_contains((string) $mover->blocked($aPool, (int) Stages::id($app, Stages::OFFER)), 'talent pool'));
    $check('…and to Joined', $mover->blocked($aPool, (int) Stages::id($app, Stages::JOINED)) !== null);
    $check('Future requirement in a pool is fine', $mover->blocked($aPool, $future) === null);
    $db->run("UPDATE applications SET stage_id = ? WHERE id = ?", [(int) Stages::id($app, Stages::OFFER), $aPool]);
    (new WaMessages($app))->afterStage($aPool, (int) Stages::id($app, Stages::OFFER));
    $check('no offer message for a talent pool, even if it got there', !$db->col("SELECT 1 FROM whatsapp_queue WHERE related_type = 'stage' AND related_id = ?", [$aPool]));

    echo "\nTaken off by the rules: another open position, else Future requirement\n";
    $fm = new FutureMoves($app);
    $cheap = $person('Cheap', ['ctc_min_lpa' => 4, 'ctc_expected_lpa' => 4.5, 'notice_days' => 15]);
    $aCheap = $apply($cheap, $roleA);
    $moved = $fm->takeOff($db->one('SELECT * FROM applications WHERE id = ?', [$aCheap]), 'By Recruit: test reason', $uid);
    $check('this position: Future requirement, with the reason', $stageOf($aCheap) === $future && str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$aCheap]), 'test reason'));
    $check('…and put on the other open Accounts position that suits them, at Applied', in_array("Zz Accounts Assistant $tag", $moved, true) && (int) ($onRole($cheap, $roleB)['stage_id'] ?? 0) === $first, json_encode($moved));
    $check('…with where they came from written', str_contains((string) ($onRole($cheap, $roleB)['fit_note'] ?? ''), "Moved from Zz Accounts Executive $tag"));
    $check('never into a talent pool that way', !$onRole($cheap, $pool));
    $dear = $person('Dear', ['ctc_min_lpa' => 9, 'ctc_expected_lpa' => 10, 'notice_days' => 15]);
    $aDear = $apply($dear, $roleA);
    $fm->takeOff($db->one('SELECT * FROM applications WHERE id = ?', [$aDear]), 'By Recruit: salary', $uid);
    $check('over every budget: Future requirement only, not put on the other position', $stageOf($aDear) === $future && !$onRole($dear, $roleB));
    $red = $person('Redlisted', ['ctc_min_lpa' => 4, 'notice_days' => 15, 'red_listed_at' => date('Y-m-d H:i:s')]);
    $check('someone red-listed is never put on another position', $fm->elsewhere($red, $roleA, 'x', $uid) === []);

    echo "\nEvery opening filled: everyone else on it moves on by itself\n";
    $roleC = $mkRole('Accounts Officer', 1);
    $joiner = $person('Joiner', ['ctc_min_lpa' => 4, 'notice_days' => 0]);
    $aJoin = $apply($joiner, $roleC);
    $wait1 = $person('Waiting', ['ctc_min_lpa' => 4, 'notice_days' => 15]);
    $aWait1 = $apply($wait1, $roleC);
    $wait2 = $person('Pricey', ['ctc_min_lpa' => 9, 'notice_days' => 15]);
    $aWait2 = $apply($wait2, $roleC);
    $msgs = $mover->move($db->one('SELECT * FROM applications WHERE id = ?', [$aJoin]), (int) Stages::id($app, Stages::JOINED), null, $uid, true);
    $check('the position is archived as filled', $db->col('SELECT status FROM roles WHERE id = ?', [$roleC]) === 'filled');
    $check('the others on it: Future requirement, "Position filled"', $stageOf($aWait1) === $future && $stageOf($aWait2) === $future
        && str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$aWait2]), FutureMoves::FILLED_NOTE));
    $dbgPlan = (new \Eshcol\Ats\Services\FunctionRouting($app))->plan($db->one('SELECT * FROM candidates WHERE id = ?', [$wait1]), (new \Eshcol\Ats\Services\Categoriser($app))->current($wait1));
    $dbg = json_encode(array_values(array_map(fn ($p) => [$p['role']['title'], $p['result'], $p['why'], $p['on_role']], array_filter($dbgPlan, fn ($p) => str_contains($p['role']['title'], $tag)))));
    $check('…the one who suits another open position is put on it', (bool) $onRole($wait1, $roleB) && !$onRole($wait2, $roleB), $dbg . ' affordable=' . var_export(FutureMoves::affordable($db->one('SELECT * FROM candidates WHERE id = ?', [$wait1]), $db->one('SELECT * FROM roles WHERE id = ?', [$roleB])), true));
    $check('…the joiner is untouched, and you are told', (string) $db->col('SELECT kind FROM stages WHERE id = ?', [$stageOf($aJoin)]) === 'success'
        && (bool) array_filter($msgs, fn ($m) => str_contains($m, 'moved to Future requirement')), json_encode($msgs));
    $check('nobody was sent anything', !$db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id IN (?, ?)', [$wait1, $wait2])
        && !$db->col('SELECT COUNT(*) FROM whatsapp_queue WHERE candidate_id IN (?, ?)', [$wait1, $wait2]));
} finally {
    foreach ($cands as $cid) {
        (new Retention($app))->delete($cid, 'test', true);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    if ($others) {
        $db->run('UPDATE roles SET accepts_routed = 1 WHERE id IN (' . implode(',', array_map('intval', $others)) . ')');
    }
    $db->run("INSERT INTO settings (k, v) VALUES ('routing_enabled', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$savedRouting]);
    echo "\n$ok passed, $bad failed\n";
}
exit($bad ? 1 : 0);
