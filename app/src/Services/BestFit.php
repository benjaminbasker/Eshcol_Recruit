<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * One active position per client, the best fit; the others there wait as backups (Benjamin, 15 Dec 2026).
 *
 * A person can be with two clients at once ("the fastest will win"), but within one client only the position they
 * fit best is in play. The others go to the "Also fits (backup)" stage with the reason. When Recruit's own rules take
 * them off the active one, or it is filled, the next backup there steps up by itself. A client's no, your own
 * Not suitable, a withdrawal or no reply closes that client to them, and the backups there go to Future requirement.
 * Nobody is messaged. From Shortlisted on, nobody is moved by these rules.
 *
 * Best fit, in order: the budget covers the lowest they'd accept; the experience stretch for their qualification
 * (0 inside the position's window, under the minimum counts double); the score; the distance; openings left.
 */
final class BestFit
{
    /** Stages up to this sort are early enough for a rule to move someone (Waiting for their details, Under review). Recommended by Recruit counts too. */
    public const EARLY_MAX_SORT = 20;
    /** Closed with one of these at a client: that client is closed to them, its backups are not brought forward. */
    public const CLOSES_CLIENT = [Stages::CLIENT_REJECTED, Stages::NOT_SUITABLE, Stages::WITHDREW, Stages::NO_RESPONSE, Stages::REJECTED];

    public function __construct(private readonly App $app)
    {
    }

    /** Years outside the position's experience window for their qualification: 0 inside, under the minimum doubled. Pure. */
    public static function stretch(array $role, array $cand): float
    {
        $m = exp_now($cand);
        if ($m === null) {
            return 0.0;
        }
        $years = $m / 12;
        $level = FunctionRouting::branchVerdict($role, $cand)[2] ?? null;
        $w = FunctionRouting::windowFor($role, $level);
        if ($w === false) {
            return 99.0; // their qualification level isn't taken here
        }
        [$min, $max] = is_array($w) ? [(float) $w[0], (float) $w[1]]
            : [$role['exp_min'] !== null && $role['exp_min'] !== '' ? (float) $role['exp_min'] : null, $role['exp_max'] !== null && $role['exp_max'] !== '' ? (float) $role['exp_max'] : null];
        if ($min !== null && $years < $min) {
            return round(($min - $years) * 2, 2);
        }
        if ($max !== null && $years > $max) {
            return round($years - $max, 2);
        }
        return 0.0;
    }

    /** The sort key: lower is a better fit. $row has the role's fields plus score, km and openings left. Pure. */
    public static function key(array $row, array $cand): array
    {
        return [
            FutureMoves::affordable($cand, $row) ? 0 : 1,
            self::stretch($row, $cand),
            -(int) ($row['score'] ?? 0),
            $row['km'] ?? 9999,
            -(int) ($row['openings_left'] ?? 1),
            (int) $row['role_id'],
        ];
    }

    /** Why one position was chosen over another, in plain words. Pure. */
    public static function why(array $best, array $other, array $cand): string
    {
        $kb = self::key($best, $cand);
        $ko = self::key($other, $cand);
        return match (true) {
            $kb[0] !== $ko[0] => 'the budget there does not cover the lowest they would accept',
            $kb[1] !== $ko[1] => $ko[1] >= 99 ? 'their qualification level is not taken there'
                : 'a closer fit for their experience on ' . $best['title'] . ' (' . self::stretchText($ko[1]) . ' on ' . $other['title'] . ')',
            $kb[2] !== $ko[2] => 'a higher score on ' . $best['title'],
            $kb[3] !== $ko[3] => 'nearer to ' . $best['title'],
            default => 'more openings on ' . $best['title'],
        };
    }

    private static function stretchText(float $s): string
    {
        return $s <= 0 ? 'inside the range' : rtrim(rtrim(number_format($s, 1), '0'), '.') . ' yrs outside the range';
    }

    /**
     * Sorts one person's positions client by client: the best fit stays or becomes active, the rest become backups.
     * Returns the messages (one a move).
     * @return list<string>
     */
    public function settle(int $candidateId, int $userId): array
    {
        $db = $this->app->db;
        $backup = Stages::id($this->app, Stages::BACKUP);
        $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$backup || !$cand || !empty($cand['red_listed_at']) || $this->app->setting('best_fit', '1') !== '1') {
            return [];
        }
        $rows = $db->all("SELECT a.*, a.id AS app_id, c.full_name, r.id AS role_id, r.title, r.client_id, r.exp_min, r.exp_max, r.exp_by_qual, r.eng_branches,
                r.ctc_max_lpa, r.notice_max_days, r.positions, r.location, r.location_scope, r.location_tiers, r.status AS role_status,
                s.kind AS stage_kind, s.sort AS stage_sort, s.code AS stage_code
            FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id JOIN candidates c ON c.id = a.candidate_id
            WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.status = 'open'", [$candidateId]);
        $byClient = [];
        foreach ($rows as $r) {
            $byClient[(int) $r['client_id']][] = $r;
        }
        $msgs = [];
        foreach ($byClient as $clientId => $list) {
            $msgs = array_merge($msgs, $this->settleClient($cand, $clientId, $list, $backup, $userId));
        }
        return $msgs;
    }

    /** Early enough for a rule to move them: not yet waiting on their reply, shortlisted or later. Pure. */
    private static function early(array $row): bool
    {
        return (int) $row['stage_sort'] <= self::EARLY_MAX_SORT || ($row['stage_code'] ?? null) === Stages::RECOMMENDED;
    }

    private function settleClient(array $cand, int $clientId, array $list, int $backup, int $userId): array
    {
        $isBackup = fn ($r) => (int) $r['stage_id'] === $backup;
        $early = array_values(array_filter($list, fn ($r) => $r['stage_kind'] === 'active' && self::early($r)));
        $advanced = array_values(array_filter($list, fn ($r) => ($r['stage_kind'] === 'active' && !self::early($r)) || $r['stage_kind'] === 'success'));
        $backups = array_values(array_filter($list, $isBackup));
        $msgs = [];
        if ($this->clientClosed((int) $cand['id'], $clientId)) {
            foreach ($backups as $b) {
                $this->move($b, (int) FutureMoves::stage($this->app), 'Backup closed: this client is no longer open to them', $userId);
                $msgs[] = 'Backup on ' . $b['title'] . ' closed: this client is no longer open to them.';
            }
            return $msgs;
        }
        if ($advanced) {
            // Already taken forward at this client: the early ones wait behind it.
            foreach ($early as $e) {
                $this->toBackup($e, $advanced[0]['title'], 'already taken forward there', $backup, $userId);
                $msgs[] = $e['title'] . ': backup (taken forward for ' . $advanced[0]['title'] . ').';
            }
            return $msgs;
        }
        $pool = array_merge($early, $backups);
        if (!$pool) {
            return [];
        }
        $fr = new FunctionRouting($this->app);
        foreach ($pool as &$p) {
            $p['score'] = $p['override_score'] ?? $p['score'] ?? 0;
            try {
                $p['km'] = $fr->kmToOffice($p, $cand);
            } catch (\Throwable) {
                $p['km'] = null;
            }
            $joined = (int) $this->app->db->col("SELECT COUNT(*) FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.role_id = ? AND s.kind = 'success'", [$p['role_id']]);
            $p['openings_left'] = max(0, (int) $p['positions'] - $joined);
        }
        unset($p);
        usort($pool, fn ($x, $y) => self::key($x, $cand) <=> self::key($y, $cand));
        $best = $pool[0];
        if ($isBackup($best)) {
            $this->promote($best, 'the best fit here now', $userId);
            $msgs[] = $best['title'] . ': back in play (the best fit at this client).';
        }
        foreach (array_slice($pool, 1) as $o) {
            if (!$isBackup($o)) {
                $this->toBackup($o, $best['title'], self::why($best, $o, $cand), $backup, $userId);
                $msgs[] = $o['title'] . ': backup (' . $best['title'] . ' is the better fit).';
            }
        }
        return $msgs;
    }

    /**
     * Has this client been closed to them: turned down by the client, withdrew, no reply, or Not suitable that you set
     * yourself? A Not suitable Recruit's own rules set (pay, experience, place) does not close the client (15 Dec 2026).
     */
    public function clientClosed(int $candidateId, int $clientId): bool
    {
        $ns = Stages::id($this->app, Stages::NOT_SUITABLE);
        $ids = array_filter(array_map(fn ($c) => Stages::id($this->app, $c), self::CLOSES_CLIENT), fn ($id) => $id !== $ns);
        $db = $this->app->db;
        if ($ids && $db->col('SELECT 1 FROM applications a JOIN roles r ON r.id = a.role_id
                WHERE a.candidate_id = ? AND r.client_id = ? AND r.is_pool = 0 AND a.stage_id IN (' . implode(',', array_map('intval', $ids)) . ') LIMIT 1', [$candidateId, $clientId])) {
            return true;
        }
        if (!$ns) {
            return false;
        }
        foreach ($db->all('SELECT a.id, a.stage_reason, a.fit_note FROM applications a JOIN roles r ON r.id = a.role_id
                WHERE a.candidate_id = ? AND r.client_id = ? AND r.is_pool = 0 AND a.stage_id = ?', [$candidateId, $clientId, $ns]) as $a) {
            if ($this->byHand($a, (int) $ns)) {
                return true;
            }
        }
        return false;
    }

    /** Did you put this application in its stage yourself, rather than one of Recruit's rules? */
    public function byHand(array $a, int $stageId): bool
    {
        $h = $this->app->db->one('SELECT * FROM stage_history WHERE application_id = ? AND to_stage_id = ? ORDER BY id DESC LIMIT 1', [(int) $a['id'], $stageId]);
        if (!$h) {
            return !self::ruleNote((string) ($a['stage_reason'] ?? ''), (string) ($a['fit_note'] ?? ''));
        }
        if (!empty($h['by_hand'])) {
            return true;
        }
        $since = $this->app->setting('by_hand_since');
        if (array_key_exists('by_hand', $h) && $since !== null && $h['created_at'] >= $since) {
            return false; // marked since update 119: not by hand
        }
        return !self::ruleNote((string) ($h['note'] ?? ''), (string) ($a['fit_note'] ?? ''), (string) ($a['stage_reason'] ?? ''));
    }

    /** Is this a note one of Recruit's own rules writes (older moves, before by-hand marks)? Pure. */
    public static function ruleNote(string ...$notes): bool
    {
        foreach ($notes as $n) {
            $n = trim($n);
            if ($n === '') {
                continue;
            }
            if (preg_match('/^(By Recruit|Screened out|Same as for|Taken forward|Also fits|Backup closed|Back in play|Position filled|Brought back|Kept for future|Moved to|Undone)/i', $n)
                || preg_match('/^\p{Ll}/u', $n) /* the routing rules' reasons start in lower case */) {
                return true;
            }
        }
        return false;
    }

    /** The next backup at this client steps up, when nothing is in play there. Returns the title, or null. */
    public function promoteNext(int $candidateId, int $clientId, int $userId, string $why): ?string
    {
        $before = $this->app->db->col("SELECT COUNT(*) FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
            WHERE a.candidate_id = ? AND r.client_id = ? AND r.is_pool = 0 AND r.status = 'open' AND s.kind = 'active'", [$candidateId, $clientId]);
        if ((int) $before > 0) {
            return null;
        }
        $msgs = $this->settle($candidateId, $userId);
        foreach ($msgs as $m) {
            if (str_contains($m, 'back in play')) {
                return strstr($m, ':', true) ?: null;
            }
        }
        return null;
    }

    private function toBackup(array $a, string $bestTitle, string $why, int $backup, int $userId): void
    {
        $note = mb_substr("Also fits: $bestTitle is the better fit ($why)", 0, 255);
        $this->move($a, $backup, $note, $userId);
        (new AutoChanges($this->app))->record('best_fit', ($a['full_name'] ?? 'Candidate') . ': ' . $a['title'] . ' is a backup; ' . $bestTitle . " is the better fit ($why).",
            ['application_id' => (int) $a['app_id'], 'stage_id' => (int) $a['stage_id']], (int) $a['role_id'], (int) $a['candidate_id']);
    }

    private function promote(array $a, string $why, int $userId): void
    {
        // Back to the stage they were at before they became a backup (else the first stage).
        $prev = (int) $this->app->db->col('SELECT from_stage_id FROM stage_history WHERE application_id = ? AND to_stage_id = ? ORDER BY id DESC LIMIT 1', [$a['app_id'], $a['stage_id']]);
        $to = $prev ?: (int) $this->app->db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        $this->move($a, $to, mb_substr("Back in play: $why", 0, 255), $userId);
        (new AutoChanges($this->app))->record('best_fit', ($a['full_name'] ?? 'Candidate') . ': back in play on ' . $a['title'] . " ($why).",
            ['application_id' => (int) $a['app_id'], 'stage_id' => (int) $a['stage_id']], (int) $a['role_id'], (int) $a['candidate_id']);
    }

    private function move(array $a, int $to, string $note, int $userId): void
    {
        if (!$to) {
            return;
        }
        $row = $this->app->db->one('SELECT * FROM applications WHERE id = ?', [(int) $a['app_id']]);
        if ($row) {
            (new StageMover($this->app))->move($row, $to, $note, $userId, true);
            Audit::log('best_fit_move', 'candidate', (int) $row['candidate_id'], ['application' => (int) $row['id'], 'to' => $to]);
        }
    }

    /**
     * Withdrew = out of the database (15 Dec 2026). Deleted completely (as "Remove my details") once Withdrew has stood
     * 7 days, so a wrong click can be undone. Never someone who joined, or who is still in play on another position.
     * Not suppressed: if they apply again, they come in as new. Returns the number deleted.
     */
    public function removeWithdrawn(int $days = 7): int
    {
        $db = $this->app->db;
        $w = Stages::id($this->app, Stages::WITHDREW);
        if (!$w) {
            return 0;
        }
        $n = 0;
        foreach ($db->all("SELECT DISTINCT a.candidate_id FROM applications a JOIN stage_history h ON h.application_id = a.id AND h.to_stage_id = a.stage_id
                WHERE a.stage_id = ? AND h.created_at < NOW() - INTERVAL ? DAY", [$w, $days]) as $r) {
            $cid = (int) $r['candidate_id'];
            if ($db->col("SELECT 1 FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.candidate_id = ? AND s.kind IN ('active','success') LIMIT 1", [$cid])) {
                continue;
            }
            (new Retention($this->app))->delete($cid, 'withdrew');
            $n++;
        }
        return $n;
    }

    /**
     * Once (15 Dec 2026): people Recruit's own rules closed on a client's open positions (Not suitable or Future
     * requirement) are judged again by today's rules: windows by qualification, the lowest salary they'd accept, the
     * region rule. Those who now pass come back to the first stage, then best fit sorts them. Never anyone you closed
     * yourself, anyone whose CV is a different kind of work, or a client that closed them. Nobody is messaged.
     * Returns [brought back, looked at].
     * @return array{0: int, 1: int}
     */
    public function recheckClient(int $clientId, int $userId, string $rules = 'the rules of 15 Dec 2026 (experience by qualification, lowest salary, region)'): array
    {
        $db = $this->app->db;
        $first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        $closed = array_filter([Stages::id($this->app, Stages::NOT_SUITABLE), Stages::id($this->app, Stages::FUTURE)]);
        if (!$first || !$closed) {
            return [0, 0];
        }
        $fr = new FunctionRouting($this->app);
        $cat = new Categoriser($this->app);
        $back = 0;
        $seen = 0;
        $touched = [];
        foreach ($db->all('SELECT a.*, r.title FROM applications a JOIN roles r ON r.id = a.role_id
                WHERE r.client_id = ? AND r.is_pool = 0 AND r.status = \'open\' AND a.stage_id IN (' . implode(',', array_map('intval', $closed)) . ')
                ORDER BY a.id', [$clientId]) as $a) {
            $seen++;
            $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [(int) $a['candidate_id']]);
            $role = $db->one('SELECT * FROM roles WHERE id = ?', [(int) $a['role_id']]);
            if (!$cand || !$role || !empty($cand['red_listed_at']) || $this->byHand($a, (int) $a['stage_id'])
                || $this->clientClosed((int) $a['candidate_id'], $clientId)
                || $db->col("SELECT 1 FROM suitability_checks WHERE application_id = ? AND verdict = 'no' LIMIT 1", [(int) $a['id']])) {
                continue;
            }
            $c = $cat->current((int) $a['candidate_id']);
            [$res] = $fr->decide($cand, $c, $role);
            if ($res !== 'pipeline' || $fr->screenFail($cand, $c, $role) !== null || !FutureMoves::affordable($cand, $role)) {
                continue;
            }
            $was = (int) $a['stage_id'];
            (new StageMover($this->app))->move($a, $first, 'Brought back: passes ' . $rules, $userId, true);
            $db->run('UPDATE applications SET fit_note = NULL WHERE id = ? AND fit_note LIKE ?', [(int) $a['id'], 'Screened out%']);
            (new AutoChanges($this->app))->record('best_fit', ($cand['full_name'] ?? 'Candidate') . ': brought back on ' . $a['title'] . ' (passes ' . $rules . ').',
                ['application_id' => (int) $a['id'], 'stage_id' => $was], (int) $a['role_id'], (int) $a['candidate_id']);
            $touched[(int) $a['candidate_id']] = true;
            $back++;
        }
        foreach (array_keys($touched) as $cid) {
            $this->settle($cid, $userId);
        }
        Audit::log('rules_recheck', 'client', $clientId, ['back' => $back, 'looked_at' => $seen]);
        return [$back, $seen];
    }

    /** Once, after update 118: everyone sorted. Returns the number of people with a change. */
    public function sortEveryone(int $userId): int
    {
        $n = 0;
        foreach ($this->app->db->all("SELECT a.candidate_id FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
                WHERE r.is_pool = 0 AND r.status = 'open' AND (s.kind = 'active' OR s.code = ?)
                GROUP BY a.candidate_id, r.client_id HAVING COUNT(*) > 1", [Stages::BACKUP]) as $r) {
            if ($this->settle((int) $r['candidate_id'], $userId)) {
                $n++;
            }
        }
        return $n;
    }
}
