<?php
/**
 * The close-out email (plan 2.1, 11 Dec 2026): 3 days after Recruit's rules take someone off a position and nowhere
 * else suits them, a kind "not this time; we keep your CV" email, by email only. Never after a reversal, never to
 * someone still in play, red-listed or removed, never twice in 30 days, never for a filled position.
 * LOCAL ONLY: throwaway "Zz Closeout" records. Run: php tests/closeouts-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\CloseOuts;
use Eshcol\Ats\Services\FutureMoves;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\Stages;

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
$routingWas = $db->col("SELECT v FROM settings WHERE k = 'routing_enabled'");
$db->run("INSERT INTO settings (k, v) VALUES ('routing_enabled', '0') ON DUPLICATE KEY UPDATE v = '0'");
$holdWas = $db->col("SELECT v FROM settings WHERE k = 'closeouts'");
$db->run("INSERT INTO settings (k, v) VALUES ('closeouts', '1') ON DUPLICATE KEY UPDATE v = '1'");
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$ids = [];
$client = $db->insert('clients', ['name' => "Zz Closeout Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Closeout Accounts Executive $tag", 'location' => 'Chennai', 'status' => 'open']);
$role2 = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Closeout Second $tag", 'location' => 'Chennai', 'status' => 'open']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$person = function (string $name) use ($db, $tag, &$ids, $role, $first): array {
    $id = $db->insert('candidates', ['full_name' => "Zz Closeout $name", 'first_name' => $name, 'email' => "zz.closeout.$name.$tag@example.test"]);
    $ids[] = $id;
    $app = $db->insert('applications', ['candidate_id' => $id, 'role_id' => $role, 'stage_id' => $first]);
    return $db->one('SELECT * FROM applications WHERE id = ?', [$app]);
};
$row = fn (int $appId) => $db->one('SELECT * FROM closeouts WHERE application_id = ?', [$appId]);
$due = fn (int $appId) => $db->run('UPDATE closeouts SET due_at = NOW() - INTERVAL 1 MINUTE WHERE application_id = ?', [$appId]);
$F = new FutureMoves($app);
$C = new CloseOuts($app);
try {
    echo "Planned when Recruit's rules take someone off\n";
    $a = $person('Asha');
    $F->takeOff($a, 'By Recruit: salary', $uid, false);
    $r = $row((int) $a['id']);
    $check('a close-out is planned', $r && $r['status'] === 'waiting');
    $check('due in 3 days', $r && abs(strtotime((string) $r['due_at']) - (time() + 3 * 86400)) < 120);
    $C->sendDue();
    $check('nothing goes before the 3 days', $row((int) $a['id'])['status'] === 'waiting');

    echo "\nOn hold (13 Dec): a due one is set aside, never sent later\n";
    $h = $person('Hold');
    $F->takeOff($h, 'By Recruit: salary', $uid, false);
    $due((int) $h['id']);
    $db->run("UPDATE settings SET v = '0' WHERE k = 'closeouts'");
    $hl = $C->sendDue();
    $hr = $row((int) $h['id']);
    $check('on hold: set aside, no email', str_starts_with($hl, 'on hold') && $hr['status'] === 'skipped' && $hr['skip_reason'] === 'Close-out emails on hold' && !$hr['email_id'], $hl);
    $check('Asha (not yet due) still waits', $row((int) $a['id'])['status'] === 'waiting');
    $db->run("UPDATE settings SET v = '1' WHERE k = 'closeouts'");

    echo "\nSent when due\n";
    $due((int) $a['id']);
    $line = $C->sendDue();
    $r = $row((int) $a['id']);
    $m = $db->one('SELECT * FROM email_queue WHERE id = ?', [(int) ($r['email_id'] ?? 0)]);
    $check('sent, and the job line says so', $r['status'] === 'sent' && str_contains($line, '1 sent'), $line);
    $check('by email, kind close-out', $m && $m['kind'] === CloseOuts::KIND && $m['to_email'] === "zz.closeout.asha.$tag@example.test");
    $check('subject names the role', $m && $m['subject'] === "Your application for Zz Closeout Accounts Executive $tag");
    $html = (string) ($m['html'] ?? '');
    $text = (string) ($m['text'] ?? '');
    $check('greets them by first name', str_contains($text, 'Thank you, Asha.'));
    $check('says we keep the CV on file', str_contains($text, 'We have kept your CV on file'));
    $check('carries Follow us on LinkedIn', str_contains($html, 'linkedin.com/company/eshcolglobal') && str_contains($html, 'Follow us on LinkedIn'));
    $check('carries a Remove my details link', str_contains($html, 'Remove my details') && (bool) preg_match('~/remove~', $text));
    $check('signed as Director', str_contains($html, 'Director'));
    $check('no em dash', !str_contains($html . $text, '—'));
    $check('one-click unsubscribe (bulk kind)', in_array(CloseOuts::KIND, \Eshcol\Ats\Services\Mailer::BULK, true));
    $check('in the audit trail', (bool) $db->col("SELECT 1 FROM audit_log WHERE action = 'closeout_sent' AND entity_id = ?", [$a['candidate_id']]));
    $check('no WhatsApp', !(int) $db->col('SELECT COUNT(*) FROM whatsapp_queue WHERE candidate_id = ?', [$a['candidate_id']]));

    echo "\nNot sent\n";
    $b = $person('Bala');
    $F->takeOff($b, 'By Recruit: notice', $uid, false);
    $db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$first, $b['id']]);
    $due((int) $b['id']);
    $C->sendDue();
    $check('when he brought them back within the 3 days', $row((int) $b['id'])['status'] === 'skipped'
        && str_contains((string) $row((int) $b['id'])['skip_reason'], 'No longer at Future requirement'));

    $c = $person('Chitra');
    $F->takeOff($c, 'By Recruit: place', $uid, false);
    $db->insert('applications', ['candidate_id' => $c['candidate_id'], 'role_id' => $role2, 'stage_id' => $first]);
    $due((int) $c['id']);
    $C->sendDue();
    $check('when they are still in play on another position', str_contains((string) $row((int) $c['id'])['skip_reason'], 'Still in play'));

    $d = $person('Divya');
    $F->takeOff($d, 'By Recruit: two misses', $uid, false);
    $db->run('UPDATE candidates SET red_listed_at = NOW(), red_listed_reason = ? WHERE id = ?', ['test', $d['candidate_id']]);
    $due((int) $d['id']);
    $C->sendDue();
    $check('when they are red-listed', $row((int) $d['id'])['skip_reason'] === 'Red-listed');

    $e = $person('Ezhil');
    $F->takeOff($e, 'By Recruit: salary', $uid, false);
    $db->run('UPDATE candidates SET removal_requested_at = NOW() WHERE id = ?', [$e['candidate_id']]);
    $due((int) $e['id']);
    $C->sendDue();
    $check('when they asked to be removed', str_contains((string) $row((int) $e['id'])['skip_reason'], 'removed'));

    // Asha again, on the second position: one close-out in 30 days is enough.
    $a2 = $db->insert('applications', ['candidate_id' => $a['candidate_id'], 'role_id' => $role2, 'stage_id' => $first]);
    $F->takeOff($db->one('SELECT * FROM applications WHERE id = ?', [$a2]), 'By Recruit: salary', $uid, false);
    $due($a2);
    $C->sendDue();
    $check('a second time within 30 days', str_contains((string) $row($a2)['skip_reason'], 'last 30 days'));

    $g = $person('Gokul');
    $F->takeOff($g, FutureMoves::FILLED_NOTE . ' on ' . date('j M Y'), $uid, true, false);
    $check('none planned when the position was filled', $row((int) $g['id']) === null);
    $h = $person('Hari');
    $db->run("UPDATE applications SET stage_id = ? WHERE id = ?", [(int) Stages::id($app, Stages::REVIEW) ?: $first, $h['id']]);
    $F->positionFilled($role, $uid);
    $check('…including through "position filled"', $row((int) $h['id']) === null);

    echo "\nDeletion\n";
    (new Retention($app))->delete((int) $a['candidate_id'], 'manual', false);
    $check('deleting the person removes their close-outs', !(int) $db->col('SELECT COUNT(*) FROM closeouts WHERE candidate_id = ?', [$a['candidate_id']]));
} finally {
    foreach ($ids as $id) {
        if ($db->col('SELECT 1 FROM candidates WHERE id = ?', [$id])) {
            (new Retention($app))->delete($id, 'manual', false);
        }
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    $db->run("UPDATE settings SET v = ? WHERE k = 'closeouts'", [$holdWas === false || $holdWas === null ? '0' : $holdWas]);
    $routingWas === false || $routingWas === null ? $db->run("DELETE FROM settings WHERE k = 'routing_enabled'")
        : $db->run("UPDATE settings SET v = ? WHERE k = 'routing_enabled'", [$routingWas]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
