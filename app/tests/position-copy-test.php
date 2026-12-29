<?php
/**
 * HINE's "Trainee Technicians (Experienced)" made once as a copy of the freshers' position (15 Dec 2026): own windows
 * (B.E. 2+ years, Diploma 5+ years), the same requirements and questions, made only once.
 * Throwaway data. LOCAL ONLY. Run: php tests/position-copy-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\FunctionRouting;
use Eshcol\Ats\Services\PositionCopy;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = substr(md5((string) microtime(true)), 0, 6);
$clientId = $db->insert('clients', ['name' => "HINE ZZ $tag", 'interview_address' => 'Tiruvallur']);
$was = $db->col("SELECT v FROM settings WHERE k = 'hine_experienced_20261215'");
$db->run("DELETE FROM settings WHERE k = 'hine_experienced_20261215'");
register_shutdown_function(function () use ($db, $clientId, $was, &$ok, &$bad) {
    $db->run("DELETE FROM settings WHERE k = 'hine_experienced_20261215'");
    if ($was !== null) {
        $db->run("INSERT INTO settings (k, v) VALUES ('hine_experienced_20261215', ?)", [$was]);
    }
    $db->run('DELETE FROM roles WHERE client_id = ?', [$clientId]);
    $db->run('DELETE FROM clients WHERE id = ?', [$clientId]);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});
$fresh = $db->insert('roles', ['client_id' => $clientId, 'title' => 'Trainee Technicians (Freshers)', 'location' => 'Tiruvallur', 'status' => 'open',
    'location_scope' => 'tiers', 'eng_branches' => 'eee,mechanical', 'exp_min' => 0, 'exp_max' => 5, 'must_any' => 1,
    'exp_by_qual' => json_encode(['degree' => [0, 2], 'diploma' => [3, 5]]),
    'jd_text' => "Trainee Technicians, Fresh Engineering Graduates\nWho can apply: B.E. freshers up to 2 years; Diploma with 3 to 5 years.\nWork: assembly, quality, testing, warehouse."]);
foreach (['Assembly', 'Quality', 'Testing', 'Warehouse'] as $i => $v) {
    $db->insert('role_criteria', ['role_id' => $fresh, 'kind' => 'must', 'value' => $v, 'sort' => $i]);
}
$db->insert('role_questions', ['role_id' => $fresh, 'sort' => 0, 'kind' => 'yesno', 'prompt' => 'Can you work in shifts?']);

$pc = new PositionCopy($app);
$id = $pc->hineExperienced();
$check('the experienced position is made', $id !== null);
$r = $db->one('SELECT * FROM roles WHERE id = ?', [(int) $id]);
$check('its title', $r['title'] === 'Trainee Technicians (Experienced)');
$check('its own windows: B.E. 2+ years, Diploma 5+ years', json_decode((string) $r['exp_by_qual'], true) === ['degree' => [2, 30], 'diploma' => [5, 30]]);
$check('same place, branches and "any one is enough"', $r['location'] === 'Tiruvallur' && $r['eng_branches'] === 'eee,mechanical' && (int) $r['must_any'] === 1 && $r['location_scope'] === 'tiers');
$check('its own code', preg_match('/^HIN-\d{4,}$/', (string) $r['code']) === 1);
$check('the four must-haves copied', (int) $db->col("SELECT COUNT(*) FROM role_criteria WHERE role_id = ? AND kind = 'must'", [$id]) === 4);
$check('the screening question copied', (int) $db->col('SELECT COUNT(*) FROM role_questions WHERE role_id = ?', [$id]) === 1);
$check('the description says who can apply', str_contains((string) $r['jd_text'], '2 years of experience or more') && str_contains((string) $r['jd_text'], '5 years of experience or more'));
$check('the freshers\' position is unchanged', json_decode((string) $db->col('SELECT exp_by_qual FROM roles WHERE id = ?', [$fresh]), true) === ['degree' => [0, 2], 'diploma' => [3, 5]]);
$check('made only once', $pc->hineExperienced() === null);

// Who fits which: a Diploma with 6 years is in the experienced window, not the freshers' one.
$cand = ['qualifications' => 'Diploma EEE', 'exp_months' => 72, 'exp_as_of' => date('Y-m-d')];
$freshRow = $db->one('SELECT * FROM roles WHERE id = ?', [$fresh]);
$inW = fn (array $role, array $c) => ($w = FunctionRouting::windowFor($role, FunctionRouting::branchVerdict($role, $c)[2])) && $c['exp_months'] / 12 >= $w[0] && $c['exp_months'] / 12 <= $w[1];
$check('Diploma, 6 years: experienced yes, freshers no', $inW($r, $cand) && !$inW($freshRow, $cand));
$be = ['qualifications' => 'B.E. Mechanical', 'exp_months' => 30, 'exp_as_of' => date('Y-m-d')];
$check('B.E., 2.5 years: experienced yes, freshers no', $inW($r, $be) && !$inW($freshRow, $be));

echo "\nWhen the experienced position is already there as a draft (HIN-0270 on live)\n";
$db->run('DELETE FROM roles WHERE id = ?', [(int) $id]);
$db->run("DELETE FROM settings WHERE k = 'hine_experienced_20261215'");
$draft = $db->insert('roles', ['client_id' => $clientId, 'title' => 'Trainee Technicians (Experienced)', 'location' => 'Tiruvallur', 'status' => 'draft',
    'location_scope' => 'tiers', 'eng_branches' => 'eee,mechanical', 'exp_min' => 1, 'exp_max' => 7,
    'jd_text' => "Trainee Technicians: Engineers and Diploma holders with experience\r\nWho can apply: B.E. / B.Tech with 1 to 3 years; Diploma with 3 to 5 years. Branches: Mechanical."]);
$id2 = $pc->hineExperienced();
$d = $db->one('SELECT * FROM roles WHERE id = ?', [$draft]);
$check('the draft is used, not a second position', $id2 === $draft && (int) $db->col("SELECT COUNT(*) FROM roles WHERE client_id = ? AND title LIKE '%(Experienced)%'", [$clientId]) === 1);
$check('…opened, with B.E. 2+ and Diploma 5+', $d['status'] === 'open' && json_decode((string) $d['exp_by_qual'], true) === ['degree' => [2, 30], 'diploma' => [5, 30]] && (int) $d['must_any'] === 1);
$check('…its "Who can apply" line rewritten, the rest kept', str_contains((string) $d['jd_text'], 'Diploma with 5 years of experience or more. Branches: Mechanical.'));

echo "\nThe freshers' position meets the experienced one, no gap (15 Dec 2026)\n";
$db->update('roles', ['exp_by_qual' => json_encode(['degree' => [0, 0.5], 'diploma' => [3, 7]]), 'exp_max' => 7], $fresh);
$check('the freshers\' position is found and changed', $pc->hineFreshersWindows() === $fresh);
$fr2 = $db->one('SELECT * FROM roles WHERE id = ?', [$fresh]);
$check('B.E. 0 to 2 years, Diploma 3 to 5 years', json_decode((string) $fr2['exp_by_qual'], true) === ['degree' => [0, 2], 'diploma' => [3, 5]] && (float) $fr2['exp_max'] === 5.0);
$mid = ['qualifications' => 'B.E. Mechanical', 'exp_months' => 15, 'exp_as_of' => date('Y-m-d')];
$check('B.E. with 1 yr 3 mos now fits the freshers\' position (it was outside 0 to 0.5)', $inW($fr2, $mid));

echo "\nThe ranges of 29 Dec 2026: B.E. 2+ and Diploma 4 to 5 are experienced, the rest freshers\n";
$db->update('roles', ['jd_text' => "Intro\r\n\r\nWho can apply: B.E. / B.Tech freshers or up to 2 years; Diploma up to 3 years. Branches: Mechanical, EEE."], $fresh);
[$ids] = $pc->hineWindows20261229();
$check('both positions are changed', $ids === [$fresh, $draft]);
$f3 = $db->one('SELECT * FROM roles WHERE id = ?', [$fresh]);
$e3 = $db->one('SELECT * FROM roles WHERE id = ?', [$draft]);
$check('freshers: B.E. 0 to 2, Diploma 0 to 4', json_decode((string) $f3['exp_by_qual'], true) === ['degree' => [0, 2], 'diploma' => [0, 4]] && (float) $f3['exp_min'] === 0.0 && (float) $f3['exp_max'] === 4.0);
$check('experienced: B.E. 2+, Diploma 4 to 5', json_decode((string) $e3['exp_by_qual'], true) === ['degree' => [2, 30], 'diploma' => [4, 5]] && (float) $e3['exp_min'] === 2.0);
$check('the freshers\' description, the rest kept', $f3['jd_text'] === "Intro\r\n\r\nWho can apply: B.E. / B.Tech freshers or up to 2 years; Diploma freshers or below 4 years. Branches: Mechanical, EEE.");
$check('the experienced description, the rest kept', str_contains((string) $e3['jd_text'], 'or more; Diploma with 4 to 5 years of experience. Branches: Mechanical.'));
$p = fn (string $q, int $m) => ['qualifications' => $q, 'exp_months' => $m, 'exp_as_of' => date('Y-m-d')];
foreach ([['Diploma EEE', 36, true], ['Diploma EEE', 12, true], ['Diploma EEE', 54, false], ['B.E. Mechanical', 12, true], ['B.E. Mechanical', 30, false]] as [$q, $m, $isFresh]) {
    $check("$q, $m months: " . ($isFresh ? 'freshers' : 'experienced') . ' only', $inW($f3, $p($q, $m)) === $isFresh && $inW($e3, $p($q, $m)) === !$isFresh);
}
