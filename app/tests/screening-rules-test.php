<?php
/**
 * Test report 9 Dec 2026, Stage 1: the screening numbers in one place (ScreeningRules), monthly figures typed as lakhs,
 * pay asked per month on low-budget positions, and matching words alone counting "partly". No database.
 * Run: php tests/screening-rules-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\Services\FitAssessor;
use Eshcol\Ats\Services\Questionnaires;
use Eshcol\Ats\Services\ScreeningRules as R;

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};

echo "Rules\n";
$check('in band with half a year of grace', R::inBand(1, 3, 3.5) && !R::inBand(1, 3, 3.6) && !R::inBand(1, 3, 0.9) && R::inBand(null, null, 40));
$check('budget leeway 35% (31 Dec 2026)', R::withinLeeway(6.75, 5.0) && !R::withinLeeway(6.8, 5.0));
$check('notice: within, 30 days over, beyond', R::noticeState(30, 30) === 'ok' && R::noticeState(60, 30) === 'check' && R::noticeState(61, 30) === 'miss');

echo "\nLooks monthly\n";
$check('18 against a 2.6 budget', R::looksMonthly(18, 2.6));
$check('7.25 against 4.2 is not (a real ask)', !R::looksMonthly(7.25, 4.2));
$check('more than 3 times current pay', R::looksMonthly(9, null, 2.5) && !R::looksMonthly(7, null, 2.5));
$check('no budget, no current pay: never', !R::looksMonthly(18, null, null) && !R::looksMonthly(18, 0, 0));
$check('nothing given: never', !R::looksMonthly(null, 2.6) && !R::looksMonthly(0, 2.6));

echo "\nPay per month\n";
$check('positions under ₹3 L ask per month', R::asksMonthly(2.58) && !R::asksMonthly(3.0) && !R::asksMonthly(null) && !R::asksMonthly(0));
$check('a form asks per month only when every budgeted position is under ₹3 L',
    Questionnaires::asksMonthly([['ctc_max_lpa' => 2.58]]) && !Questionnaires::asksMonthly([['ctc_max_lpa' => 2.58], ['ctc_max_lpa' => 4.5]])
    && Questionnaires::asksMonthly([['ctc_max_lpa' => 2.58], ['ctc_max_lpa' => null]]) && !Questionnaires::asksMonthly([['ctc_max_lpa' => null]]) && !Questionnaires::asksMonthly([]));
$check('₹18,000 a month = 2.16 L a year', R::monthlyToLpa(18000) === 2.16);
$check('2.58 L a year = about ₹21,500 a month', R::lpaToMonthly(2.58) === 21500);
foreach (['18000' => 18000.0, '18,000' => 18000.0, '₹ 18000' => 18000.0, 'Rs. 18,000/-' => 18000.0, '18k' => 18000.0, '18 thousand' => 18000.0, '21500 per month' => 21500.0, '0' => 0.0] as $in => $want) {
    $in = (string) $in;
    $check("reads \"$in\"", R::parseMonthly($in) === $want, var_export(R::parseMonthly($in), true));
}
$check('"eighteen" is not a number', R::parseMonthly('eighteen') === null);
$check('rupees in the Indian grouping', R::rupees(18000) === '₹18,000' && R::rupees(150000) === '₹1,50,000' && R::rupees(950) === '₹950' && R::rupees(12345678) === '₹1,23,45,678');

echo "\nOnly the lowest acceptable salary given (9 Dec 2026)\n";
$sl = \Eshcol\Ats\Services\ScreeningChecklist::salaryLine(['ctc_expected_lpa' => null, 'ctc_min_lpa' => 4], 5);
$check('lowest only, within budget: known and green, not "Not known"', $sl['state'] === \Eshcol\Ats\Services\ScreeningChecklist::OK, json_encode($sl));
$check('lowest only, far over budget: a miss', \Eshcol\Ats\Services\ScreeningChecklist::salaryLine(['ctc_expected_lpa' => null, 'ctc_min_lpa' => 9], 5)['state'] === \Eshcol\Ats\Services\ScreeningChecklist::MISS);
$check('nothing given: still not known', \Eshcol\Ats\Services\ScreeningChecklist::salaryLine(['ctc_expected_lpa' => null, 'ctc_min_lpa' => null], 5)['state'] === \Eshcol\Ats\Services\ScreeningChecklist::UNKNOWN);

echo "\nMatching words alone count partly (S3)\n";
$check('Claude proven + words: proven', FitAssessor::withWords('proven', true) === 'proven');
$check('Claude partly + words: proven', FitAssessor::withWords('partly', true) === 'proven');
$check('Claude not mentioned + words: partly', FitAssessor::withWords('not_mentioned', true) === 'partly');
$check('Claude related + words: partly', FitAssessor::withWords('related', true) === 'partly');
$check('contradicted stays contradicted', FitAssessor::withWords('contradicted', true) === 'contradicted');
$check('no words: Claude\'s verdict stands', FitAssessor::withWords('not_mentioned', false) === 'not_mentioned');
$reqs = [['text' => 'GST returns', 'critical' => true], ['text' => 'Tally', 'critical' => false]];
$res = ['requirements' => [['number' => 1, 'verdict' => 'not_mentioned', 'words_found' => 'GST Filing'], ['number' => 2, 'verdict' => 'proven']]];
$s = FitAssessor::score($res, $reqs, ['exp_min' => null, 'exp_max' => null], []);
$check('an old critical tick no longer knocks anyone out', $s['knockout'] === null, json_encode($s['knockout']));
$check('words-only must-have scores half, not full', abs($s['parts']['must']['points'] - $s['parts']['must']['max'] * 0.75) < 0.01, json_encode($s['parts']['must']));

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
