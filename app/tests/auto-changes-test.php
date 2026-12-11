<?php
/**
 * A1-A4 + A8 (11 Dec 2026, "Why should I interfere?"): new words, other wordings, CV corrections and small rule changes
 * are made by Recruit itself, each listed with an Undo; details reminders cover everyone.
 * LOCAL ONLY: throwaway "Zz Auto" records. Run: php tests/auto-changes-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AiReading;
use Eshcol\Ats\Services\AutoChanges;
use Eshcol\Ats\Services\NewTerms;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\RuleLessons as L;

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
[$b, $a] = AutoChanges::diff(['x' => 'a', 'y' => 1, 'z' => null], ['x' => 'b', 'y' => 1, 'z' => ''], ['x', 'y', 'z']);
$check('diff keeps only what changed (null to empty counts)', $b === ['x' => 'a', 'z' => null] && $a === ['x' => 'b', 'z' => '']);
$role = ['notice_max_days' => 60, 'exp_min' => 2, 'exp_max' => 5, 'location_radius_km' => 20, 'location_scope' => 'radius'];
$p = fn (int $notice, int $months) => ['notice_days' => $notice, 'exp_months' => $months, 'exp_as_of' => date('Y-m-d')];
$ch = L::smallChange('notice', $role, [$p(70, 36), $p(65, 36), $p(70, 36)]);
$check('notice 60 → 70 days is small (75 would be 25%)', $ch && $ch[1] === ['notice_max_days' => 70], json_encode($ch));
$check('notice 60 → 90 is too big: stays a suggestion', L::smallChange('notice', $role, [$p(90, 36), $p(90, 36), $p(90, 36)]) === null);
$ch = L::smallChange('exp', $role, [$p(30, 70), $p(30, 68), $p(30, 62)]);
$check('experience up to 5.8 years → limit 6 (20%)', $ch && $ch[1] === ['exp_max' => 6.0] && str_contains($ch[2], '2 to 5 → 2 to 6'), json_encode($ch));
$check('experience 8 years is too far: no change', L::smallChange('exp', $role, [$p(30, 96), $p(30, 96), $p(30, 96)]) === null);
$ch = L::smallChange('place', $role, [$p(0, 0), $p(0, 0), $p(0, 0)], fn () => 23);
$check('distance 20 → 23 km (25 would be over 20%)', $ch && $ch[1] === ['location_radius_km' => 23], json_encode($ch));
$check('distance 20 → 40 km is too big', L::smallChange('place', $role, [$p(0, 0)], fn () => 40) === null);
$check('salary is never moved by itself (the client\'s budget)', L::smallChange('salary', $role + ['ctc_max_lpa' => 5], [$p(0, 0), $p(0, 0), $p(0, 0)]) === null);

$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$client = $db->insert('clients', ['name' => "Zz Auto Client $tag"]);
$roleId = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Auto Technician $tag", 'location' => 'Chennai', 'status' => 'open', 'notice_max_days' => 60]);
$ids = [];
$terms = ["zz autoword $tag", "zz rareword $tag", "zz wording $tag", "zz must $tag"];
$AC = new AutoChanges($app);
try {
    echo "\nA1: new words\n";
    $s1 = $db->insert('dictionary_suggestions', ['term' => $terms[0], 'label' => "Zz Autoword $tag", 'category' => 'skill', 'seen' => 3]);
    $s2 = $db->insert('dictionary_suggestions', ['term' => $terms[1], 'label' => "Zz Rareword $tag", 'category' => 'skill', 'seen' => 1, 'created_at' => date('Y-m-d H:i:s', strtotime('-100 days'))]);
    $line = (new NewTerms($app))->autoAdd();
    $check('a word in 3 CVs joins the dictionary by itself', (bool) $db->col('SELECT 1 FROM skills_dictionary WHERE term = ?', [$terms[0]]), $line);
    $check('…listed with an Undo', (bool) ($chId = (int) $db->col("SELECT id FROM auto_changes WHERE kind = 'new_word' AND summary LIKE ?", ["%Zz Autoword $tag%"])));
    $check('a rare word over 90 days old is dropped', $db->col('SELECT status FROM dictionary_suggestions WHERE id = ?', [$s2]) === 'ignored');
    $msg = $AC->undo($chId, $uid);
    $check('Undo takes it out again', !$db->col('SELECT 1 FROM skills_dictionary WHERE term = ?', [$terms[0]]), $msg);
    $check('…and it is not added again by itself', $db->col('SELECT status FROM dictionary_suggestions WHERE id = ?', [$s1]) === 'ignored');
    $check('a second Undo does nothing', $AC->undo($chId, $uid) === 'Already undone.');

    echo "\nA2: other wordings for a position\n";
    $db->insert('dictionary_suggestions', ['term' => $terms[2], 'label' => "Zz Wording $tag", 'category' => 'skill', 'canonical' => "Zz Must $tag", 'origin' => 'role', 'role_id' => $roleId]);
    $n = (new NewTerms($app))->acceptAllForRole($roleId);
    $check('Claude\'s wordings are added without ticking', $n === 1 && (bool) $db->col('SELECT 1 FROM skills_dictionary WHERE term = ?', [$terms[2]]));
    $chId = (int) $db->col("SELECT id FROM auto_changes WHERE kind = 'wording' AND role_id = ?", [$roleId]);
    $check('…one Undo for the set, on the position', $chId > 0);
    $AC->undo($chId, $uid);
    $check('Undo takes the wording out', !$db->col('SELECT 1 FROM skills_dictionary WHERE term = ?', [$terms[2]]));

    echo "\nA3: corrections from Claude's re-reading\n";
    $cid = $db->insert('candidates', ['full_name' => "Zz Auto Person $tag", 'first_name' => 'Zz', 'email' => "zz.auto.$tag@example.test",
        'current_title' => 'Fitter', 'current_company' => 'Old Works', 'field_sources' => json_encode(['current_title' => 'cv', 'current_company' => 'you'])]);
    $ids[] = $cid;
    $file = $db->insert('cv_files', ['candidate_id' => $cid, 'sha256' => hash('sha256', "auto-$tag"), 'original_name' => 'cv.txt', 'ext' => 'txt', 'storage_path' => 'x', 'size_bytes' => 1, 'text_status' => 'ok']);
    $read = $db->insert('cv_ai_reads', ['cv_file_id' => $file, 'candidate_id' => $cid, 'mode' => 'review', 'status' => 'done',
        'fields' => json_encode(['full_name' => "Zz Auto Person $tag", 'current_title' => 'CNC Operator', 'current_company' => 'New Works']), 'raw' => json_encode([])]);
    $line = (new AiReading($app))->autoApplyWaiting();
    $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$cid]);
    $check('a re-read waiting for approval is applied by itself', $c['current_title'] === 'CNC Operator', $line . ' / ' . $c['current_title']);
    $check('…never over what you entered', $c['current_company'] === 'Old Works');
    $chId = (int) $db->col("SELECT id FROM auto_changes WHERE kind = 'cv_correction' AND candidate_id = ?", [$cid]);
    $check('…listed with what it was', $chId > 0 && str_contains((string) $db->col('SELECT summary FROM auto_changes WHERE id = ?', [$chId]), 'Fitter → CNC Operator'));
    $msg = $AC->undo($chId, $uid);
    $check('Undo puts the old position back', $db->col('SELECT current_title FROM candidates WHERE id = ?', [$cid]) === 'Fitter', $msg);

    echo "\nA4: undo of a rule change, and a detail changed again since\n";
    $chId = $AC->record('rule_change', "Notice limit 60 → 75 days [notice]", ['role_id' => $roleId, 'before' => ['notice_max_days' => 60], 'after' => ['notice_max_days' => 75]], $roleId);
    $db->update('roles', ['notice_max_days' => 75], $roleId);
    $AC->undo($chId, $uid);
    $check('Undo puts the limit back', (int) $db->col('SELECT notice_max_days FROM roles WHERE id = ?', [$roleId]) === 60);
    $chId = $AC->record('rule_change', "Notice limit 60 → 75 days [notice]", ['role_id' => $roleId, 'before' => ['notice_max_days' => 60], 'after' => ['notice_max_days' => 75]], $roleId);
    $db->update('roles', ['notice_max_days' => 90], $roleId); // you changed it yourself since
    $msg = $AC->undo($chId, $uid);
    $check('a limit you changed since is left as you set it', (int) $db->col('SELECT notice_max_days FROM roles WHERE id = ?', [$roleId]) === 90 && str_contains($msg, 'changed again since'), $msg);
    $check('the weekly pass runs', is_string((new L($app))->autoApply()));
    $check('counts for My day', is_array($AC->counts(7)));

    echo "\nA8: details reminders cover everyone\n";
    $check('the reminder pass runs with its new part', is_string((new \Eshcol\Ats\Services\AutoHousekeeping($app))->whatsAppDetailsReminders(10)));
    $view = (string) file_get_contents(dirname(__DIR__) . '/views/settings/whatsapp.php');
    $check('the box to queue them by hand is gone', !str_contains($view, 'Queue the reminders') && !str_contains((string) file_get_contents(dirname(__DIR__) . '/routes.php'), "details-reminders', ["));
} finally {
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    foreach ($terms as $t) {
        $db->run('DELETE FROM dictionary_suggestions WHERE term = ?', [$t]);
        $db->run('DELETE FROM skills_dictionary WHERE term = ?', [$t]);
    }
    $db->run("DELETE FROM skills_dictionary WHERE term = ?", [mb_strtolower("Zz Must $tag")]);
    $db->run("DELETE FROM auto_changes WHERE summary LIKE ? OR role_id = ?", ["%$tag%", $roleId]);
    $db->run('DELETE FROM auto_changes WHERE candidate_id IS NULL AND role_id IS NULL AND created_at > NOW() - INTERVAL 5 MINUTE AND summary LIKE ?', ["%Zz%"]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
