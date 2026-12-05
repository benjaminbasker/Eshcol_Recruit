<?php
/**
 * The client agreement (update 094, 5 Dec 2026): filling the v2 text from the client's record (word for word, only
 * the blanks), what blocks sending, the frozen copy, the PDF, the email with the PDF and the personal link, accepting
 * (required answers, dated that day, fingerprint, accepted PDF, owners told), a newer one replacing the old link, and
 * My day's "not yet accepted" after 7 days. LOCAL ONLY: throwaway "Zz Agreement" client. Run: php tests/agreement-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\ClientAgreements as CA;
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

echo "Filling it in\n";
$client = ['name' => 'Zz Agreement', 'legal_name' => 'Zz Agreement Private Limited', 'billing_address' => "12 Mount Road\nChennai 600002", 'gstin' => '33ABCDE1234F1Z5',
    'fee_type' => 'percent', 'fee_value' => '8.33', 'payment_terms_days' => 15, 'replacement_days' => 90, 'fee_protection_months' => null, 'replacement_timeline' => null];
$contact = ['name' => 'Priya Raman', 'designation' => 'HR Head', 'email' => 'priya@example.com'];
$check('nothing missing when all is there', CA::missing($client, $contact) === []);
$m = CA::missing(['name' => 'X', 'fee_type' => null] + array_fill_keys(['legal_name', 'billing_address', 'gstin', 'payment_terms_days', 'replacement_days'], null), ['name' => 'A', 'email' => '']);
$check('missing names every blank in plain words', count($m) === 7 && in_array('the GSTIN', $m, true) && in_array('an email address for A', $m, true));
$check('no contact is missing too', in_array('a contact to sign it', CA::missing($client, null), true));
$t = CA::terms($client);
$check('8.33% says one month\'s remuneration', $t['fee'] === '8.33% of the Candidate\'s Annual Remuneration (equivalent to one month\'s remuneration), plus GST');
$check('another % does not', CA::terms(['fee_value' => '10.00'] + $client)['fee'] === '10% of the Candidate\'s Annual Remuneration, plus GST');
$check('fixed fee reads per Candidate', CA::terms(['fee_type' => 'fixed', 'fee_value' => '25000'] + $client)['fee'] === '₹25,000 per Candidate Engaged, plus GST');
$check('payment, guarantee, protection default and timeline default', $t['payment'] === 'Within 15 days of the invoice date' && $t['guarantee'] === '90 days from the Candidate\'s date of joining'
    && $t['protection'] === '12 months from the date of Introduction' && $t['timeline'] === CA::DEFAULT_TIMELINE);
$check('client\'s own protection and timeline win', CA::terms(['fee_protection_months' => 6, 'replacement_timeline' => '4 weeks'] + $client)['protection'] === '6 months from the date of Introduction');
$body = CA::body($client, $contact, $t);
$check('client name, one-line address and GSTIN filled', str_contains($body, 'Zz Agreement Private Limited') && str_contains($body, '12 Mount Road, Chennai 600002') && str_contains($body, 'GSTIN 33ABCDE1234F1Z5'));
$check('clause 3.2 uses the payment days', str_contains($body, 'The Client will pay within 15 days of the invoice date'));
$check('clause 3.4 is the higher of 18% and the MSMED rate', str_contains($body, 'at 18% per annum or, if higher, the rate payable under section 16 of the Micro, Small and Medium Enterprises Development Act, 2006'));
$check('Eshcol signs as Managing Director', str_contains($body, 'Designation: Managing Director') && str_contains($body, 'Name: Benjamin Basker'));
$check('client signatory filled', str_contains($body, 'Name: Priya Raman') && str_contains($body, 'Designation: HR Head') && str_contains($body, 'Email: priya@example.com'));
$check('fixed fee changes clause 3.1', str_contains(CA::body($client, $contact, CA::terms(['fee_type' => 'fixed', 'fee_value' => 1000] + $client)), 'the fee set out in the Schedule (the &quot;Fee&quot;)'));
$check('every clause 1.1 to 9.6 is there', count(array_filter(['1.4', '2.4', '3.5', '4.3', '5.4', '6.2', '7.1', '8.1', '9.6'], fn ($n) => str_contains($body, '>' . $n . '</span>'))) === 9);
$check('the date waits for acceptance', str_contains(CA::withDate($body, null), 'made at Chennai on <b>the date the Client accepts it</b>') && !str_contains(CA::withDate($body, '2026-12-07 10:00:00'), CA::DATE_MARK)
    && str_contains(CA::withDate($body, '2026-12-07 10:00:00'), '7 December 2026'));
$check('client text is escaped', str_contains(CA::body(['legal_name' => 'A <b>&</b> B'] + $client, $contact, $t), 'A &lt;b&gt;&amp;&lt;/b&gt; B'));

echo "Sending and accepting\n";
foreach ($db->all("SELECT id FROM clients WHERE name LIKE 'Zz Agreement%'") as $old) {
    $db->run('DELETE FROM clients WHERE id = ?', [$old['id']]);
}
$owner = $db->one("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$cid = $db->insert('clients', array_intersect_key($client, array_flip(['name', 'legal_name', 'billing_address', 'gstin', 'fee_type', 'fee_value', 'payment_terms_days', 'replacement_days'])));
$kid = $db->insert('client_contacts', ['client_id' => $cid, 'name' => 'Priya Raman', 'designation' => 'HR Head', 'email' => 'zz-agreement@example.com']);
$svc = new CA($app);
$db->update('clients', ['gstin' => null], $cid);
$r = $svc->send($cid, $kid, (int) $owner['id']);
$check('a missing GSTIN stops it going', is_string($r) && str_contains($r, 'the GSTIN'));
$db->update('clients', ['gstin' => '33ABCDE1234F1Z5'], $cid);
$before = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$id = $svc->send($cid, $kid, (int) $owner['id'], 'Good speaking with you today.');
$check('sent', is_int($id));
$a = $db->one('SELECT * FROM client_agreements WHERE id = ?', [$id]);
$check('frozen copy with terms, signatory and version', $a['status'] === 'sent' && str_contains((string) $a['body_html'], 'Priya Raman') && json_decode((string) $a['terms'], true)['payment_days'] === 15 && $a['version'] === CA::VERSION);
$mail = $db->one("SELECT * FROM email_queue WHERE id > ? AND kind = 'agreement' ORDER BY id LIMIT 1", [$before]);
$meta = json_decode((string) ($mail['meta'] ?? ''), true) ?: [];
$check('email to the signatory with your line first and the link', $mail && $mail['to_email'] === 'zz-agreement@example.com' && strpos((string) $mail['text'], 'Good speaking') < strpos((string) $mail['text'], 'Please find attached')
    && preg_match('#/agreement/([A-Za-z0-9_-]{20,64})#', (string) $mail['text'], $mm));
$token = $mm[1] ?? '';
$pdfPath = $app->storage((string) ($meta['attachments'][0]['path'] ?? 'x'));
$check('the PDF is attached and is a PDF', is_file($pdfPath) && str_starts_with((string) file_get_contents($pdfPath), '%PDF'));
$check('you are copied', str_contains((string) ($meta['cc'] ?? ''), '@'));
$check('the link finds it', ($svc->byToken($token)['id'] ?? 0) === $id && $svc->byToken('nope') === null);
$errs = $svc->accept($a, ' ', '', false, '127.0.0.1', 'test');
$check('name, designation and authorised are required', isset($errs['name'], $errs['designation'], $errs['authorised']));
$check('still waiting after a failed try', $db->col('SELECT status FROM client_agreements WHERE id = ?', [$id]) === 'sent');
$errs = $svc->accept($a, 'Priya  Raman', 'Head of HR', true, '127.0.0.1', 'test');
$a = $db->one('SELECT * FROM client_agreements WHERE id = ?', [$id]);
$check('accepted, dated today, fingerprinted', $errs === [] && $a['status'] === 'accepted' && substr((string) $a['accepted_at'], 0, 10) === date('Y-m-d')
    && $a['accepted_name'] === 'Priya Raman' && $a['text_hash'] === CA::fingerprint(CA::withDate((string) $a['body_html'], (string) $a['accepted_at'])));
$check('accepted PDF saved', is_file($app->storage((string) $a['file_path'])) && str_contains((string) $a['file_name'], 'accepted'));
$check('owners told, client sent the accepted copy', (int) $db->col("SELECT COUNT(*) FROM email_queue WHERE id > ? AND kind = 'client_reply' AND subject LIKE 'Agreement accepted%'", [$before]) >= 1
    && (int) $db->col("SELECT COUNT(*) FROM email_queue WHERE id > ? AND kind = 'agreement' AND subject LIKE '%accepted%'", [$before]) === 1);
$check('cannot be accepted twice', isset($svc->accept($a, 'X Y', 'Z Z', true, '', '')['status']));
$check('it is the agreement in force', ($svc->current($cid)['id'] ?? 0) === $id);

echo "A newer one, and My day\n";
$id2 = $svc->send($cid, $kid, (int) $owner['id']);
$id3 = $svc->send($cid, $kid, (int) $owner['id']);
$check('a newer one replaces the one waiting, not the accepted one', $db->col('SELECT status FROM client_agreements WHERE id = ?', [$id2]) === 'replaced'
    && $db->col('SELECT status FROM client_agreements WHERE id = ?', [$id]) === 'accepted');
$check('not on My day before 7 days', !array_filter($svc->waiting(), fn ($w) => (int) $w['id'] === $id3));
$db->run('UPDATE client_agreements SET sent_at = NOW() - INTERVAL 8 DAY WHERE id = ?', [$id3]);
$check('not on My day without an open position', !array_filter($svc->waiting(), fn ($w) => (int) $w['id'] === $id3));
$rid = $db->insert('roles', ['client_id' => $cid, 'title' => 'Zz Agreement role', 'status' => 'open', 'code' => 'ZZA-' . random_int(1000, 9999)]);
$check('on My day after 7 days with an open position', (bool) array_filter($svc->waiting(), fn ($w) => (int) $w['id'] === $id3));
$pdf = $svc->pdf($db->one('SELECT * FROM client_agreements WHERE id = ?', [$id]));
$check('the accepted PDF carries the record of acceptance', str_starts_with($pdf, '%PDF') && strlen($pdf) > 20000);

// tidy up
foreach ($db->all('SELECT file_path FROM client_agreements WHERE client_id = ?', [$cid]) as $f) {
    if ($f['file_path']) {
        @unlink($app->storage((string) $f['file_path']));
    }
}
foreach (glob($app->storage('agreements') . '/client-' . $cid . '-*') ?: [] as $f) {
    @unlink($f);
}
$db->run('DELETE FROM roles WHERE id = ?', [$rid]);
$db->run('DELETE FROM email_queue WHERE id > ? AND (kind IN (\'agreement\', \'client_reply\'))', [$before]);
$db->run('DELETE FROM clients WHERE id = ?', [$cid]);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
