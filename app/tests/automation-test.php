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
$check('lowest acceptable more than 35% over budget: Future requirement (9 Dec 2026), not Not suitable', $review->decide($aDear, ["Won't accept less than 7 LPA (budget up to 5 LPA)"]) === 'unsuitable'
    && $stageOf($aDear) === (int) \Eshcol\Ats\Services\Stages::id($app, \Eshcol\Ats\Services\Stages::FUTURE));
$check('…with the reason written', str_contains((string) $db->col('SELECT note FROM stage_history WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$aDear]), 'salary'));

$near = $person('Near', ['ctc_min_lpa' => 6.5, 'ctc_expected_lpa' => 6.5, 'notice_days' => 15]);
$aNear = $apply($near, $roleB);
$check('within the 35% leeway: left for you (a point to check)', $review->decide($aNear, ["Won't accept less than 6.5 LPA (budget up to 5 LPA)"]) === null && $stageOf($aNear) === $first);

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
$ageWa = fn () => $db->run('UPDATE whatsapp_queue SET created_at = NOW() - INTERVAL 21 HOUR WHERE candidate_id = ?', [$dbAdd]); // a day between steps
$ageWa();
$db->run('UPDATE questionnaires SET reminded_at = NOW(), expires_at = NOW() + INTERVAL 10 DAY WHERE id = ?', [$lead]);
$h->whatsAppDetailsReminders(10);
$check('with the day-2 email reminder: one WhatsApp, their own link', $waN() === 1);
$h->whatsAppDetailsReminders(10);
$check('not twice for the same reminder', $waN() === 1);
$db->run('UPDATE questionnaires SET final_at = NOW() WHERE id = ?', [$lead]);
$h->whatsAppDetailsReminders(10);
$check('never two details WhatsApps within a day', $waN() === 1);
$ageWa();
$h->whatsAppDetailsReminders(10);
$check('with the final email, a day on: still no second WhatsApp (once per person, ever, 9 Dec 2026)', $waN() === 1);
// 5 Dec 2026 (Hashar Basha): reminders emailed days ago are not caught up; nor anyone who has given their details.
$late = $person('Late', []);
$aLate = $apply($late, $roleB, 'database');
$db->run('UPDATE whatsapp_queue SET created_at = NOW() - INTERVAL 30 DAY WHERE candidate_id = ?', [$late]);
$db->run('UPDATE questionnaires SET created_at = NOW() - INTERVAL 40 DAY WHERE candidate_id = ?', [$late]);
$h->askDatabaseAdds(10);
$qLate = (int) $db->col('SELECT id FROM questionnaires WHERE application_id = ? AND parent_id IS NULL ORDER BY id DESC LIMIT 1', [$aLate]);
$db->run('UPDATE whatsapp_queue SET created_at = NOW() - INTERVAL 30 DAY WHERE candidate_id = ?', [$late]);
$lateN = fn () => (int) $db->col("SELECT COUNT(*) FROM whatsapp_queue WHERE related_type = 'details_reminder' AND related_id = ?", [$qLate]);
$db->run('UPDATE questionnaires SET reminded_at = NOW() - INTERVAL 4 DAY, final_at = NOW() - INTERVAL 2 DAY, expires_at = NOW() + INTERVAL 5 DAY WHERE id = ?', [$qLate]);
$h->whatsAppDetailsReminders(10);
$check('email reminders sent days ago: no WhatsApp catch-up', $qLate > 0 && $lateN() === 0);
$db->run('UPDATE questionnaires SET final_at = NOW() WHERE id = ?', [$qLate]);
$db->run('UPDATE candidates SET ctc_expected_lpa = 4, notice_days = 30 WHERE id = ?', [$late]);
$h->whatsAppDetailsReminders(10);
$check('salary and notice already given: no reminder', $lateN() === 0);
$check('B10: nothing declined, nothing retried', $h->retryDeclined() === '');

echo "\nSalary typing slips (5 Dec 2026)\n";
$slip = ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 400, 'ctc_min_lpa' => null], 4.2);
$check('"400" LPA is a slip to check, never a miss', $slip['state'] === ScreeningChecklist::CHECK && str_contains($slip['text'], 'typing slip'), json_encode($slip));
$check('a real 7.25 LPA against 4.2 is still a miss', ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 7.25, 'ctc_min_lpa' => null], 4.2)['state'] === ScreeningChecklist::MISS);
$typo = $person('Typo', ['ctc_expected_lpa' => 400, 'notice_days' => 15]);
$aTypo = $apply($typo, $roleB);
$check('…so the application is left for you, not turned down', $review->decide($aTypo, []) === null && $stageOf($aTypo) === $first);

