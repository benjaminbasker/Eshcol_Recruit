<?php
/**
 * The Trainee Technicians full-details email, sent by itself, one version per position (Benjamin, 21 Dec 2026): who gets which, who never does,
 * once only, an hour after applying, the files, and the wording rules. LOCAL ONLY: throwaway "ZZ" records.
 * Run: php tests/trainee-details-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\TraineeDetailsEmail as T;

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
$stage = fn (string $sql) => (int) $db->col("SELECT id FROM stages WHERE $sql ORDER BY sort LIMIT 1");
$first = $stage("kind = 'active'");
$future = $stage("kind = 'hold'");
$notSuitable = $stage("name = 'Not suitable'");
$withdrew = $stage("name = 'Withdrew'");
$hired = $stage("kind = 'success'");

$cl = $db->insert('clients', ['name' => "ZZ Trainee client $tag"]);
$fresh = $db->insert('roles', ['client_id' => $cl, 'title' => "Trainee Technicians (ZZ Freshers $tag)", 'status' => 'open', 'code' => 'ZZT-' . random_int(1000, 9999)]);
$exp = $db->insert('roles', ['client_id' => $cl, 'title' => "Trainee Technicians (ZZ Experienced $tag)", 'status' => 'open', 'code' => 'ZZT-' . random_int(1000, 9999)]);
$closed = $db->insert('roles', ['client_id' => $cl, 'title' => "Trainee Technicians (ZZ Closed $tag)", 'status' => 'filled', 'code' => 'ZZT-' . random_int(1000, 9999)]);
$other = $db->insert('roles', ['client_id' => $cl, 'title' => "Accounts ZZ $tag", 'status' => 'open', 'code' => 'ZZT-' . random_int(1000, 9999)]);
$db->insert('documents', ['owner_type' => 'role', 'owner_id' => $fresh, 'kind' => 'jd', 'original_name' => 'Zz Trainee JD.pdf', 'storage_path' => 'zz/tjd.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10]);

$old = date('Y-m-d H:i:s', strtotime('-2 hours'));
$person = function (string $name, array $apps, array $extra = []) use ($db, $tag, $old): int {
    $id = $db->insert('candidates', ['full_name' => "Zz $name $tag", 'email' => 'zz.' . strtolower(str_replace(' ', '', $name)) . ".$tag@example.test", 'source' => 'manual'] + $extra);
    foreach ($apps as [$role, $stageId, $at]) {
        $db->insert('applications', ['candidate_id' => $id, 'role_id' => $role, 'stage_id' => $stageId, 'applied_at' => $at ?? $old]);
    }
    return $id;
};
$asha = $person('Asha', [[$fresh, $first, null]]);
$bala = $person('Bala', [[$fresh, $future, null], [$exp, $first, null]]);         // in play on Experienced, held on Freshers
$lata = $person('Lata', [[$fresh, $first, null], [$exp, $first, null]]);          // in play on both: not decided
$mani = $person('Mani', [[$fresh, $future, null]]);                          // one position, held: decided
$nila = $person('Nila', [[$fresh, $future, null], [$exp, $future, null]]);        // held on both: not decided
$chitra = $person('Chitra', [[$fresh, $notSuitable, null]]);                      // screened out
$deepa = $person('Deepa', [[$exp, $notSuitable, null], [$fresh, $first, null]]);  // out on one, fine on the other
$esha = $person('Esha', [[$fresh, $first, null], [$exp, $withdrew, null]]);       // withdrew
$farid = $person('Farid', [[$fresh, $first, date('Y-m-d H:i:s')]]);               // just applied
$gita = $person('Gita', [[$fresh, $first, null]], ['do_not_contact' => 1]);
$hari = $person('Hari', [[$closed, $first, null]]);                                // position not open
$indu = $person('Indu', [[$other, $first, null]]);                                 // another job
$jai = $person('Jai', [[$fresh, $first, null]]);                                   // on the skip list
$kavi = $person('Kavi', [[$fresh, $hired, null], [$exp, $first, null]]);           // already selected
$all = [$asha, $bala, $chitra, $deepa, $esha, $farid, $gita, $hari, $indu, $jai, $kavi, $lata, $mani, $nila];
$keepSkip = $app->setting('trainee_details_skip', '');
$db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['trainee_details_skip', trim($keepSkip . ',' . $jai, ',')]);

try {
    $T = new T($app);
    echo "Who is due\n";
    $dueRows = $T->due(100, $all);
    $v = array_column($dueRows, 'variant', 'candidate_id');
    $due = array_column($dueRows, 'candidate_id');
    sort($due);
    $want = [$asha, $bala, $deepa, $mani];
    sort($want);
    $check('due: passed screening on an open trainee position, an hour on (' . implode(',', $due) . ')', $due === $want);
    $check('someone on both positions appears once', count(array_keys($due, $bala)) === 1);
    $check('each gets their decided position\'s version: Asha, Deepa, Mani freshers; Bala experienced', ($v[$asha] ?? '') === 'fresh' && ($v[$deepa] ?? '') === 'fresh'
        && ($v[$mani] ?? '') === 'fresh' && ($v[$bala] ?? '') === 'exp');
    $check('in play on both, or held on both: waits until decided (Lata, Nila)', !in_array($lata, $due, true) && !in_array($nila, $due, true));
    $check('turned down on one position but fine on the other: still gets it', in_array($deepa, $due, true));
    foreach (['Chitra (screened out)' => $chitra, 'Esha (withdrew)' => $esha, 'Farid (applied minutes ago)' => $farid, 'Gita (do not contact)' => $gita,
        'Hari (position filled)' => $hari, 'Indu (another job)' => $indu, 'Jai (skip list)' => $jai, 'Kavi (selected)' => $kavi] as $who => $id) {
        $check("left out: $who", !in_array($id, $due, true));
    }

    echo "Sending\n";
    $line = $T->run(100, $all);
    $check('the run says how many it queued (' . $line . ')', str_contains($line, '4 queued (3 freshers, 1 experienced)'));
    $msgs = $db->all('SELECT m.candidate_id, m.subject, m.body, e.meta FROM candidate_messages m JOIN email_queue e ON e.id = m.email_id WHERE m.direction = \'out\' AND m.subject IN (?, ?) AND m.candidate_id IN (' . implode(',', $all) . ')', array_column(T::VARIANTS, 'subject'));
    foreach (['fresh', 'exp'] as $vv) {
        $check("$vv: the hours are 8:30 am to 5:50 pm (22 Dec 2026)", str_contains(T::email($vv)[1], '8:30 am to 5:50 pm') && !str_contains(T::email($vv)[1], '6:00 pm'));
    }
    $check('four emails, one each', count($msgs) === 4 && count(array_unique(array_column($msgs, 'candidate_id'))) === 4);
    $balaMsg = array_values(array_filter($msgs, fn ($m) => (int) $m['candidate_id'] === $bala))[0] ?? [];
    $check('the experienced email shows only ₹23,200; the freshers one only ₹21,500', str_contains((string) ($balaMsg['body'] ?? ''), '₹23,200') && !str_contains((string) ($balaMsg['body'] ?? ''), '₹21,500')
        && str_contains((string) ($balaMsg['subject'] ?? ''), '(Experienced)'));
    $asMsg = array_values(array_filter($msgs, fn ($m) => (int) $m['candidate_id'] === $asha))[0] ?? [];
    $check('personal: "Dear Zz," (their first name)', str_starts_with((string) ($asMsg['body'] ?? ''), 'Dear Zz,'));
    $att = array_column((array) (json_decode((string) ($asMsg['meta'] ?? ''), true)['attachments'] ?? []), 'name');
    $check('the position\'s files go with it (' . implode(', ', $att) . ')', count($att) >= 1);
    // 21 Dec 2026: still waiting for their details -> their own form link in section 9; a held person gets none.
    $maniMsg = array_values(array_filter($msgs, fn ($m) => (int) $m['candidate_id'] === $mani))[0] ?? [];
    $check('waiting for their details: the email carries their own form link', (bool) preg_match('~please also complete your details on this short form.*\n\S+/q/[A-Za-z0-9_-]{20,}~s', (string) ($asMsg['body'] ?? '')));
    $qOpen = (int) $db->col("SELECT COUNT(*) FROM questionnaires q JOIN applications a ON a.id = q.application_id WHERE a.candidate_id = ? AND q.status = 'sent'", [$asha]);
    $check('one open form made for that position', $qOpen === 1);
    $check('held on one position: no form link', !str_contains((string) ($maniMsg['body'] ?? ''), '/q/') && !str_contains((string) ($maniMsg['body'] ?? ''), 'short form'));
    $html = \Eshcol\Ats\Services\CandidateMessages::personal("See https://recruit.example/q/Abc_12-x.\n\nThanks", ['Benjamin'])[0];
    $check('a web address in a personal email is a link they can tap', str_contains($html, '<a href="https://recruit.example/q/Abc_12-x"'));
    $check('linkFor reuses the open form', (new \Eshcol\Ats\Services\Questionnaires($app))->linkFor((int) $db->col('SELECT id FROM applications WHERE candidate_id = ?', [$asha])) !== ''
        && (int) $db->col("SELECT COUNT(*) FROM questionnaires q JOIN applications a ON a.id = q.application_id WHERE a.candidate_id = ?", [$asha]) === 1);
    $check('a second run sends nothing more', $T->run(100, $all) === '' && count($T->due(100, $all)) === 0);
    $check('switched off with trainee_details_auto = 0', (function () use ($db, $app) {
        $db->run('INSERT INTO settings (k, v) VALUES (\'trainee_details_auto\', \'0\') ON DUPLICATE KEY UPDATE v = \'0\'');
        $off = !T::enabled($app);
        $db->run('UPDATE settings SET v = \'1\' WHERE k = \'trainee_details_auto\'');
        return $off && T::enabled($app);
    })());

    echo "The wording\n";
    [$fs, $fb] = T::email('fresh');
    [$es, $eb] = T::email('exp');
    $b = $fb . $eb;
    $check('freshers: ₹21,500 / about ₹19,500, freshers only, no experienced pay, up to 2 years B.E. or diploma below 4', str_contains($fb, '₹21,500') && str_contains($fb, '₹19,500') && !str_contains($fb, '₹23,200') && str_contains($fb, 'freshers, or with up to 2 years') && str_contains($fb, 'with less than 4 years of experience') && str_contains($fs, '(Freshers)'));
    $check('experienced: ₹23,200 / about ₹21,200, B.E. 2+ years or diploma 4 to 5, no freshers pay', str_contains($eb, '₹23,200') && str_contains($eb, '₹21,200') && !str_contains($eb, '₹21,500') && str_contains($eb, 'B.E. / B.Tech with 2 years of experience or more') && str_contains($eb, 'Diploma holders with 4 to 5 years of experience') && str_contains($es, '(Experienced)'));
    $check('no placeholder left in either', !str_contains($b, '{who}') && !str_contains($b, '{pay}'));
    $check('which version: by the position title', T::variant('Trainee Technicians (Experienced)') === 'exp' && T::variant('Trainee Technicians (Freshers)') === 'fresh');
    $check('names HINE and Eshcol as the employer', str_contains($b, 'HINE Hydraulics India') && str_contains($b, 'employed by Eshcol Global Services'));
    $check('"Leave benefits", never "paid leave"', str_contains($b, 'Leave benefits') && stripos($b, 'paid leave') === false);
    $check('no em dashes, no markdown stars', !str_contains($b, '—') && !str_contains($b, '**'));
    $check('asks for interest, joining date and area', str_contains($b, 'Yes, I am interested') && str_contains($b, 'earliest date') && str_contains($b, 'travel from'));
    $check('the cron runs it, 8 am to 8 pm, every 10 minutes', (bool) preg_match("~'trainee_details' => \[fn \(\) => \\\$dueEvery\('trainee_details', 10\)~", (string) file_get_contents(dirname(__DIR__) . '/bin/cron.php')));
    $mig = (string) file_get_contents(dirname(__DIR__) . '/migrations/121_trainee_details_email.sql');
    $check('update 121: on, Prathas and Sarpudin skipped, experienced pay in the JD', str_contains($mig, "'trainee_details_auto', '1'") && str_contains($mig, "'1681,1676'") && str_contains($mig, '₹23,200'));
    $mig2 = (string) file_get_contents(dirname(__DIR__) . '/migrations/122_trainee_freshers_diploma_years.sql');
    $check('update 122: HIN-0269 says Diploma up to 3 years', str_contains($mig2, 'Diploma 3 to 5 years.') && str_contains($mig2, 'Diploma up to 3 years.') && str_contains($mig2, 'id = 269'));
} finally {
    $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['trainee_details_skip', $keepSkip]);
    $in = implode(',', $all);
    $db->run("DELETE FROM email_queue WHERE candidate_id IN ($in)");
    $db->run("DELETE FROM questionnaires WHERE candidate_id IN ($in)");
    $db->run("DELETE FROM candidates WHERE id IN ($in)");
    $db->run("DELETE FROM documents WHERE owner_type = 'role' AND owner_id = ?", [$fresh]);
    $db->run("DELETE FROM roles WHERE id IN ($fresh, $exp, $closed, $other)");
    $db->run('DELETE FROM clients WHERE id = ?', [$cl]);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
