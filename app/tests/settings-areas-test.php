<?php
/**
 * Settings, one area per address with a sidebar (Benjamin, 6 Dec 2026): which area an address opens, that every area
 * has its route and a sidebar link, that every sidebar link has a page, and that the open page is marked. No database.
 * Run: php tests/settings-areas-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\Controllers\SettingsController as S;

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};

$check('/settings opens Pipeline stages', S::areaOf('/settings') === 'stages' && S::areaOf('/settings/') === 'stages');
$check('/settings/email opens Email', S::areaOf('/settings/email') === 'email');
$check('/settings/email-delivery opens Bounces', S::areaOf('/settings/email-delivery') === 'email-delivery');
$check('an unknown area opens Pipeline stages', S::areaOf('/settings/nonsense') === 'stages');

$routes = file_get_contents(dirname(__DIR__) . '/routes.php');
$check('every area has a route (the loop over AREAS)', str_contains($routes, 'foreach (SettingsController::AREAS as $settingsArea)'));

// The sidebar, rendered for an address
$rail = function (string $path): string {
    ob_start();
    include dirname(__DIR__) . '/views/settings/_rail.php';
    return (string) ob_get_clean();
};
$html = $rail('/settings/email');
preg_match_all('#<a href="([^"]+)"#', $html, $m);
$links = $m[1];
foreach (S::AREAS as $a) {
    $check("the sidebar links to /settings/$a", in_array("/settings/$a", $links, true));
}
$gets = [];
preg_match_all("#router->get\\('([^']+)'#", $routes, $g);
$gets = $g[1];
foreach ($links as $l) {
    $check("$l has a page", in_array($l, $gets, true) || in_array(substr($l, strlen('/settings/')), S::AREAS, true));
}
$check('the open page is marked (Email)', (bool) preg_match('#<a href="/settings/email"[^>]*class="on" aria-current="page"#', $html));
$check('only one page is marked', substr_count($html, 'aria-current="page"') === 1);
$check('/settings marks Pipeline stages', (bool) preg_match('#<a href="/settings/stages"[^>]*class="on"#', $rail('/settings')));
$check('a reader test marks Reader test', (bool) preg_match('#<a href="/settings/reader-test"[^>]*class="on"#', $rail('/settings/reader-test/4/cv/12')));
$check('a category test marks Categories', (bool) preg_match('#<a href="/settings/categories"[^>]*class="on"#', $rail('/settings/category-test/3')));
$check('Bounces is not marked as Email', !preg_match('#<a href="/settings/email"[^>]*class="on"#', $rail('/settings/email-delivery')));

// No old "#area" links left in the app
$left = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src')) as $f) {
    if (str_ends_with((string) $f, '.php') && str_contains((string) file_get_contents((string) $f), "/settings#")) {
        $left[] = basename((string) $f);
    }
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/views')) as $f) {
    if (str_ends_with((string) $f, '.php') && str_contains((string) file_get_contents((string) $f), "/settings#")) {
        $left[] = basename((string) $f);
    }
}
$check('no links to the old "/settings#area" addresses' . ($left ? ' (' . implode(', ', $left) . ')' : ''), $left === []);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
