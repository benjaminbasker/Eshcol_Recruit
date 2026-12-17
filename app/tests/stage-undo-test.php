<?php
/**
 * 17 Dec 2026 (Benjamin): Undo after Not suitable puts back everything that move did.
 * Run: php tests/stage-undo-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\StageMover;
use Eshcol\Ats\Services\StageUndo;
use Eshcol\Ats\Services\Stages;

$app = App::boot(cli: true);
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$_SESSION = [];
$tag = bin2hex(random_bytes(3));
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$cl = $db->insert('clients', ['name' => "ZZ Undo $tag"]);
$cl2 = $db->insert('clients', ['name' => "ZZ Undo Other $tag"]);
$made = [];
register_shutdown_function(function () use ($db, &$made, $cl, $cl2, &$ok, &$bad) {
    foreach ($made as $cid) {
        $db->run('DELETE FROM applications WHERE candidate_id = ?', [$cid]);
        $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
    }
    $db->run('DELETE FROM roles WHERE client_id IN (?, ?)', [$cl, $cl2]);
    $db->run('DELETE FROM clients WHERE id IN (?, ?)', [$cl, $cl2]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$r1 = $db->insert('roles', ['client_id' => $cl, 'title' => "Associate $tag", 'status' => 'open']);
$r2 = $db->insert('roles', ['client_id' => $cl2, 'title' => "Elsewhere $tag", 'status' => 'open']);
$applied = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$ns = (int) Stages::id($app, Stages::NOT_SUITABLE);
$mover = new StageMover($app);
$stageOf = fn (int $id) => $db->col('SELECT stage_id FROM applications WHERE id = ?', [$id]);

$cid = $db->insert('candidates', ['full_name' => "Asha $tag"]);
$made[] = $cid;
$a1 = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $r1, 'stage_id' => $applied, 'source' => 'upload']);

echo "Not suitable, with a new position elsewhere in the same request\n";
$mark = StageUndo::mark($app);
$a = $db->one('SELECT * FROM applications WHERE id = ?', [$a1]);
$mover->move($a, $ns, 'Not the right kind of work', $uid, true);
// What routing does: they are put on another client's position (stands in for FutureMoves::elsewhere).
$a2 = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $r2, 'stage_id' => $applied, 'source' => 'upload']);
$db->insert('stage_history', ['application_id' => $a2, 'to_stage_id' => $applied, 'user_id' => $uid, 'note' => 'Added']);
StageUndo::offer($app, $a, $mark, "/roles/$r1#app-$a1");
$check('the offer is kept for this person', ($_SESSION['stage_undo']['candidate_id'] ?? 0) === $cid);
$check('…with the new position noted', ($_SESSION['stage_undo']['new_apps'] ?? []) === [$a2]);
$shown = StageUndo::toShow();
$check('the Undo is shown on the next page', $shown !== null && $shown['name'] === "Asha $tag");
$check('…and only once', StageUndo::toShow() === null);
[$okU, $msg] = StageUndo::undo($app, 'wrong-token', $uid);
$check('a wrong token does nothing', !$okU && (int) $stageOf($a1) === $ns);

echo "\nUndo\n";
$a3 = $a2;
[$okU, $msg, $back] = StageUndo::undo($app, (string) $_SESSION['stage_undo']['token'], $uid);
$check('Undo works: "' . $msg . '"', $okU);
$check('…the position is back at the stage it was', (int) $stageOf($a1) === $applied);
$check('…the not-suitable reason is gone', (string) $db->col('SELECT stage_reason FROM applications WHERE id = ?', [$a1]) === '');
$check('…the new position elsewhere is taken off', $stageOf($a3) === null || $stageOf($a3) === false);
$check('…the message says so', str_contains($msg, 'taken off the 1 other position'));
$check('…back to the same row', $back === "/roles/$r1#app-$a1");
[$again] = StageUndo::undo($app, 'x', $uid);
$check('…and it works only once', !$again);

echo "\nMoved again since: left as it is\n";
$mark = StageUndo::mark($app);
$a = $db->one('SELECT * FROM applications WHERE id = ?', [$a1]);
$mover->move($a, $ns, 'No', $uid, true);
StageUndo::offer($app, $a, $mark, '/');
$short = (int) Stages::id($app, Stages::SHORTLISTED);
$mover->move($db->one('SELECT * FROM applications WHERE id = ?', [$a1]), $short, null, $uid, true);
[$okU, $msg] = StageUndo::undo($app, (string) $_SESSION['stage_undo']['token'], $uid);
$check('the later move is kept', (int) $stageOf($a1) === $short);
$check('…and you are told: "' . $msg . '"', !$okU && str_contains($msg, 'moved on since'));

echo "\nAfter 15 minutes\n";
$check('fresh at 14 minutes', StageUndo::fresh(['at' => 1000], 1000 + 14 * 60));
$check('not after 16 minutes', !StageUndo::fresh(['at' => 1000], 1000 + 16 * 60));
