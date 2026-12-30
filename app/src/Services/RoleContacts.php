<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Who at the client gets the emails about a position (Benjamin, 30 Dec 2026): one person it goes to, and copies.
 * Goodrich: Sales Head to the CEO with a copy to the HR Manager, Recruiter the other way round, and Corporate HR Head
 * to the CEO alone. Not set (or that contact removed): the client's main contact and no copies, as before.
 * Used by the shortlist form, the interview emails and the 6 pm email. Set on the position's edit page.
 */
final class RoleContacts
{
    public function __construct(private readonly App $app)
    {
    }

    /** @return array{name: string, email: string, cc: string}|null null when the client has nobody with an email address */
    public function forRole(int $roleId): ?array
    {
        $db = $this->app->db;
        $r = $db->one('SELECT * FROM roles WHERE id = ?', [$roleId]);
        if (!$r) {
            return null;
        }
        $all = [];
        foreach ($db->all("SELECT id, name, email FROM client_contacts WHERE client_id = ? AND email IS NOT NULL AND email <> '' ORDER BY id", [$r['client_id']]) as $c) {
            $all[(int) $c['id']] = $c;
        }
        $to = $all[(int) ($r['client_contact_id'] ?? 0)] ?? (reset($all) ?: null);
        if (!$to) {
            return null;
        }
        $cc = [];
        foreach (self::ids($r['client_cc_ids'] ?? null) as $id) {
            if (isset($all[$id]) && strcasecmp($all[$id]['email'], $to['email']) !== 0) {
                $cc[] = $all[$id]['email'];
            }
        }
        return ['name' => (string) $to['name'], 'email' => (string) $to['email'], 'cc' => implode(', ', array_unique($cc))];
    }

    /** "12,15" → [12, 15]. */
    public static function ids(?string $list): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $list)))));
    }

    /** From the position's form: only contacts of this client, never the same person twice. @return array{0: ?int, 1: ?string} */
    public function clean(int $clientId, int $to, array $cc): array
    {
        $mine = array_map('intval', array_column($this->app->db->all('SELECT id FROM client_contacts WHERE client_id = ?', [$clientId]), 'id'));
        $to = in_array($to, $mine, true) ? $to : 0;
        $cc = array_values(array_diff(array_intersect($mine, array_map('intval', $cc)), [$to]));
        return [$to ?: null, $cc ? implode(',', array_slice($cc, 0, 10)) : null];
    }

    /** Positions of a client that name this contact, by title: a contact in use is not removed. */
    public function usedBy(int $contactId, int $clientId): array
    {
        $out = [];
        foreach ($this->app->db->all('SELECT title, client_contact_id, client_cc_ids FROM roles WHERE client_id = ?', [$clientId]) as $r) {
            if ((int) $r['client_contact_id'] === $contactId || in_array($contactId, self::ids($r['client_cc_ids']), true)) {
                $out[] = (string) $r['title'];
            }
        }
        return $out;
    }
}
