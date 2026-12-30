<?php
/**
 * 30 Dec 2026: "Any graduate" is met by any degree (an MBA with a law degree scored 0), and each position's emails go
 * to the people chosen for it. Throwaway data, cleaned up. LOCAL ONLY. Run: php tests/graduate-contacts-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Graduate;
use Eshcol\Ats\Services\RoleContacts;
use Eshcol\Ats\Services\Scorer;
use Eshcol\Ats\Services\Skills;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = $bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};

echo "Which requirements mean \"any degree\"\n";
foreach (['Any graduate', 'Graduate', 'any degree', 'Graduation', "Bachelor's degree", 'Bachelor’s degree', 'Graduate in any discipline', 'Any Graduate (any stream)', 'Degree from a recognised university', 'A bachelor\'s degree in any field'] as $r) {
    $check("yes: $r", Graduate::asks($r));
}
foreach (['B.Com', 'MBA HR', 'Graduate engineer', 'Bachelor of Commerce', 'Postgraduate', 'Diploma', 'Engineering degree', 'Degree in Mechanical Engineering', 'Undergraduate student', ''] as $r) {
    $check("no: $r", !Graduate::asks($r));
}

echo "\nThe score\n";
$s = new Scorer(new Skills($db));
$q = fn (string $quals, string $cv = '', string $base = 'Any graduate') => $s->qualificationFit(['base' => $base, 'higher' => '', 'top' => ''], $quals, $cv)[0];
foreach (['MBA (HR), LLB', 'BA English Literature and Psychology', 'BE Electronics and Communication Engineering', 'B.Com, A&F', 'B.A Journalism & Mass Communication', 'b.tech mechanical', 'Bachelor of Laws', 'M.Sc Chemistry', 'BSc', 'PGDM Marketing', 'Bachelors in Commerce', 'BMS'] as $v) {
    $check("full marks: $v", $q($v) === 1.0);
}
foreach (['Diploma in Mechanical Engineering', 'HSC', '12th', 'B.Com (pursuing)', 'ITI Fitter'] as $v) {
    $check("no marks: $v", $q($v) === 0.0);
}
$check('one finished degree is enough beside one being studied', $q('MBA (pursuing), B.Sc Physics') === 1.0);
$check('no qualification read: the degree is found in the CV', $q('', "EDUCATION\nB.Com, University of Madras, 2015") === 1.0);
$check('a certificate read, the degree only in the CV (Madhan)', $q('Post-Graduate Certification in Business Analytics (PGCBA)', "EDUCATION\nB.Tech IT, 2012") === 1.0);
$check('ordinary words in a CV are not a degree', $q('', "ABOUT ME\nI want to be a master data analyst. Scrum Master. BEST EMPLOYEE.\nDiploma in EEE") === 0.0);
$check('"Graduate" beside a named degree', $q('BA History', '', 'English Literature, Graduate') === 1.0);
$check('a named degree is still looked for by name', $q('BA History', '', 'B.E.') === 0.0);

echo "\nWho gets a position's emails\n";
$tag = bin2hex(random_bytes(3));
$client = $db->insert('clients', ['name' => "ZZ Contacts $tag"]);
$other = $db->insert('clients', ['name' => "ZZ Contacts other $tag"]);
register_shutdown_function(function () use ($db, $client, $other, &$ok, &$bad) {
    $db->run('DELETE FROM roles WHERE client_id IN (?, ?)', [$client, $other]);
    $db->run('DELETE FROM client_contacts WHERE client_id IN (?, ?)', [$client, $other]);
    $db->run('DELETE FROM clients WHERE id IN (?, ?)', [$client, $other]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$ceo = $db->insert('client_contacts', ['client_id' => $client, 'name' => 'Ceo Person', 'email' => "ceo.$tag@example.com"]);
$hr = $db->insert('client_contacts', ['client_id' => $client, 'name' => 'Hr Person', 'email' => "hr.$tag@example.com"]);
$foreign = $db->insert('client_contacts', ['client_id' => $other, 'name' => 'Someone Else', 'email' => "else.$tag@example.com"]);
$role = fn (string $t, ?int $to = null, ?string $cc = null) => $db->insert('roles', ['client_id' => $client, 'title' => $t, 'status' => 'open', 'client_contact_id' => $to, 'client_cc_ids' => $cc]);
$RC = new RoleContacts($app);
$a = $RC->forRole($role('ZZ Not set'));
$check('not set: the main contact, no copies', $a['email'] === "ceo.$tag@example.com" && $a['cc'] === '');
$b = $RC->forRole($role('ZZ Recruiter', $hr, (string) $ceo));
$check('to the HR Manager, copy to the CEO', $b['email'] === "hr.$tag@example.com" && $b['cc'] === "ceo.$tag@example.com");
$c = $RC->forRole($role('ZZ HR Head', $ceo));
$check('to the CEO alone', $c['email'] === "ceo.$tag@example.com" && $c['cc'] === '');
$check('only this client\'s contacts are kept, never the same person twice', $RC->clean($client, $hr, [$ceo, $hr, $foreign]) === [$hr, (string) $ceo] && $RC->clean($client, $foreign, []) === [null, null]);
$check('a contact in use is known', $RC->usedBy($hr, $client) === ['ZZ Recruiter'] && $RC->usedBy($ceo, $client) === ['ZZ Recruiter', 'ZZ HR Head']);

echo "\nThe 6 pm interview email\n";
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$waiting = array_map('intval', array_column($db->all("SELECT id FROM interviews WHERE status = 'booked' AND client_notified_at IS NULL AND starts_at > NOW()"), 'id'));
if ($waiting) {
    $db->run('UPDATE interviews SET client_notified_at = NOW() WHERE id IN (' . implode(',', $waiting) . ')'); // other tests' leftovers
}
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$stage = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$people = [];
foreach (['ZZ Recruiter' => 'Rita Recruitercandidate', 'ZZ HR Head' => 'Hema Headcandidate'] as $title => $name) {
    $cid = $people[] = $db->insert('candidates', ['full_name' => $name, 'email' => strtolower(explode(' ', $name)[0]) . ".$tag@candidates.test"]);
    $ap = $db->insert('applications', ['role_id' => (int) $db->col('SELECT id FROM roles WHERE client_id = ? AND title = ?', [$client, $title]), 'candidate_id' => $cid, 'stage_id' => $stage]);
    $db->insert('interviews', ['application_id' => $ap, 'round' => 1, 'kind' => 'phone', 'starts_at' => date('Y-m-d 11:00:00', strtotime('+3 days')), 'duration_min' => 30, 'status' => 'booked', 'created_by' => $uid]);
}
(new \Eshcol\Ats\Services\Interviews($app))->clientDigest();
$sent = $db->all("SELECT to_email, html, meta FROM email_queue WHERE id > ? AND kind = 'client_interview' ORDER BY id", [$maxEmail]);
$toHr = array_values(array_filter($sent, fn ($m) => $m['to_email'] === "hr.$tag@example.com" || str_contains((string) $m['meta'], "hr.$tag@example.com")));
$toCeo = array_values(array_filter($sent, fn ($m) => $m['to_email'] === "ceo.$tag@example.com"));
$check('two emails, one for each set of people', count($sent) === 2 && count($toHr) === 1 && count($toCeo) === 1);
$check('the HR Manager sees the Recruiter interview only, with the CEO copied', str_contains($toHr[0]['html'] ?? '', 'Rita') && !str_contains($toHr[0]['html'] ?? '', 'Hema') && str_contains($toHr[0]['meta'] ?? '', "ceo.$tag@example.com"));
$check('the HR Head interview goes to the CEO, nobody at the client copied', str_contains($toCeo[0]['html'] ?? '', 'Hema') && !str_contains($toCeo[0]['meta'] ?? '', "hr.$tag@example.com"));
foreach ($people as $cid) {
    (new \Eshcol\Ats\Services\Retention($app))->delete($cid, 'manual', false);
}
$db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
$db->run('DELETE FROM client_contacts WHERE id = ?', [$hr]);
$check('the chosen person gone: back to the main contact, never twice', ($d = $RC->forRole((int) $db->col("SELECT id FROM roles WHERE client_id = ? AND title = 'ZZ Recruiter'", [$client])))['email'] === "ceo.$tag@example.com" && $d['cc'] === '');
