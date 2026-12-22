<?php
/**
 * 22 Dec 2026 (Benjamin): a client's own note for in-person interviews (HINE: one round, ask for Rajakumari at the
 * gate, documents to bring, own transport on the day) goes into the interview letter after the address and map,
 * into the reminder on the day, and into the facts the automatic answers may use.
 * Run: php tests/interview-note-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoAnswers;
use Eshcol\Ats\Services\Interviews as I;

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

echo "Placing the note (pure)\n";
$tpl = "Intro line.\n\nDate & Time: x\nLocation: y\nMap Link: z\n\nFor your reference, files.\n\nAll the best.";
$out = I::withNote($tpl, "About the day\n- one round");
$check('after the paragraph with the address and map', str_contains($out, "Map Link: z\n\nAbout the day\n- one round\n\nFor your reference"), $out);
$check('no note: the letter is unchanged', I::withNote($tpl, '') === $tpl);
$check('where the template puts {{interview_note}}', I::withNote("A\n\n{{interview_note}}\n\nB", 'N') === "A\n\nN\n\nB");
$check('{{interview_note}} with no note leaves no gap', I::withNote("A\n\n{{interview_note}}\n\nB", '') === "A\n\nB");
$check('no address in the template: at the end', I::withNote("A\n\nB", 'N') === "A\n\nB\n\nN");

echo "\nThe letter and the reminder\n";
$tag = bin2hex(random_bytes(3));
$note = "About the interview day\n- There is one round of interview.\n- Ask for Zz Person at the gate.";
$cl = $db->insert('clients', ['name' => "ZZ Note Client $tag", 'interview_address' => 'Plant, Zz Road', 'maps_url' => 'https://maps.example/zz', 'interview_note' => $note]);
$role = $db->insert('roles', ['client_id' => $cl, 'title' => "ZZ Note Trainee $tag", 'location' => 'Zz', 'status' => 'open', 'engagement' => 'staffing']);
$cid = $db->insert('candidates', ['full_name' => 'Zz Note Asha', 'first_name' => 'Asha', 'email' => "zz.note.$tag@example.test"]);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$appId = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $first]);
try {
    $svc = new I($app);
    $a = $svc->application($appId);
    $check('the application carries the client\'s note', I::note($a) === $note);
    $iv = ['id' => 1, 'kind' => 'in_person', 'starts_at' => date('Y-m-d 10:00:00', strtotime('+2 days')), 'address' => 'Plant, Zz Road', 'maps_url' => 'https://maps.example/zz',
        'meeting_link' => '', 'round' => 1, 'duration_min' => 60];
    [, $body] = $svc->letter($iv, $a);
    $check('in-person letter: the note follows the address and map', (bool) preg_match('~Map Link: https://maps\.example/zz\s*\n\nAbout the interview day\n- There is one round~', $body), $body);
    $check('the letter still opens "Dear Asha,"', str_starts_with($body, 'Dear Asha,'));
    [, $vbody] = $svc->letter(['kind' => 'virtual', 'meeting_link' => 'https://meet.google.com/x'] + $iv, $a);
    $check('online interview: no gate note', !str_contains($vbody, 'About the interview day'));
    $r = $svc->reminder($iv, $a);
    $texts = array_column($r['action']['paras'], 1);
    $check('the reminder on the day carries the note', in_array($note, $texts, true));
    $check('…as bullets in the email', str_contains($r['action']['paras'][1][0] ?? '', '&bull;'));
    $facts = (new AutoAnswers($app))->facts($db->one('SELECT * FROM candidates WHERE id = ?', [$cid]));
    $check('automatic answers may use it', str_contains($facts, 'For an in-person interview with this employer') && str_contains($facts, 'Ask for Zz Person at the gate'));
} finally {
    $db->run('DELETE FROM questionnaires WHERE candidate_id = ?', [$cid]);
    $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
    $db->run('DELETE FROM roles WHERE id = ?', [$role]);
    $db->run('DELETE FROM clients WHERE id = ?', [$cl]);
}

echo "\nHINE's note (update 123)\n";
$mig = (string) file_get_contents(dirname(__DIR__) . '/migrations/123_client_interview_note.sql');
$check('adds the column', str_contains($mig, 'ADD COLUMN IF NOT EXISTS interview_note TEXT'));
$check('one round; Rajakumari, General Manager - HR, at the factory gate; tell the security', str_contains($mig, 'one round of interview') && str_contains($mig, 'ask for Rajakumari, General Manager - HR')
    && str_contains($mig, 'factory gate') && str_contains($mig, 'Tell the security'));
$check('own transport on the day (auto, Rapido); company transport on working days', str_contains($mig, 'an auto or Rapido') && str_contains($mig, 'Company transport is provided on regular working days'));
$check('documents: printed CV, certificates and mark sheets, photo ID', str_contains($mig, 'printed copies of your CV') && str_contains($mig, 'mark sheets') && str_contains($mig, 'photo ID'));
$check('her phone number is not given (his choice); our WhatsApp is', !str_contains($mig, '89398') && !str_contains($mig, '8939843657') && str_contains($mig, '81228 12340'));
$check('only HINE, and never over a note he has typed', str_contains($mig, "WHERE id = 5 AND name LIKE 'HINE%' AND (interview_note IS NULL OR interview_note = '')"));
$check('no em dashes', !str_contains($mig, "\u{2014}"));
$check('the client form has the field', str_contains((string) file_get_contents(dirname(__DIR__) . '/views/clients/form.php'), 'name="interview_note"')
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Controllers/ClientController.php'), "'interview_note' => \$this->str('interview_note', 2000)"));

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