echo "\nMonthly figures typed as lakhs (test report S1, 9 Dec 2026)\n";
$m18 = ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 18, 'ctc_min_lpa' => 18], 2.6);
$check('"18" against a 2.6 L budget is to check, never a miss', $m18['state'] === ScreeningChecklist::CHECK && str_contains($m18['text'], 'monthly') && str_contains($m18['text'], '18,000'), json_encode($m18));
$check('7.25 against 4.2 is still a miss (under 3 times the budget)', ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 7.25, 'ctc_min_lpa' => null], 4.2)['state'] === ScreeningChecklist::MISS);
$m3x = ScreeningChecklist::salaryLine(['ctc_expected_lpa' => 9, 'ctc_min_lpa' => null, 'ctc_current_lpa' => 2.5], 5);
$check('more than 3 times their current pay is to check too', $m3x['state'] === ScreeningChecklist::CHECK, json_encode($m3x));
$monthly = $person('Monthly', ['ctc_expected_lpa' => 18, 'ctc_min_lpa' => 16, 'notice_days' => 15]);
$aMonthly = $apply($monthly, $roleB);
$check('…so that application is left for you, not turned down', $review->decide($aMonthly, ["Won't accept less than 16 LPA (budget up to 5 LPA)"]) === null && $stageOf($aMonthly) === $first);
[$keepM, $flagM] = \Eshcol\Ats\Services\FunctionRouting::overBand(['exp_min' => 1, 'exp_max' => 2, 'ctc_max_lpa' => 2.6, 'notice_max_days' => 30],
    ['ctc_expected_lpa' => 18, 'ctc_min_lpa' => null, 'notice_days' => 0], 4.0);
$check('over-experienced with a monthly-looking salary is kept, flagged', $keepM && str_contains($flagM, 'monthly'), $flagM);
$sal = $review->salaryRejections();
$check('Reports lists the earlier salary turn-down, still not taken forward', (bool) array_filter($sal, fn ($x) => (int) $x['application_id'] === $aDear));
$check('…and does not call 7 L against 5 L "monthly"', !array_filter($sal, fn ($x) => (int) $x['application_id'] === $aDear && $x['looks_monthly']));

echo "\nQuestions on the application form: answered by any email after them (5 Dec 2026)\n";
$q1 = ['id' => 1, 'direction' => 'in', 'source' => 'form', 'subject' => null, 'body' => 'Do you provide accommodation?', 'received_at' => '2026-12-05 18:05:00', 'read_at' => '2026-12-05 18:10:00'];
$toAnswer = fn (array $msgs) => array_column(CandidateMessages::conversations($msgs), 'to_answer', 'key')['form'] ?? null;
$check('a question nobody has answered is "to answer"', $toAnswer([$q1]) === true);
$check('an email of ours after it, on any subject, answers it', $toAnswer([$q1, ['id' => 2, 'direction' => 'out', 'source' => 'email', 'subject' => 'On the application form: Admin & HR Executive', 'body' => 'No.', 'received_at' => '2026-12-05 18:30:00', 'read_at' => null]]) === false);
$check('an email of ours from before the question does not', $toAnswer([$q1, ['id' => 3, 'direction' => 'out', 'source' => 'email', 'subject' => 'Thank you', 'body' => 'Hi', 'received_at' => '2026-12-05 09:00:00', 'read_at' => null]]) === true);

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

echo "\nScreening vs you (5 Dec 2026)\n";
[$revOf, $revRows] = $review->reversals(date('Y-m-d'), date('Y-m-d'));
$mine = array_filter($revRows, fn ($x) => in_array((int) $x['application_id'], [$aGood, $aDear], true));
$check('decisions nobody changed are counted as kept', $revOf >= 2 && !$mine);
$uidOwner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$failStage = (int) \Eshcol\Ats\Services\Stages::id($app, \Eshcol\Ats\Services\Stages::NOT_SUITABLE);
$db->insert('stage_history', ['application_id' => $aGood, 'from_stage_id' => $second, 'to_stage_id' => $failStage, 'user_id' => $uidOwner, 'note' => 'Not the right background', 'created_at' => date('Y-m-d H:i:s', time() + 5)]);
$db->insert('stage_history', ['application_id' => $aDear, 'from_stage_id' => $failStage, 'to_stage_id' => $first, 'user_id' => $uidOwner, 'note' => 'Brought back', 'created_at' => date('Y-m-d H:i:s', time() + 5)]);
[, $revRows] = $review->reversals(date('Y-m-d'), date('Y-m-d'));
$byApp = array_column($revRows, null, 'application_id');
$check('one Recruit approved and you turned down is listed', ($byApp[$aGood]['recruit'] ?? '') === 'approved' && ($byApp[$aGood]['now'] ?? '') !== '');
$check('one Recruit turned down and you brought back is listed', ($byApp[$aDear]['recruit'] ?? '') === 'future requirement', json_encode($byApp[$aDear] ?? null));

