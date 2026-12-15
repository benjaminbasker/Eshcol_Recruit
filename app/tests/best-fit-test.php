<?php
/**
 * One active position per client, the best fit; the rest are backups (Benjamin, 15 Dec 2026). A backup steps up when
 * Recruit's rules take them off the active one; a client's no closes that client; Withdrew is deleted after 7 days.
 * Throwaway data; nobody is messaged. LOCAL ONLY. Run: php tests/best-fit-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\BestFit;
use Eshcol\Ats\Services\FutureMoves;
use Eshcol\Ats\Services\StageMover;
use Eshcol\Ats\Services\Stages;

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

echo "Best fit, pure\n";
$fresh = ['role_id' => 1, 'title' => 'Freshers', 'eng_branches' => 'eee', 'exp_by_qual' => json_encode(['degree' => [0, 2], 'diploma' => [3, 5]]), 'exp_min' => 0, 'exp_max' => 5, 'ctc_max_lpa' => 3.05, 'notice_max_days' => 30];
$exper = ['role_id' => 2, 'title' => 'Experienced', 'eng_branches' => 'eee', 'exp_by_qual' => json_encode(['degree' => [2, 30], 'diploma' => [5, 30]]), 'exp_min' => 2, 'exp_max' => 30, 'ctc_max_lpa' => 4, 'notice_max_days' => 30];
$dip6 = ['qualifications' => 'Diploma EEE', 'exp_months' => 72, 'exp_as_of' => date('Y-m-d'), 'ctc_min_lpa' => 3];
$check('Diploma 6 yrs: 1 yr over the freshers\' range, inside the experienced one', [BestFit::stretch($fresh, $dip6), BestFit::stretch($exper, $dip6)] === [1.0, 0.0]);
$check('…so Experienced is the better fit', (BestFit::key($exper, $dip6) <=> BestFit::key($fresh, $dip6)) < 0);
$be18 = ['qualifications' => 'B.E. EEE', 'exp_months' => 22, 'exp_as_of' => date('Y-m-d'), 'ctc_min_lpa' => 3];
$check('B.E. 1.8 yrs: inside Freshers; 0.2 under Experienced counts double (0.33)', BestFit::stretch($fresh, $be18) === 0.0 && BestFit::stretch($exper, $be18) > 0.3);
$dear = ['ctc_min_lpa' => 3.8] + $dip6;
$fresh2 = ['exp_by_qual' => json_encode(['degree' => [0, 2], 'diploma' => [3, 7]]), 'exp_max' => 7] + $fresh;
$check('the budget comes first: 3.8 L is above Freshers\' 3.05 (and its leeway), so Experienced', (BestFit::key($exper, $dear) <=> BestFit::key($fresh2, $dear)) < 0);
$check('the reason reads plainly', str_contains(BestFit::why($exper + ['score' => 50], $fresh + ['score' => 90], $dip6), 'closer fit for their experience on Experienced'));

echo "\nOne active position per client, in the database\n";
$tag = substr(md5((string) microtime(true)), 0, 6);
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$clientA = $db->insert('clients', ['name' => "ZZ Best A $tag", 'interview_address' => 'Tiruvallur']);
$clientB = $db->insert('clients', ['name' => "ZZ Best B $tag", 'interview_address' => 'Guindy, Chennai']);
$made = [];
register_shutdown_function(function () use ($db, $clientA, $clientB, &$made, &$ok, &$bad) {
    foreach ($made as $cid) {
        $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
    }
    $db->run('DELETE FROM roles WHERE client_id IN (?, ?)', [$clientA, $clientB]);
    $db->run('DELETE FROM clients WHERE id IN (?, ?)', [$clientA, $clientB]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$role = fn (int $client, array $r) => $db->insert('roles', $r + ['client_id' => $client, 'location' => 'Tiruvallur', 'status' => 'open', 'location_scope' => 'open', 'positions' => 2]);
$rF = $role($clientA, ['title' => 'ZZ Freshers', 'eng_branches' => 'eee', 'exp_by_qual' => $fresh['exp_by_qual'], 'exp_min' => 0, 'exp_max' => 5, 'ctc_max_lpa' => 3.05]);
$rE = $role($clientA, ['title' => 'ZZ Experienced', 'eng_branches' => 'eee', 'exp_by_qual' => $exper['exp_by_qual'], 'exp_min' => 2, 'exp_max' => 30, 'ctc_max_lpa' => 4]);
$rB = $role($clientB, ['title' => 'ZZ Other client', 'eng_branches' => 'eee', 'exp_min' => 0, 'exp_max' => 30, 'ctc_max_lpa' => 5]);
$cid = $db->insert('candidates', ['full_name' => "ZZ Best $tag", 'email' => "best.$tag@candidates.test", 'qualifications' => 'Diploma EEE', 'exp_months' => 72, 'exp_as_of' => date('Y-m-d'), 'ctc_min_lpa' => 3, 'location' => 'Chennai']);
$made[] = $cid;
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$backup = (int) Stages::id($app, Stages::BACKUP);
$check('update 118 added the backup stage', $backup > 0);
$apF = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rF, 'stage_id' => $first, 'score' => 90]);
$apE = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rE, 'stage_id' => $first, 'score' => 60]);
$apB = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rB, 'stage_id' => $first, 'score' => 70]);
$stage = fn (int $ap) => (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$ap]);
$bf = new BestFit($app);
$bf->settle($cid, $uid);
$check('Diploma 6 yrs: Experienced stays in play, Freshers becomes a backup (score aside)', $stage($apE) === $first && $stage($apF) === $backup);
$check('…the other client is untouched: one per client, the fastest client wins', $stage($apB) === $first);
$check('…the backup says why', str_contains((string) $db->col('SELECT stage_reason FROM applications WHERE id = ?', [$apF]), 'ZZ Experienced is the better fit'));
$check('…listed on Reports with Undo', (bool) $db->col("SELECT 1 FROM auto_changes WHERE kind = 'best_fit' AND candidate_id = ?", [$cid]));
$bf->settle($cid, $uid);
$check('sorting again changes nothing', $stage($apE) === $first && $stage($apF) === $backup);
$acId = (int) $db->col("SELECT id FROM auto_changes WHERE kind = 'best_fit' AND candidate_id = ? ORDER BY id DESC LIMIT 1", [$cid]);
(new \Eshcol\Ats\Services\AutoChanges($app))->undo($acId, $uid);
$check('Undo on Reports puts Freshers back where it was', $stage($apF) === $first);
$db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$backup, $apF]);

$a = $db->one('SELECT * FROM applications WHERE id = ?', [$apE]);
(new FutureMoves($app))->takeOff($a, 'By Recruit: test rule', $uid, true, false);
$check('Recruit\'s rule takes them off Experienced: the Freshers backup steps up by itself', $stage($apF) === $first && $stage($apE) === (int) FutureMoves::stage($app));

// Back to the start, then the client says no on the active one.
$db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$first, $apE]);
$bf->settle($cid, $uid);
$rejected = (int) Stages::id($app, Stages::CLIENT_REJECTED);
if ($rejected) {
    $a = $db->one('SELECT * FROM applications WHERE id = ?', [$apE]);
    $m = new StageMover($app);
    $m->move($a, $rejected, 'test', $uid, true);
    $m->clientRejected($a, $rejected, 'test', $uid, true);
    $check('the client says no: their backup there closes too, never brought forward', $stage($apF) !== $first && $stage($apF) !== $backup);
    $check('…and the other client is still in play', $stage($apB) === $first);
}

echo "\nWithdrew: out of the database after 7 days\n";
$c2 = $db->insert('candidates', ['full_name' => "ZZ Withdrew $tag", 'email' => "wd.$tag@candidates.test"]);
$made[] = $c2;
$w = (int) Stages::id($app, Stages::WITHDREW);
$ap2 = $db->insert('applications', ['candidate_id' => $c2, 'role_id' => $rB, 'stage_id' => $w]);
$db->insert('stage_history', ['application_id' => $ap2, 'from_stage_id' => $first, 'to_stage_id' => $w, 'created_at' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
$bf->removeWithdrawn();
$check('3 days after Withdrew: still here (time to undo a wrong click)', (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$c2]));
$db->run('UPDATE stage_history SET created_at = ? WHERE application_id = ?', [date('Y-m-d H:i:s', strtotime('-8 days')), $ap2]);
$c3 = $db->insert('candidates', ['full_name' => "ZZ Withdrew busy $tag", 'email' => "wd2.$tag@candidates.test"]);
$made[] = $c3;
$ap3 = $db->insert('applications', ['candidate_id' => $c3, 'role_id' => $rB, 'stage_id' => $w]);
$db->insert('stage_history', ['application_id' => $ap3, 'from_stage_id' => $first, 'to_stage_id' => $w, 'created_at' => date('Y-m-d H:i:s', strtotime('-8 days'))]);
$db->insert('applications', ['candidate_id' => $c3, 'role_id' => $rF, 'stage_id' => $first]);
$n = $bf->removeWithdrawn();
$check('8 days after: deleted completely', !$db->col('SELECT 1 FROM candidates WHERE id = ?', [$c2]));
$check('…but not someone still in play on another position', (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$c3]) && $n === 1);

echo "\nYour own Not suitable closes a client; Recruit's rules do not (update 119)\n";
$check('rule notes are told from yours', BestFit::ruleNote('By Recruit: Expected salary: 5 LPA') && BestFit::ruleNote('works in IT, Software & Data')
    && BestFit::ruleNote('', 'Screened out: 6.8 yrs') && !BestFit::ruleNote('Not hands-on enough') && !BestFit::ruleNote(''));
$ns = (int) Stages::id($app, Stages::NOT_SUITABLE);
$clientC = $db->insert('clients', ['name' => "ZZ Best C $tag"]);
$mk = fn (string $t) => $db->insert('roles', ['client_id' => $clientC, 'title' => "ZZ $t $tag", 'location' => 'Chennai', 'location_scope' => 'open',
    'status' => 'open', 'is_pool' => 0, 'positions' => 1, 'score_threshold' => 0, 'function_codes' => 'ACC', 'ctc_max_lpa' => 5, 'notice_max_days' => 30]);
$c1 = $mk('Accounts Executive');
$c2 = $mk('Accounts Assistant');
register_shutdown_function(fn () => $db->run('DELETE FROM roles WHERE client_id = ?', [$clientC]) && $db->run('DELETE FROM clients WHERE id = ?', [$clientC]));
$acct = function (string $n) use ($db, $tag, &$made): int {
    $id = $db->insert('candidates', ['full_name' => "ZZ $n $tag", 'email' => strtolower($n) . ".$tag@candidates.test", 'location' => 'Chennai', 'exp_months' => 36, 'exp_as_of' => date('Y-m-d'), 'ctc_min_lpa' => 4, 'notice_days' => 15]);
    $db->insert('candidate_categories', ['candidate_id' => $id, 'function_code' => 'ACC', 'current_city' => 'Chennai', 'is_current' => 1]);
    $made[] = $id;
    return $id;
};
$closedWith = function (int $cid, int $rid, string $note, int $hand) use ($db, $ns, $first): int {
    $ap = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rid, 'stage_id' => $ns, 'stage_reason' => $note]);
    $db->insert('stage_history', ['application_id' => $ap, 'from_stage_id' => $first, 'to_stage_id' => $ns, 'note' => $note, 'by_hand' => $hand]);
    return $ap;
};
$ruleP = $acct('Rulecheck');
$apR = $closedWith($ruleP, $c1, 'By Recruit: Expected salary: 6 LPA; the budget is up to 5 LPA.', 0);
$check('Not suitable by a rule: the client stays open to them', !$bf->clientClosed($ruleP, $clientC));
$handP = $acct('Handcheck');
$apH = $closedWith($handP, $c1, 'Not hands-on enough', 1);
$check('your own Not suitable: the client is closed to them', $bf->clientClosed($handP, $clientC));

echo "\nThe one-time re-check by today's rules\n";
[$back, $seen] = $bf->recheckClient($clientC, $uid);
$check('the rule-closed one now passes (lowest 4 L within 5 L): brought back', $stage($apR) === $first && $back === 1 && $seen === 2);
$check('yours stays closed', $stage($apH) === $ns);
$check('…listed on Reports with Undo', (bool) $db->col("SELECT 1 FROM auto_changes WHERE kind = 'best_fit' AND candidate_id = ? AND summary LIKE '%brought back%'", [$ruleP]));
