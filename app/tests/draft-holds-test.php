<?php
/**
 * People held for a client's draft position (6 Dec 2026, Benjamin "5b"): experienced trainees turned down on the open
 * freshers' position are put on the draft experienced position by its own rules, with a note, and nobody is messaged;
 * the automatic review leaves them alone while it is a draft; someone who doesn't fit the draft is not held; a draft
 * with no band, or one that doesn't take CVs sent for others, holds nobody; it runs once (no duplicates).
 * Throwaway client, field "ZZH" and fictional candidates. LOCAL ONLY. Run: php tests/draft-holds-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoReview;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\FunctionRouting;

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
$tag = bin2hex(random_bytes(3));
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$db->run("INSERT IGNORE INTO functions (code, name, sort) VALUES ('ZZH', 'Zz Hydraulics Field', 999)");
$client = $db->insert('clients', ['name' => "Zz Draft Client $tag"]);
$role = fn (string $title, string $status, ?float $min, ?float $max, int $routed = 1) => $db->insert('roles', ['client_id' => $client, 'title' => "$title ZZ$tag",
    'location' => 'Chennai', 'status' => $status, 'accepts_routed' => $routed, 'score_threshold' => 0, 'exp_min' => $min, 'exp_max' => $max,
    'exp_allow_below' => 0, 'exp_allow_above' => 0, 'function_codes' => 'ZZH']);
$fresh = $role('Trainee Freshers', 'open', 0, 0.5);
$exp = $role('Trainee Experienced', 'draft', 1, 7);
$noBand = $role('Trainee No Band', 'draft', null, null);
$closed = $role('Trainee Not Routed', 'draft', 1, 7, 0);

$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$imp = new CandidateImporter($app);
$made = [];
$person = function (string $name, ?int $months, string $code = 'ZZH') use ($db, $imp, $fresh, $uid, $tag, &$made): int {
    $cid = $db->insert('candidates', ['full_name' => "Zz $name $tag", 'phone' => '96' . random_int(10000000, 99999999), 'location' => 'Chennai',
        'exp_months' => $months, 'source' => 'manual']);
    $made[] = $cid;
    $db->insert('candidate_categories', ['candidate_id' => $cid, 'function_code' => $code, 'source' => 'free', 'is_current' => 1]);
    $imp->attach($cid, $fresh, $uid, 'upload');
    return $cid;
};
$senior = $person('Experienced Fitter', 48);    // 4 years: turned down on freshers, fits the draft
$fresher = $person('Fresh Graduate', 2);        // fits freshers only
$other = $person('Software Person', 36, 'ZZX'); // another field: fits neither
$db->run("UPDATE applications SET stage_id = (SELECT id FROM stages WHERE name = 'Not suitable' LIMIT 1) WHERE candidate_id = ? AND role_id = ?", [$senior, $fresh]);
$emailsBefore = (int) $db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id IN (' . implode(',', $made) . ')');

$line = (new FunctionRouting($app))->holdForDrafts();
$on = fn (int $cid, int $rid) => $db->one('SELECT * FROM applications WHERE candidate_id = ? AND role_id = ?', [$cid, $rid]);
$h = $on($senior, $exp);
$check('turned down on freshers for experience: held on the draft experienced position', (bool) $h && (int) $h['stage_id'] === $first && $h['source'] === 'routed');
$check('…with a note saying why', str_contains((string) ($h['fit_note'] ?? ''), 'Held for this position while it is a draft: 4 yrs'));
$check('a fresher is not held (outside the draft\'s band)', !$on($fresher, $exp));
$check('another field is not held', !$on($other, $exp));
$check('a draft with no experience band holds nobody', !$db->col('SELECT 1 FROM applications WHERE role_id = ?', [$noBand]));
$check('a draft that does not take CVs sent for others holds nobody', !$db->col('SELECT 1 FROM applications WHERE role_id = ?', [$closed]));
$check('one line for Scheduled jobs', str_contains($line, "1 held for Trainee Experienced ZZ$tag"));
$check('nobody is emailed', (int) $db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id IN (' . implode(',', $made) . ')') === $emailsBefore);
$check('the automatic review leaves a held application alone while it is a draft', (new AutoReview($app))->decide((int) $h['id'], []) === null);
(new FunctionRouting($app))->holdForDrafts();
$check('run again: no second copy', (int) $db->col('SELECT COUNT(*) FROM applications WHERE candidate_id = ? AND role_id = ?', [$senior, $exp]) === 1);

// tidy up
foreach ($made as $cid) {
    $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
}
foreach ([$fresh, $exp, $noBand, $closed] as $r) {
    $db->run('DELETE FROM roles WHERE id = ?', [$r]);
}
$db->run('DELETE FROM clients WHERE id = ?', [$client]);
$db->run("DELETE FROM candidate_categories WHERE function_code IN ('ZZH','ZZX')");
$db->run("DELETE FROM functions WHERE code = 'ZZH'");

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
