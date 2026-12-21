<?php
/**
 * A9 (11 Dec 2026): simple candidate questions answered by Claude, on the same channel, signed by the Director, with
 * the LinkedIn line; "ok / thanks" needs no reply; anything else stays for Benjamin. Claude is a stand-in here.
 * LOCAL ONLY: throwaway "Zz Answers" records. Run: php tests/auto-answers-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoAnswers as A;
use Eshcol\Ats\Services\CandidateMessages;
use Eshcol\Ats\Services\Retention;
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
        'id' => 'msg_a', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 2000, 'output_tokens' => 150],
        'content' => [['type' => 'text', 'text' => json_encode($r)]],
    ])), $replies);
    $stack = HandlerStack::create(new MockHandler($responses));
    $history = [];
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
};

echo "Pure parts\n";
$check('no em dashes or markdown in a reply', A::clean("Dear Ravi, the pay is **₹21,500** \u{2014} gross.") === 'Dear Ravi, the pay is ₹21,500 ,  gross.' || !str_contains(A::clean("a \u{2014} b **c**"), "\u{2014}"));
$sig = A::waSignOff(['name' => 'Benjamin Basker', 'title' => 'Director']);
$check('WhatsApp sign-off: his name as Director and the LinkedIn line', str_contains($sig, 'Benjamin Basker, Director') && str_contains($sig, 'linkedin.com/company/eshcolglobal'), $sig);

$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$client = $db->insert('clients', ['name' => "Zz Answers Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Answers Trainee $tag", 'location' => 'Chennai', 'status' => 'open', 'ctc_max_lpa' => 3.5,
    'jd_text' => 'Trainee Technicians. Pay: Rs 21,500 a month gross. Day shift 8 am to 5 pm, six days a week.']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$ids = [];
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$person = function (string $name) use ($db, $tag, &$ids, $role, $first): int {
    $id = $db->insert('candidates', ['full_name' => "Zz Answers $name", 'first_name' => $name, 'email' => "zz.ans.$name.$tag@example.test", 'phone' => ($ph = '9' . random_int(100000000, 999999999)), 'phone_norm' => $ph]);
    $ids[] = $id;
    $db->insert('applications', ['candidate_id' => $id, 'role_id' => $role, 'stage_id' => $first]);
    return $id;
};
$msg = function (int $cid, string $body, string $source = 'email', int $minsAgo = 15) use ($db): array {
    $id = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => $source, 'from_email' => null, 'subject' => 'Question',
        'body' => $body, 'received_at' => date('Y-m-d H:i:s', time() - $minsAgo * 60)]);
    return $db->one('SELECT * FROM candidate_messages WHERE id = ?', [$id]);
};
$aa = fn (int $mid) => $db->one('SELECT * FROM auto_answers WHERE message_id = ?', [$mid]);
try {
    echo "\nWhat Claude is given\n";
    $asha = $person('Asha');
    $facts = (new A($app))->facts($db->one('SELECT * FROM candidates WHERE id = ?', [$asha]));
    $check('their position and the job description as advertised', str_contains($facts, "Zz Answers Trainee $tag in Chennai") && str_contains($facts, 'Rs 21,500 a month gross'));
    $check('their stage in plain words, never the label in quotes', str_contains($facts, 'in progress (where it stands: ') && !str_contains($facts, 'at the stage "'), $facts);
    // 21 Dec 2026 (Bharath): waiting for their details with no open form -> a fresh link, and the same link on the next message.
    preg_match('~\S+/q/[A-Za-z0-9_-]{20,}~', $facts, $l1);
    $check('waiting for their details, no open form: Claude is given a fresh link of their own', !empty($l1) && str_contains($facts, 'Whenever you mention the form, include this link'), $facts);
    preg_match('~\S+/q/[A-Za-z0-9_-]{20,}~', (new A($app))->facts($db->one('SELECT * FROM candidates WHERE id = ?', [$asha])), $l2);
    $check('the next message gets the same link, not another form', ($l1[0] ?? 'a') === ($l2[0] ?? 'b') && (int) $db->col('SELECT COUNT(*) FROM questionnaires WHERE candidate_id = ?', [$asha]) === 1);
    $tr = new A($app);
    $tr->trial = true;
    $db->run("UPDATE questionnaires SET status = 'expired' WHERE candidate_id = ?", [$asha]);
    $check('the trial never makes a form', !str_contains($tr->facts($db->one('SELECT * FROM candidates WHERE id = ?', [$asha])), '/q/') && (int) $db->col('SELECT COUNT(*) FROM questionnaires WHERE candidate_id = ?', [$asha]) === 1);
    $check('plain stage: with the client', A::plainStage('Submitted to client') === 'their profile is with the client now');
    $check('plain stage: waiting for details', str_contains(A::plainStage('Waiting for their details'), 'waiting for their details'));
    $check('plain stage: unknown label stays general', A::plainStage('Zz odd stage') === 'their application is being reviewed');
    $noApp = $db->insert('candidates', ['full_name' => 'Zz Answers NoApp', 'first_name' => 'NoApp', 'email' => "zz.ans.noapp.$tag@example.test"]);
    $ids[] = $noApp;
    $f2 = (new A($app))->facts($db->one('SELECT * FROM candidates WHERE id = ?', [$noApp]));
    $check('no position yet: their CV is on file (never "no application")', str_contains($f2, 'Their CV is on file with us') && !str_contains($f2, 'no application'), $f2);
    $check('the rules say we never reject and never quote a stage', (function () use ($app) {
        $sys = (new \ReflectionMethod(A::class, 'system'))->invoke(new A($app), 'whatsapp');
        return str_contains($sys, 'no candidate is rejected by us') && str_contains($sys, 'Never quote a stage name') && str_contains($sys, 'we share the full address with the interview time');
    })());
    $check('never the client\'s name or budget', !str_contains($facts, 'Zz Answers Client') && !str_contains($facts, '3.5'), $facts);

    echo "\nAnswered by email\n";
    $m = $msg($asha, 'What is the salary for this job?');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'salary', 'reply' => "Dear Asha,\n\nThe pay is Rs 21,500 a month gross.", 'facts_used' => ['Pay: Rs 21,500 a month gross. Day shift 8 am to 5 pm'], 'missing_fact' => '', 'why' => 'in the JD']], $hist)))->handle($m);
    $row = $aa((int) $m['id']);
    $check('answered', $out === 'answered' && $row['outcome'] === 'answered' && $row['topic'] === 'salary');
    $sent = $db->one("SELECT * FROM candidate_messages WHERE candidate_id = ? AND direction = 'out' ORDER BY id DESC LIMIT 1", [$asha]);
    $email = $db->one('SELECT * FROM email_queue WHERE id = ?', [(int) ($sent['email_id'] ?? 0)]);
    $check('sent as a reply email, quoting their question', $email && str_contains((string) $email['html'], 'The pay is Rs 21,500') && str_contains((string) $email['html'], 'What is the salary'));
    $check('…signed as Director, with Follow us on LinkedIn', $email && str_contains((string) $email['html'], 'Director') && str_contains((string) $email['html'], 'Follow us on LinkedIn'));
    $check('their message is marked read (off My day)', $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$m['id']]) !== null);
    $body = (string) ($hist[0]['request'] ?? null)?->getBody();
    $check('Claude saw the facts and the message as data', str_contains($body, 'FACTS YOU MAY USE') && str_contains($body, '<candidate_message>'));

    echo "\nAnswered on WhatsApp\n";
    $gita = $person('Gita');
    $mw = $msg($gita, 'What are the working hours?', 'whatsapp');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'timings', 'reply' => 'Gita, it is a day shift, 8 am to 5 pm, six days a week.', 'facts_used' => ['Pay: Rs 21,500 a month gross. Day shift 8 am to 5 pm'], 'missing_fact' => '', 'why' => 'in the JD']])))->handle($mw);
    $wa = $db->one("SELECT * FROM candidate_messages WHERE candidate_id = ? AND direction = 'out' AND source = 'whatsapp' ORDER BY id DESC LIMIT 1", [$gita]);
    // Locally WhatsApp sending is off: the answer can't go, so it stays for you, unread, with the reason.
    $check('a WhatsApp question is answered on WhatsApp, or left for you when it can\'t go', $out === 'for_you' && !$wa
        && str_contains((string) ($aa((int) $mw['id'])['why'] ?? ''), 'Could not send on WhatsApp')
        && $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$mw['id']]) === null);
    $check('…and the answer Claude wrote is kept for you to use', str_contains((string) ($aa((int) $mw['id'])['reply'] ?? ''), '8 am to 5 pm'));
    $src = (string) file_get_contents(dirname(__DIR__) . '/src/Services/AutoAnswers.php');
    $check('…sent through the WhatsApp chat (24-hour window), with the sign-off', str_contains($src, '(new WaChat($this->app))->send((int) $c[\'id\'], $owner, $reply . "\n\n" . self::waSignOff($u))'));

    echo "\nNo reply needed\n";
    $bala = $person('Bala');
    $m2 = $msg($bala, 'ok thanks');
    $check('"ok thanks": no reply, marked read', (new A($app, $mock([['action' => 'no_reply', 'topic' => 'thanks', 'reply' => '', 'why' => 'thanks']])))->handle($m2) === 'no_reply'
        && $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$m2['id']]) !== null
        && !$db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND direction = 'out'", [$bala]));

    echo "\nLeft for you\n";
    $chitra = $person('Chitra');
    $m3 = $msg($chitra, 'Can you make it 25,000? I have another offer.');
    $check('a money question stays for you, unread, nothing sent', (new A($app, $mock([['action' => 'for_you', 'topic' => 'salary', 'reply' => '', 'why' => 'negotiation']])))->handle($m3) === 'for_you'
        && $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$m3['id']]) === null
        && !$db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND direction = 'out'", [$chitra]));
    $m4 = $msg($chitra, 'Hello?');
    $check('"answer" with nothing written stays for you', (new A($app, $mock([['action' => 'answer', 'topic' => 'other', 'reply' => '  ', 'why' => 'x']])))->handle($m4) === 'for_you');

    echo "\nWhich messages wait\n";
    $deepa = $person('Deepa');
    $fresh = $msg($deepa, 'Where is the office?', 'email', 2);
    $w = array_column((new A($app))->waiting(50), 'id');
    $check('a message from 2 minutes ago waits (they may write more)', !in_array((int) $fresh['id'], $w, true));
    $esha = $person('Esha');
    $tap = $msg($esha, 'Tapped on WhatsApp: "Yes, I am interested"', 'whatsapp');
    $old = $msg($esha, 'Any update?', 'email', 80 * 60);
    $w = array_column((new A($app))->waiting(50), 'id');
    $check('button taps are not questions', !in_array((int) $tap['id'], $w, true));
    $check('a message older than 2 days is left for you', !in_array((int) $old['id'], $w, true));
    $check('one already handled is not asked again', !in_array((int) $m['id'], $w, true) && !in_array((int) $m3['id'], $w, true));
    $farah = $person('Farah');
    $p1 = $msg($farah, 'Hi sir', 'email', 20);
    $p2 = $msg($farah, 'What are the timings?', 'email', 15);
    $w = array_column((new A($app))->waiting(50), 'id');
    $check('lines written in a row are answered once, together', !in_array((int) $p1['id'], $w, true) && in_array((int) $p2['id'], $w, true));

    echo "\nSwitch and schedule\n";
    $check('on unless switched off (needs the Claude key)', A::SETTING === 'auto_answers' && str_contains((string) file_get_contents(dirname(__DIR__) . '/bin/cron.php'), "'auto_answers' =>"));
} finally {
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
