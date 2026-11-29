<?php
/**
 * Shared sign-in with the HRMS (update 084, 29 Nov 2026). The pass: the same fixed vector the HRMS's test checks (so
 * the two apps can never drift apart), made and accepted once, refused when reused, late, tampered with or meant for
 * the HRMS. Over real HTTP on PHP's built-in server: a pass from the HRMS signs in only a known Recruit user with
 * two-step sign-in; /go/hrms hands a signed-in user a pass for the HRMS (not a contractor); the client portal's
 * Attendance link shows only for staffing clients and hands the contact a client pass with Recruit's client id, but
 * never in the owner's preview. LOCAL ONLY: throwaway "Zz Hand" records. Run: php tests/handover-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Http;
use Eshcol\Ats\Secrets;
use Eshcol\Ats\Services\Handover;
use Eshcol\Ats\Services\Migrator;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$hadKey = Secrets::get($app, 'hrms_link_key');
$cleanup = function () use ($db): void {
    $db->run("DELETE FROM clients WHERE name LIKE 'Zz Hand%'");
    $db->run("DELETE FROM users WHERE email LIKE 'zz.hand%'");
};
$cleanup();

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$pub = dirname(__DIR__) . '/public';
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $pub, "$pub/index.php"], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$staffCookie = Http::cookieName($app, 'eshcol_ats_');
$portalCookie = Http::cookieName($app, 'eshcol_cp_');
/** GET with an optional cookie; returns [status, body, location, staff session id set (if any)]. */
$get = function (string $path, string $cookie = '') use ($port, $staffCookie): array {
    $body = (string) @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
        'header' => $cookie !== '' ? "Cookie: $cookie\r\n" : '']]));
    $st = 0;
    $loc = '';
    $set = null;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $st = (int) $m[1];
        }
        if (stripos($h, 'Location:') === 0) {
            $loc = trim(substr($h, 9));
        }
        if (preg_match('#^Set-Cookie:\s*' . preg_quote($staffCookie, '#') . '=([^;]+)#i', $h, $m) && $m[1] !== 'deleted') {
            $set = $m[1];
        }
    }
    return [$st, $body, $loc, $set];
};
$passIn = fn (string $loc) => rawurldecode(substr($loc, strpos($loc, 't=') + 2));

