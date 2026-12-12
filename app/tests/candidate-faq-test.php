<?php
/**
 * The Candidate FAQ (12 Dec 2026, Stage 2 of the WhatsApp answers plan): the agreed entries, Recruit's own search,
 * acknowledgements marked read without Claude, matching entries given to Claude, "leave for you" entries.
 * Claude is a stand-in here. LOCAL ONLY: throwaway "Zz Faq" records. Run: php tests/candidate-faq-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoAnswers as A;
use Eshcol\Ats\Services\CandidateFaq as Q;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\WaAutoReply;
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
        'id' => 'msg_q', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1500, 'output_tokens' => 150],
        'content' => [['type' => 'text', 'text' => json_encode($r)]],
    ])), $replies);
    $stack = HandlerStack::create(new MockHandler($responses));
    $history = [];
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
};

echo "No reply needed, no Claude\n";
foreach (['ok', 'Ok sir', 'OK thanks sir', 'Thank you so much', 'Done', 'done sir 🙏', '👍', '🙏🙏', 'Good morning sir', 'Hi', 'Noted.', 'tq', 'ok ok',
    'I am busy, will call you later', 'Auto reply: I am out of office'] as $t) {
    $check("\"$t\" is an acknowledgement", Q::isAcknowledgement($t));
}
foreach (['Form done, what next?', 'ok, what is the salary?', 'Hi, any update?', 'Done. When is the interview?', 'Is it work from home?', 'yes', 'Thanks, but I need more salary',
    'I am busy, will call you later. Can you tell me the office address?'] as $t) {
    $check("\"$t\" goes to Claude", !Q::isAcknowledgement($t));
}

echo "\nThe agreed FAQ\n";
$faq = new Q($app);
$all = $faq->entries();
$check('25 entries loaded', count($all) >= 25, (string) count($all));
$by = array_column($all, null, 'title');
$check('no fee, at any stage', str_contains($by['Do I have to pay anything?']['answer'] ?? '', 'never charges job seekers'));
$check('address only with a booked interview', str_contains($by['Office address, walking in']['answer'] ?? '', 'only with a booked interview'));
$check('CVs welcome on WhatsApp', str_contains($by['How do I apply? Can I send my CV here?']['answer'] ?? '', 'here on WhatsApp as a PDF or Word file'));
$check('after the form: "as soon as possible", no time promise', str_contains($by['I filled the form. What next?']['answer'] ?? '', 'as soon as possible'));
$check('CV and photo ID only as good practice', str_contains($by['What to bring, how to prepare']['answer'] ?? '', 'as a good practice'));
$check('"got another job" left for you', ($by['Not interested, got another job']['action'] ?? '') === 'for_you');
$check('salary negotiation, offers, documents, number changes, rescheduling left for you',
    count(array_filter($all, fn ($e) => $e['action'] === 'for_you')) >= 6);
$check('no em dash in any answer', !array_filter($all, fn ($e) => str_contains($e['answer'] . $e['title'], "\u{2014}")));

echo "\nRecruit's own search\n";
$t = fn (string $msg) => array_column(Q::best($msg, $all), 'title');
$check('"Do I need to pay any registration fee?" finds the fee entry first', ($t('Do I need to pay any registration fee?')[0] ?? '') === 'Do I have to pay anything?', implode(' / ', $t('Do I need to pay any registration fee?')));
$check('"can I send resume here" finds how to apply', in_array('How do I apply? Can I send my CV here?', $t('Sir can I send resume here'), true));
$check('"velai iruka" (Tanglish) finds openings', in_array('What openings do you have?', $t('velai iruka sir'), true));
$check('"I want to reschedule my interview" finds rescheduling', in_array('Changing an interview time', $t('I want to reschedule my interview'), true));
$check('"can\'t attend" matches "cant attend"', in_array('Changing an interview time', $t("I can't attend tomorrow"), true));
$check('at most 4 entries', count(Q::best('job vacancy fee interview offer letter documents remove salary hike linkedin tamil', $all)) <= 4);
$check('a message about nothing in the FAQ finds nothing', $t('My cousin is getting married on Sunday') === []);
$check('"pan" does not fire inside "company"', !in_array('Documents and background check', $t('which company is this'), true));

$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$client = $db->insert('clients', ['name' => "Zz Faq Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Faq Analyst $tag", 'location' => 'Chennai', 'status' => 'open', 'jd_text' => 'Analyst. Day shift.']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$ids = [];
try {
    $cid = $db->insert('candidates', ['full_name' => 'Zz Faq Mala', 'first_name' => 'Mala', 'email' => "zz.faq.$tag@example.test", 'phone' => ($ph = '9' . random_int(100000000, 999999999)), 'phone_norm' => $ph]);
    $ids[] = $cid;
    $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $first]);
    $m = function (string $body) use ($db, $cid): array {
        $id = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'email', 'subject' => 'Q', 'body' => $body, 'received_at' => date('Y-m-d H:i:s', time() - 900)]);
        return $db->one('SELECT * FROM candidate_messages WHERE id = ?', [$id]);
    };

    echo "\nIn Claude's answers\n";
    $q1 = $m('Thank you sir 🙏');
    $out = (new A($app, $mock([], $h0)))->handle($q1);
    $row = $db->one('SELECT * FROM auto_answers WHERE message_id = ?', [$q1['id']]);
    $check('"Thank you sir": no reply, marked read, Claude never asked, no cost', $out === 'no_reply' && $h0 === [] && (float) $row['cost_usd'] === 0.0
        && $db->col('SELECT read_at FROM candidate_messages WHERE id = ?', [$q1['id']]) !== null);
    $q2 = $m('Do I have to pay any fee for this job?');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'other', 'reply' => 'Dear Mala, Eshcol Global never charges job seekers, at any stage.',
        'facts_used' => ['Do I have to pay anything?'], 'missing_fact' => '', 'why' => 'FAQ']], $h1)))->handle($q2);
    $req = (string) ($h1[0]['request'] ?? null)?->getBody();
    $check('the matching FAQ entry is given to Claude', str_contains($req, "ESHCOL'S ANSWERS TO COMMON QUESTIONS") && str_contains($req, 'never charges job seekers'));
    $check('…only the few that match, not the whole FAQ', !str_contains($req, 'Following Eshcol for new jobs') && !str_contains($req, 'Changed number or email'));
    $check('answered, and which entries it had is kept', $out === 'answered' && (string) $db->col('SELECT kb_used FROM auto_answers WHERE message_id = ?', [$q2['id']]) !== '');
    $q3 = $m('Can I reschedule my interview to Monday?');
    (new A($app, $mock([['action' => 'for_you', 'topic' => 'interview', 'reply' => '', 'facts_used' => [], 'missing_fact' => '', 'why' => 'FAQ says leave for you']], $h2)))->handle($q3);
    $req = (string) ($h2[0]['request'] ?? null)?->getBody();
    $check('a "leave for you" entry reaches Claude marked so', str_contains($req, 'Changing an interview time [LEAVE FOR THE DIRECTOR]'));
    $check('Claude is told what the mark means', str_contains($req, 'means: choose \"for_you\"') || str_contains($req, 'means: choose \\"for_you\\"') || str_contains($req, 'for that kind of question'));

    echo "\nEditing and thumbs\n";
    $new = $faq->save(null, ['title' => 'Zz test entry', 'asked_as' => 'zzqq', 'answer' => "A \u{2014} B", 'action' => 'answer', 'active' => '1'], 1);
    $check('a new entry is saved, without em dashes', $new > 0 && !str_contains((string) $db->col('SELECT answer FROM kb_entries WHERE id = ?', [$new]), "\u{2014}"));
    $faq->save($new, ['title' => 'Zz test entry', 'asked_as' => 'zzqq', 'answer' => 'B', 'action' => 'for_you'], 1);
    $check('…changed to "leave for you" and out of use', ($r = $db->one('SELECT * FROM kb_entries WHERE id = ?', [$new])) && $r['action'] === 'for_you' && (int) $r['active'] === 0);
    $check('…an entry out of use is never matched', !in_array('Zz test entry', array_column($faq->match('zzqq'), 'title'), true));
    $db->run('DELETE FROM kb_entries WHERE id = ?', [$new]);
    $check('thumbs are kept on each answer', (bool) $db->col("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'auto_answers' AND column_name = 'rating'"));

    echo "\nJOBS keyword reply\n";
    $jobs = (string) (new ReflectionMethod(WaAutoReply::class, 'text'))->invoke(null, 'JOBS');
    $check('says CVs can be sent here on WhatsApp', str_contains($jobs, 'send your CV here as a PDF or Word file') && !str_contains($jobs, "can't take CVs"), $jobs);
} finally {
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM email_queue WHERE to_email LIKE ?', ["zz.faq.$tag%"]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
