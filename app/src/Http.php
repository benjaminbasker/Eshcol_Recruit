<?php
declare(strict_types=1);

namespace Eshcol\Ats;

/** Request, response, session, CSRF and flash helpers. */
final class Http
{
    public static function startSession(App $app): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = !$app->isLocal();
        session_name(self::cookieName($app, 'eshcol_ats_'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        // Kept in the app's own folder, so the host's shared clean-up (often 24 minutes)
        // can't cut a sign-in short; PHP removes files older than a day and a bit.
        $dir = $app->storage('sessions');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // On Windows, is_writable() says no for a OneDrive folder that takes writes fine (local copy, 6 Dec 2026).
        if (is_dir($dir) && (is_writable($dir) || PHP_OS_FAMILY === 'Windows')) {
            session_save_path($dir);
        }
        ini_set('session.gc_maxlifetime', (string) (self::TRUSTED_SESSION + 3600));
        session_start();

        // On a trusted device (see Auth::trustDevice) a sign-in lasts 7 days (Benjamin, 13 Nov 2026), even if the
        // browser is closed. Anywhere else, two hours without activity signs you out.
        $now = time();
        if (!empty($_SESSION['uid']) && !empty($_SESSION['trusted'])) {
            if ($now - (int) ($_SESSION['login_at'] ?? 0) > self::TRUSTED_SESSION) {
                $_SESSION = [];
                session_regenerate_id(true);
                self::flash('info', 'Your 7-day sign-in on this device has ended. Please sign in again.');
            }
        } elseif (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > self::IDLE_SESSION) {
            $_SESSION = [];
            session_regenerate_id(true);
            self::flash('info', 'You were signed out after two hours of inactivity.');
        }
        $_SESSION['last_seen'] = $now;
    }

    /** Sign-in length on a trusted device, and the idle limit everywhere else (seconds). */
    public const TRUSTED_SESSION = 7 * 86400;
    public const IDLE_SESSION = 7200;

    /** Keeps this sign-in's cookie through a browser restart, until 7 days after signing in. */
    public static function persistSession(App $app): void
    {
        $_SESSION['trusted'] = true;
        $_SESSION['login_at'] ??= time();
        if (PHP_SAPI === 'cli') {
            return;
        }
        // Signing in re-issues the session cookie as a browser-session cookie (no expiry) a moment earlier in the same
        // response. Two cookies of one name left it to the browser or the host's proxy to pick one, and a "kept for 7
        // days" sign-in that loses that pick ends at the next restart (28 Nov 2026). Send only the 7-day one.
        $keep = [];
        foreach (headers_list() as $h) {
            if (stripos($h, 'Set-Cookie:') === 0 && !preg_match('/^Set-Cookie:\s*' . preg_quote(session_name(), '/') . '=/i', $h)) {
                $keep[] = $h;
            }
        }
        header_remove('Set-Cookie');
        foreach ($keep as $h) {
            header($h, false);
        }
        setcookie(session_name(), session_id(), [
            'expires' => (int) $_SESSION['login_at'] + self::TRUSTED_SESSION, 'path' => '/',
            'secure' => !$app->isLocal(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    /**
     * Each install (database) gets its own cookie names, so two copies never share a sign-in.
     * Over HTTPS the __Host- prefix makes the browser refuse the cookie from any other site or path.
     */
    public static function cookieName(App $app, string $base): string
    {
        $suffix = substr(hash('sha256', ($app->config['db']['name'] ?? '') . '|' . ($app->config['app']['key'] ?? '')), 0, 8);
        return ($app->isLocal() ? '' : '__Host-') . $base . $suffix;
    }

    public static function method(): string
    {
        return $_SERVER['REQUEST_METHOD'] ?? 'GET';
    }

    /**
     * A simple limit: true while fewer than $max hits for $key in the last $seconds (and counts this one).
     * Kept as small files under storage/ratelimit (no database needed, so it works even mid-update).
     */
    public static function throttle(string $key, int $max, int $seconds): bool
    {
        $dir = \Eshcol\Ats\App::get()->storage('ratelimit');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $file = $dir . '/' . hash('sha256', $key) . '.json';
        $now = time();
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            return true; // never lock people out because of a file problem
        }
        flock($fh, LOCK_EX);
        $hits = array_values(array_filter((array) json_decode((string) stream_get_contents($fh), true), fn ($t) => is_int($t) && $t > $now - $seconds));
        $ok = count($hits) < $max;
        if ($ok) {
            $hits[] = $now;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($hits));
        flock($fh, LOCK_UN);
        fclose($fh);
        if (random_int(1, 200) === 1) { // now and then, tidy files nobody has used for a day
            foreach (glob("$dir/*.json") ?: [] as $old) {
                if (filemtime($old) < $now - 86400) {
                    @unlink($old);
                }
            }
        }
        return $ok;
    }

    public static function path(): string
    {
        $p = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Some mail programs tack "&something=1" onto a link with no "?" (seen 16 Nov 2026: "/s/<code>&routed=1"),
        // which made a client's shortlist link show "Page not found". No path of ours has "&" in it, so drop what follows.
        if (($amp = strpos($p, '&')) !== false) {
            $p = substr($p, 0, $amp) ?: '/';
        }
        return rtrim($p, '/') ?: '/';
    }

    public static function input(string $key, mixed $default = ''): mixed
    {
        $v = $_POST[$key] ?? $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public static function ip(): string
    {
        // Behind Cloudflare the visitor's address arrives in CF-Connecting-IP. It is believed only when the request
        // really came through Cloudflare (9 Dec 2026, test report S5): anyone reaching the server directly could
        // otherwise write any address there and dodge the limits on sign-in and forms.
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        return filter_var($cf, FILTER_VALIDATE_IP) && self::fromCloudflare($remote) ? $cf : $remote;
    }

    /** Cloudflare's published address ranges (cloudflare.com/ips). */
    public const CLOUDFLARE = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14',
        '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32'];

    public static function fromCloudflare(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach (self::CLOUDFLARE as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $n = @inet_pton($net);
            if ($n === false || strlen($n) !== strlen($bin)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($n, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($n[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function redirect(string $to): never
    {
        // After an action on a page opened from somewhere else, go back there (Back, 24 Nov 2026).
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['_back'])) {
            $failed = (bool) array_filter($_SESSION['flash'] ?? [], fn ($f) => ($f[0] ?? '') === 'error');
            $to = Back::afterPost($to, Back::safe($_POST['_back']), Back::safe($_POST['_here'] ?? null), $failed);
        }
        header('Location: ' . $to, true, 303);
        exit;
    }

    public static function json(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function abort(int $code, string $message = ''): never
    {
        http_response_code($code);
        echo View::render('layout/error', ['code' => $code, 'message' => $message ?: match ($code) {
            403 => 'You do not have access to this page.',
            404 => 'That page does not exist.',
            419 => 'This form expired. Please go back, refresh and try again.',
            default => 'Something went wrong.',
        }], 'layout/bare');
        exit;
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::csrfToken() . '">';
    }

    public static function verifyCsrf(): void
    {
        $sent = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($sent) || !isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
            self::abort(419);
        }
    }

    public static function flash(string $type, string $msg): void
    {
        $_SESSION['flash'][] = [$type, $msg];
    }

    public static function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; worker-src 'self' blob:; connect-src 'self' data: blob:; frame-ancestors 'none'; form-action 'self'");
        // 15 Nov 2026 (audit B16): the in-browser scan reader is gone (Claude writes out scans), so WebAssembly, outside
        // workers and the OCR data host are no longer allowed. 16 Nov 2026: the branded-CV builder's two libraries (pdf-lib,
        // mammoth) are served from /assets/vendor, still integrity-checked, so no outside script host is allowed at all.
    }
}
