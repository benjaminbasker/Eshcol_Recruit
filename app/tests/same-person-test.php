<?php
/**
 * One person, one profile (1 Jan 2027): picture CVs joined once Claude has read them, families sharing a mobile left
 * apart, profiles with history kept, the list you are asked about, old links. Fake Claude replies: no key, no cost.
 * LOCAL ONLY: throwaway "Zz" candidates, deleted at the end. Run: php tests/same-person-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AiReading;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\CvReader;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\SamePerson;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = $bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = strtr(bin2hex(random_bytes(4)), '0123456789', 'ghijklmnop');
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$keys = ['routing_enabled', 'ai_read_cheap', 'ai_read_enabled', 'ai_read_count_' . date('Ym'), 'ai_read_cost_' . date('Ym')];
$was = [];
foreach ($keys as $k) {
    $was[$k] = $db->col('SELECT v FROM settings WHERE k = ?', [$k]);
}
$put = fn (string $k, string $v) => $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
$put('routing_enabled', '0');
$put('ai_read_cheap', '0');
$put('ai_read_enabled', '1');
// Other waiting readings on this PC must not be read by the fake Claude.
$db->run("UPDATE cv_ai_reads SET status = 'failed', error = 'zz-same-person-test' WHERE status = 'pending'");
$made = [];
$client = $db->insert('clients', ['name' => "Zz Same $tag"]);
register_shutdown_function(function () use ($app, $db, &$made, $was, $client, &$ok, &$bad) {
    foreach (array_unique(array_filter($made)) as $id) {
        (new Retention($app))->delete((int) $id, 'manual', false);
        $db->run('DELETE FROM candidate_joined WHERE old_id = ? OR new_id = ?', [$id, $id]);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    $db->run("UPDATE cv_ai_reads SET status = 'pending', error = NULL WHERE error = 'zz-same-person-test'");
    foreach ($was as $k => $v) {
        $v === null || $v === false ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $db->run('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    }
    echo "\n$ok passed, $bad failed\n";
});
$stage = fn (string $name) => (int) $db->col('SELECT id FROM stages WHERE name = ?', [$name]);
$role = fn (string $t) => $db->insert('roles', ['client_id' => $client, 'title' => "Zz $t", 'code' => 'ZZ-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)), 'status' => 'open']);
$num = fn () => '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);

/** A CV sent as a picture: a PNG with no text; each one a different file. */
$picture = function (?int $roleId = null, string $source = 'whatsapp') use ($app, $uid, &$made): array {
    $tmp = $app->storage('uploads-tmp/zz-same-' . bin2hex(random_bytes(4)) . '.png');
    file_put_contents($tmp, file_get_contents(__DIR__ . '/fixtures/Divya_Krishnan_scan.png') . random_bytes(8));
    $r = (new CandidateImporter($app))->import($tmp, 'Zz CV.png', $roleId, $uid, $source, $source);
    @unlink($tmp);
    $made[] = $r['candidate_id'];
    (new AiReading($app))->queue((int) $r['cv_file_id'], (int) $r['candidate_id']); // no Claude key on this PC, so the import doesn't
    return [(int) $r['candidate_id'], (int) $r['cv_file_id']];
};
/** Claude reads the next CV waiting, and finds this. */
$read = function (array $f) use ($app): void {
    $json = json_encode($f + ['full_name' => '', 'email' => '', 'phone' => '', 'city' => 'Chennai', 'locality' => '', 'current_title' => 'Production Machine Operator', 'current_company' => 'Zz Brakes',
        'qualifications' => ['Diploma EEE'], 'stated_total_experience_years' => '3', 'jobs' => [], 'notice_period_days' => '', 'current_ctc_lpa' => '', 'expected_ctc_lpa' => '',
        'cv_text' => str_repeat('Production machine operator, quality inspection, 5S and Kaizen. ', 4)]);
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $json]], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]]))]));
    (new AiReading($app, new CvReader($app, new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]))))->processNext();
};
$there = fn (int $id) => (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$id]);
$pair = fn (int $a, int $b) => $db->one('SELECT * FROM same_person WHERE candidate_a = ? AND candidate_b = ?', [min($a, $b), max($a, $b)]);
$S = new SamePerson($app);

