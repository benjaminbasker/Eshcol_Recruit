<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Recommended by Recruit (31 Dec 2026, Benjamin: "create a stage Recommended by Recruit so that I can review those and
 * push to shortlisted and then to the client"). Before that, a panel of picks in the Shortlisted tab (audit C2, 5 Dec).
 *
 * For each open position Recruit keeps its best people in the stage "Recommended by Recruit": details complete, Claude
 * has read the CV against the position, nothing missing on the checklist; fewest points to check first, then score.
 * You choose Shortlist or Not this one; the next best then steps up. Nobody is messaged and nothing goes to the
 * client from here. "Not this one" (or moving them back yourself) is remembered: they are not recommended there again.
 */
final class RecruitShortlist
{
    /** The checklist points that must be known before Recruit recommends anyone ("details complete"). */
    public const MUST_KNOW = ['work', 'place', 'salary', 'notice'];

    public function __construct(private readonly App $app)
    {
    }

    /** How many to offer: three per opening, at least 3, at most 10. */
    public static function size(array $role): int
    {
        return max(3, min(10, 3 * max(1, (int) ($role['positions'] ?? 1))));
    }

    /**
     * The people in Recommended by Recruit on a position, best first, with why and what to check.
     * @return list<array{application_id:int, candidate_id:int, full_name:string, score:int, checks:int, why:string, to_check:list<string>}>
     */
    public function picks(int $roleId): array
    {
        return self::$memo[$roleId] ??= $this->compute($roleId);
    }

    /** @var array<int, array> picks per position, once per request (the position page and My day both ask). */
    private static array $memo = [];

    public static function forget(): void
    {
        self::$memo = [];
    }

    private function compute(int $roleId): array
    {
        $stage = Stages::id($this->app, Stages::RECOMMENDED);
        if (!$stage || !$this->app->db->col("SELECT 1 FROM roles WHERE id = ? AND is_pool = 0 AND status = 'open'", [$roleId])) {
            return [];
        }
        $out = [];
        foreach ($this->app->db->all('SELECT a.id, a.candidate_id, COALESCE(a.override_score, a.score) AS eff, c.full_name
                FROM applications a JOIN candidates c ON c.id = a.candidate_id WHERE a.role_id = ? AND a.stage_id = ?', [$roleId, $stage]) as $r) {
            $out[] = $this->card($r, (new ScreeningChecklist($this->app))->forApplication((int) $r['id']) ?? ['lines' => [], 'misses' => 0]);
        }
        return self::rank($out);
    }

    /** One person as shown: what they meet, and what to check (a miss, if you put them there yourself, comes first). */
    private function card(array $r, array $checklist): array
    {
        $ok = $check = $miss = [];
        foreach ($checklist['lines'] as $l) {
            match ($l['state']) {
                ScreeningChecklist::OK => $ok[] = $l['label'],
                ScreeningChecklist::MISS => $miss[] = $l['label'] . ': ' . $l['text'],
                default => $check[] = $l['label'] . ': ' . $l['text'],
            };
        }
        foreach ($this->flags((int) $r['id']) as $f) {
            if (!preg_match('/^(Notice |Won\'t accept|Expects )/', $f)) { // salary and notice have their own lines
                $check[] = 'They said: ' . $f . '.';
            }
        }
        $check = array_merge($miss, $check);
        return ['application_id' => (int) $r['id'], 'candidate_id' => (int) $r['candidate_id'], 'full_name' => (string) $r['full_name'],
            'score' => (int) $r['eff'], 'checks' => count($check), 'why' => 'Meets ' . count($ok) . ' of ' . count($checklist['lines']) . ($ok ? ': ' . implode(', ', $ok) : ''),
            'to_check' => $check];
    }

    /** The points their answers to the details request raised. @return list<string> */
    private function flags(int $applicationId): array
    {
        $j = $this->app->db->col("SELECT flags FROM questionnaires WHERE application_id = ? AND status = 'answered' ORDER BY id DESC LIMIT 1", [$applicationId]);
        return array_values(array_filter(array_map('strval', json_decode((string) $j, true) ?: [])));
    }

    /** Fewest points to check first, then the higher score. Pure. */
    private static function rank(array $cards): array
    {
        usort($cards, fn ($x, $y) => [$x['checks'], -$x['score'], $x['application_id']] <=> [$y['checks'], -$y['score'], $y['application_id']]);
        return $cards;
    }

    /** Good enough to recommend: nothing missing, and salary, notice, place and the kind of work all known. Pure. */
    public static function ready(?array $checklist): bool
    {
        if (!$checklist || $checklist['misses'] > 0) {
            return false;
        }
        foreach ($checklist['lines'] as $l) {
            if ($l['state'] === ScreeningChecklist::UNKNOWN && in_array($l['key'], self::MUST_KNOW, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Who could step up on a position, best first: from Under Eshcol review, and from the first stage once they have
     * answered the details request. Left out: already sent to the client, turned down by it, taken forward on another
     * of its positions, or sent back from here by you.
     */
    public function eligible(array $role): array
    {
        $db = $this->app->db;
        $rec = (int) Stages::id($this->app, Stages::RECOMMENDED);
        $review = (int) Stages::id($this->app, Stages::REVIEW);
        $first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        $out = [];
        foreach ($db->all("SELECT a.id, a.candidate_id, COALESCE(a.override_score, a.score) AS eff, c.full_name
                FROM applications a JOIN candidates c ON c.id = a.candidate_id
                WHERE a.role_id = ? AND (a.stage_id = ? OR (a.stage_id = ?
                      AND EXISTS (SELECT 1 FROM questionnaires q WHERE q.application_id = a.id AND q.status = 'answered')))
                  AND " . Contact::putForwardSql('c') . "
                  AND " . ClientRejections::notRejectedSql($this->app, 'c', (string) (int) $role['client_id']) . "
                  AND NOT EXISTS (SELECT 1 FROM shortlist_items i WHERE i.application_id = a.id)
                  AND NOT EXISTS (SELECT 1 FROM stage_history h WHERE h.application_id = a.id AND h.from_stage_id = ? AND h.by_hand = 1)
                  AND NOT EXISTS (SELECT 1 FROM applications x JOIN roles xr ON xr.id = x.role_id JOIN stages xs ON xs.id = x.stage_id
                      WHERE x.candidate_id = a.candidate_id AND x.id <> a.id AND xr.client_id = ? AND xr.is_pool = 0 AND xr.status IN ('open','on_hold') AND xs.kind = 'active')
                ORDER BY eff DESC LIMIT 120", [(int) $role['id'], $review, $first, $rec, (int) $role['client_id']]) as $r) {
            $c = (new ScreeningChecklist($this->app))->forApplication((int) $r['id']);
            $cannot = array_filter($this->flags((int) $r['id']), fn ($f) => str_starts_with($f, 'Not able to work in'));
            if (self::ready($c) && !$cannot) {
                $out[] = $this->card($r, $c);
            }
        }
        return self::rank($out);
    }

    /**
     * Keeps one position's Recommended by Recruit up to date: anyone Recruit put there who no longer qualifies goes back
     * to Under Eshcol review; free places are filled with the next best. Someone you put there yourself stays.
     * Returns [added, taken back].
     * @return array{0:int, 1:int}
     */
    public function fill(int $roleId): array
    {
        $db = $this->app->db;
        $rec = Stages::id($this->app, Stages::RECOMMENDED);
        $review = Stages::id($this->app, Stages::REVIEW);
        $role = $db->one("SELECT * FROM roles WHERE id = ? AND is_pool = 0 AND status = 'open'", [$roleId]);
        if (!$rec || !$review || !$role || !$db->col('SELECT is_active FROM stages WHERE id = ?', [$rec])) {
            return [0, 0];
        }
        $uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        $mover = new StageMover($this->app);
        $back = 0;
        $here = 0;
        foreach ($db->all('SELECT a.*, (SELECT h.by_hand FROM stage_history h WHERE h.application_id = a.id AND h.to_stage_id = a.stage_id ORDER BY h.id DESC LIMIT 1) AS placed_by_hand,
                (' . Contact::putForwardSql('c') . ' AND ' . ClientRejections::notRejectedSql($this->app, 'c', (string) (int) $role['client_id']) . ') AS can_go
                FROM applications a JOIN candidates c ON c.id = a.candidate_id WHERE a.role_id = ? AND a.stage_id = ?', [$roleId, $rec]) as $a) {
            $ck = (new ScreeningChecklist($this->app))->forApplication((int) $a['id']);
            if (!empty($a['placed_by_hand']) || ($a['can_go'] && self::ready($ck))) {
                $here++;
                continue;
            }
            $miss = array_values(array_filter($ck['lines'] ?? [], fn ($l) => $l['state'] === ScreeningChecklist::MISS));
            $why = $miss ? $miss[0]['label'] . ': ' . $miss[0]['text'] : ($a['can_go'] ? 'something needed is no longer known' : 'cannot be put forward now');
            $mover->move($a, $review, mb_substr('No longer recommended: ' . $why, 0, 255), $uid, true);
            $back++;
        }
        $added = 0;
        $free = self::size($role) - $here;
        foreach ($free > 0 ? array_slice($this->eligible($role), 0, $free) : [] as $p) {
            $a = $db->one('SELECT * FROM applications WHERE id = ?', [$p['application_id']]);
            $mover->move($a, $rec, mb_substr('Recommended by Recruit. ' . $p['why'], 0, 255), $uid, true);
            (new Questionnaires($this->app))->markReviewed((int) $a['id'], (int) $a['candidate_id'], null);
            $added++;
        }
        if ($added || $back) {
            self::forget();
            Audit::log('recommended', 'role', $roleId, ['added' => $added, 'back' => $back]);
        }
        return [$added, $back];
    }

    /** The scheduled job: every open position. Returns a line for Scheduled jobs. */
    public function run(): string
    {
        $n = [0, 0];
        foreach ($this->app->db->all("SELECT id FROM roles WHERE status = 'open' AND is_pool = 0 ORDER BY id") as $r) {
            [$in, $out] = $this->fill((int) $r['id']);
            $n[0] += $in;
            $n[1] += $out;
        }
        return $n[0] || $n[1] ? "{$n[0]} recommended to you" . ($n[1] ? ", {$n[1]} back to Under Eshcol review" : '') : '';
    }

    /**
     * Your answer on one person: Shortlist, or Not this one (back to Under Eshcol review, not recommended there again).
     * The next best then steps up. Returns the message to show, or null when they are no longer in this stage.
     */
    public function answer(int $roleId, int $appId, bool $yes, int $userId, bool $byOwner): ?string
    {
        $db = $this->app->db;
        $a = $db->one('SELECT a.*, c.full_name FROM applications a JOIN candidates c ON c.id = a.candidate_id WHERE a.id = ? AND a.role_id = ?', [$appId, $roleId]);
        $to = Stages::id($this->app, $yes ? Stages::SHORTLISTED : Stages::REVIEW);
        if (!$a || !$to || !Stages::is($this->app, (int) $a['stage_id'], Stages::RECOMMENDED)) {
            return null;
        }
        $mover = new StageMover($this->app);
        $note = $yes ? "From Recruit's recommendations" : 'Not this one, from Recruit\'s recommendations';
        $mover->move($a, $to, $note, $userId, $byOwner);
        $db->run('UPDATE stage_history SET by_hand = 1 WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$appId]);
        if ($yes) {
            $mover->mirror($a, $to, $note, $userId, $byOwner);
        }
        self::forget();
        [$added] = $this->fill($roleId);
        return $a['full_name'] . ($yes ? ' moved to Shortlisted. Send them to the client from the Shortlisted tab when you are ready.' : ' moved back to Under Eshcol review.')
            . ($added ? ' The next best has stepped up.' : '');
    }

    /**
     * Open positions with people waiting for your answer, for My day: [role id, title, client, count]. $scope limits to
     * the user's own positions the same way as the rest of My day.
     */
    public function waiting(string $scope = '1=1'): array
    {
        $out = [];
        foreach ($this->app->db->all("SELECT r.id, r.title, cl.name AS client, COUNT(*) AS n FROM applications a JOIN roles r ON r.id = a.role_id JOIN clients cl ON cl.id = r.client_id
                WHERE r.status = 'open' AND r.is_pool = 0 AND a.stage_id = ? AND $scope GROUP BY r.id, r.title, cl.name ORDER BY r.id", [(int) (Stages::id($this->app, Stages::RECOMMENDED) ?? 0)]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'client' => (string) $r['client'], 'count' => (int) $r['n']];
        }
        return $out;
    }
}
