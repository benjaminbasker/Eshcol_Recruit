<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * "Add all relevant" from the database (the button on a position's matches page), and the same every morning for
 * positions that ask for it (23 Nov 2026, Benjamin, before the Trainee Technicians WhatsApp campaign: applications
 * whose email subject names no position must not be missed). Relevant = the position's rules as "Found in your
 * database" applies them (field, experience, place), since 4 Dec 2026; with categories off, the old free check
 * (half the must-haves, experience inside the allowance). Those added go through the screening rules (branch, region) as
 * anyone picked from the database does, and Claude assesses the relevant ones. Nobody is emailed.
 */
final class DatabaseSweep
{
    /**
     * The sweep runs every hour from HOUR to LAST_HOUR (server time) on every open position (5 Dec 2026, Benjamin: "if they
     * fit, why wait for me to review? Move them straightaway"). There is no switch and no button any more.
     */
    public const HOUR = 7;
    public const LAST_HOUR = 21;

    public function __construct(private readonly App $app)
    {
    }

    /** Is the sweep on for this position? Always, for a client position (5 Dec 2026); kept for the pages that ask. */
    public static function on(App $app, int $roleId): bool
    {
        return true;
    }

    public static function set(App $app, int $roleId, bool $on): void
    {
        $app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ["role_sweep_$roleId", $on ? '1' : '0']);
    }

    /** The last morning sweep on a position: ['at' => 'Y-m-d H:i:s', 'added' => [names]], or null. */
    public static function last(App $app, int $roleId): ?array
    {
        $v = json_decode((string) $app->setting("role_sweep_last_$roleId"), true);
        return is_array($v) && isset($v['at']) ? $v + ['added' => []] : null;
    }

    /**
     * Adds every relevant match on file to the position. Returns the candidates added as [id => name].
     * $note, when given, goes on each new application ("Added by the morning sweep").
     */
    public function addRelevant(array $role, int $userId, ?string $note = null): array
    {
        $importer = new CandidateImporter($this->app);
        $added = [];
        // Categories on (4 Dec 2026, screening review): the same rules as "Found in your database" (field, experience
        // including the over-experience rule, place, qualification), never the must-have keyword count: a must-have
        // phrase that no CV contains kept every accountant on file off Accounts Executive.
        if (Categoriser::mode($this->app) === 'on') {
            foreach ((new FunctionRouting($this->app))->suggestions($role, 300)['fits'] as $c) {
                if (!Contact::canPutForward($c)) {
                    continue;
                }
                if ($importer->attach((int) $c['id'], (int) $role['id'], $userId, 'database')) {
                    $added[(int) $c['id']] = (string) $c['full_name'];
                    $why = trim((string) ($c['why'] ?? ''));
                    $text = implode(': ', array_filter([$note, $why !== '' ? ucfirst($why) : null]));
                    if ($text !== '') {
                        $this->app->db->run("UPDATE applications SET fit_note = COALESCE(fit_note, ?) WHERE candidate_id = ? AND role_id = ?", [mb_substr($text, 0, 255), $c['id'], $role['id']]);
                    }
                }
            }
            return $added;
        }
        foreach ((new Matcher($this->app))->forRole($role, 200) as $m) {
            $c = $m['cand'] ?? null;
            $must = $m['breakdown']['parts']['must'] ?? null;
            if (!$c || !Contact::canPutForward($c)) {
                continue;
            }
            $nMust = $must ? count($must['matched']) + count($must['missing']) : 0;
            if (!RoleRouter::sameField($must ? count($must['matched']) : 0, $nMust)) {
                continue;
            }
            $months = exp_now($c);
            if (($role['exp_min'] !== null || $role['exp_max'] !== null)
                && ($months === null ? (float) ($role['exp_min'] ?? 0) > 1 : !RoleRouter::inWindow($role, $months / 12))) {
                continue;
            }
            if ($importer->attach((int) $c['id'], (int) $role['id'], $userId, 'database')) {
                $added[(int) $c['id']] = (string) $c['full_name'];
                if ($note !== null) {
                    $this->app->db->run("UPDATE applications SET fit_note = COALESCE(fit_note, ?) WHERE candidate_id = ? AND role_id = ?", [$note, $c['id'], $role['id']]);
                }
            }
        }
        return $added;
    }

    /** The morning run: every open position with the sweep on. Returns a line for Scheduled jobs. */
    /** $onlyRoles: just these positions (the test suite, so it never touches anything else; 10 Dec 2026). */
    public function runDaily(int $userId, ?array $onlyRoles = null): string
    {
        $db = $this->app->db;
        $out = [];
        $only = $onlyRoles === null ? '' : ' AND r.id IN (' . (implode(',', array_map('intval', $onlyRoles)) ?: '0') . ')';
        foreach ($db->all("SELECT r.* FROM roles r WHERE r.status = 'open' AND r.is_pool = 0$only ORDER BY r.id") as $role) {
            $added = $this->addRelevant($role, $userId, 'Added from your database automatically');
            if ($added && FitAssessor::enabled($this->app)) {
                (new FitAssessor($this->app))->queueRole((int) $role['id']);
            }
            $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
                ['role_sweep_last_' . $role['id'], json_encode(['at' => date('Y-m-d H:i:s'), 'added' => array_values($added)])]);
            Audit::log('database_sweep', 'role', (int) $role['id'], ['added' => count($added)]);
            $out[] = ($role['code'] ?: $role['title']) . ': ' . count($added) . ' added';
        }
        return $out ? implode('; ', $out) : 'no open position';
    }
}
