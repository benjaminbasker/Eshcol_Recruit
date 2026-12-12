<?php
/**
 * WhatsApp welcome message and keyword replies (12 Dec 2026, update 109): the approved wording, which message gets which
 * reply, strangers vs candidates (his choices), once a day, STOP wins, never to anyone silenced, TEAM pauses everything
 * automatic for 24 hours (Claude's answers too), the office-closed note, and where it all shows.
 * LOCAL ONLY: throwaway "ZZ" records. Run: php tests/wa-auto-reply-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\WaAutoReply as A;
use Eshcol\Ats\Services\WaInbox;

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

echo "The approved wording\n";
$all = ['WELCOME', 'JOBS', 'APPLIED', 'INTERVIEW', 'FEE', 'HIRE', 'STAFFING', 'PAYROLL', 'HR', 'TRAINING', 'RETENTION', 'PRICE', 'BROCHURE', 'PROPERTY', 'MANAGE', 'LEASE', 'BUYSELL', 'CONTACT', 'TEAM', 'REMOVE', 'STOP', 'CLOSED'];
$check('every keyword has its text', !array_filter($all, fn ($k) => A::text($k) === ''));
$check('every keyword in the list has a text', !array_filter(array_keys(A::KEYWORDS), fn ($k) => A::text($k) === ''));
$check('no em or en dashes anywhere', !array_filter($all, fn ($k) => preg_match('/[\x{2013}\x{2014}]/u', A::text($k))));
$check('no markdown double stars (WhatsApp bold is one star)', !array_filter($all, fn ($k) => str_contains(A::text($k), '**')));
$check('job-seeker replies carry the LinkedIn line', !array_filter(['WELCOME', 'JOBS', 'APPLIED', 'INTERVIEW', 'FEE'], fn ($k) => !str_contains(A::text($k), 'linkedin.com/company/eshcolglobal')));
$check('each fits one WhatsApp text (WABridge cuts at 1,000)', !array_filter($all, fn ($k) => mb_strlen(A::text($k)) > 1000));
$check('the welcome names the jobs page and the client words', str_contains(A::text('WELCOME'), 'eshcolglobal.com/jobs/') && str_contains(A::text('WELCOME'), '*HIRE*'));
$check('FEE says we never charge, with the company number', str_contains(A::text('FEE'), 'never charges job seekers') && str_contains(A::text('FEE'), '81228 12340'));
$check('button replies have their own text', A::text('BUTTON:yes, please call me') !== '' && str_contains(A::text("BUTTON:yes, i'm interested"), 'noted your interest'));

echo "Which reply (strangers: any listed word)\n";
$m = fn (string $t, string $kind = 'text') => A::match($t, $kind, false);
$check('"JOBS" and "jobs" and "Job." → JOBS', $m('JOBS') === 'JOBS' && $m('jobs') === 'JOBS' && $m('Job.') === 'JOBS');
$check('"I am looking for a job in Chennai" → JOBS', $m('I am looking for a job in Chennai') === 'JOBS');
$check('"I want to apply for the accountant position" → JOBS, not HIRE', $m('I want to apply for the accountant position') === 'JOBS');
$check('"We are hiring 3 accountants" → HIRE', $m('We are hiring 3 accountants') === 'HIRE');
$check('"we have an opening to fill" → HIRE (phrase before JOBS\'s "opening")', $m('we have an opening to fill') === 'HIRE');
$check('"Is this a real estate company?" → PROPERTY, not FEE\'s "real"', $m('Is this a real estate company?') === 'PROPERTY');
$check('"Do I have to pay any fee?" → FEE', $m('Do I have to pay any fee?') === 'FEE');
$check('"need manpower for our work site" → STAFFING ("work" only on its own)', $m('need manpower for our work site') === 'STAFFING');
$check('"work" on its own → JOBS', $m('Work') === 'JOBS');
$check('"Hi" / "hello sir" / "MENU" → WELCOME', $m('Hi') === 'WELCOME' && $m('hello sir') === 'WELCOME' && $m('MENU') === 'WELCOME');
$check('"Hi, I need a job" → JOBS (a greeting only counts on its own)', $m('Hi, I need a job') === 'JOBS');
$check('"STOP" → STOP, "please don\'t stop the process" → no STOP', $m('STOP') === 'STOP' && $m("please don't stop the process") !== 'STOP');
$check('"opt out" → STOP', $m('opt out') === 'STOP');
$check('"please delete my data" → REMOVE; "delete" inside a sentence → not REMOVE', $m('please delete my data') === 'REMOVE' && $m('I will delete the old file and send it') !== 'REMOVE');
$check('"Can I talk to someone" → TEAM', $m('Can I talk to someone') === 'TEAM');
$check('the tapped button text → its own reply', $m('Yes, please call me', 'button') === 'BUTTON:yes, please call me' && $m("Yes, I\u{2019}m interested", 'button') === "BUTTON:yes, i'm interested");
$check('an unknown button → nothing (never a keyword inside it)', $m('Some other button', 'button') === null);
$check('"BUYSELL", "MANAGE", "LEASE" → their own', $m('buysell') === 'BUYSELL' && $m('Manage') === 'MANAGE' && $m('LEASE') === 'LEASE');
$check('"Tell me about your payroll outsourcing" → PAYROLL', $m('Tell me about your payroll outsourcing') === 'PAYROLL');
$check('"ok thanks" → nothing', $m('ok thanks') === null);
$check('"interviewer" does not match "interview" (whole words)', $m('the interviewer was kind') === null);

echo "Which reply (candidates: only the whole message)\n";
$c = fn (string $t) => A::match($t, 'text', true);
$check('"FEE" → FEE, "team" → TEAM', $c('FEE') === 'FEE' && $c('team') === 'TEAM');
$check('"Any update on my interview?" → nothing (Claude\'s answers)', $c('Any update on my interview?') === null);
$check('"status" → APPLIED', $c('status') === 'APPLIED');

echo "Office hours (Monday to Saturday, 9 am to 6 pm)\n";
$check('Saturday 11 am open; Sunday 11 am closed', A::officeOpen(strtotime('2026-12-12 11:00')) && !A::officeOpen(strtotime('2026-12-13 11:00')));
$check('8:59 am and 6 pm closed; 5:59 pm open', !A::officeOpen(strtotime('2026-12-14 08:59')) && !A::officeOpen(strtotime('2026-12-14 18:00')) && A::officeOpen(strtotime('2026-12-14 17:59')));

// The webhook, end to end, with a fake sender.
$sent = [];
A::$sender = function (string $to, string $text) use (&$sent): ?string {
    $sent[] = ['to' => $to, 'text' => $text];
    return null;
};
$day = strtotime('today 11:00');
while ((int) date('N', $day) === 7) {
    $day -= 86400;
}
A::$now = $day;
$I = new WaInbox($app);
$tag = bin2hex(random_bytes(3));
$num = fn () => '97' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
$msg = fn (string $from, string $text, string $type = 'text') => json_encode(['entry' => [['changes' => [['value' => ['messages' => [
    $type === 'button' ? ['from' => '91' . $from, 'id' => 'wamid.zzar' . bin2hex(random_bytes(5)), 'type' => 'button', 'button' => ['text' => $text]]
        : ['from' => '91' . $from, 'id' => 'wamid.zzar' . bin2hex(random_bytes(5)), 'type' => 'text', 'text' => ['body' => $text]]]]]]]]]);
$start = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
$startAr = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM wa_auto_replies');
$cands = [];
$last = function () use (&$sent): string { return $sent ? (string) $sent[count($sent) - 1]['text'] : ''; };
$lastKw = function (string $n) use ($db): string { return (string) $db->col('SELECT keyword FROM wa_auto_replies WHERE from_number = ? ORDER BY id DESC LIMIT 1', [$n]); };
$rows = fn (string $n) => $db->all('SELECT * FROM wa_auto_replies WHERE from_number = ? ORDER BY id', [$n]);

try {
    echo "A stranger\n";
    $s1 = $num();
    $I->record($msg($s1, 'Good day, I saw your number'));
    $check('first message → the welcome, then the keyword in it (CONTACT, "number")', count($sent) === 2 && $sent[0]['text'] === A::text('WELCOME') && $last() === A::text('CONTACT') && $sent[0]['to'] === '91' . $s1);
    $I->record($msg($s1, 'I need a job please'));
    $check('then "I need a job please" → JOBS', count($sent) === 3 && $last() === A::text('JOBS'));
    $s0 = $num();
    $n0 = count($sent);
    $I->record($msg($s0, 'I need a job'));
    $check('a first message about a job → the welcome only (it has the jobs page)', count($sent) === $n0 + 1 && $last() === A::text('WELCOME'));
    $I->record($msg($s1, 'any job for freshers?'));
    $check('JOBS again the same day → nothing more', count($sent) === $n0 + 1);
    $I->record($msg($s1, 'ok'));
    $check('"ok" in office hours, not the first message → nothing', count($sent) === $n0 + 1);
    $check('both logged as sent, with their text', count($rows($s1)) === 3 && $rows($s1)[2]['keyword'] === 'JOBS' && $rows($s1)[2]['their_text'] === 'I need a job please');
    $check('marked on the inbox row', $db->col("SELECT handled FROM whatsapp_inbox WHERE from_number = ? AND body = 'I need a job please'", [$s1]) === 'auto_jobs');
    $others = array_values(array_filter($I->unknownSenders(30), fn ($o) => $o['number'] === $s1));
    $check('the WhatsApp page lists what Recruit sent them between their messages', $others && count(array_filter($others[0]['messages'], fn ($x) => !empty($x['auto']))) === 3 && $others[0]['count'] === 4);
    $check('and their own last message stays the summary', $others && array_values(array_filter($others[0]['messages'], fn ($x) => empty($x['auto'])))[0]['body'] === 'ok');

    echo "Retries and limits\n";
    $s2 = $num();
    $raw = $msg($s2, 'HIRE');
    $I->record($raw);
    $I->record($raw);
    $check('the same message posted twice → replied once (welcome, then HIRE)', array_column($rows($s2), 'keyword') === ['WELCOME', 'HIRE']);
    foreach (['STAFFING', 'PAYROLL', 'TRAINING', 'PROPERTY'] as $w) {
        $I->record($msg($s2, $w));
    }
    $check('at most ' . A::MAX_PER_DAY . ' replies a day to one number', count(array_filter($rows($s2), fn ($r) => $r['status'] === 'sent')) === A::MAX_PER_DAY);
    $enq = array_filter((new A($app))->clientEnquiries(7), fn ($q) => $q['from_number'] === $s2);
    $check('client words show as enquiries for My day', count($enq) >= 3 && in_array('HIRE', array_column($enq, 'keyword'), true));

    echo "Outside office hours\n";
    A::$now = strtotime(date('Y-m-d', $day) . ' 21:00');
    $s3 = $num();
    $I->record($msg($s3, 'Good evening'));
    $check('a first message after hours → the welcome (more useful than closed)', $last() === A::text('WELCOME') && $lastKw($s3) === 'WELCOME');
    $s4 = $num();
    $db->insert('whatsapp_inbox', ['kind' => 'text', 'from_number' => $s4, 'body' => 'earlier message', 'received_at' => date('Y-m-d H:i:s', $day - 5 * 86400)]);
    $I->record($msg($s4, 'Please reply soon'));
    $check('an unmatched message after hours, nothing sent today → the closed note', $lastKw($s4) === 'CLOSED' && $last() === A::text('CLOSED'));
    $I->record($msg($s4, 'Hello??'));
    $check('"Hello??" still gets the welcome (a greeting)', $lastKw($s4) === 'WELCOME');
    $n = count($sent);
    $I->record($msg($s4, 'still waiting'));
    $check('another unmatched one after hours → nothing (something went today)', count($sent) === $n);
    A::$now = $day;

    echo "STOP and TEAM\n";
    $s5 = $num();
    $I->record($msg($s5, 'stop'));
    $check('STOP from a stranger → the polite confirmation only', $last() === A::text('STOP') && count($rows($s5)) === 1);
    $I->record($msg($s5, 'TEAM'));
    $check('TEAM → its reply', $last() === A::text('TEAM'));
    $n = count($sent);
    $I->record($msg($s5, 'I need a job'));
    $check('after TEAM nothing automatic for 24 hours', count($sent) === $n && (new A($app))->paused($s5));
    A::$now = $day + 25 * 3600;
    $check('and after 24 hours it is over', !(new A($app))->paused($s5));
    A::$now = $day;

    echo "A candidate\n";
    $d1 = $num();
    $cid = $db->insert('candidates', ['full_name' => "Zz Autoreply $tag", 'email' => "zz.ar.$tag@example.test", 'phone' => '+91 ' . $d1, 'phone_norm' => $d1, 'source' => 'manual']);
    $cands[] = $cid;
    $n = count($sent);
    $I->record($msg($d1, 'Hi'));
    $check('"Hi" from a candidate → no welcome', count($sent) === $n);
    $I->record($msg($d1, 'Sir any update on my interview for the accounts role?'));
    $check('a longer question → nothing (left to Claude\'s answers), still unread', count($sent) === $n
        && $db->col("SELECT read_at FROM candidate_messages WHERE candidate_id = ? AND body LIKE 'Sir any update%'", [$cid]) === null);
    $I->record($msg($d1, 'FEE'));
    $check('"FEE" on its own → FEE', $last() === A::text('FEE') && count($sent) === $n + 1);
    $out = $db->one("SELECT * FROM candidate_messages WHERE candidate_id = ? AND direction = 'out' ORDER BY id DESC LIMIT 1", [$cid]);
    $check('the reply is in their conversation', $out && $out['body'] === A::text('FEE') && $out['source'] === 'whatsapp');
    $check('and their messages count as answered (Claude leaves them)', !$db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND direction = 'in' AND read_at IS NULL", [$cid]));
    $conv = (new \Eshcol\Ats\Services\WaChat($app))->conversation($cid);
    $autoItem = array_values(array_filter($conv, fn ($x) => $x['kind'] === 'auto'));
    $check('the chat shows it as an automatic reply, named', count($autoItem) === 1 && $autoItem[0]['by'] === 'FEE');
    $I->record($msg($d1, 'Yes, please call me', 'button'));
    $check('a button tap → its own short reply', $last() === A::text('BUTTON:yes, please call me'));
    $check('and the button still does what it did (noted: call them)', $db->col("SELECT handled FROM whatsapp_inbox WHERE from_number = ? AND kind = 'button' ORDER BY id DESC LIMIT 1", [$d1]) === 'call');

    echo "TEAM pauses Claude's answers for a candidate\n";
    $I->record($msg($d1, 'team'));
    $check('TEAM → its reply, and their message stays unread for you', $last() === A::text('TEAM')
        && $db->col("SELECT read_at FROM candidate_messages WHERE candidate_id = ? AND body = 'team'", [$cid]) === null);
    $db->run("UPDATE candidate_messages SET received_at = NOW() - INTERVAL 20 MINUTE WHERE candidate_id = ? AND body = 'team'", [$cid]);
    $mrow = $db->one("SELECT * FROM candidate_messages WHERE candidate_id = ? AND body = 'team'", [$cid]);
    $fake = new \Anthropic\Client(apiKey: 'zz-not-used');
    $res = (new \Eshcol\Ats\Services\AutoAnswers($app, $fake))->handle($mrow);
    $check('Claude\'s answers leave it for you ("asked to talk to a person")', $res === 'for_you'
        && str_contains((string) $db->col('SELECT why FROM auto_answers WHERE message_id = ?', [$mrow['id']]), 'TEAM'));

    echo "Never to anyone silenced; STOP always wins\n";
    $d2 = $num();
    $cid2 = $db->insert('candidates', ['full_name' => "Zz Autoreply2 $tag", 'email' => "zz.ar2.$tag@example.test", 'phone' => '+91 ' . $d2, 'phone_norm' => $d2, 'source' => 'manual', 'red_listed_at' => date('Y-m-d H:i:s')]);
    $cands[] = $cid2;
    $n = count($sent);
    $I->record($msg($d2, 'JOBS'));
    $check('red-listed → nothing', count($sent) === $n);
    $db->run('UPDATE candidates SET red_listed_at = NULL, do_not_contact = 1 WHERE id = ?', [$cid2]);
    $I->record($msg($d2, 'FEE'));
    $check('do not contact → nothing', count($sent) === $n);
    $db->run('UPDATE candidates SET do_not_contact = 0 WHERE id = ?', [$cid2]);
    $I->record($msg($d2, 'STOP'));
    $check('STOP → WhatsApp off, and the confirmation goes once', (int) $db->col('SELECT whatsapp_off FROM candidates WHERE id = ?', [$cid2]) === 1 && $last() === A::text('STOP') && count($sent) === $n + 1);
    $I->record($msg($d2, 'JOBS'));
    $check('then, with WhatsApp off → nothing', count($sent) === $n + 1);
    $I->record($msg($d2, 'stop'));
    $check('STOP again the same day → no second confirmation', count($sent) === $n + 1);

    echo "Removal by a candidate stays with their own link\n";
    $d3 = $num();
    $cid3 = $db->insert('candidates', ['full_name' => "Zz Autoreply3 $tag", 'email' => "zz.ar3.$tag@example.test", 'phone' => '+91 ' . $d3, 'phone_norm' => $d3, 'source' => 'manual']);
    $cands[] = $cid3;
    $n = count($sent);
    $I->record($msg($d3, 'remove my details'));
    $check('no REMOVE auto reply to a candidate (WaReplies answers with their link)', !array_filter(array_slice($sent, $n), fn ($s) => $s['text'] === A::text('REMOVE')));
    $s6 = $num();
    $I->record($msg($s6, 'please delete my data'));
    $check('a stranger asking → the REMOVE reply', $last() === A::text('REMOVE'));

    echo "Switched off\n";
    $db->run("INSERT INTO settings (k, v) VALUES ('wa_auto_reply', '0') ON DUPLICATE KEY UPDATE v = VALUES(v)");
    $n = count($sent);
    $s7 = $num();
    (new A($app))->handle($s7, null, 'text', 'JOBS');
    $check('with the setting off → nothing', count($sent) === $n && !A::enabled($app));
} finally {
    $db->run("INSERT INTO settings (k, v) VALUES ('wa_auto_reply', '1') ON DUPLICATE KEY UPDATE v = VALUES(v)");
    A::$sender = null;
    A::$now = null;
    $db->run('DELETE FROM wa_auto_replies WHERE id > ?', [$startAr]);
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ?', [$start]);
    foreach ($cands as $id) {
        $db->run('DELETE FROM auto_answers WHERE candidate_id = ?', [$id]);
        $db->run('DELETE FROM candidate_messages WHERE candidate_id = ?', [$id]);
        $db->run("DELETE FROM notes WHERE entity_type = 'candidate' AND entity_id = ?", [$id]);
        $db->run('DELETE FROM cv_requests WHERE candidate_id = ?', [$id]);
        $db->run('DELETE FROM candidates WHERE id = ?', [$id]);
    }
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
