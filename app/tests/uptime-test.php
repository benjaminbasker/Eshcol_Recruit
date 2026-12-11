<?php
/**
 * /health for the outside uptime monitor (plan 5.6, 11 Dec 2026): 200 "OK" only when the scheduled jobs ran in the
 * last 20 minutes; otherwise 503 and one line. Public, no session, nothing about anyone.
 * Run: php tests/uptime-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\Controllers\UptimeController as U;

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$now = strtotime('2026-12-11 12:00:00');
$check('jobs ran 4 minutes ago: 200 OK', U::verdict('2026-12-11 11:56:00', $now) === [200, 'OK']);
$check('20 minutes ago is still OK', U::verdict('2026-12-11 11:40:00', $now)[0] === 200);
$check('25 minutes ago: 503, says how late', U::verdict('2026-12-11 11:35:00', $now) === [503, 'LATE: the scheduled jobs last ran 25 minutes ago']);
$check('never ran: 503', U::verdict(null, $now)[0] === 503 && U::verdict('', $now)[0] === 503);
$check('reads this app\'s heartbeat', U::BEAT === 'cron_heartbeat' && str_contains((string) file_get_contents(dirname(__DIR__) . '/bin/cron.php'), 'cron_heartbeat'));
$routes = (string) file_get_contents(dirname(__DIR__) . '/routes.php');
$check('the address is public', (bool) preg_match("~get\('/health', \[[^\]]*UptimeController::class, 'health'\], public: true\)~", $routes));
$check('it opens no session (no session file per check)', str_contains((string) file_get_contents(dirname(__DIR__) . '/public/index.php'), 'Http::path() !== "/health"'));
$src = (string) file_get_contents(dirname(__DIR__) . '/src/Controllers/UptimeController.php');
$check('never cached', str_contains($src, 'no-store'));
$router = (string) file_get_contents(dirname(__DIR__) . '/src/Router.php');
$check('the monitor\'s HEAD check is answered (it got 404 on 11 Dec), and only for /health', str_contains($router, "if (\$method === 'HEAD' && \$path === '/health') {"));
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