echo "Names\n";
$check('Sarpudin S and S. Sarpudin are the same', SamePerson::names('Sarpudin S', 'S. Sarpudin') === 'same');
$check('capitals, titles and a split name do not matter', SamePerson::names('MR. RAJA KUMAR', 'Rajakumar') === 'same');
$check('brothers are not: Ravi Kumar, Suresh Kumar', SamePerson::names('Ravi Kumar', 'Suresh Kumar') === 'no');
$check('a shorter name is only close', SamePerson::names('Ravi', 'Ravi Kumar') === 'close');
$check('different initials are only close', SamePerson::names('Ravi K', 'Ravi S') === 'close');
$check('no name is no match', SamePerson::names('', 'Ravi') === 'no' && SamePerson::names('S', 'S') === 'no');

echo "\nThe same person sends two picture CVs (as Sarpudin did)\n";
$m1 = $num();
$name = 'Zzsarp' . $tag;
$r1 = $role('Technician');
$r2 = $role('Operator');
[$a, $fa] = $picture();
$read(['full_name' => "$name S", 'email' => "$name@candidates.test", 'phone' => $m1]);
$check('the first is a new profile, with the details Claude read', $db->col('SELECT phone_norm FROM candidates WHERE id = ?', [$a]) === $m1);
$app1 = $db->insert('applications', ['candidate_id' => $a, 'role_id' => $r1, 'stage_id' => $stage('Client interview'), 'source' => 'whatsapp']);
[$b, $fb] = $picture($r1);
$check('the second is a picture too, so it starts as a second profile', $b !== $a);
$db->insert('candidate_messages', ['candidate_id' => $b, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'Zz my new CV', 'received_at' => date('Y-m-d H:i:s')]);
$db->insert('email_queue', ['kind' => 'ack', 'candidate_id' => $b, 'to_email' => 'zz@candidates.test', 'subject' => 'Zz thanks', 'html' => 'x', 'status' => 'pending']);
$db->insert('email_queue', ['kind' => 'questions', 'candidate_id' => $b, 'to_email' => 'zz@candidates.test', 'subject' => 'Zz details', 'html' => 'x', 'status' => 'pending']);
$read(['full_name' => 'S. ' . strtoupper($name), 'email' => "$name@candidates.test", 'phone' => '+91 ' . $m1, 'current_title' => 'Quality Technician']);
$check('once read, they are one profile: the first', !$there($b) && $there($a));
$check('both CVs are on it, the new one the latest', (int) $db->col('SELECT MAX(id) FROM cv_files WHERE candidate_id = ?', [$a]) === $fb && (int) $db->col('SELECT COUNT(*) FROM cv_files WHERE candidate_id = ?', [$a]) === 2);
$check('the file itself is still there', is_file($app->storage((string) $db->col('SELECT storage_path FROM cv_files WHERE id = ?', [$fb]))));
$check('the newest CV gives the job title', $db->col('SELECT current_title FROM candidates WHERE id = ?', [$a]) === 'Quality Technician');
$check('the message came along', (bool) $db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND body = 'Zz my new CV'", [$a]));
$check('their stage is not touched, and there is one entry for the position', $db->col('SELECT GROUP_CONCAT(stage_id) FROM applications WHERE candidate_id = ? AND role_id = ?', [$a, $r1]) === (string) $stage('Client interview')
    && (int) $db->col('SELECT id FROM applications WHERE candidate_id = ? AND role_id = ?', [$a, $r1]) === $app1);
$check('the thank-you still goes; the second request for details does not', $db->col("SELECT status FROM email_queue WHERE candidate_id = ? AND kind = 'ack' AND subject = 'Zz thanks'", [$a]) === 'pending'
    && $db->col("SELECT status FROM email_queue WHERE candidate_id = ? AND subject = 'Zz details'", [$a]) === 'cancelled');
$check('the old reference leads to the right person', $S->movedTo($b) === $a);
$check('it is on Reports, Changed by Recruit', (bool) $db->col("SELECT 1 FROM auto_changes WHERE kind = 'same_person' AND candidate_id = ?", [$a]));
[$b2] = $picture($r2, 'website');
$read(['full_name' => "$name S", 'email' => "$name@candidates.test", 'phone' => $m1]);
$check('a position they applied for with the new CV moves across', !$there($b2) && (bool) $db->col('SELECT 1 FROM applications WHERE candidate_id = ? AND role_id = ?', [$a, $r2]));

echo "\nA doubt means asking\n";
$m2 = $num();
[$c] = $picture();
$read(['full_name' => "Zzravi $name", 'phone' => $m2]);
[$d] = $picture();
$read(['full_name' => "Zzsuresh $name", 'phone' => $m2]);
$check('two names on one mobile: both stay, and you are asked', $there($c) && $there($d) && ($pair($c, $d)['status'] ?? '') === 'ask' && str_contains($pair($c, $d)['why'], 'different name'));
$S->different($c, $d, $uid);
$S->sweep();
$check('"Different people" is remembered', $pair($c, $d)['status'] === 'different');
$check('and can no longer be joined', $S->joinPair($c, $d, $uid) !== null && $there($d));
[$e] = $picture();
$read(['full_name' => "$name S"]);
$check('the same name with no email or mobile is never matched', $there($e) && !$pair($a, $e));
$db->run('UPDATE candidates SET phone = ?, phone_norm = ? WHERE id = ?', [$m1, $m1, $e]);
$db->insert('applications', ['candidate_id' => $e, 'role_id' => $r1, 'stage_id' => $stage('Shortlisted'), 'source' => 'upload']);
$S->sweep();
$row = array_values(array_filter($S->waiting(500), fn ($p) => (int) $p['a']['id'] === $a && (int) $p['b']['id'] === $e))[0] ?? null;
$check('two profiles that both have history are listed, without a join', $row && $row['stays'] === null && $S->joinPair($a, $e, $uid) !== null && $there($e));

echo "\nProfiles already on file twice\n";
$m3 = $num();
[$g] = $picture();
$read(['full_name' => 'Zzmeena R', 'phone' => $m3]);
[$h, $fh] = $picture();
$db->run("UPDATE cv_ai_reads SET status = 'done', fields = ? WHERE candidate_id = ?", [json_encode(['full_name' => 'R Zzmeena', 'phone' => $m3, 'current_title' => 'Team Leader']), $h]);
$db->run("UPDATE candidates SET full_name = 'R Zzmeena' WHERE id = ?", [$h]);
$S->sweep();
$row = array_values(array_filter($S->waiting(500), fn ($p) => (int) $p['a']['id'] === $g && (int) $p['b']['id'] === $h))[0] ?? null;
$check('found from the CV reading, though the profile shows no mobile; nothing joined by itself', $row && $row['stays'] === $g && $row['sure'] && $there($h));
$check('joined when you say so', $S->joinPair($h, $g, $uid) === null && !$there($h) && (int) $db->col('SELECT candidate_id FROM cv_files WHERE id = ?', [$fh]) === $g);
$check('off the list', !$pair($g, $h));
ob_start();
$pairs = $S->waiting(500);
include dirname(__DIR__) . '/views/candidates/same.php';
$html = (string) ob_get_clean();
$check('the page shows who stays, without errors or em dashes', str_contains($html, 'Different people') && !preg_match('/Warning:|Notice:|Deprecated:/', $html) && !str_contains($html, "\u{2014}"));
