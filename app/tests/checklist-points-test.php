<?php
/**
 * 👍 / 👎 and a comment on each point of the screening checklist (12 Dec 2026, Benjamin): saved per point, shown on
 * Reports, given to Claude as his own decisions, and a 👎 on a missed point counts towards the weekly small rule change.
 * LOCAL ONLY: throwaway "Zz Points" records. Run: php tests/checklist-points-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\RuleLessons;
use Eshcol\Ats\Services\ScreeningChecklist;
use Eshcol\Ats\Services\YourDecisions;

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
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$client = $db->insert('clients', ['name' => "Zz Points Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Points Admin $tag", 'location' => 'Chennai', 'location_scope' => 'open', 'status' => 'open',
    'score_threshold' => 0, 'accepts_routed' => 0, 'exp_min' => 3, 'exp_max' => 5, 'ctc_max_lpa' => 5, 'notice_max_days' => 30]);
$ids = [];
$apps = [];
$person = function (string $name, int $notice) use ($db, $tag, $role, $first, &$ids, &$apps): int {
    $id = $db->insert('candidates', ['full_name' => "Zz Points $name $tag", 'first_name' => $name, 'email' => "zz.pts.$name.$tag@candidates.test", 'source' => 'manual',
        'location' => 'Chennai', 'exp_months' => 48, 'exp_as_of' => date('Y-m-d'), 'ctc_expected_lpa' => 4.5, 'notice_days' => $notice]);
    $ids[] = $id;
    $a = $db->insert('applications', ['candidate_id' => $id, 'role_id' => $role, 'stage_id' => $first, 'source' => 'upload']);
    $db->insert('suitability_checks', ['application_id' => $a, 'candidate_id' => $id, 'role_id' => $role, 'status' => 'done', 'verdict' => 'yes', 'reason' => 'Office admin work, as the position.']);
    return $apps[] = $a;
};
$S = new ScreeningChecklist($app);
try {
    echo "Saving a point\n";
    $a = $person('Asha', 90);
    $lines = array_column($S->forApplication($a)['lines'], 'state', 'key');
    $check('(the checklist has a notice point, missed)', ($lines['notice'] ?? '') === 'miss', json_encode($lines));
    $check('👎 on one point is saved', $S->pointFeedback($a, $uid, 'notice', 'down', null) && ($S->pointsOf($a, $uid)['notice']['verdict'] ?? '') === 'down');
    $check('a comment alone keeps the 👎', $S->pointFeedback($a, $uid, 'notice', '', 'Client takes 90 days for good people') && ($p = $S->pointsOf($a, $uid)['notice']) && $p['verdict'] === 'down' && $p['note'] === 'Client takes 90 days for good people');
    $check('a thumb alone keeps the comment', $S->pointFeedback($a, $uid, 'notice', 'down', null) && $S->pointsOf($a, $uid)['notice']['note'] === 'Client takes 90 days for good people');
    $check('emptying the comment clears it', $S->pointFeedback($a, $uid, 'notice', '', '') && $S->pointsOf($a, $uid)['notice']['note'] === null);
    $S->pointFeedback($a, $uid, 'notice', '', 'Client takes 90 days for good people');
    $check('👍 on another point is its own', $S->pointFeedback($a, $uid, 'work', 'up', null) && ($S->pointsOf($a, $uid)['work']['verdict'] ?? '') === 'up' && $S->pointsOf($a, $uid)['notice']['verdict'] === 'down');
    $check('a point not on the checklist is refused', !$S->pointFeedback($a, $uid, 'nonsense', 'down', null));
    $check('the point as it read is kept', str_starts_with((string) $db->col("SELECT line_text FROM screening_point_feedback WHERE application_id = ? AND point = 'notice'", [$a]), 'Notice period'));

    echo "\nReports\n";
    $sum = $S->feedbackSummary(date('Y-m-d'), date('Y-m-d'));
    $check('point thumbs are counted', $sum['down'] >= 1 && $sum['up'] >= 1);
    $check('the 👎 is listed with the point and your comment', (bool) array_filter($sum['downs'], fn ($d) => (int) $d['application_id'] === $a && str_contains((string) $d['note'], 'Notice period') && str_contains((string) $d['note'], '90 days')));

    echo "\nClaude sees it\n";
    $db->run('UPDATE screening_point_feedback SET created_at = created_at - INTERVAL 10 DAY, updated_at = updated_at - INTERVAL 10 DAY WHERE application_id = ?', [$a]);
    $block = (new YourDecisions($app))->block($role);
    $check('the point and your comment are in Claude\'s examples', str_contains($block, 'was WRONG') && str_contains($block, 'Client takes 90 days'), $block);
    $check('…without the name', !str_contains($block, 'Asha'));

    echo "\nRule lessons\n";
    $b = $person('Bala', 90);
    $c = $person('Chitra', 75);
    foreach ([$b, $c] as $x) {
        $S->pointFeedback($x, $uid, 'notice', 'down', null);
    }
    $S->pointFeedback($b, $uid, 'work', 'down', 'Not really admin');
    $L = new RuleLessons($app);
    $ls = array_column($L->lessons(date('Y-m-d', strtotime('-30 days')), date('Y-m-d')), null, 'key');
    $mine = array_filter($ls['notice']['people'] ?? [], fn ($p) => in_array((int) $p['application_id'], $apps, true));
    $check('👎 on a missed point counts against that rule', count($mine) === 3 && !in_array(false, array_column($mine, 'strict'), true));
    $w = array_values(array_filter($ls['work']['people'] ?? [], fn ($p) => (int) $p['application_id'] === $b));
    $check('👎 on a point that was met is a lesson only', $w && $w[0]['strict'] === false && str_contains($w[0]['how'], 'not a miss'));
} finally {
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
