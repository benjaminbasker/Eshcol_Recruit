<?php
/**
 * The trial of Claude's answers (12 Dec 2026, Stage 4): past messages read again, nothing sent or changed, his marks,
 * the go-live bar. Claude and WhatsApp are stand-ins. LOCAL ONLY. Run: php tests/answer-trial-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AnswerTrial as T;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\WaAutoReply as W;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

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
$mock = function (array $replies, ?array &$history = null) {
    $responses = array_map(fn (array $r) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_t', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        'content' => [['type' => 'text', 'text' => json_encode($r)]],
    ])), $replies);
    $stack = HandlerStack::create(new MockHandler($responses));
    $history = [];
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
};
$sent = [];
W::$sender = function (string $to, string $text) use (&$sent): ?string {
    $sent[] = $to;
    return null;
};
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$startInbox = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
$startRun = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM answer_trial_runs');
$counts = fn () => [(int) $db->col('SELECT COUNT(*) FROM auto_answers'), (int) $db->col('SELECT COUNT(*) FROM stranger_answers'), (int) $db->col('SELECT COUNT(*) FROM email_queue'),
    (int) $db->col('SELECT COUNT(*) FROM answer_gaps'), (int) $db->col("SELECT COUNT(*) FROM candidate_messages WHERE direction = 'out'")];
$ids = [];
$client = $db->insert('clients', ['name' => "Zz Trial Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Trial Analyst $tag", 'location' => 'Chennai', 'status' => 'open', 'jd_text' => 'Analyst. Day shift.']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
try {
    // Past messages: a candidate's two lines (read long ago by him), a keyword-only message, a stranger company.
    $cid = $db->insert('candidates', ['full_name' => 'Zz Trial Ravi', 'first_name' => 'Ravi', 'email' => "zz.trial.$tag@example.test", 'phone' => ($ph = '9' . random_int(100000000, 999999999)), 'phone_norm' => $ph]);
    $ids[] = $cid;
    $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $first]);
    $old = fn (int $days, int $min = 0) => date('Y-m-d H:i:s', time() - $days * 86400 - $min * 60);
    $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'out', 'source' => 'whatsapp', 'body' => 'Please fill the form', 'received_at' => $old(5, 30), 'read_at' => $old(5, 30)]);
    $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'Sir one doubt', 'received_at' => $old(5, 3), 'read_at' => $old(4)]);
    $m2 = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'Is there any fee to pay for this job?', 'received_at' => $old(5, 2), 'read_at' => $old(4)]);
    $m3 = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'JOBS', 'received_at' => $old(3), 'read_at' => $old(3)]);
    $m4 = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'Thank you sir', 'received_at' => $old(2), 'read_at' => $old(2)]);
    $m5 = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp', 'body' => 'Very old question about salary', 'received_at' => $old(40), 'read_at' => $old(40)]);
    $sn = '95' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $w1 = $db->insert('whatsapp_inbox', ['kind' => 'text', 'from_number' => $sn, 'body' => 'We are a hospital in Chennai and need 5 nurses on contract', 'received_at' => $old(6)]);
    $w2 = $db->insert('whatsapp_inbox', ['kind' => 'text', 'from_number' => $sn, 'body' => 'fee', 'received_at' => $old(1)]);
    $before = $counts();

    echo "Picking the messages\n";
    $t = new T($app, $mock([
        ['action' => 'answer', 'topic' => 'other', 'reply' => 'Dear Ravi, Eshcol Global never charges job seekers, at any stage.', 'facts_used' => ['Do I have to pay anything?'], 'missing_fact' => '', 'why' => 'FAQ'],
        ['sender' => 'company', 'action' => 'answer', 'reply' => 'Thank you for writing. We provide contract staff. Please share your name, company and city, and our Director, Benjamin Basker, will get back to you.', 'facts_used' => ['Contract and temporary staff (staffing)'], 'enquiry' => 'Hospital, 5 nurses', 'why' => 'company'],
    ], $h));
    $run = $t->start(1);
    $rows = $db->all('SELECT * FROM answer_trials WHERE run_id = ?', [$run]);
    $src = fn (string $kind) => array_map('intval', array_column(array_filter($rows, fn ($r) => $r['kind'] === $kind), 'source_id'));
    $check('the last line of a burst is taken, not the first', in_array($m2, $src('candidate'), true) && count(array_filter($src('candidate'), fn ($i) => $i === $m2 - 1)) === 0);
    $check('a keyword-only message is left to the keyword reply', !in_array($m3, $src('candidate'), true));
    $check('older than 30 days is left out', !in_array($m5, $src('candidate'), true));
    $check('a stranger\'s long message is in, their short keyword is not', in_array($w1, $src('stranger'), true) && !in_array($w2, $src('stranger'), true));

    echo "\nReading them, sending nothing\n";
    // Only ours in this run, so the mock answers line up.
    $db->run('DELETE FROM answer_trials WHERE run_id = ? AND NOT ((kind = ? AND source_id IN (?, ?)) OR (kind = ? AND source_id = ?))', [$run, 'candidate', $m2, $m4, 'stranger', $w1]);
    $out = $t->process(10);
    $r2 = $db->one('SELECT * FROM answer_trials WHERE run_id = ? AND source_id = ? AND kind = ?', [$run, $m2, 'candidate']);
    $r4 = $db->one('SELECT * FROM answer_trials WHERE run_id = ? AND source_id = ? AND kind = ?', [$run, $m4, 'candidate']);
    $rw = $db->one('SELECT * FROM answer_trials WHERE run_id = ? AND source_id = ? AND kind = ?', [$run, $w1, 'stranger']);
    $check('all read, the run finished', $out !== '' && $db->col('SELECT finished_at FROM answer_trial_runs WHERE id = ?', [$run]) !== null, $out);
    $check('both of the candidate\'s lines read together, though already read by you', str_contains((string) $r2['their_text'], 'Sir one doubt') && str_contains((string) $r2['their_text'], 'fee to pay'));
    $check('…would answer, with the reply and the facts used', $r2['outcome'] === 'answered' && str_contains((string) $r2['reply'], 'never charges') && (string) $r2['facts_used'] !== '');
    $check('"Thank you sir": no reply, no Claude', $r4['outcome'] === 'no_reply' && count($h) === 2);
    $check('the stranger: a company, would answer', $rw['sender'] === 'company' && $rw['outcome'] === 'answered');
    $check('NOTHING sent, logged, emailed, marked or added', $sent === [] && $counts() === $before, json_encode([$before, $counts()]));
    $check('no message marked read by the trial', (string) $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$m2]) === $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$m2 - 1]));
    $check('the cost is kept', (float) $r2['cost_usd'] > 0);

    echo "\nMarking and the go-live bar\n";
    $s = $t->summary($run);
    $check('2 would-answers, none marked: bar not met', $s['answered'] === 2 && !$s['bar_met']);
    $t->mark((int) $r2['id'], 'right');
    $t->mark((int) $rw['id'], 'right');
    $s = $t->summary($run);
    $check('both right, no wrong fact: bar met', $s['bar_met'] && $s['right_share'] === 1.0);
    $t->mark((int) $rw['id'], 'wrong_fact', 'We do not supply nurses');
    $s = $t->summary($run);
    $check('one wrong fact: bar not met', !$s['bar_met'] && $s['wrong_fact'] === 1);
    $check('…the note is kept', $db->col('SELECT note FROM answer_trials WHERE id = ?', [$rw['id']]) === 'We do not supply nurses');
    $t->mark((int) $r2['id'], 'right');
    $check('the same mark again takes it off', $db->col('SELECT mark FROM answer_trials WHERE id = ?', [$r2['id']]) === null);
    $check('an unknown mark is refused', !$t->mark((int) $r2['id'], 'maybe'));
    $check('"Would answer" list shows the two', count($t->items($run, 'answered')) === 2 && count($t->items($run, 'left')) === 1);
} finally {
    W::$sender = null;
    $db->run('DELETE FROM answer_trials WHERE run_id > ?', [$startRun]);
    $db->run('DELETE FROM answer_trial_runs WHERE id > ?', [$startRun]);
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ?', [$startInbox]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
