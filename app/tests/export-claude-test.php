<?php
/**
 * "Download their data" is complete (plan 4.4, 10 Dec 2026): it also carries Claude's CV report, its kind-of-work
 * check and each position's screening checklist.
 * LOCAL ONLY: throwaway "Zz Export" records. Run: php tests/export-claude-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Consents;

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
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$client = $db->insert('clients', ['name' => 'ZZ Export ' . strrev($tag)]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => 'Export Accountant ' . strrev($tag), 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0,
    'exp_min' => 1, 'exp_max' => 4, 'opened_at' => date('Y-m-d')]);
$cand = $db->insert('candidates', ['full_name' => "Zz Export $tag", 'email' => "zz.export.$tag@example.test", 'location' => 'Chennai', 'exp_months' => 24]);
$app_ = $db->insert('applications', ['candidate_id' => $cand, 'role_id' => $role, 'stage_id' => $first]);
try {
    $db->run("INSERT INTO suitability_checks (application_id, candidate_id, role_id, status, verdict, reason, checked_at) VALUES (?, ?, ?, 'done', 'yes', ?, NOW())
        ON DUPLICATE KEY UPDATE status = 'done', verdict = 'yes', reason = VALUES(reason), checked_at = NOW()", [$app_, $cand, $role, "Zz same work $tag"]);
    $db->insert('cv_ai_reports', ['candidate_id' => $cand, 'model' => 'test', 'report' => json_encode(['summary' => "Zz report $tag"])]);
    $e = (new Consents($app))->export($cand);
    $check('Claude\'s CV report is in the download', str_contains(json_encode($e['claude_cv_reports'] ?? []), "Zz report $tag"));
    $check('Claude\'s kind-of-work check is in the download', str_contains(json_encode($e['claude_kind_of_work'] ?? []), "Zz same work $tag"));
    $ck = $e['screening_checklists'] ?? [];
    $check('the position\'s checklist is in the download', count($ck) === 1 && count($ck[0]['lines'] ?? []) >= 3, json_encode($ck));
    $check('…with the kind-of-work line Claude gave', str_contains(json_encode($ck), "Zz same work $tag"));
    $check('position fit and CV readings are listed (empty here)', isset($e['claude_position_fit'], $e['claude_cv_readings']));
} finally {
    $db->run('DELETE FROM cv_ai_reports WHERE candidate_id = ?', [$cand]);
    $db->run('DELETE FROM suitability_checks WHERE candidate_id = ?', [$cand]);
    $db->run('DELETE FROM applications WHERE candidate_id = ?', [$cand]);
    $db->run('DELETE FROM candidates WHERE id = ?', [$cand]);
    $db->run('DELETE FROM roles WHERE id = ?', [$role]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
