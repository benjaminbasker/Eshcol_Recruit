<?php
/**
 * 5 Dec 2026, audit items B1-B10 ("All B items yes"): the routine steps Recruit now does by itself.
 * B1 completed applications decided by the rules; B2 details requests to database adds; B4 interview-time reminders;
 * B6 held emails; B7 removal requests; B9 plain removal wording. LOCAL ONLY. Run: php tests/automation-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Secrets;
use Eshcol\Ats\Services\AutoHousekeeping;
use Eshcol\Ats\Services\AutoReview;
use Eshcol\Ats\Services\CandidateMessages;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\ScreeningChecklist;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};
$tag = substr(bin2hex(random_bytes(3)), 0, 6);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$second = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 AND sort > (SELECT sort FROM stages WHERE id = ?) ORDER BY sort LIMIT 1", [$first]);
$client = $db->insert('clients', ['name' => "Zz Auto Client $tag"]);
$otherClient = $db->insert('clients', ['name' => "Zz Auto Other $tag"]);
$mkRole = fn (int $cl, string $t) => $db->insert('roles', ['client_id' => $cl, 'title' => "$t $tag", 'location' => 'Chennai', 'location_scope' => 'open', 'status' => 'open',
    'score_threshold' => 0, 'accepts_routed' => 0, 'exp_min' => 3, 'exp_max' => 5, 'ctc_max_lpa' => 5, 'notice_max_days' => 30]);
$role = $mkRole($client, 'Zz Auto Accounts');
$role2 = $mkRole($client, 'Zz Auto Accounts Two');
$roleB = $mkRole($otherClient, 'Zz Auto Elsewhere');
$cands = [];
$n = 0;
$person = function (string $name, array $f) use ($db, $tag, &$cands, &$n): int {
    $n++;
    $phone = '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $id = $db->insert('candidates', $f + ['full_name' => "Zz $name $tag", 'email' => strtolower($name) . ".$tag@candidates.test", 'email_norm' => strtolower($name) . ".$tag@candidates.test",
        'phone' => $phone, 'phone_norm' => $phone, 'source' => 'manual', 'location' => 'Chennai', 'exp_months' => 48, 'exp_as_of' => date('Y-m-d')]);
    $cands[] = $id;
    return $id;
};
$apply = function (int $cid, int $rid, string $source = 'upload') use ($db, $first): int {
    $a = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $rid, 'stage_id' => $first, 'source' => $source]);
    $db->insert('suitability_checks', ['application_id' => $a, 'candidate_id' => $cid, 'role_id' => $rid, 'status' => 'done', 'verdict' => 'yes', 'reason' => 'Accounts work, as the position.']);
    return $a;
};
$stageOf = fn (int $a) => (int) $db->col('SELECT stage_id FROM applications WHERE id = ?', [$a]);
$review = new AutoReview($app);

echo "B1 Completed applications decided by the rules\n";
$good = $person('Good', ['ctc_min_lpa' => 4.0, 'ctc_expected_lpa' => 4.5, 'notice_days' => 15]);
$aGood = $apply($good, $roleB);
$ck = (new ScreeningChecklist($app))->forApplication($aGood);
$check('(the checklist for the clean case is all green)', $ck && $ck['misses'] === 0 && $ck['checks'] === 0, json_encode(array_map(fn ($l) => $l['key'] . ':' . $l['state'], $ck['lines'] ?? [])));
$check('nothing flagged, all green: approved and moved on', $review->decide($aGood, []) === 'approved' && $stageOf($aGood) === $second);
$check('…tagged "By Recruit" in the stage history', str_starts_with((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$aGood]), 'By Recruit:'));
$check('…and listed for Reports', in_array($aGood, array_map('intval', array_column($review->recent(date('Y-m-d'), date('Y-m-d')), 'application_id')), true));
$check('a second run leaves it alone (no longer in the first stage)', $review->decide($aGood, []) === null);

$dear = $person('Dear', ['ctc_min_lpa' => 7.0, 'ctc_expected_lpa' => 8.0, 'notice_days' => 15]);
$aDear = $apply($dear, $roleB);
$check('lowest acceptable more than 20% over budget: Not suitable', $review->decide($aDear, ["Won't accept less than 7 LPA (budget up to 5 LPA)"]) === 'unsuitable'
    && (string) $db->col('SELECT kind FROM stages WHERE id = ?', [$stageOf($aDear)]) === 'fail');
$check('…with the reason written', str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$aDear]), 'salary'));

$near = $person('Near', ['ctc_min_lpa' => 5.5, 'ctc_expected_lpa' => 6.0, 'notice_days' => 15]);
$aNear = $apply($near, $roleB);
$check('within the 20% leeway: left for you (a point to check)', $review->decide($aNear, ["Won't accept less than 5.5 LPA (budget up to 5 LPA)"]) === null && $stageOf($aNear) === $first);

$far = $person('Far', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aFar = $apply($far, $roleB);
$check('"not able to work there": Not suitable', $review->decide($aFar, ['Not able to work in Chennai']) === 'unsuitable');

$long = $person('Long', ['ctc_min_lpa' => 4.0, 'notice_days' => 90]);
$aLong = $apply($long, $roleB);
$check('notice longer than allowed: Not suitable', $review->decide($aLong, ['Notice 3 months (role wants 30 days or less)']) === 'unsuitable');

$own = $person('Own', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aOwn = $apply($own, $roleB);
$check('one of your own questions flagged: left for you', $review->decide($aOwn, ['Have you filed GST returns yourself?: No']) === null);

$two = $person('Two', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aTwo1 = $apply($two, $role);
$apply($two, $role2);
$check('two positions at one client: left for you', $review->decide($aTwo1, []) === null && $stageOf($aTwo1) === $first);

$unread = $person('Unread', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aUnread = $db->insert('applications', ['candidate_id' => $unread, 'role_id' => $roleB, 'stage_id' => $first, 'source' => 'upload']);
$check('Claude has not read the CV against the position yet: left for later', $review->decide($aUnread, []) === null);
$check('nobody was messaged by these moves', !$db->col('SELECT 1 FROM email_queue WHERE candidate_id IN (' . implode(',', $cands) . ')') && !$db->col('SELECT 1 FROM whatsapp_queue WHERE candidate_id IN (' . implode(',', $cands) . ')'));

echo "\nB9 Plain removal wording\n";
foreach (['Please remove my details' => true, 'unsubscribe' => true, 'Kindly delete my resume from your database.' => true,
          'Can you remove my number?' => false, "Don't remove my details, I am still interested" => false, 'Remove my old CV, here is the new one' => false,
          'I am interested in the job' => false] as $t => $want) {
    $check(($want ? 'plain: ' : 'not plain: ') . "\"$t\"", CandidateMessages::clearRemoval($t) === $want);
}
$rm = $person('Remover', []);
(new CandidateMessages($app))->record($rm, 'Please remove my details', 'email', "remover.$tag@candidates.test");
$check('a plain request is acted on by itself: removal recorded', $db->col('SELECT removal_requested_at FROM candidates WHERE id = ?', [$rm]) !== null
    && $db->col("SELECT removal FROM candidate_messages WHERE candidate_id = ? ORDER BY id DESC LIMIT 1", [$rm]) === 'confirmed');
$unc = $person('Unclear', []);
(new CandidateMessages($app))->record($unc, 'Can you remove my number? I changed it.', 'email', "unclear.$tag@candidates.test");
$check('an unclear one still waits for you', $db->col('SELECT removal_requested_at FROM candidates WHERE id = ?', [$unc]) === null
    && $db->col("SELECT removal FROM candidate_messages WHERE candidate_id = ? ORDER BY id DESC LIMIT 1", [$unc]) === 'asked');

echo "\nB7 Removal requests deleted after 7 days\n";
$h = new AutoHousekeeping($app);
$old = $person('OldAsk', ['removal_requested_at' => date('Y-m-d H:i:s', strtotime('-8 days'))]);
$fresh = $person('FreshAsk', ['removal_requested_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]);
$busy = $person('BusyAsk', ['removal_requested_at' => date('Y-m-d H:i:s', strtotime('-8 days'))]);
$apply($busy, $roleB);
$h->removals();
$check('asked 8 days ago, nothing open: deleted', !$db->col('SELECT 1 FROM candidates WHERE id = ?', [$old]));
$check('asked 2 days ago: kept for now', (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$fresh]));
$check('still on an open position: kept', (bool) $db->col('SELECT 1 FROM candidates WHERE id = ?', [$busy]));

echo "\nB6 Held emails\n";
$e1 = $db->insert('email_queue', ['kind' => 'message', 'candidate_id' => $good, 'to_email' => "good.$tag@gmail.com", 'subject' => 'x', 'status' => 'held', 'hold_reason' => 'x', 'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours'))]);
$e2 = $db->insert('email_queue', ['kind' => 'message', 'candidate_id' => $good, 'to_email' => "good.$tag@nodomain-zz.invalid", 'subject' => 'x', 'status' => 'held', 'hold_reason' => 'x', 'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours'))]);
$h->heldEmails(fn (string $d) => $d === 'gmail.com');
$check('an address that works is sent', $db->col('SELECT status FROM email_queue WHERE id = ?', [$e1]) === 'pending');
$check('one that cannot receive email is not sent, with the reason', $db->col('SELECT status FROM email_queue WHERE id = ?', [$e2]) === 'cancelled'
    && str_contains((string) $db->col('SELECT last_error FROM email_queue WHERE id = ?', [$e2]), 'cannot receive'));
$db->run('DELETE FROM email_queue WHERE id IN (?, ?)', [$e1, $e2]);

echo "\nB2 Details request to people added from the database\n";
$dbAdd = $person('DbAdd', []);
$aDb = $apply($dbAdd, $roleB, 'database');
$known = $person('Known', ['ctc_expected_lpa' => 4.0, 'notice_days' => 15]);
$apply($known, $roleB, 'database');
$check('outside 9 am to 7 pm: nothing sent', $h->askDatabaseAdds(22) === '' && !$db->col('SELECT 1 FROM questionnaires WHERE candidate_id = ?', [$dbAdd]));
$h->askDatabaseAdds(10);
$check('salary or notice not known: the details request is sent', (bool) $db->col('SELECT 1 FROM questionnaires WHERE application_id = ?', [$aDb]));
$check('salary and notice known: not asked', !$db->col('SELECT 1 FROM questionnaires WHERE candidate_id = ?', [$known]));
$before = (int) $db->col('SELECT COUNT(*) FROM questionnaires WHERE candidate_id = ?', [$dbAdd]);
$h->askDatabaseAdds(10);
$check('not asked twice', (int) $db->col('SELECT COUNT(*) FROM questionnaires WHERE candidate_id = ?', [$dbAdd]) === $before);

echo "\nB3 WhatsApp with the automatic email reminders\n";
$lead = (int) $db->col('SELECT id FROM questionnaires WHERE application_id = ? AND parent_id IS NULL', [$aDb]);
$waN = fn () => (int) $db->col("SELECT COUNT(*) FROM whatsapp_queue WHERE related_type = 'details_reminder' AND related_id = ?", [$lead]);
$h->whatsAppDetailsReminders(10);
$check('before the day-2 email reminder: no WhatsApp', $waN() === 0);
$db->run('UPDATE questionnaires SET reminded_at = NOW(), expires_at = NOW() + INTERVAL 10 DAY WHERE id = ?', [$lead]);
$h->whatsAppDetailsReminders(10);
$check('with the day-2 email reminder: one WhatsApp, their own link', $waN() === 1);
$h->whatsAppDetailsReminders(10);
$check('not twice for the same reminder', $waN() === 1);
$db->run('UPDATE questionnaires SET final_at = NOW() WHERE id = ?', [$lead]);
$h->whatsAppDetailsReminders(10);
$check('with the final email: the second WhatsApp', $waN() === 2);
$check('B10: nothing declined, nothing retried', $h->retryDeclined() === '');

echo "\nSalary typing slips (5 Dec 2026)\n";
$slip = ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 400, 'ctc_min_lpa' => null], 4.2);
$check('"400" LPA is a slip to check, never a miss', $slip['state'] === ScreeningChecklist::CHECK && str_contains($slip['text'], 'typing slip'), json_encode($slip));
$check('a real 7.25 LPA against 4.2 is still a miss', ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 7.25, 'ctc_min_lpa' => null], 4.2)['state'] === ScreeningChecklist::MISS);
$typo = $person('Typo', ['ctc_expected_lpa' => 400, 'notice_days' => 15]);
$aTypo = $apply($typo, $roleB);
$check('…so the application is left for you, not turned down', $review->decide($aTypo, []) === null && $stageOf($aTypo) === $first);

echo "\nB4 Interview-time reminders\n";
$token = 'zz' . bin2hex(random_bytes(8));
$db->insert('interview_slots', ['role_id' => $roleB, 'round' => 1, 'kind' => 'phone', 'starts_at' => date('Y-m-d 11:00:00', strtotime('+3 days')), 'duration_min' => 30, 'source' => 'you']);
$iv = $db->insert('interviews', ['application_id' => $aGood, 'round' => 1, 'kind' => 'phone', 'status' => 'choosing', 'duration_min' => 30,
    'token_hash' => hash('sha256', $token), 'token_enc' => Secrets::seal($app, $token, 'interview'), 'created_at' => date('Y-m-d H:i:s', strtotime('-25 hours'))]);
$h->interviewPickReminders(10);
$check('after 24 hours: reminded once (email queued)', (int) $db->col('SELECT pick_reminders FROM interviews WHERE id = ?', [$iv]) === 1
    && (bool) $db->col("SELECT 1 FROM email_queue WHERE candidate_id = ? AND subject LIKE 'Reminder: choose your interview time%'", [$good]));
$h->interviewPickReminders(10);
$check('not again before 48 hours', (int) $db->col('SELECT pick_reminders FROM interviews WHERE id = ?', [$iv]) === 1);
$db->run('UPDATE interviews SET created_at = NOW() - INTERVAL 49 HOUR WHERE id = ?', [$iv]);
$h->interviewPickReminders(10);
$check('after 48 hours: the second reminder', (int) $db->col('SELECT pick_reminders FROM interviews WHERE id = ?', [$iv]) === 2);

echo "\nC3 Interview invitations when the position has times\n";
$db->run('DELETE FROM interviews WHERE id = ?', [$iv]);
$sl = $db->insert('shortlists', ['role_id' => $roleB, 'token_hash' => hash('sha256', "zz$tag"), 'token_enc' => 'x', 'to_email' => "client.$tag@clients.test", 'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days'))]);
$picked = $person('Picked', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aPicked = $apply($picked, $roleB);
$held = $person('Held', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aHeld = $apply($held, $roleB);
$db->insert('shortlist_items', ['shortlist_id' => $sl, 'application_id' => $aPicked, 'profile' => '{}', 'decision' => 'shortlist']);
$db->insert('shortlist_items', ['shortlist_id' => $sl, 'application_id' => $aHeld, 'profile' => '{}', 'decision' => 'hold']);
$ivOf = fn (int $a) => $db->all('SELECT status FROM interviews WHERE application_id = ? AND round = 1', [$a]);
$check('after 8 pm: nobody invited', $h->interviewInvites(21) === '' && !$ivOf($aPicked));
$line = $h->interviewInvites(10);
$check('the client marked Shortlist and there are times: invited', count($ivOf($aPicked)) === 1 && $ivOf($aPicked)[0]['status'] === 'choosing'
    && (bool) $db->col("SELECT 1 FROM email_queue WHERE candidate_id = ? AND subject LIKE 'Choose your interview time%'", [$picked]), $line);
$check('marked Hold: not invited', !$ivOf($aHeld));
$h->interviewInvites(10);
$check('the next run does not invite again', count($ivOf($aPicked)) === 1);
$db->run("UPDATE interviews SET status = 'cancelled' WHERE application_id = ?", [$aPicked]);
$h->interviewInvites(10);
$check('an invitation you cancelled is not sent again by itself', count($ivOf($aPicked)) === 1);
$check('…it is offered on the position as "invite again" instead', AutoHousekeeping::neverInvited($app, (new \Eshcol\Ats\Services\Interviews($app))->readyFor($roleB, 1), 1) === []
    && count((new \Eshcol\Ats\Services\Interviews($app))->readyFor($roleB, 1)) === 1);
$db->run('DELETE FROM interview_slots WHERE role_id = ?', [$roleB]);
$picked2 = $person('Later', ['ctc_min_lpa' => 4.0, 'notice_days' => 15]);
$aLater = $apply($picked2, $roleB);
$db->insert('shortlist_items', ['shortlist_id' => $sl, 'application_id' => $aLater, 'profile' => '{}', 'decision' => 'shortlist']);
$check('no times on the position: nobody invited', $h->interviewInvites(10) === '' && !$ivOf($aLater));
$db->insert('interview_slots', ['role_id' => $roleB, 'round' => 1, 'kind' => 'phone', 'starts_at' => date('Y-m-d 15:00:00', strtotime('+4 days')), 'duration_min' => 30, 'source' => 'client']);
$h->interviewInvites(10);
$check('times added later: invited at the next run', count($ivOf($aLater)) === 1);

// Tidy up.
$db->run('DELETE FROM interviews WHERE application_id IN (?, ?, ?, ?)', [$aGood, $aPicked, $aHeld, $aLater]);
$db->run('DELETE FROM shortlists WHERE id = ?', [$sl]);
$db->run('DELETE FROM interview_slots WHERE role_id = ?', [$roleB]);
foreach ($cands as $cid) {
    if ($db->col('SELECT 1 FROM candidates WHERE id = ?', [$cid])) {
        (new Retention($app))->delete($cid, 'manual', false);
    }
}
$db->run('DELETE FROM email_queue WHERE candidate_id IN (' . implode(',', $cands) . ')');
$db->run('DELETE FROM whatsapp_queue WHERE candidate_id IN (' . implode(',', $cands) . ')');
$db->run('DELETE FROM roles WHERE client_id IN (?, ?)', [$client, $otherClient]);
$db->run('DELETE FROM clients WHERE id IN (?, ?)', [$client, $otherClient]);
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
