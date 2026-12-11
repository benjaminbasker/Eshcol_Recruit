<?php
/**
 * Stages 3 and 4 (9 Dec 2026). Stage 3: the website's job forms ask pay, the lowest pay they would accept, the time to
 * join, whether they can work at the job's location and their area. Recruit reads them from the form's email, saves them
 * as the person's own answers, and the details form then skips them. Stage 4: deleting a person also removes their
 * WhatsApp messages, email delivery records, CV-inbox log details, upload lines and website answers, and "download their
 * data" includes WhatsApp. LOCAL ONLY: throwaway "Zz Web" records. Run: php tests/web-form-answers-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Consents;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Questionnaires;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\WebFormAnswers;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};
$tag = bin2hex(random_bytes(3));

echo "Reading the form's email\n";
$monthly = "Job application — Trainee Technicians (Thiruvallur) — Zz Web\n\nName: Zz Web\nEmail: zz@example.test\nRole: Trainee Technicians (Thiruvallur)\n"
    . "Current CTC: ₹0 a month\nLowest they would accept: ₹18,000 a month\nTime required to join: 15 days\nCan work at the job location: Yes\nLives in: Tambaram, Chennai\nPIN code: 600045\n";
$p = WebFormAnswers::parse($monthly);
$check('monthly pay becomes lakhs a year (18,000 a month = 2.16)', ($p['ctc_min_lpa'] ?? null) === 2.16, json_encode($p));
$check('"0 if not working" is kept as 0', ($p['ctc_current_lpa'] ?? null) === 0.0);
$check('time to join, can work there, area', ($p['notice_days'] ?? null) === 15 && ($p['can_work'] ?? '') === 'Yes' && ($p['area'] ?? '') === 'Tambaram, Chennai');
$yearly = WebFormAnswers::parse("Current CTC\t₹4,50,000 a year\nLowest they would accept\t₹5,00,000 a year\nTime required to join\t30 days\nCan work at the job location\tNo\nLives in\tAnna Nagar\n");
$check('yearly pay, with tabs between label and value (as Outlook gives a table)', ($yearly['ctc_current_lpa'] ?? null) === 4.5 && ($yearly['ctc_min_lpa'] ?? null) === 5.0 && ($yearly['can_work'] ?? '') === 'No');
$old = WebFormAnswers::parse("Current CTC: ₹600000\nExpected CTC: ₹800000\nTime required to join: 60 days\n");
$check('a page from before the update (expected CTC, a year) is still read', ($old['ctc_expected_lpa'] ?? null) === 8.0 && ($old['notice_days'] ?? null) === 60 && !isset($old['can_work']));
$check('the PIN code (11 Dec 2026)', ($p['pin'] ?? '') === '600045' && !isset($yearly['pin']));
$check('an email without our rows gives nothing', WebFormAnswers::parse('Dear Sir, please find my CV attached.') === []);

echo "\nSaved as their own answers, and not asked again\n";
$client = $db->insert('clients', ['name' => "ZZ Web $tag", 'legal_name' => "ZZ Web Industries $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Trainee ZZ$tag", 'location' => 'Thiruvallur', 'status' => 'open', 'engagement' => 'staffing']);
$roleRow = $db->one('SELECT * FROM roles WHERE id = ?', [$role]);
$cand = $db->insert('candidates', ['full_name' => "Zz Web Priya", 'email' => "zz.web.$tag@example.test", 'phone' => '98765 1' . random_int(1000, 9999), 'source' => 'manual']);
$other = $db->insert('candidates', ['full_name' => "Zz Web Ravi", 'email' => "zz.web2.$tag@example.test", 'phone' => '98765 2' . random_int(1000, 9999), 'source' => 'manual']);
try {
    $W = new WebFormAnswers($app);
    $saved = $W->apply($cand, $role, $p);
    $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$cand]);
    $src = json_decode((string) $c['field_sources'], true) ?: [];
    $check('pay, notice and area are on their record', (float) $c['ctc_min_lpa'] === 2.16 && (int) $c['notice_days'] === 15 && $c['locality'] !== null && $c['location'] === 'Chennai', json_encode($saved));
    $check('the PIN is on their record, so the details form shows it filled in', $c['pin_code'] === '600045' && ($src['pin_code'] ?? '') === 'candidate');
    $check('…marked as coming from them', ($src['ctc_min_lpa'] ?? '') === 'candidate' && ($src['notice_days'] ?? '') === 'candidate');
    $check('"can work there" is kept for the place', $W->canWorkAt($cand, 'Thiruvallur') === true && $W->canWorkAt($cand, 'Pune') === null);
    $keys = array_column((new Questionnaires($app))->questionsFor([$roleRow], $c), 'key');
    $check('the details form skips salary, notice and "can you work there"', !array_intersect(['ctc_min', 'ctc_current', 'notice', 'relocate'], $keys), implode(',', $keys));
    $W->apply($other, $role, $yearly + ['can_work' => 'No']);
    $keys2 = array_column((new Questionnaires($app))->questionsFor([$roleRow], $db->one('SELECT * FROM candidates WHERE id = ?', [$other])), 'key');
    $check('a "No" on the website is asked again on the form', in_array('relocate', $keys2, true), implode(',', $keys2));

    echo "\nDeleting a person removes everything\n";
    $phone = (string) $c['phone'];
    $num = \Eshcol\Ats\Services\WaBridge::number($phone);
    $db->insert('whatsapp_queue', ['to_number' => $num, 'template' => 'questions_request', 'language' => 'en', 'candidate_id' => $cand, 'variables' => '["Priya"]', 'status' => 'sent', 'not_before' => date('Y-m-d H:i:s')]);
    $db->insert('whatsapp_queue', ['to_number' => $num, 'template' => 'application_received', 'language' => 'en', 'candidate_id' => null, 'variables' => '["Priya"]', 'status' => 'sent', 'not_before' => date('Y-m-d H:i:s')]);
    $db->insert('whatsapp_inbox', ['received_at' => date('Y-m-d H:i:s'), 'kind' => 'text', 'from_number' => $num, 'candidate_id' => $cand, 'body' => 'Hello, I am interested']);
    $db->insert('email_events', ['candidate_id' => $cand, 'to_email' => "zz.web.$tag@example.test", 'event' => 'delivered', 'event_at' => date('Y-m-d H:i:s')]);
    $mi = $db->insert('mail_intake', ['message_key' => hash('sha256', "zz$tag"), 'from_email' => "zz.web.$tag@example.test", 'from_name' => 'Zz Web Priya', 'subject' => 'Job application — Zz Web Priya',
        'outcome' => 'imported', 'detail' => 'cv.pdf: added Zz Web Priya', 'candidate_ids' => (string) $cand]);
    $export = (new Consents($app))->export($cand);
    $check('"download their data" now includes WhatsApp both ways and the website answer',
        count($export['whatsapp_sent'] ?? []) === 1 && count($export['whatsapp_received'] ?? []) === 1 && count($export['website_form'] ?? []) === 1);
    (new Retention($app))->delete($cand, 'test');
    $left = fn (string $sql, array $a) => (int) $db->col($sql, $a);
    $check('their WhatsApp messages are gone, both ways (also one not linked to them)', $left('SELECT COUNT(*) FROM whatsapp_queue WHERE candidate_id = ? OR to_number = ?', [$cand, $num]) === 0
        && $left('SELECT COUNT(*) FROM whatsapp_inbox WHERE candidate_id = ? OR from_number = ?', [$cand, $num]) === 0);
    $check('email delivery records are gone', $left('SELECT COUNT(*) FROM email_events WHERE to_email = ?', ["zz.web.$tag@example.test"]) === 0);
    $m = $db->one('SELECT * FROM mail_intake WHERE id = ?', [$mi]);
    $check('the CV-inbox line keeps no name, address or subject (only that an email was read)', $m && $m['from_email'] === null && $m['from_name'] === null && $m['subject'] === null && $m['candidate_ids'] === null);
    $check('the website answer is gone', $left('SELECT COUNT(*) FROM web_answers WHERE candidate_id = ?', [$cand]) === 0);
    $db->run('DELETE FROM mail_intake WHERE id = ?', [$mi]);
} finally {
    $db->run('DELETE FROM candidates WHERE id IN (?, ?)', [$cand, $other]);
    $db->run('DELETE FROM roles WHERE id = ?', [$role]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    echo "\n$ok passed, $bad failed\n";
}
exit($bad ? 1 : 0);
