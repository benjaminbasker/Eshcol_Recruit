<?php
/**
 * After "Offer made" (update 088, 1 Dec 2026): offer accepted, a discount as a % off our fee with its reason, every
 * joining-date change kept, the evening-before WhatsApp for client placements, the joining-day email (by date, once),
 * the client page's offers list; and a position archived once every opening is filled, brought back on request.
 * LOCAL ONLY: throwaway "Zz Offer" records. Run: php tests/offers-archive-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\JoiningDay;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Placements;
use Eshcol\Ats\Services\StageMover;
use Eshcol\Ats\Services\Stages;
use Eshcol\Ats\Services\WaMessages;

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
$cleanup = function () use ($db): void {
    $db->run("DELETE FROM email_queue WHERE to_email LIKE 'zz.offer%'");
    $db->run("DELETE FROM whatsapp_queue WHERE to_number LIKE '%98765123%'");
    $db->run("DELETE FROM candidates WHERE full_name LIKE '%Zzoffer'");
    $db->run("DELETE FROM roles WHERE title LIKE 'Zz Offer%'");
    $db->run("DELETE FROM clients WHERE name LIKE 'Zz Offer%'");
};
$cleanup();
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");

try {
    $cl = $db->insert('clients', ['name' => 'Zz Offer Client', 'fee_type' => 'percent', 'fee_value' => 10, 'payment_terms_days' => 30, 'replacement_days' => 90, 'interview_address' => 'Zz Road, Pune']);
    $role = $db->insert('roles', ['client_id' => $cl, 'title' => 'Zz Offer Accountant', 'status' => 'open', 'positions' => 1, 'engagement' => 'placement']);
    $c = $db->insert('candidates', ['full_name' => 'Ravi Zzoffer', 'email' => 'zz.offer.ravi@example.test', 'phone' => '+91 9876512301', 'phone_norm' => '9876512301']);
    $stApplied = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
    $a = $db->insert('applications', ['candidate_id' => $c, 'role_id' => $role, 'stage_id' => $stApplied]);
    $P = new Placements($app);
    $offer = (int) $P->offerStageId();
    $M = new StageMover($app);
    $M->move($db->one('SELECT * FROM applications WHERE id = ?', [$a]), $offer, null, $uid, true);
    $p = $db->one('SELECT * FROM placements WHERE application_id = ?', [$a]);

    echo "The offer\n";
    $check('Offer made opens a placement', $p && $p['status'] === 'offer');
    $P->save((int) $p['id'], ['offer_date' => '2026-12-01', 'accepted_on' => '2026-12-02', 'offer_ctc_lpa' => '6', 'expected_join' => '2026-12-15', 'discount_pct' => '20', 'discount_reason' => 'Second hire this quarter'], $uid);
    $p = $db->one('SELECT * FROM placements WHERE id = ?', [$p['id']]);
    $check('accepted date kept', $p['accepted_on'] === '2026-12-02');
    $check('fee = 10% of 6 lakh = 60,000, less 20% = 48,000', (float) $p['fee_amount'] === 48000.0 && (float) $p['discount_pct'] === 20.0 && $p['discount_reason'] === 'Second hire this quarter');
    $check('a discount works out the same without the database', Placements::discounted(60000.0, '20') === 48000.0 && Placements::discounted(60000.0, null) === 60000.0);
    $P->save((int) $p['id'], ['offer_date' => '2026-12-01', 'accepted_on' => '2026-12-02', 'offer_ctc_lpa' => '6', 'expected_join' => '2026-12-22', 'discount_pct' => '20', 'fee_amount' => '48000', 'fee_auto' => '48000'], $uid);
    $moves = $db->all('SELECT * FROM placement_dates WHERE placement_id = ?', [$p['id']]);
    $check('a moved joining date is kept: 15 Dec to 22 Dec, by whom', count($moves) === 1 && $moves[0]['old_date'] === '2026-12-15' && $moves[0]['new_date'] === '2026-12-22' && (int) $moves[0]['changed_by'] === $uid);

    echo "Evening before, and the day itself\n";
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $db->run('UPDATE placements SET expected_join = ? WHERE id = ?', [$tomorrow, $p['id']]);
    $wasLive = $app->setting('wa_live', '0');
    (new WaMessages($app))->joiningReminders();
    $q = $db->one("SELECT * FROM whatsapp_queue WHERE template = 'joining_reminder' AND related_type = 'placement' AND related_id = ?", [$p['id']]);
    $check('the evening before, the joining reminder WhatsApp is queued for the placement', (bool) $q && str_contains((string) $q['variables'], 'Zz Offer Client'));
    (new WaMessages($app))->joiningReminders();
    $check('only once', (int) $db->col("SELECT COUNT(*) FROM whatsapp_queue WHERE template = 'joining_reminder' AND related_type = 'placement' AND related_id = ?", [$p['id']]) === 1);
    $J = new JoiningDay($app);
    $J->run(date('Y-m-d'));
    $check('not the day before', !$db->col("SELECT 1 FROM email_queue WHERE to_email = 'zz.offer.ravi@example.test' AND subject LIKE 'All the best on your first day%'"));
    $J->run($tomorrow);
    $e = $db->one("SELECT * FROM email_queue WHERE to_email = 'zz.offer.ravi@example.test' AND subject LIKE 'All the best on your first day%'");
    $check('on the joining day: the welcome email, personal, with the client named', $e && str_contains((string) $e['html'], 'Dear Ravi') && str_contains((string) $e['html'], 'Zz Offer Client'));
    $J->run($tomorrow);
    $check('only once', (int) $db->col("SELECT COUNT(*) FROM email_queue WHERE to_email = 'zz.offer.ravi@example.test' AND subject LIKE 'All the best on your first day%'") === 1);

    echo "Archive\n";
    $joined = (int) Stages::id($app, Stages::JOINED);
    $msgs = $M->move($db->one('SELECT * FROM applications WHERE id = ?', [$a]), $joined, null, $uid, true);
    $check('the one opening filled: the position is archived', $db->col('SELECT status FROM roles WHERE id = ?', [$role]) === 'filled' && (bool) array_filter($msgs, fn ($m) => str_contains($m, 'archived')));
    $role2 = $db->insert('roles', ['client_id' => $cl, 'title' => 'Zz Offer Two Seats', 'status' => 'open', 'positions' => 2, 'engagement' => 'placement']);
    $c2 = $db->insert('candidates', ['full_name' => 'Sita Zzoffer', 'email' => 'zz.offer.sita@example.test']);
    $a2 = $db->insert('applications', ['candidate_id' => $c2, 'role_id' => $role2, 'stage_id' => $stApplied]);
    $M->move($db->one('SELECT * FROM applications WHERE id = ?', [$a2]), $joined, null, $uid, true);
    $check('one of two openings filled: still open', $db->col('SELECT status FROM roles WHERE id = ?', [$role2]) === 'open');
} finally {
    $cleanup();
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
