<?php
/**
 * A5, learning from your decisions (11 Dec 2026): Claude sees Benjamin's recent decisions on a position (reversals,
 * turn-downs with a remark, checklist thumbs), blind, frozen each Monday, in both of its CV reads.
 * LOCAL ONLY: throwaway "Zz Decisions" records. Run: php tests/your-decisions-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\YourDecisions as Y;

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

echo "Pure parts\n";
$check('week starts on Monday', Y::weekStart('2026-12-11') === '2026-12-07 00:00:00' && Y::weekStart('2026-12-07') === '2026-12-07 00:00:00' && Y::weekStart('2026-12-13') === '2026-12-07 00:00:00');
$check('Recruit\'s own words are kept as its reason', Y::recruitWhy('By Recruit: Expected salary: 9 L over the budget') === 'took them off (Expected salary: 9 L over the budget)');
$check('notes Recruit writes itself are not his reasons', Y::systemNote('Brought back from Not suitable: the screening rules screened them out on one point') && Y::systemNote('Round 2') && !Y::systemNote('Only sales experience, no plant work'));
$c = ['full_name' => 'Ravi Kumar', 'exp_months' => 30, 'exp_as_of' => date('Y-m-d'), 'qualifications' => 'Diploma Mechanical'];
$line = Y::line(['kind' => 'brought_back', 'recruit' => 'took them off (Location: lives in Madurai)', 'note' => 'Ravi will relocate, said so on the call'], $c, 'CNC machine operator');
$check('a decision reads as a blind line', str_contains($line, 'background: CNC machine operator') && str_contains($line, '2.5 years') && str_contains($line, 'Diploma Mechanical') && str_contains($line, 'BROUGHT THEM BACK'), $line);
$check('…with no name in it', !str_contains($line, 'Ravi') && str_contains($line, 'the candidate will relocate'), $line);

$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$client = $db->insert('clients', ['name' => "Zz Decisions Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Decisions Technician $tag", 'location' => 'Chennai', 'status' => 'open']);
$other = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Decisions Other $tag", 'location' => 'Chennai', 'status' => 'open']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$fail = (int) $db->col("SELECT id FROM stages WHERE kind = 'fail' ORDER BY sort LIMIT 1");
$ids = [];
$lastWeek = date('Y-m-d H:i:s', strtotime(Y::weekStart()) - 86400);
$hist = fn (int $app, int $to, ?int $user, string $note, string $when) => $db->insert('stage_history', ['application_id' => $app, 'to_stage_id' => $to, 'user_id' => $user, 'note' => $note, 'created_at' => $when]);
$person = function (string $name, int $roleId) use ($db, $tag, &$ids, $first): int {
    $id = $db->insert('candidates', ['full_name' => "Zz Decisions $name", 'first_name' => $name, 'email' => "zz.dec.$name.$tag@example.test", 'exp_months' => 24, 'exp_as_of' => date('Y-m-d')]);
    $ids[] = $id;
    return $db->insert('applications', ['candidate_id' => $id, 'role_id' => $roleId, 'stage_id' => $first]);
};
try {
    echo "\nWhat Claude sees\n";
    $Y = new Y($app);
    $check('nothing decided yet: no block', $Y->block($role) === '');
    $a1 = $person('Anand', $role);   // Recruit took off, he brought back
    $hist($a1, $fail, null, 'By Recruit: Location: lives in Madurai', date('Y-m-d H:i:s', strtotime($lastWeek) - 60));
    $hist($a1, $first, $uid, 'Brought back from Not suitable: the screening rules screened them out on one point', $lastWeek);
    $a2 = $person('Bina', $role);    // Recruit approved, he turned down with a reason
    $hist($a2, $first, null, 'By Recruit: nothing flagged, checklist all green', date('Y-m-d H:i:s', strtotime($lastWeek) - 60));
    $hist($a2, $fail, $uid, 'Only sales experience, no plant work', $lastWeek);
    $a3 = $person('Chitra', $role);  // thumbs down with a note
    $db->insert('screening_feedback', ['application_id' => $a3, 'user_id' => $uid, 'verdict' => 'down', 'note' => 'ITI fitter counts as mechanical', 'created_at' => $lastWeek]);
    $a4 = $person('Deepa', $role);   // this week: not yet
    $hist($a4, $fail, $uid, 'Too far for a night shift', date('Y-m-d H:i:s'));
    $a5 = $person('Esha', $other);   // another position
    $hist($a5, $fail, $uid, 'Different reason elsewhere', $lastWeek);
    $a6 = $person('Fathima', $role); // a move with only Recruit's own note: not a lesson
    $hist($a6, $fail, $uid, 'Round 2', $lastWeek);

    $rows = $Y->forRole($role);
    $kinds = array_column($rows, 'kind', 'application_id');
    $check('a reversal Recruit made is a lesson', ($kinds[$a1] ?? '') === 'brought_back');
    $check('an approval he turned down is a lesson', ($kinds[$a2] ?? '') === 'turned_down');
    $check('a thumbs down is a lesson', ($kinds[$a3] ?? '') === 'checklist_wrong');
    $check('this week\'s decisions wait for Monday (Claude\'s instructions change once a week)', !isset($kinds[$a4]));
    $check('another position\'s decisions are not shown', !isset($kinds[$a5]));
    $check('a note Recruit wrote itself is not a lesson', !isset($kinds[$a6]));
    $block = $Y->block($role);
    $check('the block names his reasons', str_contains($block, 'Only sales experience, no plant work') && str_contains($block, 'ITI fitter counts as mechanical'), $block);
    $check('…and Recruit\'s reason for the reversal', str_contains($block, 'Location: lives in Madurai'));
    $check('…but not the automatic bring-back note', !str_contains($block, 'screened them out on one point'));
    $check('blind: no names, no emails', !preg_match('/Anand|Bina|Chitra|example\.test/', $block), $block);
    $check('next week, this week\'s decision joins', isset(array_column($Y->forRole($role, date('Y-m-d H:i:s', time() + 7 * 86400)), 'kind', 'application_id')[$a4]));

    echo "\nIn both of Claude's reads\n";
    $in = (new \Eshcol\Ats\Services\SuitabilityCheck($app))->inputs($a2);
    $check('the kind-of-work check sees the decisions', $in && str_contains($in['role'], "THE RECRUITER'S OWN RECENT DECISIONS"));
    $src = (string) file_get_contents(dirname(__DIR__) . '/src/Services/FitAssessor.php');
    $check('the full assessment adds them to the cached position part', str_contains($src, '(new YourDecisions($this->app))->block((int) $role[\'id\'])'));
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