echo "\nRecommended by Recruit (31 Dec 2026)\n";
$S = \Eshcol\Ats\Services\Stages::class;
$review = (int) $S::id($app, $S::REVIEW);
$recSt = (int) $S::id($app, $S::RECOMMENDED);
$shortSt = (int) $S::id($app, $S::SHORTLISTED);
$sorts = array_column($db->all('SELECT id, sort FROM stages'), 'sort', 'id');
$check('the stage sits between Under Eshcol review and Shortlisted', $recSt > 0 && $sorts[$review] < $sorts[$recSt] && $sorts[$recSt] < $sorts[$shortSt]);
$check('it does not share its place with another stage', count(array_keys($sorts, $sorts[$recSt])) === 1);
$check('it is not "shortlisted": the client is still not named to them', !\Eshcol\Ats\Services\Shortlists::isShortlisted($app, $recSt));
$check('a candidate only ever hears "being reviewed"', \Eshcol\Ats\Services\AutoAnswers::plainStage('Recommended by Recruit') === 'their application is being reviewed');
$roleP = $mkRole($otherClient, 'Zz Auto Picks');
$rec = new \Eshcol\Ats\Services\RecruitShortlist($app);
$uidO = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$fine = ['ctc_min_lpa' => 4.0, 'ctc_expected_lpa' => 4.5, 'notice_days' => 15];
$atStage = function (string $name, array $f, int $stage, int $score) use ($person, $apply, $db, $roleP): int {
    $a = $apply($person($name, $f), $roleP);
    $db->run('UPDATE applications SET stage_id = ?, score = ? WHERE id = ?', [$stage, $score, $a]);
    return $a;
};
$pBest = $atStage('Best', $fine, $review, 90);
$pGood = $atStage('Good2', $fine, $review, 60);
$pOver = $atStage('Over2', ['ctc_min_lpa' => 6.5] + $fine, $review, 99);
$pDear = $atStage('Dear2', ['ctc_min_lpa' => 9.0, 'ctc_expected_lpa' => 9.5] + $fine, $review, 95);
$pBlank = $atStage('Blank2', ['ctc_min_lpa' => 4.0], $review, 97);
$pUnread = $atStage('Unread2', $fine, $review, 98);
$db->run('DELETE FROM suitability_checks WHERE application_id = ?', [$pUnread]);
$pQuiet = $atStage('Quiet2', $fine, $first, 96);
$pSent = $atStage('Sent2', $fine, $review, 99);
$slP = $db->insert('shortlists', ['role_id' => $roleP, 'token_hash' => hash('sha256', "zzp$tag"), 'token_enc' => 'x', 'to_email' => "c.$tag@clients.test", 'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days'))]);
$db->insert('shortlist_items', ['shortlist_id' => $slP, 'application_id' => $pSent, 'profile' => '{}']);
$roleRow = $db->one('SELECT * FROM roles WHERE id = ?', [$roleP]);
$ids = array_column($rec->eligible($roleRow), 'application_id');
$check('nothing missing: best score first; salary up to 35% over comes after, to check', $ids === [$pBest, $pGood, $pOver], json_encode([$ids, [$pBest, $pGood, $pOver]]));
$check('salary far over budget: never', !in_array($pDear, $ids, true));
$check('notice not known, or CV not yet read by Claude: not yet', !array_intersect([$pBlank, $pUnread], $ids));
$check('still waiting for their details: not yet', !in_array($pQuiet, $ids, true));
$check('already sent to the client once: not again', !in_array($pSent, $ids, true));
$check('the job moves them in', $rec->fill($roleP) === [3, 0] && $stageOf($pBest) === $recSt && $stageOf($pOver) === $recSt);
$check('a second run changes nothing', $rec->fill($roleP) === [0, 0]);
$picks = $rec->picks($roleP);
$check('the page lists them best first, with why and what to check', array_column($picks, 'application_id') === [$pBest, $pGood, $pOver] && str_starts_with($picks[0]['why'], 'Meets ')
    && str_contains(implode(' ', $picks[2]['to_check']), 'salary'), json_encode($picks[2] ?? null));
