<?php
/**
 * Numbers not in Recruit (12 Dec 2026, Stage 3 of the WhatsApp answers plan): Claude places the sender, answers job
 * seekers from the FAQ and companies from the services write-up, company enquiries to My day and by email, suppliers
 * left alone, the FEE misfire. Claude and WhatsApp are stand-ins. LOCAL ONLY. Run: php tests/stranger-answers-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\StrangerAnswers as S;
use Eshcol\Ats\Services\WaAutoReply as W;
use Eshcol\Ats\Services\WaInbox;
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
        'id' => 'msg_s', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 120],
        'content' => [['type' => 'text', 'text' => json_encode($r)]],
    ])), $replies);
    $stack = HandlerStack::create(new MockHandler($responses));
    $history = [];
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
};
$sent = [];
W::$sender = function (string $to, string $text) use (&$sent): ?string {
    $sent[] = [$to, $text];
    return null;
};
S::$forceEnabled = true;
$num = fn () => '96' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
$start = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
$startMail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
// A message as the webhook stores it, 15 minutes old (Recruit waits 10 for the rest of their lines).
$in = function (string $from, string $body, int $ago = 900) use ($db): array {
    $id = $db->insert('whatsapp_inbox', ['kind' => 'text', 'from_number' => $from, 'body' => $body, 'received_at' => date('Y-m-d H:i:s', time() - $ago)]);
    return $db->one('SELECT * FROM whatsapp_inbox WHERE id = ?', [$id]);
};
$ans = fn (string $sender, string $action, string $reply, array $used = [], string $enquiry = '', string $why = 'test')
    => ['sender' => $sender, 'action' => $action, 'reply' => $reply, 'facts_used' => $used, 'enquiry' => $enquiry, 'why' => $why];

try {
    echo "The services write-up\n";
    $serv = (new Eshcol\Ats\Services\CandidateFaq($app))->entries('services');
    $check('13 services entries, from the approved keyword replies', count($serv) === 13, (string) count($serv));
    $check('the price entry says never quote a price', str_contains(implode(' ', array_column($serv, 'answer')), 'Never quote a fee, rate or price'));
    $check('no LinkedIn line or WhatsApp stars in them', !array_filter($serv, fn ($e) => str_contains($e['answer'], 'linkedin.com') || str_contains($e['answer'], '*')));

    echo "\nThe FEE misfire\n";
    $check('"Payment link shared over your mail" from a stranger → no keyword inside it', W::match('Payment link shared over your mail', 'text', W::words('Payment link shared over your mail') >= W::LONG_WORDS) === null);
    $check('"fee?" on its own → still FEE', W::match('fee?') === 'FEE');
    $check('"any registration fee" (3 words) → still FEE', W::match('any registration fee') === 'FEE');
    $check('words are counted without punctuation', W::words("Hi, I'm looking for a job!!") === 6 && W::words('👍') === 0);
    $s0 = $num();
    $w0 = $in($s0, 'Payment link shared over your mail', 60);
    (new W($app))->handle($s0, null, 'text', 'Payment link shared over your mail', (int) $w0['id']);
    $check('…so it gets the welcome only, not the FEE reply', !$db->col("SELECT 1 FROM wa_auto_replies WHERE from_number = ? AND keyword = 'FEE'", [$s0])
        && $db->col("SELECT 1 FROM wa_auto_replies WHERE from_number = ? AND keyword = 'WELCOME'", [$s0]));

    echo "\nWho wrote, and what Claude does\n";
    // A supplier: nothing sent, left for him, not on My day.
    $db->run('UPDATE whatsapp_inbox SET received_at = NOW() - INTERVAL 15 MINUTE WHERE id = ?', [$w0['id']]);
    $n = count($sent);
    $out = (new S($app, $mock([$ans('supplier', 'for_you', '', [], '', 'A payment notice from a vendor')])))->handle($db->one('SELECT * FROM whatsapp_inbox WHERE id = ?', [$w0['id']]));
    $r = $db->one('SELECT * FROM stranger_answers WHERE inbox_id = ?', [$w0['id']]);
    $check('a supplier → left for you, nothing sent', $out === 'for_you' && $r['sender'] === 'supplier' && count($sent) === $n);
    $check('…not a company enquiry, no email', !(new S($app))->enquiries() || !in_array($s0, array_column((new S($app))->enquiries(), 'from_number'), true));

    // A job seeker: answered from the FAQ.
    $s1 = $num();
    $w1 = $in($s1, 'Sir I am looking for a job in accounts, how to apply?');
    $out = (new S($app, $mock([$ans('job_seeker', 'answer', 'Hello. Our openings are at https://www.eshcolglobal.com/jobs/ and you can send your CV here as a PDF.', ['How do I apply? Can I send my CV here?'])], $h1)))->handle($w1);
    $req = (string) ($h1[0]['request'] ?? null)?->getBody();
    $check('a job seeker → answered', $out === 'answered' && count($sent) === $n + 1);
    $check('…the job-seeker FAQ entry was given to Claude', str_contains($req, 'FOR JOB SEEKERS') && str_contains($req, 'How do I apply'));
    $check('…signed, with the LinkedIn line', str_contains(end($sent)[1], 'Regards,') && str_contains(end($sent)[1], 'linkedin.com/company/eshcolglobal'));
    $check('…logged with the auto replies (counts towards 4 a day)', (bool) $db->col("SELECT 1 FROM wa_auto_replies WHERE from_number = ? AND keyword = 'CLAUDE' AND status = 'sent'", [$s1]));
    $check('…the inbox row marked', $db->col('SELECT handled FROM whatsapp_inbox WHERE id = ?', [$w1['id']]) === 'claude_answer');
    $check('…and not waiting any more', !in_array((int) $w1['id'], array_map('intval', array_column((new S($app))->waiting(50), 'id')), true));

    // A company: answered, on My day, emailed once.
    $s2 = $num();
    $w2a = $in($s2, 'Hello, we are a manufacturing company in Sriperumbudur', 1000);
    $w2 = $in($s2, 'We need 20 machine operators on contract, what are your charges?');
    $out = (new S($app, $mock([$ans('company', 'answer', 'Thank you for writing to Eshcol Global. We provide contract staff on our payroll. Please share your name, company and city, and our Director, Benjamin Basker, will get back to you.',
        ['Contract and temporary staff (staffing)'], 'Manufacturing company, Sriperumbudur: 20 machine operators on contract')], $h2)))->handle($w2);
    $req = (string) ($h2[0]['request'] ?? null)?->getBody();
    $check('a company → answered', $out === 'answered');
    $check('…both their lines read together', str_contains($req, 'manufacturing company in Sriperumbudur') && str_contains($req, '20 machine operators'));
    $check('…the services entries were given to Claude', str_contains($req, 'FOR COMPANIES AND PROPERTY OWNERS') && str_contains($req, 'Contract and temporary staff'));
    $check('…on My day', in_array($s2, array_column((new S($app))->enquiries(), 'from_number'), true));
    $mail = $db->one('SELECT * FROM email_queue WHERE id > ? AND kind = ? ORDER BY id DESC LIMIT 1', [$startMail, 'enquiry']);
    $check('…emailed to you, with what they need and our reply', $mail && str_contains((string) $mail['subject'], 'WhatsApp enquiry from +91') && str_contains((string) $mail['text'], '20 machine operators') && str_contains((string) $mail['text'], 'Recruit replied'));
    $w2b = $in($s2, 'Please reply soon, it is urgent for us this week');
    (new S($app, $mock([$ans('company', 'for_you', '', [], 'Same company, urgent')])))->handle($w2b);
    $check('…a second message the same day: no second email', (int) $db->col('SELECT COUNT(*) FROM email_queue WHERE id > ? AND kind = ?', [$startMail, 'enquiry']) === 1);
    $id2 = (int) $db->col('SELECT id FROM stranger_answers WHERE inbox_id = ?', [$w2['id']]);
    $db->run('UPDATE stranger_answers SET followed_up_at = NOW() WHERE from_number = ?', [$s2]);
    $check('…marked followed up: off My day', !in_array($s2, array_column((new S($app))->enquiries(), 'from_number'), true) && $id2 > 0);

    echo "\nThe checks\n";
    $s3 = $num();
    $w3 = $in($s3, 'What is your fee for hiring one accountant for us?');
    $n = count($sent);
    $out = (new S($app, $mock([$ans('company', 'answer', 'Our fee is 8.33% of the annual salary.', ['Prices, quotes and proposals'], 'Hiring one accountant')])))->handle($w3);
    $r = $db->one('SELECT * FROM stranger_answers WHERE inbox_id = ?', [$w3['id']]);
    $check('a price to a company is never sent', $out === 'for_you' && count($sent) === $n && (string) $r['stopped_by'] !== '', (string) $r['stopped_by']);
    $s4 = $num();
    $w4 = $in($s4, 'Is there any job for freshers in Coimbatore right now?');
    $out = (new S($app, $mock([$ans('job_seeker', 'answer', 'Yes, we have an opening in Coimbatore paying 25,000 a month.', ['What openings do you have?'])])))->handle($w4);
    $check('a number not in the entries is never sent', $out === 'for_you' && count($sent) === $n);
    $s5 = $num();
    $w5 = $in($s5, 'ok thank you sir 🙏');
    $out = (new S($app, $mock([], $h5)))->handle($w5);
    $check('"ok thank you sir": no reply, no Claude', $out === 'no_reply' && $h5 === [] && $db->col('SELECT sender FROM stranger_answers WHERE inbox_id = ?', [$w5['id']]) === 'ack');
    $s6 = $num();
    $db->insert('wa_auto_replies', ['from_number' => $s6, 'keyword' => 'TEAM', 'status' => 'sent', 'their_text' => 'talk']);
    $w6 = $in($s6, 'I want to talk to someone about my salary');
    $out = (new S($app, $mock([], $h6)))->handle($w6);
    $check('after TEAM: left for you, no Claude', $out === 'for_you' && $h6 === []);
    $s7 = $num();
    $w7 = $in($s7, 'Please tell me about the walk in drive tomorrow', 120);
    $check('a message under 10 minutes old waits', !in_array((int) $w7['id'], array_map('intval', array_column((new S($app))->waiting(200), 'id')), true));
    $s8 = $num();
    $w8 = $in($s8, 'Do you have any data entry openings in Chennai?');
    $db->insert('whatsapp_inbox', ['kind' => 'echo', 'from_number' => $s8, 'body' => 'Yes, please send your CV']);
    $check('answered by you from the phone: not read by Claude', !in_array((int) $w8['id'], array_map('intval', array_column((new S($app))->waiting(200), 'id')), true));
    $s9 = $num();
    $w9 = $in($s9, 'I am interested in this job please');
    $db->insert('wa_auto_replies', ['from_number' => $s9, 'inbox_id' => $w9['id'], 'keyword' => 'JOBS', 'status' => 'sent', 'their_text' => 'x']);
    $check('settled by a keyword reply: not read by Claude', !in_array((int) $w9['id'], array_map('intval', array_column((new S($app))->waiting(200), 'id')), true));

    echo "\nSettings\n";
    S::$forceEnabled = null;
    $db->run("INSERT INTO settings (k, v) VALUES ('stranger_answers', '0') ON DUPLICATE KEY UPDATE v = VALUES(v)");
    $check('switched off in Settings → off', !S::enabled($app));
    $check('…and then a long message gets its keyword reply as before', W::match('Payment link shared over your mail', 'text', W::words('Payment link shared over your mail') >= W::LONG_WORDS && S::enabled($app)) === 'FEE');
} finally {
    $db->run("INSERT INTO settings (k, v) VALUES ('stranger_answers', '1') ON DUPLICATE KEY UPDATE v = VALUES(v)");
    W::$sender = null;
    S::$forceEnabled = null;
    $db->run('DELETE FROM stranger_answers WHERE inbox_id > ?', [$start]);
    $db->run("DELETE FROM wa_auto_replies WHERE from_number LIKE '96%' AND (inbox_id > ? OR inbox_id IS NULL) AND created_at > NOW() - INTERVAL 1 HOUR", [$start]);
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ?', [$start]);
    $db->run('DELETE FROM email_queue WHERE id > ? AND kind = ?', [$startMail, 'enquiry']);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
