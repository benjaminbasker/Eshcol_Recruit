<?php
/**
 * 17 Nov 2026 (Mayur Wani: Jalgaon, BBM + MBA, on Accounting Associate): the screening rules.
 * B.Com required (M.Com, CA, CMA count; a known other degree is out; MBA/PGDM only is confirmed by you) and
 * "local candidates only". Run: php tests/screening-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\FunctionRouting;
use Eshcol\Ats\Services\QualificationGate as Q;
use Eshcol\Ats\Services\Stages;

$app = App::boot(cli: true);
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = bin2hex(random_bytes(3));
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$clientId = $db->insert('clients', ['name' => "ZZ Screening $tag"]);
$made = [];
// The checks below up to "The checklist model" are the old rules (still a setting); the checklist model has its own section.
$modelWas = $app->setting('screening_model');
$setModel = fn (?string $m) => $m === null ? $db->run("DELETE FROM settings WHERE k = 'screening_model'") : $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['screening_model', $m]);
$setModel('rules');
register_shutdown_function(function () use ($db, &$made, $clientId, &$ok, &$bad, $setModel, $modelWas) {
    $setModel($modelWas);
    foreach ($made as $cid) {
        $db->run('DELETE FROM stage_history WHERE application_id IN (SELECT id FROM applications WHERE candidate_id = ?)', [$cid]);
        $db->run('DELETE FROM applications WHERE candidate_id = ?', [$cid]);
        $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
    }
    $db->run('DELETE FROM role_criteria WHERE role_id IN (SELECT id FROM roles WHERE client_id = ?)', [$clientId]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$clientId]);
    $db->run('DELETE FROM clients WHERE id = ?', [$clientId]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});

echo "The B.Com rule\n";
$v = fn (string $q) => Q::verdict($q)[0];
$check('B.Com passes; so do M.Com, CA and CMA (B.Com assumed)', $v('B.Com') === 'pass' && $v('M.Com') === 'pass' && $v('CA Final') === 'pass' && $v('CMA (Qualified)') === 'pass' && $v('CA Inter (Group 1 cleared)') === 'pass');
$check('…and B.Com listed after a higher degree', $v('MBA Finance, B.Com') === 'pass');
$check('Mayur: MBA Finance, BBM is out', $v('MBA Finance, BBM (BS)') === 'fail');
$check('BBA, BMS, BCA (with dots too), B.Sc, B.A., B.E. are out', $v('BBA') === 'fail' && $v('BMS') === 'fail' && $v('B.C.A.') === 'fail' && $v('B.Sc') === 'fail' && $v('B.A. Economics') === 'fail' && $v('B.E. Mechanical') === 'fail');
$check('MBA or PGDM with no graduation shown: you confirm (not rejected)', $v('MBA Finance') === 'confirm' && $v('PGDM') === 'confirm' && $v('') === 'confirm');
$check('US CMA and CA Foundation don\'t imply B.Com: you confirm', $v('US CMA (pursuing)') === 'confirm' && $v('CA Foundation') === 'confirm');
$check('BAF counts as B.Com: "Bachelor of Accounts and Finance", "Bachelor\'s in Accounting and Finance" (Pratiksha, Yash)',
    $v('MBA Finance & Marketing, Bachelor of Accounts and Finance') === 'pass' && $v("Bachelor's in Accounting and Finance") === 'pass' && $v('BAF') === 'pass');
$check('"Bachelor\'s" or "Bachelor\'s degree" with no subject: you confirm (Sathish, Pramila)', $v("Bachelor's") === 'confirm' && $v("MBA/PGDM Accounting and Finance, Bachelor's degree") === 'confirm');
$check('…but a named other subject is out: "Bachelor\'s degree in Biology", "Bachelor of Computer Applications", "Bachelor in Management Studies"',
    $v("Bachelor's degree in Biology") === 'fail' && $v('Bachelor of Computer Applications (pursuing)') === 'fail' && $v('Bachelor in Management Studies') === 'fail');
$check('a position asks for B.Com when its qualification says so', Q::requiresBcom(['BCom']) && Q::requiresBcom(['B.Com or M.Com']) && !Q::requiresBcom(['MBA']) && !Q::requiresBcom([]));

echo "\nOn a position: B.Com, local candidates only (Pune)\n";
$role = $db->insert('roles', ['client_id' => $clientId, 'title' => "Zz Associate $tag", 'location' => 'Pune', 'location_scope' => 'local', 'status' => 'open', 'exp_min' => 2, 'exp_max' => 3, 'score_threshold' => 0]);
$db->insert('role_criteria', ['role_id' => $role, 'kind' => 'qualification', 'value' => 'BCom', 'sort' => 0]);
$st = fn (string $code) => (int) Stages::id($app, $code);
$applied = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$person = function (string $name, string $city, string $quals, int $stage) use ($db, $tag, $role, &$made): array {
    $cid = $db->insert('candidates', ['full_name' => "$name $tag", 'email' => strtolower($name) . ".$tag@candidates.test", 'location' => $city, 'qualifications' => $quals, 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')]);
    $made[] = $cid;
    $aid = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $stage, 'source' => 'upload']);
    return [$cid, $aid];
};
[, $mayur] = $person('Mayur', 'Jalgaon', 'MBA Finance, BBM (BS)', $applied);
[, $bba] = $person('Bhavna', 'Pune', 'BBA', $st(Stages::SHORTLISTED) ? $applied : $applied);
[, $away] = $person('Kunal', 'Kolhapur', 'B.Com', $applied);
[, $mba] = $person('Meena', 'Pune', 'MBA Finance', $applied);
[, $good] = $person('Ganesh', 'Pune', 'M.Com, B.Com', $applied);
[, $shorted] = $person('Sana', 'Nagpur', 'BBA', $st(Stages::SHORTLISTED));
$fr = new FunctionRouting($app);
$list = $fr->screenPosition($role, false, $uid);
$names = array_map(fn ($r) => explode(' ', $r['name'])[0], $list);
sort($names);
$check('the list: Mayur and Bhavna (not B.Com), Kunal (Kolhapur)', $names === ['Bhavna', 'Kunal', 'Mayur']);
$why = array_column($list, 'reason', 'app');
$check('Mayur\'s reason names his degree', str_contains((string) ($why[$mayur] ?? ''), 'Not a B.Com (MBA Finance, BBM (BS))') && str_contains((string) $why[$mayur], 'needs B.Com'));
$check('Kunal\'s reason names his city', ($why[$away] ?? '') === 'Lives in Kolhapur; this position takes local candidates only');
$check('MBA only (Meena) stays, for you to confirm; M.Com + B.Com in Pune (Ganesh) stays', !isset($why[$mba]) && !isset($why[$good]));
$check('someone already Shortlisted (Sana, Nagpur, BBA) is never touched', !isset($why[$shorted]));
$check('listing moves nobody', (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$mayur]) === $applied);
$fr->screenPosition($role, true, $uid);
$ns = $st(Stages::FUTURE); // Recruit's own screening: Future requirement since 9 Dec 2026
$row = $db->one('SELECT * FROM applications WHERE id = ?', [$mayur]);
$check('Apply: Mayur is Future requirement, with the reason kept', (int) $row['stage_id'] === $ns && str_contains((string) $row['stage_reason'], 'Not a B.Com'));
$check('…Bhavna and Kunal too; Meena, Ganesh and Sana unchanged', (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$bba]) === $ns && (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$away]) === $ns
    && (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$mba]) === $applied && (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$good]) === $applied
    && (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$shorted]) === $st(Stages::SHORTLISTED));
$check('the move is in the stage history with the reason', str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$mayur]), 'B.Com'));
$check('nobody was emailed', !(int) $db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id IN (SELECT candidate_id FROM applications WHERE role_id = ?) AND created_at >= NOW() - INTERVAL 1 MINUTE', [$role]));
$check('running it again finds nobody', $fr->screenPosition($role, false, $uid) === []);

echo "\nWithin a distance of the office (17 Nov 2026: freshers from Tamil Nadu towns for Chennai engineering roles)\n";
$cl2 = $db->insert('clients', ['name' => "ZZ Screening Chennai $tag", 'interview_address' => 'Guindy Industrial Estate, Guindy, Chennai']);
$eng = $db->insert('roles', ['client_id' => $cl2, 'title' => "Zz Graduate Engineer $tag", 'location' => 'Chennai', 'location_scope' => 'radius', 'location_radius_km' => 300, 'status' => 'open', 'score_threshold' => 0]);
$engRow = $db->one('SELECT * FROM roles WHERE id = ?', [$eng]);
$catE = ['function_code' => 'EPC', 'secondary_code' => null, 'preferred_cities' => ''];
$at = fn (string $city, string $loc = '') => ['id' => 0, 'qualifications' => 'B.E. Mechanical', 'location' => $city, 'locality' => $loc, 'exp_months' => 0, 'exp_as_of' => date('Y-m-d')];
$kmV = $fr->kmToOffice($engRow, $at('Vellore'));
$check("Vellore is about 130 km from a Guindy office ($kmV km)", $kmV !== null && $kmV >= 110 && $kmV <= 150);
[$rV, $nV] = $fr->decide($at('Vellore'), $catE, $engRow);
$check('within 300 km: on the pipeline, the distance noted', $rV === 'pipeline' && str_contains($nV, 'about') && str_contains($nV, 'km from the office'));
$kmTk = $fr->kmToOffice($engRow, $at('Tenkasi', 'Chennai'));
$check("town Tenkasi with the area \"Chennai\" (where they work) goes by the town ($kmTk km)", $kmTk !== null && $kmTk > 400);
$kmGu = $fr->kmToOffice($engRow, $at('Chennai', 'Guindy'));
$check("an area in their own town still counts (Guindy, Chennai: $kmGu km)", $kmGu !== null && $kmGu <= 10);
// 13 Dec 2026 (Jerom, "madhavram"): an area not found is measured from the middle of their town, and says so.
$dGu = $fr->distanceToOffice($engRow, $at('Chennai', 'Guindy'));
$dXx = $fr->distanceToOffice($engRow, $at('Chennai', 'Zzqqnowhere'));
$check('area found: a real distance; area not found: marked as the town only', $dGu && empty($dGu['town_only']) && $dXx && !empty($dXx['town_only']));
[$rT] = $fr->decide($at('Trichy'), $catE, $engRow);
$check('Tiruchirappalli (about 300 km, "Trichy") is judged by its distance too', in_array($rT, ['pipeline', 'other_city'], true) && $fr->kmToOffice($engRow, $at('Trichy')) > 250);
[$rM, $wM] = $fr->decide($at('Madurai'), $catE, $engRow);
$check('Madurai (about 420 km): further than 300, with the reason', $rM === 'other_city' && str_contains($wM, 'within 300 km'));
[$rC] = $fr->decide($at('Chennai', 'Tambaram'), $catE, $engRow);
$check('the job\'s own city is always in, whatever the distance setting', $rC === 'pipeline');
[$rU, $nU] = $fr->decide($at('Some Village'), $catE, $engRow);
$check('a place with no map point is never kept out: on the pipeline, "distance not known"', $rU === 'pipeline' && str_contains($nU, 'distance not known'));
$check('the clean-up page uses the same rule', ($fr->screenFail($at('Madurai'), $catE, $engRow)[0] ?? '') === 'other_city' && $fr->screenFail($at('Vellore'), $catE, $engRow) === null);
$check('no distance set: 100 km', FunctionRouting::radiusOf(['location_radius_km' => null]) === 100 && FunctionRouting::radiusOf(['location_radius_km' => 250]) === 250);
$db->run('DELETE FROM roles WHERE client_id = ?', [$cl2]);
$db->run('DELETE FROM clients WHERE id = ?', [$cl2]);

echo "\nNew CVs: the routing decision\n";
$roleRow = $db->one('SELECT * FROM roles WHERE id = ?', [$role]);
$cat = ['function_code' => 'ACC', 'secondary_code' => null, 'preferred_cities' => ''];
[$res1] = $fr->decide(['id' => 0, 'qualifications' => 'BBM', 'location' => 'Pune', 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')], $cat, $roleRow);
[$res2, $note2] = $fr->decide(['id' => 0, 'qualifications' => 'MBA Finance', 'location' => 'Pune', 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')], $cat, $roleRow);
[$res3] = $fr->decide(['id' => 0, 'qualifications' => 'B.Com', 'location' => 'Jalgaon', 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')], $cat, $roleRow);
$check('a BBM in Pune: not qualified', $res1 === 'not_qualified');
$check('an MBA only in Pune: on the pipeline, noted "confirm B.Com"', $res2 === 'pipeline' && str_contains($note2, 'confirm B.Com'));
$check('a B.Com in Jalgaon: another city', $res3 === 'other_city');

echo "\nThe CV report's Best roles never recommends a role whose hard screening they'd fail (18 Nov 2026: Dinesh Chavan, BBA)\n";
[$bbaCid, $bbaAid] = $person('ZzBBAFree', 'Pune', 'BBA', $applied);
$db->run('DELETE FROM stage_history WHERE application_id = ?', [$bbaAid]);
$db->run('DELETE FROM applications WHERE id = ?', [$bbaAid]);
$rep = (new \Eshcol\Ats\Services\CvReport($app))->build($bbaCid);
$ids = array_column($rep['roles'] ?? [], 'id');
$check('BBA, not on the role: not recommended as a best role', !in_array($role, $ids, true));

[$onCid] = $person('ZzBBAOnRole', 'Pune', 'BBA', $applied);
$rep2 = (new \Eshcol\Ats\Services\CvReport($app))->build($onCid);
$ids2 = array_column($rep2['roles'] ?? [], 'id');
$check('BBA, already on the role: still shown (the pipeline stays visible)', in_array($role, $ids2, true));

echo "\nAdding from the database screens straight to Not suitable instead of landing as Applied\n";
$imp = new \Eshcol\Ats\Services\CandidateImporter($app);
$added = $imp->attach($bbaCid, $role, $uid, 'database');
$appRow = $db->one('SELECT * FROM applications WHERE candidate_id = ? AND role_id = ?', [$bbaCid, $role]);
$check('added, but straight to Future requirement with the reason', $added && (int) $appRow['stage_id'] === $ns && str_contains((string) $appRow['stage_reason'], 'Not a B.Com'));
$check('the stage history records it', str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$appRow['id']]), 'Screened out'));

[$bcomCid, $bcomAid] = $person('ZzBComFree', 'Pune', 'B.Com', $applied);
$db->run('DELETE FROM stage_history WHERE application_id = ?', [$bcomAid]);
$db->run('DELETE FROM applications WHERE id = ?', [$bcomAid]);
$added2 = $imp->attach($bcomCid, $role, $uid, 'database');
$appRow2 = $db->one('SELECT * FROM applications WHERE candidate_id = ? AND role_id = ?', [$bcomCid, $role]);
$check('a B.Com candidate added from the database lands as Applied, not screened out', $added2 && (int) $appRow2['stage_id'] === $applied);

echo "\nThe checklist model (4 Dec 2026): one point missed stays in; two, or living far away, is Not suitable\n";
$setModel('checklist');
$check('the model is a setting: checklist', FunctionRouting::model($app) === 'checklist');
$roleRow = $db->one('SELECT * FROM roles WHERE id = ?', [$role]);
$c = fn (string $city, string $q) => ['id' => 0, 'qualifications' => $q, 'location' => $city, 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')];
$mBba = $fr->misses($c('Pune', 'BBA'), $cat, $roleRow);
$check('a BBA in Pune misses one point (B.Com)', count($mBba) === 1 && $mBba[0][0] === 'not_qualified');
$check('…and stays in (not screened out)', $fr->screenFail($c('Pune', 'BBA'), $cat, $roleRow) === null);
$check('…with the point to check noted', str_contains((string) $fr->softMiss($c('Pune', 'BBA'), $cat, $roleRow), 'Not a B.Com'));
$both = $fr->screenFail($c('Jalgaon', 'BBA'), $cat, $roleRow);
$check('a BBA in Jalgaon misses two: Not suitable, both reasons', $both !== null && str_contains($both[1], 'Not a B.Com') && str_contains($both[1], 'Jalgaon'));
$check('a B.Com in Jalgaon (far, or distance not known): still Not suitable', ($fr->screenFail($c('Jalgaon', 'B.Com'), $cat, $roleRow)[0] ?? '') === 'other_city');
$check('screenOut: one place miss within the near distance stays in', $fr->screenOut([['other_city', 'Lives in Kanchipuram; this position takes local candidates only', 70]]) === null);
$check('…beyond it, out', $fr->screenOut([['other_city', 'Lives in Tenkasi', 600]]) !== null);
$check('…distance not known, out', $fr->screenOut([['other_city', 'Lives in Somewhere', null]]) !== null);
$check('a branch the client doesn\'t take is out on its own', $fr->screenOut([['not_qualified', 'B.E. Civil', null, true]]) !== null);
$check('the near distance is a setting (100 km unless set)', FunctionRouting::nearKm($app) === max(0, (int) $app->setting('screening_near_km', '100')));
$list2 = array_map(fn ($r) => explode(' ', $r['name'])[0], $fr->screenPosition($role, false, $uid));
$check('the clean-up page lists nobody already moved, and no single-point BBA', !in_array('ZzBBAOnRole', $list2, true));

echo "\nBringing back the ones screened out on one point\n";
// Bhavna (Pune, BBA) was screened out above under the old rules: one point, so the checklist keeps her.
$so = $fr->screenedOut($role);
$check('Bhavna (BBA, Pune) would stay in under the checklist', ($so[$bba]['keep'] ?? null) === true);
$check('Mayur (Jalgaon, BBM) is still out: two points', ($so[$mayur]['keep'] ?? null) === false);
$n = $fr->bringBack($role, [$bba, $mayur, 999999999], $uid);
$check('bringing back moves only screened-out people on this position', $n === 2);
$rowB = $db->one('SELECT * FROM applications WHERE id = ?', [$bba]);
$check('…to the first stage, with "To check: Not a B.Com"', (int) $rowB['stage_id'] === $applied && str_starts_with((string) $rowB['fit_note'], 'To check: Not a B.Com'));
$check('…in the stage history', str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$bba]), 'Brought back'));
$check('nobody was emailed', !(int) $db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id IN (SELECT candidate_id FROM applications WHERE role_id = ?) AND created_at >= NOW() - INTERVAL 1 MINUTE', [$role]));

echo "\nThe checklist on a candidate's page\n";
$ck = (new \Eshcol\Ats\Services\ScreeningChecklist($app))->forApplication($bba);
$byKey = array_column($ck['lines'] ?? [], null, 'key');
$check('it has kind of work, location, qualification and experience', isset($byKey['work'], $byKey['place'], $byKey['qual'], $byKey['exp']));
$check('the BBA is red, Pune is green, 2.5 years against 2 to 3 is green', ($byKey['qual']['state'] ?? '') === 'miss' && ($byKey['place']['state'] ?? '') === 'ok' && ($byKey['exp']['state'] ?? '') === 'ok');
$check('kind of work not read yet: grey', ($byKey['work']['state'] ?? '') === 'unknown');
$check('one point missed', ($ck['misses'] ?? null) === 1);
$S = \Eshcol\Ats\Services\ScreeningChecklist::class;
$check('salary: 4 LPA against 4.5 green; 4.8 amber (within 35%); 6.5 red; would take 4.2 green (the lowest decides, 15 Dec 2026)', $S::salaryLine(['ctc_expected_lpa' => 4], 4.5)['state'] === 'ok' && $S::salaryLine(['ctc_expected_lpa' => 4.8], 4.5)['state'] === 'check'
    && $S::salaryLine(['ctc_expected_lpa' => 6.5], 4.5)['state'] === 'miss' && $S::salaryLine(['ctc_expected_lpa' => 6, 'ctc_min_lpa' => 4.2], 4.5)['state'] === 'ok');
$check('notice: 30 against 30 green; 45 amber; 90 red; not known grey', $S::noticeLine(['notice_days' => 30], 30)['state'] === 'ok' && $S::noticeLine(['notice_days' => 45], 30)['state'] === 'check'
    && $S::noticeLine(['notice_days' => 90], 30)['state'] === 'miss' && $S::noticeLine([], 30)['state'] === 'unknown');
$check('experience: 1 year against 2 to 3 is in the allowance (amber); 12 years is amber, never red (salary has its own line, 7 Dec 2026)', $S::experienceLine(['exp_months' => 12, 'exp_as_of' => date('Y-m-d')], ['exp_min' => 2, 'exp_max' => 3])['state'] === 'check'
    && $S::experienceLine(['exp_months' => 144, 'exp_as_of' => date('Y-m-d'), 'ctc_expected_lpa' => 9], ['exp_min' => 2, 'exp_max' => 3, 'exp_allow_above' => 2, 'ctc_max_lpa' => 4])['state'] === 'check');
// The over-experience rule (Benjamin, 4 Dec 2026: Balaji, 12.4 yrs, on a 3 to 5 year Accounts Executive).
$acc = ['exp_min' => 3, 'exp_max' => 5, 'exp_allow_above' => 5, 'ctc_max_lpa' => 4.2, 'notice_max_days' => 30];
$ob = fn (array $c, float $y = 12.4) => FunctionRouting::overBand($acc, $c, $y);
$bal = $ob(['ctc_expected_lpa' => 4.8, 'notice_days' => 7]);
$check('over the range, expects 4.80 L on a 4.20 L budget (within 35%), 7 days: kept, flagged', $bal[0] === true
    && str_contains($bal[1], 'Over-experienced: 12.4 yrs against 3 to 5') && str_contains($bal[1], 'Above budget: ₹4.8 L vs ₹4.2 L'));
$check('…the lowest acceptable salary counts: expects 6 L, would take 4.5 L: kept', $ob(['ctc_expected_lpa' => 6, 'ctc_min_lpa' => 4.5, 'notice_days' => 0])[0] === true);
$check('…more than 35% over the budget: left out, with the reason', $ob(['ctc_expected_lpa' => 5.8, 'notice_days' => 0])[0] === false && str_contains($ob(['ctc_expected_lpa' => 5.8])[1], 'more than 35%'));
$check('…exactly budget + 35% (5.67 L) is kept', $ob(['ctc_expected_lpa' => 5.67, 'notice_days' => 0])[0] === true);
$check('…notice longer than allowed: left out', $ob(['ctc_expected_lpa' => 4, 'notice_days' => 60])[0] === false);
$check('…salary and notice not known yet: kept, saying so', $ob([])[0] === true && str_contains($ob([])[1], 'salary not known yet') && str_contains($ob([])[1], 'notice not known yet'));
$check('…within budget: no above-budget flag', $ob(['ctc_expected_lpa' => 4, 'notice_days' => 30])[1] === 'Over-experienced: 12.4 yrs against 3 to 5');
$check('…below or inside the range is not this rule', $ob(['ctc_expected_lpa' => 3], 1.0)[0] === false && $ob(['ctc_expected_lpa' => 3], 4.0)[0] === false);
$check('…the checklist shows it amber, for you to decide', $S::experienceLine(['exp_months' => 149, 'exp_as_of' => date('Y-m-d'), 'ctc_expected_lpa' => 4.8, 'notice_days' => 7], $acc)['state'] === 'check');
// 15 Dec 2026: the checklist measures each qualification by its own window, as the score does.
$fresh = ['exp_min' => 0, 'exp_max' => 5, 'exp_by_qual' => json_encode(['degree' => [0, 2], 'diploma' => [3, 5]]), 'eng_branches' => 'eee,mechanical'];
$dipl = $S::experienceLine(['exp_months' => 36, 'exp_as_of' => date('Y-m-d'), 'qualifications' => 'Diploma Electrical & Electronics (EEE)'], $fresh);
$check('checklist: a Diploma with 3 years reads "Diploma 3 to 5 years", not 0 to 5 [' . $dipl['text'] . ']', $dipl['state'] === 'ok' && str_contains($dipl['text'], 'Diploma 3 to 5 years') && !str_contains($dipl['text'], '0 to 5'));
$deg = $S::experienceLine(['exp_months' => 48, 'exp_as_of' => date('Y-m-d'), 'qualifications' => 'B.E. Mechanical Engineering'], $fresh);
$check('…a B.E. with 4 years is measured against B.E. 0 to 2, not 0 to 5 [' . $deg['text'] . ']', $deg['state'] !== 'ok' && str_contains($deg['text'], '0 to 2 years'));
$check('salary: 4.80 L against 4.20 L is amber (within 35%); 5.80 L is red', $S::salaryLine(['ctc_expected_lpa' => 4.8], 4.2)['state'] === 'check' && $S::salaryLine(['ctc_expected_lpa' => 5.8], 4.2)['state'] === 'miss');
// decide() puts him on the position (no field set on this test position: experience is the only rule here).
$fr = new FunctionRouting($app);
$accRole = $acc + ['id' => 0, 'title' => 'Accounts Executive', 'location' => '', 'location_scope' => 'any', 'function_codes' => null, 'work_mode' => 'onsite', 'eng_branches' => null];
$dec = $fr->decide(['exp_months' => 149, 'exp_as_of' => date('Y-m-d'), 'ctc_expected_lpa' => 4.8, 'notice_days' => 7], ['function_code' => 'ACC', 'secondary_code' => null, 'preferred_cities' => ''], $accRole);
$check('decide(): over-experienced within salary and notice is on the pipeline, flagged', $dec[0] === 'pipeline' && str_contains($dec[1], 'Over-experienced'));
$dec2 = $fr->decide(['exp_months' => 149, 'exp_as_of' => date('Y-m-d'), 'ctc_expected_lpa' => 7, 'notice_days' => 7], ['function_code' => 'ACC', 'secondary_code' => null, 'preferred_cities' => ''], $accRole);
$check('decide(): …expecting far over budget stays outside, with the reason', $dec2[0] === 'outside_band' && str_contains($dec2[1], 'more than 35%'));
$svc = new \Eshcol\Ats\Services\ScreeningChecklist($app);
$svc->feedback($bba, $uid, 'down', 'B.A. Commerce is fine for this client');
$svc->feedback($bba, $uid, 'up');
$fb = $svc->feedbackOf($bba, $uid);
$check('thumbs up / down: one per person, the latest kept', ($fb['verdict'] ?? '') === 'up' && (int) $db->col('SELECT COUNT(*) FROM screening_feedback WHERE application_id = ?', [$bba]) === 1);
$check('…with the checklist as it was', str_contains((string) $db->col('SELECT snapshot FROM screening_feedback WHERE application_id = ?', [$bba]), 'Not a B.Com'));
$svc->feedback($bba, $uid, 'sideways');
$check('anything but up or down is ignored', ($svc->feedbackOf($bba, $uid)['verdict'] ?? '') === 'up');
$sum = $svc->feedbackSummary(date('Y-m-d'), date('Y-m-d'));
$check('Reports counts it', $sum['up'] >= 1);
echo "\nThe checklist on the position page's rows (15 Dec 2026)\n";
$Ln = fn ($k, $lab, $st, $t) => ['key' => $k, 'label' => $lab, 'state' => $st, 'text' => $t];
$SC = \Eshcol\Ats\Services\ScreeningChecklist::class;
$check('chip text: experience is the years only', $SC::short($Ln('exp', 'Experience', 'ok', '3 years; the position asks for Diploma 3 to 5 years.')) === '3 years');
$check('…salary and notice carry their name', $SC::short($Ln('salary', 'Lowest salary', 'ok', '3 LPA; the budget is up to 3.05 LPA.')) === 'Lowest 3 LPA'
    && $SC::short($Ln('notice', 'Notice period', 'ok', '15 days; the client needs someone within 30 days.')) === 'Notice 15 days');
$check('…"B.E." is not cut at its dots', $SC::short($Ln('qual', 'Qualification', 'ok', 'B.E. / B.Tech Mechanical, accepted.')) === 'B.E. / B.Tech Mechanical, accepted');
$check('…not known says which point', $SC::short($Ln('exp', 'Experience', 'unknown', 'Not known; the position asks for B.E. / B.Tech 2 to 30 years.')) === 'Experience: not known'
    && $SC::short($Ln('notice', 'Notice period', 'unknown', 'Not known; the client needs someone within 30 days.')) === 'Notice not known');
$check('…the place without "from the office"', $SC::short($Ln('place', 'Location', 'ok', 'Tier 1 · Tiruvallur, about 15 km by road from the office.')) === 'Tier 1 · Tiruvallur, about 15 km by road');
$check('…kind of work in plain words', $SC::short($Ln('work', 'Kind of work', 'check', 'anything')) === 'Related work: check');
$vl = [$Ln('a', 'Location', 'ok', ''), $Ln('b', 'Notice period', 'miss', ''), $Ln('c', 'Lowest salary', 'unknown', ''), $Ln('d', 'Requirements', 'check', '')];
$check('verdict: "Meets 1 of 4" and what is left, by name', $SC::verdict($vl) === ['Meets 1 of 4', 'misses notice · check must-haves · not known: lowest salary']);
$check('…nothing left says so', $SC::verdict([$Ln('a', 'Location', 'ok', '')])[1] === 'nothing to check');
$check('row colour: a miss is red, a check orange, else green', $SC::tone($vl) === 'miss' && $SC::tone([$vl[0], $vl[3]]) === 'check' && $SC::tone([$vl[0]]) === 'ok');
$sv = (string) file_get_contents(dirname(__DIR__) . '/views/roles/show.php');
$check('the position page shows the checklist, the asks band and the quick decisions', str_contains($sv, 'ScreeningChecklist::verdict') && str_contains($sv, 'asks-band')
    && str_contains($sv, 'list="stage-reasons-role"') && str_contains($sv, 'data-ck-tools'));
