<?php
/**
 * 30 Dec 2026: the other words for a requirement choose themselves. Word forms, the other way round, words near each
 * other, the check on CVs from other fields, learning from Claude's own readings with an Undo, and words written the
 * old way written again. Claude's replies are faked: nothing is sent. LOCAL ONLY. Run: php tests/word-match-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoChanges;
use Eshcol\Ats\Services\FitAssessor;
use Eshcol\Ats\Services\RequirementTerms as RT;
use Eshcol\Ats\Services\Skills;
use Eshcol\Ats\Services\WordMatch as W;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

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
$tag = bin2hex(random_bytes(3));

echo "Every form of an action word (Benjamin's question: Recruitment, and the CV says hired)\n";
foreach ([['recruitment', 'Hired 40 engineers'], ['recruitment', 'Hiring for clients'], ['recruitment', 'Recruiting staff'], ['recruitment', 'I recruited staff for clients'],
    ['sales hiring', 'Sales recruitment'], ['sales hiring', 'Hired 40 sales staff'], ['sales hiring', 'hiring for the sales team'], ['payroll processing', 'Processed monthly payroll'],
    ['key account management', 'Key Account Manager'], ['key account management', 'managed 12 key accounts'], ['labour law compliance', 'Compliance with all labor laws'],
    ['grievance handling', 'handled employee grievances'], ['bank reconciliation', 'reconciled bank statements'], ['bank reconciliations', 'Bank reconciliation'], ['gst filing', 'Filed GST returns'],
    ['wage negotiation', 'negotiated wage settlement'], ['employee onboarding', 'on-boarded new employees']] as [$t, $cv]) {
    $check("\"$t\" finds \"$cv\"", W::hits($cv, [$t]));
}
echo "What must not be found\n";
foreach ([['recruitment', 'Was hired by Infosys'], ['recruitment', 'Hired as trainee engineer'], ['recruitment', 'recruited through campus'], ['recruitment', 'Hired in 2019'], ['recruitment', 'Selected for the best employee award'],
    ['sales hiring', 'hired by sales head'], ['accounting', 'account opening'], ['training', 'trained in Tally'], ['sales leadership', 'generated sales leads'], ['payroll processing', 'process improvement. Payroll'],
    ['engineering sales', 'engineer. sales'], ['gst', 'gsts'], ['auditing', 'editing']] as [$t, $cv]) {
    $check("\"$t\" does not find \"$cv\"", !W::hits($cv, [$t]));
}

echo "Words near each other\n";
$r = RT::cleanRules([['one_of' => ['led', 'managed', 'headed'], 'near' => ['Sales Engineers', 'area sales managers', 'sales team']]]);
foreach (['Led a team of 12 sales engineers', 'Managed 8 area sales managers', "Led a team\nof 12 sales engineers", 'Sales team of 14 people managed by me'] as $cv) {
    $check('found: "' . str_replace("\n", ' / ', $cv) . '"', W::near($cv, $r) !== null);
}
foreach (["Managed payroll.\nSales team attendance", '• Managed payroll • Sales team', "Managed stock\nSales team reports", 'sales team', 'Managed ' . str_repeat('one two ', 8) . 'sales team'] as $cv) {
    $check('not found: "' . mb_substr(str_replace("\n", ' / ', $cv), 0, 50) . '"', W::near($cv, $r) === null);
}
$h = W::near('Role: Led a team of 12 sales engineers in Pune', $r);
$check('the hit is the real text, at its real place', $h && $h['offset'] === 6 && $h['term'] === 'Led a team of 12 sales engineers');
$check('rules tidied: an empty half is dropped, at most 4 rules', RT::cleanRules([['one_of' => [], 'near' => ['x y']]]) === [] && count(RT::cleanRules(array_fill(0, 9, ['one_of' => ['led'], 'near' => ['sales team']]))) === 4);

echo "The check on CVs from other fields\n";
$other = array_merge(array_fill(0, 30, 'Accountant. Team management, Tally and GST filing. Good with MS Excel.'), array_fill(0, 30, 'Site engineer. Piping drawings. MS Excel.'));
[$t, $ru, $d] = RT::guard('Sales team leadership', ['team management', 'sales force management'], $r, $other, RT::TOO_COMMON);
$check('a word half of the accountants have is left out; a real one stays', $t === ['sales force management'] && $d === ['team management'] && $ru === $r);
[$t, , $d] = RT::guard('MS Excel', ['ms excel', 'excel'], [], $other, RT::TOO_COMMON);
$check('a requirement common everywhere keeps its words', $t === ['ms excel', 'excel'] && $d === []);
[$t] = RT::guard('Sales team leadership', ['team management'], [], array_slice($other, 0, 10), RT::TOO_COMMON);
$check('too few CVs to tell: nothing is left out', $t === ['team management']);
[, $ru, $d] = RT::guard('Zz', [], [['a' => ['good'], 'b' => ['ms excel']]], $other, RT::TOO_COMMON);
$check('a near rule is checked the same way', $ru === [] && count($d) === 1);

// ---------------------------------------------------------------- with a position
$history = [];
$client = function (array $answers) use (&$history): Anthropic\Client {
    $history = [];
    $stack = HandlerStack::create(new MockHandler(array_map(fn ($a) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_x', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => json_encode(['requirements' => $a])]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 100]])), $answers)));
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack])]);
};
$cl = $db->insert('clients', ['name' => "Zz Match Client $tag"]);
$role = $db->insert('roles', ['client_id' => $cl, 'title' => "Zz Sales Head $tag", 'location' => 'Chennai', 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0, 'jd_text' => 'Lead the sales team.']);
$must = "Zz team leadership $tag";
$nice = "Zz quiet one $tag";
$db->insert('role_criteria', ['role_id' => $role, 'kind' => 'must', 'value' => $must]);
$db->insert('role_criteria', ['role_id' => $role, 'kind' => 'nice', 'value' => $nice]);
$stage = (int) $db->col('SELECT id FROM stages ORDER BY sort LIMIT 1');
$cvText = "Regional manager, industrial products.\nLed a team of 12 sales engineers across the south.\nGuided branch sellers to reach their yearly numbers.\n" . str_repeat('Met refinery buyers and closed orders every month. ', 8);
$cid = $db->insert('candidates', ['full_name' => "Zz Match $tag", 'phone' => '9800000771', 'phone_norm' => '9800000771', 'source' => 'manual']);
$db->insert('cv_files', ['candidate_id' => $cid, 'sha256' => hash('sha256', "m-$tag"), 'original_name' => 'cv.txt', 'ext' => 'txt', 'storage_path' => 'x', 'size_bytes' => 1, 'text_status' => 'ok', 'text' => $cvText]);
$appId = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $stage, 'source' => 'upload']);
$row = fn (string $v) => $db->one('SELECT * FROM requirement_terms WHERE phrase_key = ?', [Skills::phraseKey($v)]);

echo "The words choose themselves\n";
$db->run("INSERT INTO requirement_terms (phrase_key, phrase, terms, source, removed) VALUES (?, ?, ?, 'ai', ?)", [Skills::phraseKey($must), $must, json_encode(['old wording']), json_encode(['banned wording'])]);
Skills::forgetRequirementTerms();
$rt = new RT($app, $client([[['requirement' => $must, 'terms' => ['Sales Force Management', 'banned wording'], 'together' => [['one_of' => ['led', 'headed'], 'near' => ['sales engineers']]]]]]));
$check('words written the old way count as missing', in_array($must, array_column($rt->missing($role), 'value'), true));
$n = $rt->generate($role, false);
$x = $row($must);
$terms = json_decode((string) $x['terms'], true);
$check('one call; new words and near rule kept, the old words kept too', count($history) === 1 && in_array('sales force management', $terms, true) && in_array('old wording', $terms, true) && str_contains((string) $x['rules'], 'sales engineers') && (int) $x['ver'] === RT::VER);
$check('a word you undid does not come back', !in_array('banned wording', $terms, true));
$check('a requirement Claude skipped keeps its own wording, so it is not asked about for ever', $row($nice) !== null && $rt->missing($role) === []);
$sk = new Skills($db);
$hit = $sk->locate($cvText, $must);
$check('"Led a team of 12 sales engineers" is now found in the CV', $hit !== null && str_starts_with($hit['term'], 'Led a team'));
$rt->afterWords($role);
$check('and counts in the score', str_contains((string) $db->col('SELECT score_breakdown FROM applications WHERE id = ?', [$appId]), 'Led a team') || (int) (array_column(RT::lastCoverage($app, $role)['rows'], null, 'value')[$must]['found'] ?? 0) === 1);
$lines = $rt->pageLines([$must]);
$check('the position page shows the rule in plain words', ($lines[$must]['rules'][0] ?? '') === 'led, headed near sales engineers');
$check('"Choose the words again" makes them due', $rt->askAgain($role) === 2 && count($rt->missing($role)) === 2);
$db->run('UPDATE requirement_terms SET ver = 2 WHERE phrase_key IN (?, ?)', [Skills::phraseKey($must), Skills::phraseKey($nice)]);

echo "Learning from what Claude proved\n";
$db->run('UPDATE requirement_terms SET terms = ?, rules = NULL, updated_at = NOW() WHERE phrase_key = ?', [json_encode(['sales force management']), Skills::phraseKey($must)]);
Skills::forgetRequirementTerms();
$fit = new FitAssessor($app);
$fitRow = fn (string $verdict) => json_encode(['requirements' => [['number' => 1, 'verdict' => $verdict, 'evidence' => 'Guided branch sellers to reach their yearly numbers', 'reason' => 'x', 'recency' => 'current']]]);
$fid = $db->insert('fit_assessments', ['application_id' => $appId, 'candidate_id' => $cid, 'role_id' => $role, 'status' => 'done', 'role_version' => $fit->roleVersion($db->one('SELECT * FROM roles WHERE id = ?', [$role])), 'result' => $fitRow('partly')]);
$check('"partly proven" teaches nothing', $rt->missed($role) === []);
$db->run('UPDATE fit_assessments SET result = ? WHERE id = ?', [$fitRow('proven'), $fid]);
$check('proven by Claude, missed by the words: noticed', count($rt->missed($role)[$must] ?? []) === 1);
$learner = new RT($app, $client([[['requirement' => $must, 'terms' => ['guided branch sellers', 'words not in that cv'], 'together' => []]]]));
$check('learnt: only the word that really finds that CV', $learner->learn($role, null, []) === 1 && in_array('guided branch sellers', json_decode((string) $row($must)['terms'], true), true) && !str_contains((string) $row($must)['terms'], 'words not in that cv'));
$body = (string) $history[0]['request']->getBody();
$check('Claude is sent the quoted line only, not the CV or the name', str_contains($body, 'Guided branch sellers') && !str_contains($body, 'refinery buyers') && !str_contains($body, "Zz Match $tag"));
$check('the CV is no longer missed', $learner->missed($role) === []);
$ch = $db->one("SELECT * FROM auto_changes WHERE role_id = ? AND kind = 'wording' ORDER BY id DESC LIMIT 1", [$role]);
$check('on Reports with an Undo', $ch !== null && str_contains((string) $ch['summary'], 'guided branch sellers'));
$uid = (int) $db->col('SELECT id FROM users ORDER BY id LIMIT 1');
$msg = (new AutoChanges($app))->undo((int) $ch['id'], $uid);
$check('Undo takes it out and remembers it', str_starts_with($msg, 'Undone') && !in_array('guided branch sellers', json_decode((string) $row($must)['terms'], true), true) && str_contains((string) $row($must)['removed'], 'guided branch sellers'));
$again = new RT($app, $client([[['requirement' => $must, 'terms' => ['guided branch sellers'], 'together' => []]]]));
$check('and it is never learnt again', $again->learn($role, null, []) === 0);

echo "A failed answer rests\n";
$db->run('UPDATE requirement_terms SET ver = 1 WHERE phrase_key = ?', [Skills::phraseKey($must)]);
$check('the position is due', in_array($role, $rt->rolesMissing(99), true));
$db->run('INSERT INTO settings (k, v) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE v = NOW()', ["req_words_failed_$role"]);
$check('after a failure it waits 6 hours', !in_array($role, $rt->rolesMissing(99), true));
$db->run('UPDATE settings SET v = NOW() - INTERVAL 7 HOUR WHERE k = ?', ["req_words_failed_$role"]);
$check('then it is tried again', in_array($role, $rt->rolesMissing(99), true));

// Tidy up.
$db->run('DELETE FROM fit_assessments WHERE role_id = ?', [$role]);
$db->run('DELETE FROM auto_changes WHERE role_id = ?', [$role]);
$db->run('DELETE FROM applications WHERE role_id = ?', [$role]);
$db->run('DELETE FROM cv_files WHERE candidate_id = ?', [$cid]);
$db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
$db->run('DELETE FROM role_criteria WHERE role_id = ?', [$role]);
$db->run('DELETE FROM roles WHERE id = ?', [$role]);
$db->run('DELETE FROM clients WHERE id = ?', [$cl]);
$db->run('DELETE FROM settings WHERE k IN (?, ?, ?)', ["req_words_failed_$role", "req_cov_$role", "req_learn_$role"]);
$db->run('DELETE FROM requirement_terms WHERE phrase_key IN (?, ?)', [Skills::phraseKey($must), Skills::phraseKey($nice)]);
Skills::forgetRequirementTerms();

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
