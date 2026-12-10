<?php
/**
 * Interview scorecards (plan 9.3, 10 Dec 2026): criteria made from the position, changed within 3 to 5, scores by
 * Eshcol and the client side by side, only for an interview that has taken place.
 * LOCAL ONLY: throwaway "Zz Score" records. Run: php tests/scorecards-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\Scorecards;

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
$owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$client = $db->insert('clients', ['name' => "ZZ Score $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Score Accountant ZZ$tag", 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0, 'opened_at' => date('Y-m-d')]);
$role2 = $db->insert('roles', ['client_id' => $client, 'title' => "Score Bare ZZ$tag", 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0, 'opened_at' => date('Y-m-d')]);
$db->insert('role_requirements', ['role_id' => $role, 'text' => 'GST returns filing (GSTR-1, GSTR-3B), monthly', 'critical' => 1, 'sort' => 0]);
$db->insert('role_requirements', ['role_id' => $role, 'text' => 'Tally ERP 9; ledgers and bank reconciliation', 'critical' => 0, 'sort' => 1]);
$cand = 0;
try {
    $S = new Scorecards($app);
    echo "The criteria\n";
    $c = $S->criteria($role);
    $labels = array_column($c, 'label');
    $check('made from the requirements, then general ones: 4 in all', count($c) === 4 && $labels[0] === 'GST returns filing' && $labels[1] === 'Tally ERP 9' && $labels[2] === 'Communication', implode(' | ', $labels));
    $check('…and kept: asking again gives the same', array_column($S->criteria($role), 'id') === array_column($c, 'id'));
    $check('a position with no requirements gets the 3 general ones', array_column($S->criteria($role2), 'label') === ['Communication', 'Attitude and fit with the team', 'Knowledge of the work']);
    $check('fewer than 3 is refused', $S->setCriteria($role2, ['One', '', 'Two'], $owner) !== null);
    $check('more than 5 is refused', $S->setCriteria($role2, ['1', '2', '3', '4', '5', '6'], $owner) !== null);

    echo "\nScoring\n";
    $phone = '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $cand = $db->insert('candidates', ['full_name' => "Zz Score $tag", 'email' => "zzscore.$tag@candidates.test", 'email_norm' => "zzscore.$tag@candidates.test", 'phone' => $phone, 'phone_norm' => $phone, 'source' => 'manual']);
    $first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
    $a = $db->insert('applications', ['candidate_id' => $cand, 'role_id' => $role, 'stage_id' => $first, 'source' => 'upload']);
    $future = $db->insert('interviews', ['application_id' => $a, 'round' => 1, 'kind' => 'virtual', 'status' => 'booked', 'starts_at' => date('Y-m-d H:i:s', strtotime('+2 days')), 'duration_min' => 30]);
    $held = $db->insert('interviews', ['application_id' => $a, 'round' => 2, 'kind' => 'virtual', 'status' => 'done', 'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')), 'duration_min' => 30]);
    $check('an interview still to come cannot be scored; one held can', !Scorecards::scorable($db->one('SELECT * FROM interviews WHERE id = ?', [$future])) && Scorecards::scorable($db->one('SELECT * FROM interviews WHERE id = ?', [$held])));
    $ids = array_map('intval', array_column($c, 'id'));
    $check('your scores are saved (a score of 9 and another position\'s criterion are ignored)', $S->score($held, 'eshcol', $owner, [$ids[0] => 4, $ids[1] => 5, $ids[2] => 9, 999999 => 3]) === 2);
    $S->score($held, 'client', 77, [$ids[0] => 2, $ids[1] => 3, $ids[2] => 4]);
    $sum = $S->summary($held);
    $check('side by side: you 4 and 5 (4.5); the client 2, 3 and 4 (3)', $sum['rows'][0]['eshcol'] === 4.0 && $sum['rows'][0]['client'] === 2.0 && $sum['eshcol'] === 4.5 && $sum['client'] === 3.0, json_encode($sum));
    $S->score($held, 'eshcol', $owner, [$ids[0] => '']);
    $check('emptying a score clears it', !isset($S->mine($held, 'eshcol', $owner)[$ids[0]]));
    $check('renaming a line keeps its scores', $S->setCriteria($role, ['GST returns', 'Tally', 'Communication', 'Attitude'], $owner) === null && $S->summary($held)['rows'][0]['client'] === 2.0 && $S->summary($held)['rows'][0]['label'] === 'GST returns');
    $S->setCriteria($role, ['GST returns', 'Tally', 'Communication'], $owner);
    $check('removing a line removes its scores', count($S->summary($held)['rows']) === 3 && !$db->col('SELECT 1 FROM interview_scores WHERE criterion_id = ?', [$ids[3]]));
} finally {
    if ($cand) {
        (new Retention($app))->delete($cand, 'manual', false);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
