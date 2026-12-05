<?php
/**
 * 5 Dec 2026: the matching words for each requirement. Claude writes, once per requirement, the ways a CV says it;
 * plain code then matches every CV against those words. Checks the forgiving match (GSTR-3B / GSTR 3B / GSTR3B,
 * "&" and "and", plurals), the tidying of Claude's words, that saved words are used when looking for a requirement
 * in a CV (the Balaji case: "GST & TDS Filing" for "GST returns (GSTR-1 and GSTR-3B)"), and the test on save
 * ("found in X of Y CVs"). LOCAL ONLY. Run: php tests/requirement-terms-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\RequirementTerms;
use Eshcol\Ats\Services\Skills;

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
$re = fn (string $term) => '/(?<![\p{L}\p{N}])(' . Skills::loosePattern($term) . ')(?![\p{L}\p{N}])/iu';

echo "Forgiving match\n";
$check('"gstr-3b" finds GSTR3B', (bool) preg_match($re('gstr-3b'), 'Filed GSTR3B monthly'));
$check('"gstr-3b" finds GSTR 3B', (bool) preg_match($re('gstr-3b'), 'Filed GSTR 3B monthly'));
$check('"gstr 3b" finds GSTR-3B', (bool) preg_match($re('gstr 3b'), 'Filed GSTR-3B monthly'));
$check('"gst and tds filing" finds "GST & TDS Filing"', (bool) preg_match($re('gst and tds filing'), 'Handled GST & TDS Filing for 40 clients'));
$check('"bank reconciliation" finds "Bank Reconciliations"', (bool) preg_match($re('bank reconciliation'), 'Monthly Bank Reconciliations'));
$check('"sales invoice" finds "sales invoices"', (bool) preg_match($re('sales invoice'), 'raising sales invoices daily'));
$check('still whole words: "tds" does not find "tdsx"', !preg_match($re('tds'), 'tdsx module'));
$check('short words get no plural: "gst" does not find "gsts"', !preg_match($re('gst'), 'gsts'));
$check('"e-way bill" finds "eway bill"', (bool) preg_match($re('e-way bill'), 'generated eway bills'));

echo "Misspellings\n";
$fz = fn (string $text, string $term) => Skills::fuzzyLocate($text, [$term]);
$check('"bank reconciliation" finds "Bank Reconcilation"', ($fz('Did monthly Bank Reconcilation for 3 banks', 'bank reconciliation')['term'] ?? '') === 'Bank Reconcilation');
$check('"bank reconciliation" finds "bank reconsiliation"', $fz('bank reconsiliation statements', 'bank reconciliation') !== null);
$check('"taxation" finds "taxtion"', $fz('Direct taxtion and TDS', 'taxation') !== null);
$check('"accounts receivable" finds "acounts recievable" (both long words off by one)', $fz('handled acounts recievable', 'accounts receivable') !== null);
$check('"statutory compliance" finds "statutary complaince" (two letters off in the 10-letter word)', $fz('statutary complaince work', 'statutory compliance') !== null);
$check('"gst and tds filing" finds "GST & TDS Filling"', $fz('GST & TDS Filling', 'gst and tds filing') !== null);
$check('the hit is marked as a misspelling', ($fz('taxtion', 'taxation')['fuzzy'] ?? false) === true);
$check('a number must be exact: "gstr-3b" does not find "gstr-4b"', $fz('filed gstr-4b', 'gstr-3b') === null);
$check('short words must be exact: "tally" does not find "tolly"', $fz('tolly', 'tally') === null);
$check('short words in a phrase must be exact: "bank reconciliation" does not find "blank reconcilation"', $fz('blank reconcilation', 'bank reconciliation') === null);
$check('the first letter must be right: "auditing" does not find "editing"', $fz('video editing', 'auditing') === null);
$check('one letter only in a short-ish word: "payroll" does not find "parole"', $fz('on parole', 'payroll') === null);
$check('words in order and whole: "accounts payable" does not find "accounts" alone', $fz('accounts team', 'accounts payable') === null);
$check('the earliest hit wins', ($fz('taxtion first, later taxatoin', 'taxation')['offset'] ?? -1) === 0);
$skillsM = new Skills($db);
$check('locate uses it when nothing is written right', ($skillsM->locate('Handled bank reconcilations and vendor ledgers', 'Bank reconciliation')['fuzzy'] ?? false) === true);
$check('locate prefers the right spelling when it is there', !isset($skillsM->locate('bank reconcilation and bank reconciliation', 'Bank reconciliation')['fuzzy']));

echo "Tidying Claude's words\n";
$c = RequirementTerms::clean(['  GST Filing ', 'gst filing', '', 'x', 'a very long phrase of more than five words here', 'GSTR-3B', 'TDS (Sec 194C)', 'c++']);
$check('lower case, no duplicates', in_array('gst filing', $c, true) && count(array_keys($c, 'gst filing', true)) === 1);
$check('drops empty, one-letter and over five words', !in_array('', $c, true) && !in_array('x', $c, true) && count(array_filter($c, fn ($t) => str_contains($t, 'very long'))) === 0);
$check('keeps hyphens and plus signs, drops brackets', in_array('gstr-3b', $c, true) && in_array('c++', $c, true) && in_array('tds sec 194c', $c, true));
$check('at most MAX_TERMS', count(RequirementTerms::clean(array_map(fn ($i) => "term $i", range(1, 100)))) === RequirementTerms::MAX_TERMS);

echo "Saved words are used\n";
$must = "Zz GST returns (GSTR-1 and GSTR-3B) $tag";
$nice = "Zz Sales invoice raising $tag";
$rt = new RequirementTerms($app);
$balaji = "Accounts Executive with 12 years. Responsibilities: GST & TDS Filing, raising Sales Invoices in Tally, "
    . "vendor payments and bank reconciliation for a distribution company in Chennai. Prepared monthly MIS reports.";
$skills = new Skills($db);
$check('before words: the literal must-have is not found in Balaji\'s CV', $skills->locate($balaji, $must) === null);
$rt->save($must, RequirementTerms::clean(['GST filing', 'GST returns', 'GSTR-1', 'GSTR-3B', 'GST & TDS filing']), 'ai');
$rt->save($nice, RequirementTerms::clean(['sales invoice', 'invoicing', 'billing']), 'ai');
$skills = new Skills($db);
$check('wordsFor gives the saved words', in_array('gstr-3b', $skills->wordsFor($must), true));
$check('wordsFor ignores case and spacing in the wording', $skills->wordsFor('  ' . strtoupper($must)) === $skills->wordsFor($must));
$hit = $skills->locate($balaji, $must);
$check('after words: found in Balaji\'s CV ("GST & TDS Filing")', $hit !== null && stripos($hit['term'], 'GST') !== false);
$check('the nice-to-have is found too ("Sales Invoices")', $skills->locate($balaji, $nice) !== null);
$check('termsFor still includes the wording itself', in_array(Skills::phraseKey($must), $skills->termsFor($must), true));
$rt->save($nice, ['invoicing'], 'ai');
$skills = new Skills($db);
$check('saving again replaces the words', $skills->wordsFor($nice) === ['invoicing']);

echo "Test on save\n";
$client = $db->insert('clients', ['name' => "Zz Words Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Accounts Executive $tag", 'location' => 'Chennai', 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0]);
$never = "Zz Knows SAP S4 HANA FICO $tag";
foreach ([['must', $must], ['nice', $nice], ['must', $never]] as [$k, $v]) {
    $db->insert('role_criteria', ['role_id' => $role, 'kind' => $k, 'value' => $v]);
}
$stage = (int) $db->col('SELECT id FROM stages ORDER BY sort LIMIT 1');
$cands = [];
foreach ([$balaji . ' Earlier worked as junior accountant handling petty cash, ledger posting and payroll inputs.', str_repeat('Filed GSTR3B and GSTR-1 every month for twelve clients, handled invoicing. ', 4), str_repeat('Front office reception and visitor management work. ', 6), 'too short'] as $i => $text) {
    $cid = $db->insert('candidates', ['full_name' => "Zz Words $i $tag", 'phone' => '98000000' . $i . $i, 'phone_norm' => '98000000' . $i . $i, 'source' => 'manual']);
    $cands[] = $cid;
    $db->insert('cv_files', ['candidate_id' => $cid, 'sha256' => hash('sha256', "w$i-$tag"), 'original_name' => "cv$i.txt", 'ext' => 'txt', 'storage_path' => 'x', 'size_bytes' => 1, 'text_status' => 'ok', 'text' => $text]);
    $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $stage, 'source' => 'upload']);
}
$cov = $rt->keepCoverage($role);
$by = array_column($cov, null, 'value');
$check('counts only readable CVs (3 of 4)', ($by[$must]['of'] ?? 0) === 3);
$check('the GST must-have is found in 2 of 3', ($by[$must]['found'] ?? -1) === 2);
$check('a requirement no CV says is found in 0 (shown red)', ($by[$never]['found'] ?? -1) === 0 && ($by[$never]['words'] ?? -1) === 0);
$check('the nice-to-have is counted with its kind', ($by[$nice]['kind'] ?? '') === 'nice' && ($by[$nice]['found'] ?? -1) === 1); // its words are now "invoicing" only
$last = RequirementTerms::lastCoverage($app, $role);
$check('kept for the position page', $last !== null && count($last['rows']) === 3 && !empty($last['at']));
$check('missing() lists the requirement with no words', in_array($never, array_column($rt->missing($role), 'value'), true) && !in_array($must, array_column($rt->missing($role), 'value'), true));

// Tidy up.
$db->run('DELETE FROM applications WHERE role_id = ?', [$role]);
foreach ($cands as $cid) {
    $db->run('DELETE FROM cv_files WHERE candidate_id = ?', [$cid]);
    $db->run('DELETE FROM candidates WHERE id = ?', [$cid]);
}
$db->run('DELETE FROM role_criteria WHERE role_id = ?', [$role]);
$db->run('DELETE FROM roles WHERE id = ?', [$role]);
$db->run('DELETE FROM clients WHERE id = ?', [$client]);
$db->run('DELETE FROM settings WHERE k = ?', ["req_cov_$role"]);
$db->run('DELETE FROM requirement_terms WHERE phrase_key IN (?, ?)', [Skills::phraseKey($must), Skills::phraseKey($nice)]);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
