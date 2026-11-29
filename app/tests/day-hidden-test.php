<?php
/**
 * My day, less cluttered (29 Nov 2026): every section its own light tint and an "x" that puts it away for today.
 * Checks \Eshcol\Ats\Services\DayHidden (per person, on the server, today only, back sooner when something new arrives,
 * "Show them" brings all back, nothing else touched) and the page itself on its own copy of the app.
 * Uses a throwaway recruiter and removes it. LOCAL ONLY. Run: php tests/day-hidden-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\DayHidden;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
if ((new \Eshcol\Ats\Services\Migrator($app))->pending()) {
    exit("Apply the pending updates first.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};

$tag = bin2hex(random_bytes(3));
$rec = $db->insert('users', ['name' => "Dayhide Recruiter $tag", 'email' => "dayhide.$tag@smoke.test", 'role' => 'recruiter', 'password_hash' => 'x', 'is_active' => 1]);
$rec2 = $db->insert('users', ['name' => "Dayhide Other $tag", 'email' => "dayhide2.$tag@smoke.test", 'role' => 'recruiter', 'password_hash' => 'x', 'is_active' => 1]);
$client = $db->insert('clients', ['name' => "ZZ Dayhide $tag"]);
$db->insert('roles', ['client_id' => $client, 'title' => "Dayhide Accountant ZZ$tag", 'location' => 'Pune', 'status' => 'open', 'accepts_routed' => 0, 'score_threshold' => 0, 'opened_at' => date('Y-m-d')]);
$server = null;
$sid = null;
$sessDir = $app->storage('sessions');
register_shutdown_function(function () use ($db, $rec, $rec2, $client, &$server, &$sid, $sessDir, &$ok, &$bad) {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    $db->run('DELETE FROM day_hidden WHERE user_id IN (?, ?)', [$rec, $rec2]);
    $db->run('DELETE FROM users WHERE id IN (?, ?)', [$rec, $rec2]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    if ($sid) {
        @unlink("$sessDir/sess_$sid");
    }
    echo "\n$ok passed, $bad failed\n";
});

session_save_path($sessDir);
session_name(Http::cookieName($app, 'eshcol_ats_'));
$sid = bin2hex(random_bytes(16));
session_id($sid);
session_start();
$_SESSION = ['uid' => $rec, 'login_at' => time(), 'last_seen' => time(), 'trusted' => true];
session_write_close();
$cookie = session_name() . '=' . $sid;
$h = new DayHidden($app);
$tables = ['candidates', 'applications', 'candidate_messages', 'questionnaires', 'interviews', 'shortlists', 'roles', 'email_queue'];
$before = array_map(fn ($t) => (int) $db->col("SELECT COUNT(*) FROM $t"), array_combine($tables, $tables));

echo "Putting a section away\n";
$check('section keys follow the group names', DayHidden::key('Contact changes to approve') === 'contact-changes-to-approve' && DayHidden::key('Applications to review') === 'applications-to-review');
$check('every to-do group My day can show has a key it knows', !array_diff(array_map([DayHidden::class, 'key'], ['Client decisions', 'Interviews', 'Messages', 'Applications to review', 'Shortlists to send', 'Contact changes to approve', 'No longer interested', 'Other']), array_keys(DayHidden::SECTIONS)));
$check('Messages, holding 9: put away', $h->hide($rec, 'messages', 9));
$check('…and stays away while it holds 9', $h->hidden($rec, ['messages' => 9, 'interviews' => 2]) === ['messages']);
$check('…or fewer (one dealt with elsewhere)', $h->hidden($rec, ['messages' => 7]) === ['messages']);
$check('…but comes back when a 10th arrives', $h->hidden($rec, ['messages' => 10]) === []);
$check('…and when the section is not on the page at all, nothing is hidden for it', $h->hidden($rec, []) === []);
$check('only for that person: another recruiter still sees it', $h->hidden($rec2, ['messages' => 9]) === []);
$check('an unknown section is refused', !$h->hide($rec, 'settings', 1) && !$h->hide($rec, '<script>', 1));
$check('kept on the server, one row per person and section', (int) $db->col('SELECT COUNT(*) FROM day_hidden WHERE user_id = ?', [$rec]) === 1);
$h->hide($rec, 'messages', 4);
$check('putting it away again keeps the newer count (one row)', (int) $db->col('SELECT count_at FROM day_hidden WHERE user_id = ? AND section = ?', [$rec, 'messages']) === 4
    && (int) $db->col('SELECT COUNT(*) FROM day_hidden WHERE user_id = ?', [$rec]) === 1);
$db->run('UPDATE day_hidden SET hidden_on = ? WHERE user_id = ?', [date('Y-m-d', strtotime('-1 day')), $rec]);
$check('the next day it is back', $h->hidden($rec, ['messages' => 4]) === []);
$check('…and yesterday\'s rows are cleared by the tidy-up', $h->prune() >= 1 && !$db->col('SELECT 1 FROM day_hidden WHERE user_id = ?', [$rec]));
$h->hide($rec, 'notes', 3);
$h->hide($rec, 'open-roles', 5);
$check('two put away', count($h->hidden($rec, ['notes' => 3, 'open-roles' => 5])) === 2);
$h->showAll($rec);
$check('"Show them" brings every one back', $h->hidden($rec, ['notes' => 3, 'open-roles' => 5]) === []);
$after = array_map(fn ($t) => (int) $db->col("SELECT COUNT(*) FROM $t"), array_combine($tables, $tables));
$check('nothing else changed (candidates, messages, interviews, shortlists, emails...)', $before === $after);

echo "\nThe page\n";
$port = 0;
foreach (range(8161, 8190) as $p) {
    $s = @fsockopen('127.0.0.1', $p, $e1, $e2, 0.2);
    if (!$s) {
        $port = $p;
        break;
    }
    fclose($s);
}
$root = dirname(__DIR__);
$server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=' . E_ALL, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"],
    [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); $i++) {
    usleep(100000);
}
$req = function (string $path, ?array $post = null) use ($port, $cookie): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIE => $cookie, CURLOPT_HEADER => $post !== null]
        + ($post !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)] : []));
    $body = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $body, preg_match('/^Location: (.+)$/mi', $body, $m) ? trim($m[1]) : ''];
};
$phpError = fn (string $b) => preg_match('#<b>(Warning|Notice|Deprecated|Fatal error)</b>|Uncaught #', $b) ? 'PHP error on the page' : '';
[$code, $day] = $req('/?view=all');
$check('My day opens with no PHP warning', $code === 200 && $phpError($day) === '', "status $code");
preg_match_all('#<section class="card md-sec[^"]*" data-tint="([a-z-]+)"#', $day, $m);
$tints = $m[1];
$check('every section is a tinted card (' . implode(', ', $tints) . ')', count($tints) >= 3 && !array_diff($tints, array_keys(DayHidden::SECTIONS)));
$css = (string) file_get_contents("$root/public/assets/app.css");
$colours = [];
foreach (array_keys(DayHidden::SECTIONS) as $k) {
    $colours[$k] = preg_match('/\.md-sec\[data-tint="' . $k . '"\] \{ --t: (#[0-9A-F]{6})/i', $css, $cm) ? strtoupper($cm[1]) : '';
}
$check('each of the ' . count($colours) . ' sections has its own light tint in app.css', !in_array('', $colours, true) && count(array_unique($colours)) === count($colours), json_encode($colours));
$light = array_filter($colours, function ($hex) {
    [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
    return $r > 225 && $g > 225 && $b > 225;
});
$check('…all of them light', count($light) === count($colours));
$xs = preg_match_all('#<form method="post" action="/day/hide" class="md-x-form">#', $day);
$check("every section that can be put away has its \"x\" ($xs)", $xs === count(array_filter($tints, fn ($t) => true)) - (str_contains($day, 'You\'re all caught up') ? 1 : 0));
$check('the "x" says what it does, for screen readers too', str_contains($day, 'aria-label="Hide Open positions for today"'));
$check('Mine / Everyone and Upload CVs are still there', str_contains($day, 'href="/?view=mine"') && str_contains($day, 'href="/?view=all"') && str_contains($day, 'href="/upload"'));
$check('the Waiting on you area keeps its id (Back lands there)', str_contains($day, 'id="waiting"'));
$check('no hidden-sections line yet', !str_contains($day, 'action="/day/show"'));
$csrf = preg_match('/<meta name="csrf" content="([^"]+)"/', $day, $cm) ? $cm[1] : '';
$openCount = preg_match('#name="section" value="open-roles"><input type="hidden" name="count" value="(\d+)"#', $day, $cm) ? (int) $cm[1] : -1;
[$code, , $loc] = $req('/day/hide', ['_csrf' => $csrf, 'section' => 'open-roles', 'count' => $openCount]);
$check('the "x" on Open positions: back to My day', in_array($code, [302, 303], true) && $loc === '/', "status $code, to $loc");
[$code, $day2] = $req('/');
$check('…Open positions is gone, the others stay', !str_contains($day2, 'id="open-roles"') && str_contains($day2, 'data-tint="upcoming"'));
$check('…and "Show 1 hidden section (Open positions)" is offered', str_contains($day2, 'Show 1 hidden section</button>') && str_contains($day2, '(Open positions)'));
$db->run('UPDATE day_hidden SET count_at = ? WHERE user_id = ? AND section = ?', [max(0, $openCount - 1), $rec, 'open-roles']);
[$code, $day3] = $req('/');
$check('something new in Open positions: it comes back by itself', str_contains($day3, 'id="open-roles"') && !str_contains($day3, 'action="/day/show"'));
$req('/day/hide', ['_csrf' => $csrf, 'section' => 'upcoming', 'count' => 999999]);
[$code, , $loc] = $req('/day/show', ['_csrf' => $csrf]);
[$code2, $day4] = $req('/');
$check('"Show hidden sections" brings them back', $loc === '/' && str_contains($day4, 'data-tint="upcoming"') && !$db->col('SELECT 1 FROM day_hidden WHERE user_id = ?', [$rec]));
[$code] = $req('/day/hide', ['section' => 'upcoming', 'count' => 1]);
$check('without the form\'s token it is refused', $code === 419 && !$db->col('SELECT 1 FROM day_hidden WHERE user_id = ?', [$rec]), "status $code");
