<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * A position's job description and company profile at a link candidates can open (30 Nov 2026), for the WhatsApp
 * "interest_profile_jd": a WhatsApp template can carry only one file, so its button opens this page with both.
 *
 * The link is /j/<token>: the position's number and a signature made with the app's key, so it can't be guessed for
 * other positions. It shows only those two files (never anything about candidates), and only while the position is
 * open or on hold.
 */
final class JobFiles
{
    public const KINDS = ['jd' => ['role', 'jd', 'Job description'], 'profile' => ['client', 'company_profile', 'Company profile']];

    public function __construct(private readonly App $app)
    {
    }

    public function token(int $roleId): string
    {
        return 'j' . $roleId . 'x' . substr(hash_hmac('sha256', "job-files|$roleId", (string) ($this->app->config['app']['key'] ?? '')), 0, 18);
    }

    public function url(int $roleId): string
    {
        return rtrim((string) ($this->app->config['app']['url'] ?? ''), '/') . '/j/' . $this->token($roleId);
    }

    /** The position a link points to, if the link is genuine and the position still open. */
    public function role(string $token): ?array
    {
        if (!preg_match('/^j(\d{1,9})x[0-9a-f]{18}$/', $token, $m) || !hash_equals($this->token((int) $m[1]), $token)) {
            return null;
        }
        return $this->app->db->one("SELECT r.id, r.title, r.location, r.client_id FROM roles r WHERE r.id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold')", [(int) $m[1]]) ?: null;
    }

    /** The files on record for a position: ['jd' => doc|null, 'profile' => doc|null]. */
    public function files(array $role): array
    {
        $out = [];
        foreach (self::KINDS as $k => [$ownerType, $kind]) {
            $out[$k] = $this->app->db->one('SELECT * FROM documents WHERE owner_type = ? AND owner_id = ? AND kind = ? ORDER BY id DESC LIMIT 1',
                [$ownerType, $ownerType === 'role' ? (int) $role['id'] : (int) $role['client_id'], $kind]) ?: null;
        }
        return $out;
    }
}
