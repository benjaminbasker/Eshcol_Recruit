<?php
/**
 * Stage 6 (10 Dec 2026): the build stamp, and files on the server that are not in the installed zip. Works in a
 * throwaway folder; touches no database. Run: php tests/build-info-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\Services\BuildInfo;

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};
$root = sys_get_temp_dir() . '/zz-build-' . bin2hex(random_bytes(4));
$mk = function (string $rel) use ($root): void {
    @mkdir(dirname("$root/$rel"), 0777, true);
    file_put_contents("$root/$rel", 'x');
};
try {
    foreach (['src/A.php', 'views/a.php', 'public/index.php', 'src/Old.php', 'views/old/gone.php', 'public/error_log', 'vendor/x/y.php'] as $f) {
        $mk($f);
    }
    $b = new BuildInfo($root);
    $check('no stamp (an older install): nothing claimed', $b->info() === null && $b->leftovers() === null);
    file_put_contents("$root/BUILD.json", json_encode(['zip' => 'eshcol-ats-20261210-0900.zip', 'built' => '2026-12-10T09:00:00+05:30',
        'tests' => ['suites' => 92], 'files' => ['src/A.php', 'views/a.php', 'public/index.php']]));
    $left = $b->leftovers();
    $check('the stamp is read', ($b->info()['zip'] ?? '') === 'eshcol-ats-20261210-0900.zip');
    $check('files not in the zip are listed', $left === ['src/Old.php', 'views/old/gone.php'], json_encode($left));
    $check('the server\'s own error log and vendor are not listed', !in_array('public/error_log', $left, true) && !in_array('vendor/x/y.php', $left, true));
    $check('at most the number asked for', count($b->leftovers(1)) === 1);
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    @rmdir($root);
    echo "\n$ok passed, $bad failed\n";
}
exit($bad ? 1 : 0);