try {
    echo "The pass\n";
    $check('the fixed vector the HRMS also checks', Handover::signPart(str_repeat('k', 43), 'eyJ2IjoxfQ') === 'QY6elP6B1sFm2rJm9QWaGseQrVceANnem2ody9wS69k');
    Secrets::put($app, 'hrms_link_key', str_repeat('A', 43));
    $H = new Handover($app);
    $p = (string) $H->make('recruit', 'staff', 'Zz.Hand.Rec@eshcol.test', 'Zz Hand Rec');
    $got = $H->accept($p, 'recruit');
    $check('made and accepted', is_array($got) && $got['email'] === 'zz.hand.rec@eshcol.test');
    $check('used once only', is_string($H->accept($p, 'recruit')));
    $check('a pass for the HRMS is refused here', is_string($H->accept((string) $H->make('hrms', 'staff', 'a@b.test', 'A'), 'recruit')));
    $check('a late pass is refused', is_string($H->accept((string) $H->make('recruit', 'staff', 'a@b.test', 'A', null, time() - 61), 'recruit')));

    echo "Staff, over HTTP\n";
    $rec = $db->insert('users', ['name' => 'Zz Hand Rec', 'email' => 'zz.hand.rec@eshcol.test', 'password_hash' => 'x', 'role' => 'owner', 'totp_enabled' => 1]);
    $db->insert('users', ['name' => 'Zz Hand Con', 'email' => 'zz.hand.con@eshcol.test', 'password_hash' => 'x', 'role' => 'contractor', 'totp_enabled' => 1]);
    $db->insert('users', ['name' => 'Zz Hand No2fa', 'email' => 'zz.hand.no2fa@eshcol.test', 'password_hash' => 'x', 'role' => 'owner', 'totp_enabled' => 0]);
    [$st, , $loc, $sid] = $get('/handover?t=' . rawurlencode((string) $H->make('recruit', 'staff', 'zz.hand.rec@eshcol.test', 'Zz Hand Rec')));
    $check('a pass from the HRMS signs in a known Recruit user and goes home', in_array($st, [302, 303], true) && $loc === '/' && $sid);
    [$st, $home] = $get('/', "$staffCookie=$sid");
    $check('the home page opens, with a link to the HRMS', $st === 200 && str_contains($home, 'href="/go/hrms"'));
    [$st, $body] = $get('/handover?t=' . rawurlencode((string) $H->make('recruit', 'staff', 'zz.hand.no2fa@eshcol.test', 'X')));
    $check('no two-step sign-in: refused', $st === 403 && str_contains($body, 'No Recruit account'));
    [$st] = $get('/handover?t=' . rawurlencode((string) $H->make('recruit', 'staff', 'zz.hand.stranger@eshcol.test', 'X')));
    $check('no Recruit account: refused (the HRMS grants nothing here)', $st === 403);
    [$st] = $get('/handover?t=' . rawurlencode((string) $H->make('recruit', 'client', 'zz.hand.rec@eshcol.test', 'X', 5)));
    $check('a client pass never signs anyone in to Recruit', $st === 400);
    [$st, , $loc] = $get('/go/hrms', "$staffCookie=$sid");
    $pp = $H->accept($passIn($loc), 'hrms');
    $check('/go/hrms hands over a staff pass for the HRMS', in_array($st, [302, 303], true) && is_array($pp) && $pp['kind'] === 'staff' && $pp['email'] === 'zz.hand.rec@eshcol.test');
    [, , , $csid] = $get('/handover?t=' . rawurlencode((string) $H->make('recruit', 'staff', 'zz.hand.con@eshcol.test', 'Zz Hand Con')));
    [$st] = $get('/go/hrms', "$staffCookie=$csid");
    $check('a contractor gets no way into the HRMS', $st === 403);

    echo "The client portal's Attendance link\n";
    $cl = $db->insert('clients', ['name' => 'Zz Hand Client']);
    $perm = $db->insert('clients', ['name' => 'Zz Hand Perm']);
    $db->insert('client_terms', ['client_id' => $cl]);
    $session = function (int $client, ?int $previewBy = null) use ($db): string {
        $c = $db->insert('client_contacts', ['client_id' => $client, 'name' => 'Zz Hand Sup', 'email' => 'zz.hand.sup' . $client . '@client.test', 'portal_access' => 1]);
        $tok = bin2hex(random_bytes(20));
        $db->insert('client_sessions', ['contact_id' => $c, 'token_hash' => hash('sha256', $tok), 'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'preview_by' => $previewBy]);
        return $tok;
    };
    $t1 = $session($cl);
    [$st, $home] = $get('/portal', "$portalCookie=$t1");
    $check('a staffing client\'s portal shows Attendance', $st === 200 && str_contains($home, 'href="/portal/attendance"'));
    [$st, $home2] = $get('/portal', "$portalCookie=" . $session($perm));
    $check('a permanent-hiring-only client\'s portal doesn\'t', $st === 200 && !str_contains($home2, 'href="/portal/attendance"'));
    [$st, , $loc] = $get('/portal/attendance', "$portalCookie=$t1");
    $cp = $H->accept($passIn($loc), 'hrms');
    $check('clicking it hands over a client pass with Recruit\'s client id and their email', in_array($st, [302, 303], true) && is_array($cp)
        && $cp['kind'] === 'client' && (int) $cp['cid'] === $cl && $cp['email'] === "zz.hand.sup$cl@client.test");
    [$st, $body] = $get('/portal/attendance', "$portalCookie=" . $session($cl, $rec));
    $check('not from the owner\'s preview of the portal', $st === 200 && str_contains($body, 'Not in a preview'));
    [$st, , $loc] = $get('/portal/attendance');
    $check('not signed in to the portal: back to its sign-in', in_array($st, [302, 303], true) && $loc === '/portal');
} finally {
    @proc_terminate($proc);
    $cleanup();
    $hadKey !== null ? Secrets::put($app, 'hrms_link_key', $hadKey) : Secrets::forget($app, 'hrms_link_key');
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
