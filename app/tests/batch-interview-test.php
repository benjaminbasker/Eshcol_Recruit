<?php
/**
 * 22 Dec 2026 (Benjamin): "Can I fix the same time to multiple candidates?" For a client marked for interviews in a
 * batch (HINE), everyone ticked is booked for one in-person reporting time, each with their own letter; other clients
 * keep the one-at-a-time check.
 * Run: php tests/batch-interview-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Interviews as I;
use Eshcol\Ats\Services\Stages;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new \Eshcol\Ats\Services\Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$tag = bin2hex(random_bytes(3));
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$submitted = (int) Stages::id($app, Stages::SUBMITTED);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$batchCl = $db->insert('clients', ['name' => "ZZ Batch $tag", 'interview_address' => 'Zz Plant, Gate 1', 'maps_url' => 'https://maps.example/zz', 'batch_interviews' => 1,
    'interview_note' => "About the interview day\n- Ask for Zz at the gate."]);
$oneCl = $db->insert('clients', ['name' => "ZZ OneByOne $tag", 'interview_address' => 'Zz Office']);
$role = $db->insert('roles', ['client_id' => $batchCl, 'title' => "ZZ Batch Trainee $tag", 'location' => 'Zz', 'status' => 'open']);
$role2 = $db->insert('roles', ['client_id' => $oneCl, 'title' => "ZZ One Role $tag", 'location' => 'Zz', 'status' => 'open']);
$cands = [];
$person = function (string $name, int $roleId, int $stage, ?string $email = 'x') use ($db, $tag, &$cands): int {
    $cid = $db->insert('candidates', ['full_name' => "Zz $name", 'first_name' => $name, 'email' => $email === null ? null : "zz.batch.$name.$tag@example.test"]);
    $cands[] = $cid;
    return $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $roleId, 'stage_id' => $stage]);
};
try {
    $svc = new I($app);
    $a1 = $person('Asha', $role, $submitted);
    $a2 = $person('Bala', $role, $submitted);
    $a3 = $person('Chitra', $role, $submitted);
    $early = $person('Deepa', $role, $first);          // still waiting for their details: not ready
    $noMail = $person('Esha', $role, $submitted, null);  // no email: not ready

    echo "Who is ready\n";
    $ready = array_column($svc->batchReady($role, 1), 'application_id');
    $check('submitted to the client: ready (Asha, Bala, Chitra)', !array_diff([$a1, $a2, $a3], $ready));
    $check('waiting for their details, or no email: not ready', !in_array($early, $ready, true) && !in_array($noMail, $ready, true));
    $check('a batch client is known; others are not', I::batchClient($app, $batchCl) && !I::batchClient($app, $oneCl));

    echo "\nOne time for all\n";
    $when = date('Y-m-d\T10:00', strtotime('+3 days'));
    [$n, $not] = $svc->bookBatch($role, 1, [$a1, $a2, $a3, $early], $when, 120, $uid);
    $check('three booked at the same time', $n === 3, implode(' | ', $not));
    $check('the one not ready is named, not booked', count($not) === 1 && str_contains($not[0], 'not ready'));
    $times = $db->all("SELECT starts_at, kind, address, duration_min FROM interviews WHERE application_id IN ($a1, $a2, $a3) AND status = 'booked'");
    $check('same time, in person at the client\'s address, 2 hours', count($times) === 3 && count(array_unique(array_column($times, 'starts_at'))) === 1
        && array_unique(array_column($times, 'kind')) === ['in_person'] && $times[0]['address'] === 'Zz Plant, Gate 1' && (int) $times[0]['duration_min'] === 120);
    $letters = (int) $db->col("SELECT COUNT(*) FROM email_queue WHERE id > ? AND to_email LIKE ? AND text LIKE '%Ask for Zz at the gate%'", [$maxEmail, "zz.batch.%.$tag@example.test"]);
    $check('each gets their own letter, with the client\'s note', $letters === 3, "letters: $letters");
    $check('booked ones leave the list', !array_intersect([$a1, $a2, $a3], array_column($svc->batchReady($role, 1), 'application_id')));
    [$n2] = $svc->bookBatch($role, 1, [$a1], $when, 120, $uid);
    $check('booking the same person again is refused (already booked)', $n2 === 0);

    echo "\nOther clients keep one at a time\n";
    $b1 = $person('Farid', $role2, $submitted);
    $b2 = $person('Gita', $role2, $submitted);
    [$ok1] = $svc->book($b1, 1, 'in_person', $when, 60, [], $uid);
    [$ok2, $msg2] = $svc->book($b2, 1, 'in_person', $when, 60, [], $uid);
    $check('a one-to-one client: a second booking at the same time is refused', $ok1 && !$ok2 && str_contains($msg2, 'already booked'), $msg2);
    [$n3, $not3] = $svc->bookBatch($role2, 1, [$b2], $when, 60, $uid);
    $check('…and "book a batch" is not offered for it', $n3 === 0 && str_contains($not3[0] ?? '', 'not set for interviews in a batch'));

    echo "\nDay and time as buttons (22 Dec 2026)\n";
    $check('a day button and a time button', I::postedWhen(['when_date' => '2026-12-23', 'when_time' => '11:00']) === '2026-12-23 11:00');
    $check('"Another day" and "Another time" win over the buttons', I::postedWhen(['when_date' => '2026-12-23', 'when_date_other' => '2027-01-08', 'when_time' => '11:00', 'when_time_other' => '14:15']) === '2027-01-08 14:15');
    $check('half a choice: nothing (so "Choose a date and time" shows)', I::postedWhen(['when_date' => '2026-12-23']) === '' && I::postedWhen(['when_time' => '11:00']) === '');
    $check('the old single field still works', I::postedWhen(['when' => '2026-12-23T11:00']) === '2026-12-23T11:00');
    $views = ['views/candidates/_interviews.php', 'views/roles/_interviews.php', 'views/calendar/index.php'];
    $check('no browser date-and-time wheel left in the booking forms', !array_filter($views, fn ($v) => str_contains((string) file_get_contents(dirname(__DIR__) . "/$v"), 'datetime-local')));
    $check('Book directly, Change the time, Book a batch and the calendar use the buttons', count(array_filter($views, fn ($v) => str_contains((string) file_get_contents(dirname(__DIR__) . "/$v"), 'partials/when_picker.php'))) === 3);
    $i = 'the page\'s own $i';
    $wpId = 'zz';
    $wpValue = strtotime('tomorrow 11:00');
    ob_start();
    include dirname(__DIR__) . '/views/partials/when_picker.php';
    $html = (string) ob_get_clean();
    $check('the picker shows day and time buttons', substr_count($html, 'name="when_date"') >= 12 && str_contains($html, 'value="11:00"') && str_contains($html, '11:00 AM'));
    $check('Change the time: the booked day and time come ticked', (bool) preg_match('~name="when_date" value="' . date('Y-m-d', $wpValue) . '" checked~', $html) || date('N', $wpValue) === '7');
    $check('…and 11:00 is ticked', str_contains($html, 'name="when_time" value="11:00" checked'));
    $check('the picker never overwrites the page\'s variables', $i === 'the page\'s own $i');
    echo "\nThe pages\n";
    $view = (string) file_get_contents(dirname(__DIR__) . '/views/roles/_interviews.php');
    $check('the position page has "Book a batch" for a batch client', str_contains($view, 'Book a batch: one time for everyone ticked') && str_contains($view, '/interviews/batch') && str_contains($view, 'data-check-all="batch[]"'));
    $check('the route is there', str_contains((string) file_get_contents(dirname(__DIR__) . '/routes.php'), "'/roles/{id}/interviews/batch'"));
    $check('the client form has the tick', str_contains((string) file_get_contents(dirname(__DIR__) . '/views/clients/form.php'), 'name="batch_interviews"'));
    $mig = (string) file_get_contents(dirname(__DIR__) . '/migrations/124_client_batch_interviews.sql');
    $check('update 124: the column, and HINE set for a batch', str_contains($mig, 'ADD COLUMN IF NOT EXISTS batch_interviews') && str_contains($mig, "WHERE id = 5 AND name LIKE 'HINE%'"));
} finally {
    if ($cands) {
        $in = implode(',', $cands);
        $db->run("DELETE FROM email_queue WHERE id > ? AND (candidate_id IN ($in) OR to_email LIKE ?)", [$maxEmail, "%$tag%"]);
        $db->run("DELETE FROM candidates WHERE id IN ($in)");
    }
    $db->run("DELETE FROM roles WHERE id IN ($role, $role2)");
    $db->run("DELETE FROM clients WHERE id IN ($batchCl, $oneCl)");
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
