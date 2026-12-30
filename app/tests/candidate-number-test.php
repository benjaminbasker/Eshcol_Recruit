<?php
/** Candidates see the company number, clients see the sender's own (30 Dec 2026). LOCAL ONLY. Run: php tests/candidate-number-test.php */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\CandidateEmail;
use Eshcol\Ats\Services\CandidateMessages;
use Eshcol\Ats\Services\Interest;
use Eshcol\Ats\Services\Interviews;
use Eshcol\Ats\Services\Retention;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = $bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = bin2hex(random_bytes(3));
$owner = $db->one("SELECT id, mobile FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$db->run("UPDATE users SET mobile = '+91 90000 11111' WHERE id = ?", [$owner['id']]);
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$cid = $db->insert('candidates', ['full_name' => 'Nila Number', 'email' => "nila.$tag@candidates.test"]);
register_shutdown_function(function () use ($app, $db, $owner, $maxEmail, $cid, &$ok, &$bad) {
    $db->run('UPDATE users SET mobile = ? WHERE id = ?', [$owner['mobile'], $owner['id']]);
    (new Retention($app))->delete($cid, 'manual', false);
    $db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$company = fn (string $s) => str_contains($s, '81228 12340') && !str_contains($s, '90000 11111') && !str_contains($s, '9000011111');
$own = fn (string $s) => str_contains($s, '90000 11111') && !str_contains($s, '81228');
$u = $db->one('SELECT name, title, mobile, email, role FROM users WHERE id = ?', [$owner['id']]);

[$html] = CandidateEmail::render((new Interest($app))->email(['title' => 'Recruiter', 'place' => 'Vepery, Chennai', 'points' => 'A point', 'job_url' => ''], 'Nila', '#', 'first', 'Indeed'));
$check('the interest email', $company($html));
$check('and the phone link behind it', str_contains($html, 'tel:+918122812340'));
(new CandidateMessages($app))->send($cid, (int) $owner['id'], 'Hello', 'A short note.', now: false);
$m = $db->one('SELECT html, text FROM email_queue WHERE candidate_id = ? AND id > ? ORDER BY id DESC LIMIT 1', [$cid, $maxEmail]) ?: ['html' => '', 'text' => ''];
$check('your own email to a candidate, both copies', $company($m['html']) && $company($m['text']));
$I = new Interviews($app);
$queue = fn (string $fn, array $args) => $db->one('SELECT html, text FROM email_queue WHERE id = ?', [(new ReflectionMethod($I, $fn))->invokeArgs($I, $args)]);
$to = ['email' => "nila.$tag@candidates.test", 'full_name' => 'Nila Number', 'candidate_id' => $cid];
$m = $queue('queue', ['interview', $to, 'Zz', 'Body', $u, [], [], 5, null]);
$check('an interview reminder, both copies', $company($m['html']) && $company($m['text']));
$m = $queue('designed', ['interview', $to + ['engagement' => 'client'], 'Zz', ['eyebrow' => 'Interview', 'headline' => 'Hello', 'preheader' => 'Hello', 'sub' => 'Sub', 'action' => ['paras' => [['Body', 'Body']]]], $u, [], [], 5, null]);
$check('a call letter, both copies', $company($m['html']) && $company($m['text']));
$m = $queue('queue', ['client_interview', ['email' => "client.$tag@example.com", 'full_name' => 'A Client', 'candidate_id' => null], 'Zz', 'Body', $u, [], [], 5, null]);
$check('a client still sees your own number', $own($m['html']) && $own($m['text']));
$check('the shared signature is unchanged for clients', $own(signature_html($u)));
