<?php
/**
 * Faster pages (plan 5.4, 10 Dec 2026): "no update waiting" is remembered for a few minutes instead of asked on
 * every page, a new update file is noticed at once, and machine callers (/hooks/...) get no session.
 * LOCAL ONLY. Run: php tests/fast-pages-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Migrator;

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
$root = dirname(__DIR__);
$marker = $app->storage('cache/no-updates-waiting.txt');
$extra = "$root/migrations/999_zz_fast_pages_test.sql";

echo "Remembered update check\n";
Migrator::forget($app);
$check('no marker after forget', !is_file($marker));
$m = new Migrator($app);
$check('nothing waiting on this copy', $m->pending() === []);
$check('the answer is remembered in a file', is_file($marker));
$check('asked again: still nothing waiting', (new Migrator($app))->pending() === []);
try {
    file_put_contents($extra, "-- test only\nSELECT 1;;\n");
    $p = (new Migrator($app))->pending();
    $check('a new update file is noticed at once, even with the answer remembered', $p === ['999_zz_fast_pages_test'], json_encode($p));
    $check('the remembered answer is dropped while an update waits', !is_file($marker));
} finally {
    @unlink($extra);
}
$check('update file gone: nothing waiting again', (new Migrator($app))->pending() === []);
touch($marker, time() - Migrator::REMEMBER_SECONDS - 5);
Migrator::forget(); // a new page: this request's memory gone, the file kept
clearstatcache();
$check('an old remembered answer is checked again', (new Migrator($app))->pending() === [] && (clearstatcache() || true) && filemtime($marker) > time() - 60);

echo "Sessions only where needed\n";
$port = 0;
foreach (range(8191, 8220) as $p) {
    $s = @fsockopen('127.0.0.1', $p, $e1, $e2, 0.2);
    if (!$s) {
        $port = $p;
        break;
    }
    fclose($s);
}
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"],
    [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); $i++) {
    usleep(100000);
}
$head = function (string $path) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
    $raw = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $raw];
};
try {
    [$code, $raw] = $head('/hooks/mcp/positions');
    $check('a data-link call answers (no key: refused)', in_array($code, [401, 403, 404, 503], true), (string) $code);
    $check('a data-link call gets no session cookie', stripos($raw, 'Set-Cookie: eshcol_ats') === false);
    $check('a data-link call shows no PHP warning', !preg_match('/Warning|Notice|Fatal error/', $raw));
    [$code, $raw] = $head('/hooks/wabridge/' . str_repeat('x', 32));
    $check('the WhatsApp webhook with a wrong code gets no session cookie', stripos($raw, 'Set-Cookie: eshcol_ats') === false, (string) $code);
    [$code, $raw] = $head('/login');
    $check('the sign-in page still gets its session cookie', $code === 200 && stripos($raw, 'Set-Cookie: eshcol_ats') !== false, (string) $code);
} finally {
    proc_terminate($server);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
