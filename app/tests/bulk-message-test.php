<?php
/**
 * "Email everyone on this position" (30 Nov 2026): the stages you tick, plus people who emailed a CV for the job but
 * were filed in a talent pool; never anyone marked do not contact, asking to be removed, or with no email; each gets
 * their own email with their first name, the files ticked, kept in their conversation and left to the queue.
 * LOCAL ONLY: throwaway "Zz Bulk" records. Run: php tests/bulk-message-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\BulkMessage;
use Eshcol\Ats\Services\Migrator;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$cleanup = function () use ($db): void {
    $db->run("DELETE FROM email_queue WHERE to_email LIKE 'zz.bulk%'");
    $db->run("DELETE FROM documents WHERE original_name LIKE 'Zz Bulk%'");
    $db->run("DELETE FROM candidates WHERE full_name LIKE 'Zz Bulk%' OR full_name LIKE '%Zzbulk'");
    $db->run("DELETE FROM roles WHERE title LIKE 'Zz Bulk%'");
    $db->run("DELETE FROM clients WHERE name LIKE 'Zz Bulk%'");
};
$cleanup();

try {
    $cl = $db->insert('clients', ['name' => 'Zz Bulk Client']);
    $role = $db->insert('roles', ['client_id' => $cl, 'title' => 'Zz Bulk Fitter (Freshers)', 'status' => 'open']);
    $stApplied = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
    $stFail = (int) $db->col("SELECT id FROM stages WHERE kind = 'fail' ORDER BY sort LIMIT 1");
    $mk = function (string $name, ?string $email, int $stage, array $more = []) use ($db, $role): int {
        $c = $db->insert('candidates', ['full_name' => $name, 'email' => $email] + $more);
        $stage && $db->insert('applications', ['candidate_id' => $c, 'role_id' => $role, 'stage_id' => $stage]);
        return $c;
    };
    $a = $mk('Arun Kumar Zzbulk', 'zz.bulk.arun@example.test', $stApplied);
    $b = $mk('Banu Zzbulk', 'zz.bulk.banu@example.test', $stApplied);
    $mk('Zz Bulk Nomail', null, $stApplied);
    $mk('Zz Bulk Quiet', 'zz.bulk.quiet@example.test', $stApplied, ['do_not_contact' => 1]);
    $f = $mk('Zz Bulk Failed', 'zz.bulk.failed@example.test', $stFail);
    $p = $mk('Zz Bulk Pooled', 'zz.bulk.pooled@example.test', 0, ['applied_for' => 'Zz Bulk Fitter']);
    $jd = $db->insert('documents', ['owner_type' => 'role', 'owner_id' => $role, 'kind' => 'jd', 'original_name' => 'Zz Bulk JD.pdf', 'storage_path' => 'zz/jd.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10]);
    $other = $db->insert('documents', ['owner_type' => 'client', 'owner_id' => $cl, 'kind' => 'other', 'original_name' => 'Zz Bulk Client Profile.pdf', 'storage_path' => 'zz/cp.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10]);
    $R = $db->one('SELECT r.*, c.name AS client FROM roles r JOIN clients c ON c.id = r.client_id WHERE r.id = ?', [$role]);
    $B = new BulkMessage($app);

    echo "Who it goes to\n";
    $st = $B->stages($role);
    $check('groups by stage with counts', ($st[$stApplied]['n'] ?? 0) === 4 && ($st[$stFail]['n'] ?? 0) === 1);
    $check('"Zz Bulk Fitter (Freshers)" looks for CVs emailed as "zz bulk fitter"', BulkMessage::jobWords('Zz Bulk Fitter (Freshers)') === 'zz bulk fitter');
    $check('finds the CV emailed for the job but filed elsewhere', $B->elsewhere($R) === [$p]);
    $ids = fn (array $people) => array_map(fn ($c) => (int) $c['id'], $people);
    $r1 = $ids($B->recipients($R, [$stApplied], false));
    sort($r1);
    $check('the ticked stage only, leaving out do not contact and no email', $r1 === [$a, $b]);
    $r2 = $ids($B->recipients($R, [$stApplied, $stFail], true));
    $check('more stages and the talent-pool CVs when ticked', in_array($f, $r2, true) && in_array($p, $r2, true) && count($r2) === 4);
    $check('both files are offered', count($B->docs($R)) === 2);

    echo "Sending\n";
    $check('{first} becomes their first name', str_starts_with(BulkMessage::personalise("Dear {first},\n\nHello", $db->one('SELECT * FROM candidates WHERE id = ?', [$a])), 'Dear Arun,'));
    $uid = (int) $db->col('SELECT id FROM users ORDER BY id LIMIT 1');
    $res = $B->send($R, $uid, 'Zz Bulk: the full details', "Dear {first},\n\nHere are the details.", [$stApplied], false, [$jd, $other]);
    $check('sent to the two who can be written to, with both files', $res['sent'] === 2 && $res['files'] === 2);
    $q = $db->all("SELECT * FROM email_queue WHERE to_email IN ('zz.bulk.arun@example.test', 'zz.bulk.banu@example.test') ORDER BY id");
    $check('one personal email each, left to the queue', count($q) === 2 && $q[0]['status'] === 'pending' && str_contains((string) $q[0]['html'], 'Dear Arun,')
        && count(json_decode((string) $q[0]['meta'], true)['attachments'] ?? []) === 2);
    $check('kept in each person\'s conversation', (int) $db->col("SELECT COUNT(*) FROM candidate_messages WHERE candidate_id IN (?, ?) AND direction = 'out' AND subject = 'Zz Bulk: the full details'", [$a, $b]) === 2);
    $check('nothing went to the do-not-contact person', !$db->col("SELECT 1 FROM email_queue WHERE to_email = 'zz.bulk.quiet@example.test'"));
} finally {
    $cleanup();
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
