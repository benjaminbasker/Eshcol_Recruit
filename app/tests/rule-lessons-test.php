<?php
/**
 * Learning from your thumbs (plan 9.1, 10 Dec 2026): the rules you overruled, most first, with a suggested change.
 * Sources: Recruit decisions you reversed, and your thumbs down on a checklist.
 * LOCAL ONLY: throwaway "Zz Lesson" records. Run: php tests/rule-lessons-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoReview;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\RuleLessons;
use Eshcol\Ats\Services\ScreeningChecklist;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$stage = fn (string $name) => (int) $db->col('SELECT id FROM stages WHERE name = ? AND is_active = 1', [$name]);
$applied = $stage('Waiting for their details');
$future = $stage('Future requirement');
$review = $stage('Under Eshcol review');
$client = $db->insert('clients', ['name' => "ZZ Lesson $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Lesson Accountant ZZ$tag", 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0,
    'exp_min' => 2, 'exp_max' => 5, 'ctc_max_lpa' => 5, 'notice_max_days' => 30, 'opened_at' => date('Y-m-d')]);
$cands = [];
try {
    $person = function (string $name, array $f) use ($db, $tag, &$cands, $role, $applied): int {
        $phone = '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $c = $db->insert('candidates', $f + ['full_name' => "Zz Lesson $name $tag", 'email' => strtolower($name) . ".$tag@candidates.test", 'email_norm' => strtolower($name) . ".$tag@candidates.test",
            'phone' => $phone, 'phone_norm' => $phone, 'source' => 'manual', 'location' => 'Chennai', 'exp_months' => 36, 'exp_as_of' => date('Y-m-d')]);
        $cands[] = $c;
        return $db->insert('applications', ['candidate_id' => $c, 'role_id' => $role, 'stage_id' => $applied, 'source' => 'upload']);
    };
    // Recruit takes someone off, then you bring them back (a reversal).
    $reverse = function (int $a, string $why) use ($db, $applied, $future, $review, $owner): void {
        $db->insert('stage_history', ['application_id' => $a, 'from_stage_id' => $applied, 'to_stage_id' => $future, 'user_id' => $owner, 'note' => AutoReview::TAG . ": $why"]);
        $db->insert('stage_history', ['application_id' => $a, 'from_stage_id' => $future, 'to_stage_id' => $review, 'user_id' => $owner, 'note' => 'Brought back: fine for us']);
        $db->update('applications', ['stage_id' => $review], $a);
    };
    $s1 = $person('Sal1', ['ctc_min_lpa' => 6.4, 'notice_days' => 15]);   // 28% over a 5 L budget
    $s2 = $person('Sal2', ['ctc_min_lpa' => 6.2, 'notice_days' => 15]);   // 24% over
    $n1 = $person('Not1', ['ctc_min_lpa' => 4, 'notice_days' => 90]);      // 60 days over 30
    $reverse($s1, 'Expected salary: 6.4 L; the budget is up to 5 L.');
    $reverse($s2, 'Expected salary: 6.2 L; the budget is up to 5 L.');
    $reverse($n1, 'Notice period: 90 days; the client needs someone within 30 days.');
    // A thumbs down on a checklist where Experience was a miss.
    $e1 = $person('Exp1', ['ctc_min_lpa' => 4, 'notice_days' => 15, 'exp_months' => 12]);
    $db->run('INSERT INTO screening_feedback (application_id, user_id, verdict, note, snapshot, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
        [$e1, $owner, 'down', 'One year is enough here', json_encode([['key' => 'exp', 'label' => 'Experience', 'state' => ScreeningChecklist::MISS, 'text' => '1 year'],
            ['key' => 'salary', 'label' => 'Expected salary', 'state' => ScreeningChecklist::OK, 'text' => '4 L']])]);

    echo "Reading the notes\n";
    $check('a note naming salary and a place', RuleLessons::rulesInNote('By Recruit: Expected salary: 9 L; Not able to work in Pune') === ['salary', 'place']);
    $check('last month is the full calendar month before', RuleLessons::lastMonth('2026-12-10') === ['2026-11-01', '2026-11-30'] && RuleLessons::lastMonth('2027-01-03') === ['2026-12-01', '2026-12-31']);

    echo "\nThe lessons\n";
    $today = date('Y-m-d');
    $all = (new RuleLessons($app))->lessons($today, $today);
    $mine = [];
    foreach ($all as $l) {
        $ids = array_map(fn ($p) => (int) $p['application_id'], $l['people']);
        $n = count(array_intersect($ids, [$s1, $s2, $n1, $e1]));
        if ($n) {
            $mine[$l['key']] = $l + ['mine' => $n];
        }
    }
    $check('salary, notice and experience each counted', isset($mine['salary'], $mine['notice'], $mine['exp']) && $mine['salary']['mine'] === 2 && $mine['notice']['mine'] === 1 && $mine['exp']['mine'] === 1, implode(',', array_keys($mine)));
    $check('salary: "Up to 30% over the budget" (the two were 28% and 24% over; Recruit allows 20%)', str_starts_with($mine['salary']['suggestion'] ?? '', 'Up to 30% over the budget'), $mine['salary']['suggestion'] ?? '');
    $check('notice: "Up to 60 days over" the limit', str_starts_with($mine['notice']['suggestion'] ?? '', 'Up to 60 days over'), $mine['notice']['suggestion'] ?? '');
    $check('experience: kept someone 1 year below the band', str_contains($mine['exp']['suggestion'] ?? '', 'below by 1'), $mine['exp']['suggestion'] ?? '');
    $check('your note is kept with each person', ($mine['exp']['people'][0]['note'] ?? '') === 'One year is enough here');
    $check('nothing for a period with no changes', (new RuleLessons($app))->lessons('2001-01-01', '2001-01-31') === []);
} finally {
    foreach ($cands as $c) {
        (new Retention($app))->delete($c, 'manual', false);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
