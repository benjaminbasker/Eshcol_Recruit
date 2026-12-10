<?php
/**
 * Runs every *-test.php here, one at a time, and reports any failure or PHP fatal error (Stage 6, 10 Dec 2026, like
 * the HRMS). When all pass, it records the code's fingerprint: the zip builder only builds code that passed.
 * Usage (from ATS/app): ..\tools\php-8.5\php.exe tests\run.php      Only some: tests\run.php email questionnaire
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/tools/fingerprint.php';

$php = PHP_BINARY;
$only = array_slice($argv, 1);
$failed = [];
$checks = 0;
$suites = 0;
$start = time();
$before = ats_fingerprint(dirname(__DIR__));
foreach (glob(__DIR__ . '/*-test.php') as $file) {
    $name = basename($file);
    if ($only && !array_filter($only, fn ($o) => str_starts_with($name, $o))) {
        continue;
    }
    $suites++;
    $t = microtime(true);
    $out = [];
    exec(escapeshellarg($php) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    $text = implode("\n", $out);
    $last = '';
    foreach (array_reverse($out) as $line) {
        if (preg_match('/\d+ passed, \d+ failed/', $line)) {
            $last = trim($line);
            break;
        }
    }
    preg_match('/(\d+) passed/', $last, $m);
    $checks += (int) ($m[1] ?? 0);
    $fatal = str_contains($text, 'Fatal error') || str_contains($text, 'Uncaught');
    $bad = $code !== 0 || $fatal || !preg_match('/ 0 failed/', $last);
    printf("%-34s %5.0fs  %s%s\n", $name, microtime(true) - $t, $last !== '' ? $last : '(no result line)', $fatal ? '  (FATAL ERROR)' : '');
    if ($bad) {
        $failed[] = $name;
        echo preg_replace('/^(?!  FAIL|.*(Fatal|Uncaught|rror)).*\n?/m', '', $text . "\n");
    }
    flush();
}
$mins = round((time() - $start) / 60, 1);
if ($failed) {
    echo "\nFAILED: " . implode(', ', $failed) . "\n";
    exit(1);
}
echo "\nAll $suites suites passed ($checks checks, $mins min).\n";
// Only a full run, on code that didn't change while it ran, lets the builder build.
if (!$only) {
    if (ats_fingerprint(dirname(__DIR__)) !== $before) {
        echo "The code changed while the tests ran: run them again before building.\n";
        exit(1);
    }
    file_put_contents(ats_stamp_path(dirname(__DIR__, 2)), json_encode(['fingerprint' => $before, 'at' => date('c'), 'suites' => $suites, 'checks' => $checks], JSON_PRETTY_PRINT));
    echo "Recorded: the zip builder may now build this code.\n";
}
exit(0);
