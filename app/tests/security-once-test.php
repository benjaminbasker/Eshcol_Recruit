<?php
/**
 * Security fixes of 9 Dec 2026 (test report S5). The visitor's address from Cloudflare's header is believed only when
 * the request came from a Cloudflare address, so nobody reaching the server directly can dodge the sign-in and form
 * limits by writing their own. An authenticator code signs in once: the same code again is refused.
 * LOCAL ONLY: one throwaway "Zz Sec" user. Run: php tests/security-once-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Auth;
use Eshcol\Ats\Http;
use Eshcol\Ats\Totp;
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

echo "Visitor address\n";
$check('a Cloudflare address is recognised (IPv4)', Http::fromCloudflare('172.70.12.34') && Http::fromCloudflare('104.16.0.1') && Http::fromCloudflare('162.159.255.255'));
$check('a Cloudflare address is recognised (IPv6)', Http::fromCloudflare('2606:4700:10::6816:1'));
$check('other addresses are not', !Http::fromCloudflare('49.207.1.2') && !Http::fromCloudflare('104.32.0.1') && !Http::fromCloudflare('2401:4900::1') && !Http::fromCloudflare('nonsense'));
$_SERVER['REMOTE_ADDR'] = '172.70.12.34';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '49.207.1.2';
$check('through Cloudflare: the visitor\'s address is used', Http::ip() === '49.207.1.2');
$_SERVER['REMOTE_ADDR'] = '49.207.9.9';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '1.2.3.4';
$check('straight to the server with a made-up header: the real address is used', Http::ip() === '49.207.9.9');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
$check('no header: the real address', Http::ip() === '49.207.9.9');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

echo "\nAn authenticator code works once\n";
$secret = Totp::newSecret();
$uid = $db->insert('users', ['name' => 'Zz Sec Once', 'email' => 'zz.sec.' . bin2hex(random_bytes(3)) . '@eshcol.test', 'password_hash' => 'x', 'totp_secret' => $secret, 'totp_enabled' => 1]);
try {
    $try = function (string $code) use ($uid): bool {
        $_SESSION['pending_uid'] = $uid;
        $_SESSION['pending_at'] = time();
        return @Auth::attemptCode($code);
    };
    $code = Totp::code($secret);
    $check('a wrong code is refused', !$try($code === '000000' ? '111111' : '000000'));
    $check('the right code signs in', $try($code));
    $check('the same code again is refused', !$try($code));
    $check('the code before it (still in the drift window) is refused too', !$try(Totp::code($secret, time() - 30)));
    $check('the next code works', $try(Totp::code($secret, time() + 30)));

    echo "\nFive wrong codes end the sign-in (plan 5.2)\n";
    $wrong = fn () => Totp::code($secret) === '000000' ? '111111' : '000000';
    $_SESSION = ['pending_uid' => $uid, 'pending_at' => time(), 'code_fails' => 0];
    for ($i = 1; $i <= Auth::MAX_CODE_TRIES - 1; $i++) {
        @Auth::attemptCode($wrong());
    }
    $check('after 4 wrong codes they can still try', ($_SESSION['pending_uid'] ?? null) === $uid);
    @Auth::attemptCode($wrong());
    $check('the 5th wrong code ends the sign-in (password needed again)', empty($_SESSION['pending_uid']));
    $check('…and the right code no longer works without the password', !@Auth::attemptCode(Totp::code($secret, time() + 60)));
    $check('the ending is in the audit trail', (bool) $db->col("SELECT 1 FROM audit_log WHERE action = '2fa_sign_in_ended' AND entity_id = ?", [$uid]));
} finally {
    $db->run('DELETE FROM users WHERE id = ?', [$uid]);
    $db->run("DELETE FROM auth_throttle WHERE ip = '127.0.0.1'");
    echo "\n$ok passed, $bad failed\n";
}
exit($bad ? 1 : 0);
