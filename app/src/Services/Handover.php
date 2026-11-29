<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Secrets;

/**
 * Shared sign-in between Recruit and the HRMS (framework 6.5, 29 Nov 2026).
 *
 * A pass is "<payload>.<signature>", both base64url. The payload says who (email, name), what kind ("staff" or
 * "client", with Recruit's client id), which app it is for, and when it ends (60 seconds). It is signed with a key
 * derived from the link key the two apps already share, so a pass can never be mistaken for a signed API request.
 * Each pass has a random number that is remembered once used, so it works once only. It carries nobody's password
 * and grants nothing by itself: the receiving app signs in only someone it already knows, with that app's own roles.
 *
 * KEEP IDENTICAL to the HRMS's src/Services/Handover.php (namespace and the key's name aside); a test checks both
 * produce the same pass.
 */
final class Handover
{
    public const SECONDS = 60;
    public const KINDS = ['staff', 'client'];
    private const KEY_NAME = 'hrms_link_key';
    private const LABEL = 'eshcol-handover-v1';

    public function __construct(private readonly App $app)
    {
    }

    public function configured(): bool
    {
        return Secrets::has($this->app, self::KEY_NAME);
    }

    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    /** The signature over the payload part, with a key used for nothing else. */
    public static function signPart(string $linkKey, string $payloadPart): string
    {
        $k = hash_hmac('sha256', self::LABEL, $linkKey, true);
        return self::b64(hash_hmac('sha256', self::LABEL . '|' . $payloadPart, $k, true));
    }

    /** A pass for the other app. $aud is the app it is for: "recruit" or "hrms". */
    public function make(string $aud, string $kind, string $email, string $name, ?int $clientId = null, ?int $now = null): ?string
    {
        $key = Secrets::get($this->app, self::KEY_NAME);
        if (!$key || !in_array($kind, self::KINDS, true)) {
            return null;
        }
        $now ??= time();
        $p = ['v' => 1, 'aud' => $aud, 'kind' => $kind, 'email' => mb_strtolower(trim($email)), 'name' => mb_substr(trim($name), 0, 120),
            'iat' => $now, 'exp' => $now + self::SECONDS, 'n' => bin2hex(random_bytes(16))];
        if ($kind === 'client') {
            $p['cid'] = (int) $clientId;
        }
        $part = self::b64((string) json_encode($p, JSON_UNESCAPED_UNICODE));
        return $part . '.' . self::signPart($key, $part);
    }

    /**
     * Checks a pass meant for this app ($aud). Returns its payload, or why not (a string). A good pass is used up
     * here, so the same pass a second time is refused.
     */
    public function accept(string $pass, string $aud, ?int $now = null): array|string
    {
        $key = Secrets::get($this->app, self::KEY_NAME);
        if (!$key) {
            return 'The link between Recruit and the HRMS isn\'t set up.';
        }
        $now ??= time();
        $bits = explode('.', $pass);
        if (count($bits) !== 2 || !hash_equals(self::signPart($key, $bits[0]), $bits[1])) {
            return 'That sign-in link isn\'t valid.';
        }
        $p = json_decode((string) self::unb64($bits[0]), true);
        if (!is_array($p) || ($p['v'] ?? 0) !== 1 || ($p['aud'] ?? '') !== $aud || !in_array($p['kind'] ?? '', self::KINDS, true)
            || !filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9a-f]{32}$/', (string) ($p['n'] ?? ''))) {
            return 'That sign-in link isn\'t valid.';
        }
        $iat = (int) ($p['iat'] ?? 0);
        $exp = (int) ($p['exp'] ?? 0);
        if ($exp < $now || $iat > $now + 30 || $exp - $iat > self::SECONDS) {
            return 'That sign-in link has run out. Go back and click it again.';
        }
        $db = $this->app->db;
        $db->run('DELETE FROM handover_used WHERE used_at < NOW() - INTERVAL 1 DAY');
        try {
            $db->run('INSERT INTO handover_used (nonce) VALUES (?)', [$p['n']]);
        } catch (\PDOException) {
            return 'That sign-in link has already been used. Go back and click it again.';
        }
        return $p;
    }
}
