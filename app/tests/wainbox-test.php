<?php
/**
 * The WABridge webhook (update 083, 28 Nov 2026): the secret address, Meta-shaped and flat payloads, matching a
 * reply to a candidate by mobile, STOP turning WhatsApp off, delivery reports, and anything unreadable still kept.
 * LOCAL ONLY: throwaway "ZZ" records. Run: php tests/wainbox-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Migrator;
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
$tag = bin2hex(random_bytes(3));
$digits = '98' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
$cand = $db->insert('candidates', ['full_name' => "Zz Wainbox $tag", 'email' => "zz.wainbox.$tag@example.test", 'phone' => '+91 ' . $digits, 'phone_norm' => $digits, 'source' => 'manual']);
$qid = $db->insert('whatsapp_queue', ['candidate_id' => $cand, 'to_number' => '91' . $digits, 'template' => 'call_request', 'status' => 'sent', 'message_id' => "zzmsg$tag"]);
$I = new WaInbox($app);
$start = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
$rows = fn () => $db->all('SELECT * FROM whatsapp_inbox WHERE id > ? ORDER BY id', [$start]);

try {
    echo "The address\n";
    $url = $I->webhookUrl();
    $tok = substr($url, strrpos($url, '/') + 1);
    $check('ends in a long secret', strlen($tok) >= 32 && str_contains($url, '/hooks/wabridge/'));
    $check('the same secret each time', $I->webhookUrl() === $url);
    $check('the right secret is accepted', $I->validToken($tok));
    $check('a wrong or short one is refused', !$I->validToken($tok . 'x') && !$I->validToken('') && !$I->validToken('abc'));

    echo "Meta-shaped reply (button tap)\n";
    $I->record(json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '91' . $digits, 'id' => 'wamid.zz1', 'type' => 'button', 'button' => ['text' => 'Yes, please call me']]]]]]]]]));
    $r = $rows();
    $check('stored as a button tap from the candidate', count($r) === 1 && $r[0]['kind'] === 'button' && $r[0]['body'] === 'Yes, please call me' && (int) $r[0]['candidate_id'] === $cand);
    $check('with the raw payload kept', str_contains((string) $r[0]['payload'], 'wamid.zz1'));

    echo "Flat reply\n";
    $I->record(json_encode(['data' => ['mobile' => $digits, 'message' => 'I will be there']]));
    $r = $rows();
    $check('stored as text, matched by the last 10 digits', end($r)['kind'] === 'text' && end($r)['body'] === 'I will be there' && (int) end($r)['candidate_id'] === $cand);

    echo "Delivery report\n";
    $I->record(json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => "zzmsg$tag", 'status' => 'read', 'recipient_id' => '91' . $digits]]]]]]]]));
    $check('updates the sent message', $db->col('SELECT dlr_status FROM whatsapp_queue WHERE id = ?', [$qid]) === 'read');
    $check('and stays out of the replies list', !array_filter($I->recent(50), fn ($x) => $x['kind'] === 'status' && (int) $x['candidate_id'] === $cand));
    $I->record(json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => "zzmsg$tag", 'status' => 'failed', 'recipient_id' => '91' . $digits,
        'errors' => [['code' => 131049, 'title' => 'This message was not delivered to maintain healthy ecosystem engagement.']]]]]]]]]]));
    $q = $db->one('SELECT dlr_status, last_error FROM whatsapp_queue WHERE id = ?', [$qid]);
    $check('a failure keeps Meta\'s reason ("Error 131049: ...")', $q['dlr_status'] === 'failed' && str_starts_with((string) $q['last_error'], 'Error 131049: This message was not delivered'));
    $sum = (new \Eshcol\Ats\Services\WaBridge($app))->deliverySummary(30);
    $check('the 30-day summary counts it, with the reason', in_array('failed', array_column($sum['results'], 'result'), true) && array_filter($sum['reasons'], fn ($r) => str_starts_with((string) $r['reason'], 'Error 131049')));

    echo "WABridge's own shape (their sample, 30 Nov 2026: one entry, no \"entry\" list, their message_id alongside)\n";
    $db->run("UPDATE whatsapp_queue SET dlr_status = NULL, message_id = ? WHERE id = ?", ["8624$tag", $qid]);
    $before = count($rows());
    $I->record(json_encode(['id' => '774236845050302', 'changes' => [['value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '918122812340', 'phone_number_id' => '1'],
        'statuses' => [['id' => 'wamid.HBgzz==', 'status' => 'delivered', 'timestamp' => 1796016687286]]], 'field' => 'messages']], 'message_id' => "8624$tag"]));
    $r = $rows();
    $check('read as a delivery report, not "unknown"', count($r) === $before + 1 && end($r)['kind'] === 'status' && end($r)['body'] === 'delivered');
    $check('matched to our sent message by WABridge\'s id', $db->col('SELECT dlr_status FROM whatsapp_queue WHERE id = ?', [$qid]) === 'delivered');
    $I->record(json_encode(['id' => '774236845050302', 'changes' => [['value' => ['messaging_product' => 'whatsapp',
        'messages' => [['from' => '91' . $digits, 'id' => 'wamid.zz2', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'b1', 'title' => 'Yes, I will attend']]]]], 'field' => 'messages']]]));
    $r = $rows();
    $check('a button tap in their shape is read, from the candidate', end($r)['kind'] === 'button' && end($r)['body'] === 'Yes, I will attend' && (int) end($r)['candidate_id'] === $cand);
    $I->record(json_encode(['id' => '774236845050302', 'changes' => [['value' => ['messages' => [['from' => '91' . $digits, 'id' => 'wamid.zz3', 'type' => 'text', 'text' => ['body' => 'Thank you sir']]]], 'field' => 'messages']]]));
    $r = $rows();
    $check('and a typed reply too', end($r)['kind'] === 'text' && end($r)['body'] === 'Thank you sir');

    echo "The job files link (30 Nov 2026)\n";
    $J = new \Eshcol\Ats\Services\JobFiles($app);
    $tk = $J->token(1);
    $check('a link per position, long enough for the router, that can\'t be guessed for another', strlen($tk) >= 20 && $J->token(2) !== $tk && preg_match('/^[A-Za-z0-9_-]{20,64}$/', $tk)
        && $J->role('j1x' . str_repeat('0', 18)) === null && $J->role('nonsense') === null);

    echo "What a reply does (30 Nov 2026)\n";
    $wshape = fn (array $m) => json_encode(['id' => '1', 'changes' => [['value' => ['messages' => [$m + ['from' => '91' . $digits]]], 'field' => 'messages']]]);
    $msgs = fn () => $db->all("SELECT * FROM candidate_messages WHERE candidate_id = ? AND source = 'whatsapp' ORDER BY id", [$cand]);
    $before = count($msgs());
    $check('the typed reply above went into their conversation (My day, Messages)', $before >= 1 && in_array('Thank you sir', array_column($msgs(), 'body'), true));
    $I->record($wshape(['id' => "wamid.call$tag", 'type' => 'button', 'button' => ['text' => 'Yes, please call me']]));
    $check('"Yes, please call me": in the conversation, and a note to call', count($mm1 = $msgs()) === $before + 1 && str_contains($mm1[array_key_last($mm1)]['body'], 'Yes, please call me')
        && (bool) $db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE 'Asked on WhatsApp to be called%'", [$cand]));
    $I->record($wshape(['id' => "wamid.call$tag", 'type' => 'button', 'button' => ['text' => 'Yes, please call me']]));
    $check('the same tap posted twice is acted on once', count($msgs()) === $before + 1);
    $cl = $db->insert('clients', ['name' => "Zz Wainbox Client $tag"]);
    $role = $db->insert('roles', ['client_id' => $cl, 'title' => "Zz Wainbox Role $tag", 'status' => 'open']);
    $appRow = $db->insert('applications', ['candidate_id' => $cand, 'role_id' => $role, 'stage_id' => (int) $db->col('SELECT MIN(id) FROM stages')]);
    $iv = $db->insert('interviews', ['application_id' => $appRow, 'status' => 'booked', 'starts_at' => date('Y-m-d H:i:s', strtotime('+2 days'))]);
    $I->record($wshape(['id' => "wamid.att$tag", 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'x', 'title' => 'Yes, I will attend']]]));
    $check('"Yes, I will attend": their booked interview is marked confirmed by them', $db->col('SELECT candidate_confirmed_at FROM interviews WHERE id = ?', [$iv]) !== null
        && (bool) $db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE 'Confirmed on WhatsApp they will attend%'", [$cand]));
    $sent = [];
    \Eshcol\Ats\Services\WaReplies::$sender = function (string $to, string $text) use (&$sent): ?string {
        $sent[] = [$to, $text];
        return null;
    };
    $I->record($wshape(['id' => "wamid.rm$tag", 'type' => 'text', 'text' => ['body' => 'Please remove my details']]));
    $link = $sent[0][1] ?? '';
    $check('"remove my details": their own Remove my details link goes straight back on WhatsApp', count($sent) === 1 && $sent[0][0] === '91' . $digits && preg_match('#/u/[A-Za-z0-9_-]{20,64}/remove#', $link));
    preg_match('#/u/([A-Za-z0-9_-]{20,64})/remove#', $link, $mm);
    $check('the link works (a request only for the link, never emailed by the campaign)', ($mm[1] ?? '') !== '' && (new \Eshcol\Ats\Services\CvRequests($app))->byToken($mm[1]) !== null
        && $db->col("SELECT next_at FROM cv_requests WHERE candidate_id = ? ORDER BY id DESC LIMIT 1", [$cand]) === null);
    $check('nobody is deleted from the message itself', (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$cand]));
    $check('and the inbox row says what was done', $db->col("SELECT handled FROM whatsapp_inbox WHERE message_id = ?", ["wamid.rm$tag"]) === 'removal_link_sent');
    \Eshcol\Ats\Services\WaReplies::$sender = function () { return 'Invalid auth key'; };
    $I->record($wshape(['id' => "wamid.rm2$tag", 'type' => 'text', 'text' => ['body' => 'delete my data']]));
    $check('if the link can\'t go, a note says so for you to send it', (bool) $db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE '%could not be sent on WhatsApp%'", [$cand]));
    \Eshcol\Ats\Services\WaReplies::$sender = null;
    $db->run('DELETE FROM interviews WHERE id = ?', [$iv]);
    $db->run('DELETE FROM roles WHERE id = ?', [$role]);
    $db->run('DELETE FROM clients WHERE id = ?', [$cl]);

    echo "Your reply from the phone, and the two inboxes (1 Dec 2026)\n";
    $CM = new \Eshcol\Ats\Services\CandidateMessages($app);
    $check('their WhatsApp is in the WhatsApp inbox, not the Email inbox', (bool) array_filter($CM->inbox(500, 'whatsapp'), fn ($r) => (int) $r['candidate_id'] === $cand)
        && !array_filter($CM->inbox(500, 'email'), fn ($r) => (int) $r['candidate_id'] === $cand && $r['source'] === 'whatsapp'));
    $db->run("UPDATE candidate_messages SET read_at = NULL WHERE candidate_id = ? AND source = 'whatsapp' AND direction = 'in'", [$cand]);
    $I->record(json_encode(['id' => '1', 'changes' => [['value' => ['metadata' => ['display_phone_number' => '918122812340'],
        'message_echoes' => [['from' => '918122812340', 'to' => '91' . $digits, 'id' => "wamid.echo$tag", 'type' => 'text', 'text' => ['body' => 'Sure, I will call you at 4']]]], 'field' => 'smb_message_echoes']]]));
    $echo = $db->one("SELECT * FROM candidate_messages WHERE candidate_id = ? AND source = 'whatsapp' AND direction = 'out' ORDER BY id DESC LIMIT 1", [$cand]);
    $check('a reply sent from the phone comes into their chat as yours', $echo && $echo['body'] === 'Sure, I will call you at 4' && $echo['sent_by'] === null);
    $check('and their WhatsApp messages count as read', !(int) $db->col("SELECT COUNT(*) FROM candidate_messages WHERE candidate_id = ? AND source = 'whatsapp' AND read_at IS NULL", [$cand]));
    $I->record(json_encode(['id' => '1', 'changes' => [['value' => ['metadata' => ['display_phone_number' => '918122812340'],
        'messages' => [['from' => '918122812340', 'to' => '91' . $digits, 'id' => "wamid.echo2$tag", 'type' => 'text', 'text' => ['body' => 'Also: bring your ID']]]], 'field' => 'messages']]]));
    $check('an echo filed under "messages" with our number as sender is understood too', (bool) $db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND direction = 'out' AND body = 'Also: bring your ID'", [$cand]));
    $W = new \Eshcol\Ats\Services\WaChat($app);
    $conv = $W->conversation($cand);
    $check('the chat shows their messages and yours in order', count($conv) >= 3 && end($conv)['text'] === 'Also: bring your ID');
    $did = array_values(array_filter($conv, fn ($i) => !empty($i['did'])));
    $check('what Recruit did with a reply shows under it (6 Dec 2026)', $did && $did[0]['dir'] === 'in' && in_array($did[0]['did'], \Eshcol\Ats\Services\WaChat::DID, true));
    $check('within 24 hours of their last message you can write freely', $W->open($cand));
    // They asked to be removed above, which is now recorded by itself (B9, 5 Dec 2026) and silences them; undo it so
    // this check is about the 24-hour window only.
    $db->run('UPDATE candidates SET removal_requested_at = NULL WHERE id = ?', [$cand]);
    $db->run("UPDATE candidate_messages SET received_at = NOW() - INTERVAL 2 DAY WHERE candidate_id = ? AND source = 'whatsapp' AND direction = 'in'", [$cand]);
    $why = $W->send($cand, 1, 'Hello again');
    $check('after 24 hours a free message is refused, pointing to Call back', !$W->open($cand) && is_string($why) && str_contains($why, '24 hours'));

    echo "STOP\n";
    $I->record(json_encode(['from' => '+91 ' . $digits, 'text' => 'Stop']));
    $check('turns WhatsApp off for them', (int) $db->col('SELECT whatsapp_off FROM candidates WHERE id = ?', [$cand]) === 1);
    $check('with a note', (bool) $db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE '%STOP%'", [$cand]));

    echo "Anything else\n";
    $n = $I->record('not json at all {');
    $r = $rows();
    $check('an unreadable call is still kept', $n === 1 && end($r)['kind'] === 'unknown' && end($r)['payload'] === 'not json at all {');
    $I->record(json_encode(['from' => '9000000001', 'text' => 'Hello']));
    $r = $rows();
    $check('an unknown number is stored without a candidate', end($r)['candidate_id'] === null && end($r)['from_number'] === '9000000001');
    $check('and shown masked', ($I->recent(1)[0]['from_masked'] ?? '') === '90xxxxx001');

    echo "Numbers not in Recruit, on the WhatsApp page\n";
    $other = '93' . substr($digits, 2, 4) . '1234';
    $db->run('DELETE FROM candidates WHERE phone_norm = ?', [$other]);
    $I->record(json_encode(['id' => '1', 'changes' => [['value' => ['metadata' => ['display_phone_number' => '918122812340'],
        'contacts' => [['profile' => ['name' => "Zz Stranger $tag"], 'wa_id' => '91' . $other]],
        'messages' => [['from' => '91' . $other, 'id' => "wamid.o1$tag", 'type' => 'text', 'text' => ['body' => 'Test 6']]]], 'field' => 'messages']]]));
    $I->record(json_encode(['id' => '1', 'changes' => [['value' => ['messages' => [['from' => '91' . $other, 'id' => "wamid.o2$tag", 'type' => 'text', 'text' => ['body' => 'Test 7']]]], 'field' => 'messages']]]));
    $I->record(json_encode(['id' => '1', 'changes' => [['value' => ['messages' => [['from' => '910000000000', 'id' => "wamid.o3$tag", 'type' => 'text', 'text' => ['body' => 'check']]]], 'field' => 'messages']]]));
    $u = array_values(array_filter($I->unknownSenders(30), fn ($x) => $x['number'] === $other));
    $check('one entry per number, with both messages, newest first', count($u) === 1 && $u[0]['count'] === 2 && $u[0]['messages'][0]['body'] === 'Test 7');
    $check('named from their WhatsApp profile', ($u[0]['name'] ?? '') === "Zz Stranger $tag");
    $check('a candidate\'s own number is not listed there', !array_filter($I->unknownSenders(30), fn ($x) => $x['number'] === $digits));
    $check('an all-zero test number is left out', !array_filter($I->unknownSenders(30), fn ($x) => $x['number'] === '0000000000'));
    $late = $db->insert('candidates', ['full_name' => "Zz Later $tag", 'email' => "zz.later.$tag@example.test", 'phone' => '+91 ' . $other, 'phone_norm' => $other, 'source' => 'manual']);
    $u = array_values(array_filter($I->unknownSenders(30), fn ($x) => $x['number'] === $other));
    $check('once someone is added with that number, the entry links to them', ($u[0]['candidate_id'] ?? 0) === $late);
    $db->run('DELETE FROM candidates WHERE id = ?', [$late]);
} finally {
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ?', [$start]);
    $db->run('DELETE FROM whatsapp_queue WHERE id = ?', [$qid]);
    $db->run("DELETE FROM notes WHERE entity_type = 'candidate' AND entity_id = ?", [$cand]);
    $db->run('DELETE FROM candidates WHERE id = ?', [$cand]);
}

echo "\nThe candidate's Email part reads like an inbox (4 Dec 2026)\n";
$mk = fn ($id, $dir, $src, $subj, $when, $read = true) => ['id' => $id, 'direction' => $dir, 'source' => $src, 'subject' => $subj, 'body' => "b$id", 'received_at' => $when, 'read_at' => $read ? $when : null];
$conv = \Eshcol\Ats\Services\CandidateMessages::conversations([
    $mk(1, 'out', 'email', 'Interview', '2026-12-02 09:00:00'), $mk(2, 'in', 'email', 'RE: Interview', '2026-12-02 11:00:00'),
    $mk(3, 'in', 'email', 'Re: Fwd: Interview', '2026-12-04 18:00:00', false), $mk(4, 'out', 'email', 'Details form', '2026-11-29 10:00:00'),
    $mk(5, 'in', 'form', null, '2026-12-01 10:00:00'), $mk(6, 'in', 'whatsapp', null, '2026-12-05 10:00:00', false)]);
$check('one row per subject ("Re:"/"Fwd:" ignored), WhatsApp left out', count($conv) === 3 && $conv[0]['subject'] === 'Interview' && count($conv[0]['items']) === 3);
$check('newest conversation first, oldest message first inside it', $conv[0]['last']['id'] === 3 && $conv[0]['items'][0]['id'] === 1 && $conv[2]['subject'] === 'Details form');
$check('unread counted, and Reply goes to their latest email', $conv[0]['unread'] === 1 && $conv[0]['last_in']['id'] === 3);
$check('a conversation with nothing from them has no reply target (Follow up instead)', $conv[2]['last_in'] === null);
$check('the application form note is its own row', $conv[1]['form'] && $conv[1]['subject'] === 'On their application form');

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