$w = array_column($rec->waiting(), 'count', 'id');
$check('My day counts them', ($w[$roleP] ?? 0) === 3);
[, $revNow] = (new AutoReview($app))->reversals(date('Y-m-d'), date('Y-m-d'));
$check('a recommendation is not counted as a turn-down', !in_array($pBest, array_map('intval', array_column($revNow, 'application_id')), true));
$pNext = $atStage('Next2', $fine, $review, 50);
$check('full (three an opening): the next one waits', $rec->fill($roleP) === [0, 0] && $stageOf($pNext) === $review);
$msg = (string) $rec->answer($roleP, $pBest, true, $uidO, true);
$check('Shortlist: moved to Shortlisted, and the next best steps up', $stageOf($pBest) === $shortSt && $stageOf($pNext) === $recSt && str_contains($msg, 'stepped up'), $msg);
$rec->answer($roleP, $pGood, false, $uidO, true);
$check('Not this one: back to Under Eshcol review', $stageOf($pGood) === $review);
$rec->fill($roleP);
$check('…and not recommended there again', $stageOf($pGood) === $review);
$check('answering twice does nothing', $rec->answer($roleP, $pGood, true, $uidO, true) === null && $stageOf($pGood) === $review);
$check('someone on another position cannot be moved through this one', $rec->answer($roleB, $pNext, true, $uidO, true) === null && $stageOf($pNext) === $recSt);
$db->run('UPDATE candidates SET ctc_min_lpa = 9, ctc_expected_lpa = 9 WHERE id = (SELECT candidate_id FROM applications WHERE id = ?)', [$pNext]);
$check('no longer fits (salary changed): taken back by itself', $rec->fill($roleP)[1] === 1 && $stageOf($pNext) === $review);
$db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$recSt, $pDear]);
$db->insert('stage_history', ['application_id' => $pDear, 'from_stage_id' => $review, 'to_stage_id' => $recSt, 'user_id' => $uidO, 'note' => null, 'by_hand' => 1]);
$check('someone you put there yourself stays', $rec->fill($roleP)[1] === 0 && $stageOf($pDear) === $recSt);
$db->insert('questionnaires', ['application_id' => $pQuiet, 'candidate_id' => (int) $db->col('SELECT candidate_id FROM applications WHERE id = ?', [$pQuiet]), 'role_id' => $roleP, 'status' => 'answered',
    'token_hash' => hash('sha256', "zzq$tag"), 'token_enc' => 'x', 'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')), 'answered_at' => date('Y-m-d H:i:s'), 'flags' => json_encode(['Says 9 years of experience; the CV suggests about 4 years'])]);
$rec->fill($roleP);
$check('details answered: in, straight from the first stage', $stageOf($pQuiet) === $recSt);
\Eshcol\Ats\Services\RecruitShortlist::forget();
$card = array_column($rec->picks($roleP), null, 'application_id')[$pQuiet] ?? null;
$check('…showing what their answers raised', str_contains(implode(' ', $card['to_check'] ?? []), 'They said: Says 9 years'));
$check('…and off "applications to review"', (bool) $db->col('SELECT reviewed_at FROM questionnaires WHERE application_id = ?', [$pQuiet]));
$check('three per opening, at least 3, at most 10', $rec::size(['positions' => 1]) === 3 && $rec::size(['positions' => 5]) === 10);
$check('nobody is sent anything', !$db->col('SELECT 1 FROM email_queue WHERE candidate_id IN (SELECT candidate_id FROM applications WHERE role_id = ?)', [$roleP])
    && !$db->col('SELECT 1 FROM whatsapp_queue WHERE candidate_id IN (SELECT candidate_id FROM applications WHERE role_id = ?)', [$roleP]));
$db->run("UPDATE roles SET status = 'on_hold' WHERE id = ?", [$roleP]);
$check('a position on hold: left alone', $rec->fill($roleP) === [0, 0]);
$db->run('DELETE FROM shortlists WHERE id = ?', [$slP]);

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
