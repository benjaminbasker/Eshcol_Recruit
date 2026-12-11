<?php
/**
 * Errors not hidden (plan 5.5, 10 Dec 2026): a problem the page carried on from still goes in the error log, in the
 * form Settings › System › Error log reads. LOCAL ONLY. Run: php tests/handled-errors-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$tag = bin2hex(random_bytes(4));
$file = $app->storage('logs/app.log');
App::logError('Zz test spot', new RuntimeException("Zz handled $tag"));
$tail = (string) @file_get_contents($file, false, null, max(0, (int) @filesize($file) - 4000));
$check('the handled error is in the error log', str_contains($tail, "Zz handled $tag"));
$block = '';
foreach (preg_split('/\n\n(?=\[)/', trim($tail)) ?: [] as $b) {
    if (str_contains($b, "Zz handled $tag")) {
        $block = $b;
    }
}
// The same pattern SettingsController::errors() uses to list entries.
$check('Settings › System › Error log can read it', (bool) preg_match('/^\[([^\]]+)\] (\S+) (\S+): (.*?) in (\S+):(\d+)\n(.*)$/s', $block), $block);
$check('it says where, and that the page carried on', str_contains($block, '(Zz test spot, the page carried on)'));

$src = '';
foreach (['Services/AiLog.php', 'Services/Skills.php', 'Services/Reports.php', 'Services/Retention.php', 'Services/CandidateImporter.php',
    'Services/Acknowledger.php', 'Services/ScreeningChecklist.php', 'Audit.php'] as $f) {
    $s = (string) file_get_contents(dirname(__DIR__) . "/src/$f");
    $check("$f logs what it catches", str_contains($s, 'logError('));
}

echo "\nThe five left on 11 Dec 2026\n";
foreach (['Services/SuitabilityCheck.php', 'Services/FairCheck.php', 'Services/FitAssessor.php'] as $f) {
    $check("$f logs what it catches", str_contains((string) file_get_contents(dirname(__DIR__) . "/src/$f"), 'logError'));
}
$acc = (string) file_get_contents(dirname(__DIR__) . '/src/Access.php');
$check('recruiter access no longer hides a failure (fails closed)', !preg_match('/catch \(\\\\PDOException\)\s*\{\s*return \[\]; \/\/ before update 048/', $acc));
$mark = $app->storage('logs/once-' . substr(sha1("Zz hourly $tag"), 0, 12) . '.txt');
App::logErrorHourly("Zz hourly $tag", new RuntimeException("Zz hourly one $tag"));
App::logErrorHourly("Zz hourly $tag", new RuntimeException("Zz hourly two $tag"));
$tail = (string) @file_get_contents($file, false, null, max(0, (int) @filesize($file) - 4000));
$check('a retried fault is logged once an hour, not every time', str_contains($tail, "Zz hourly one $tag") && !str_contains($tail, "Zz hourly two $tag"));
@unlink($mark);
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
