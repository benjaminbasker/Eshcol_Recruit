<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Where people go when Recruit's own rules take them off a position (Benjamin, 9 Dec 2026): "Why should it wait for my
 * action?" Onto another open position that suits them (same field, place, experience, and within its salary and
 * notice), else to Future requirement with the reason. Not suitable is kept for his own decisions, the client's and
 * the red list. Also: when every opening on a position is filled, everyone else on it moves the same way. No message
 * goes to anyone ("No message", 9 Dec 2026).
 */
final class FutureMoves
{
    public const FILLED_NOTE = 'Position filled';

    public function __construct(private readonly App $app)
    {
    }

    /** The stage for people Recruit's rules take off a position: Future requirement, else Not suitable if it is missing. */
    public static function stage(App $app): int
    {
        return (int) (Stages::id($app, Stages::FUTURE) ?? Stages::id($app, Stages::NOT_SUITABLE)
            ?? $app->db->col("SELECT id FROM stages WHERE kind = 'hold' AND is_active = 1 ORDER BY sort LIMIT 1") ?? 0);
    }

    /**
     * Takes application $a off its position: first onto other open positions that suit them, then this one to Future
     * requirement with $reason. Returns the titles of the positions they were put on.
     * @return list<string>
     */
    public function takeOff(array $a, string $reason, int $userId, bool $byOwner = true, bool $closeOut = true): array
    {
        $to = self::stage($this->app);
        if (!$to) {
            return [];
        }
        $moved = $this->elsewhere((int) $a['candidate_id'], (int) $a['role_id'], $reason, $userId);
        $note = mb_substr($reason . ($moved ? '. Put on ' . implode(', ', $moved) . ' instead' : ''), 0, 255);
        (new StageMover($this->app))->move($a, $to, $note, $userId, $byOwner);
        // The next backup at this client steps up (15 Dec 2026), and the new positions are sorted by best fit.
        $clientId = (int) $this->app->db->col('SELECT client_id FROM roles WHERE id = ?', [(int) $a['role_id']]);
        $bf = new BestFit($this->app);
        if ($up = $bf->promoteNext((int) $a['candidate_id'], $clientId, $userId, $reason)) {
            $moved[] = $up;
        }
        $bf->settle((int) $a['candidate_id'], $userId);
        // Plan 2.1 (11 Dec 2026): not put anywhere else, so a kind close-out email goes in 3 days unless he brings them back.
        if (!$moved && $closeOut && !empty($a['id']) && Stages::id($this->app, Stages::FUTURE) === $to) {
            (new CloseOuts($this->app))->plan($a);
        }
        return $moved;
    }

    /**
     * Puts the candidate on every other OPEN position that suits them, as the routing rules decide (field, place,
     * experience, positions that take CVs sent for others), and whose salary and notice they are within. Nobody is
     * emailed; the new position screens them as usual. Never for someone red-listed, unreliable or turned down by
     * that client. Returns the titles.
     * @return list<string>
     */
    public function elsewhere(int $candidateId, int $fromRoleId, string $reason, int $userId, ?int $notClientId = null): array
    {
        $db = $this->app->db;
        $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$cand || !empty($cand['red_listed_at']) || !empty($cand['unreliable_at']) || $this->app->setting('routing_enabled', '1') !== '1') {
            return [];
        }
        $cat = (new Categoriser($this->app))->current($candidateId);
        if (!$cat) {
            return [];
        }
        $from = (string) ($db->col('SELECT title FROM roles WHERE id = ?', [$fromRoleId]) ?: 'another position');
        $importer = new CandidateImporter($this->app);
        $out = [];
        foreach ((new FunctionRouting($this->app))->plan($cand, $cat) as $p) {
            $r = $p['role'];
            if ($p['on_role'] || $p['result'] !== 'pipeline' || (int) $r['id'] === $fromRoleId || !self::affordable($cand, $r)
                || ($notClientId !== null && (int) $r['client_id'] === $notClientId)) {
                continue;
            }
            if ($importer->attach($candidateId, (int) $r['id'], $userId, 'routed')) {
                $db->run('UPDATE applications SET fit_note = ? WHERE candidate_id = ? AND role_id = ?',
                    [mb_substr("Moved from $from ($reason)" . ($p['why'] !== '' ? '; ' . $p['why'] : ''), 0, 255), $candidateId, $r['id']]);
                $out[] = (string) $r['title'];
            }
        }
        if ($out) {
            Audit::log('cv_routed', 'candidate', $candidateId, ['from' => $fromRoleId, 'to' => $out, 'by' => 'taken off']);
        }
        return $out;
    }

    /** Within the position's salary and notice (a red salary or notice line there would only take them off again). Pure. */
    public static function affordable(array $cand, array $role): bool
    {
        $budget = (float) ($role['ctc_max_lpa'] ?? 0);
        if ($budget > 0) {
            // The lowest they would take, else what they hope for (either may be given alone); a monthly-looking
            // figure or a typing slip is not held against them.
            $num = fn ($v) => $v === null || $v === '' || (float) $v <= 0 ? null : (float) $v;
            $pay = $num($cand['ctc_min_lpa'] ?? null) ?? $num($cand['ctc_expected_lpa'] ?? null);
            if ($pay !== null && $pay <= Questionnaires::SALARY_MAX_LPA && !ScreeningRules::looksMonthly($pay, $budget, $num($cand['ctc_current_lpa'] ?? null))
                && !ScreeningRules::withinLeeway($pay, $budget)) {
                return false;
            }
        }
        if (!empty($role['notice_max_days']) && isset($cand['notice_days']) && $cand['notice_days'] !== null && $cand['notice_days'] !== ''
            && ScreeningChecklist::noticeLine($cand, (int) $role['notice_max_days'])['state'] === ScreeningChecklist::MISS) {
            return false;
        }
        return true;
    }

    /**
     * Every opening on the position is filled: everyone else still on it (any active stage before Offer made) is taken
     * off the same way, to another open position that suits them or to Future requirement. Returns how many moved.
     */
    public function positionFilled(int $roleId, int $userId): int
    {
        $db = $this->app->db;
        $offer = $db->one('SELECT id, sort FROM stages WHERE id = ?', [(int) (Stages::id($this->app, Stages::OFFER) ?? 0)]);
        $n = 0;
        foreach ($db->all("SELECT a.* FROM applications a JOIN stages s ON s.id = a.stage_id JOIN roles r ON r.id = a.role_id
                WHERE a.role_id = ? AND r.is_pool = 0 AND ((s.kind = 'active'" . ($offer ? ' AND s.sort < ' . (int) $offer['sort'] : '') . ") OR s.code = '" . Stages::BACKUP . "') ORDER BY a.id", [$roleId]) as $a) {
            $this->takeOff($a, self::FILLED_NOTE . ' on ' . date('j M Y'), $userId, true, false); // no close-out (9 Dec: no message)
            $n++;
        }
        if ($n) {
            Audit::log('position_filled_moves', 'role', $roleId, ['moved' => $n]);
        }
        return $n;
    }

    /**
     * Once after the update (9 Dec 2026): positions already filled (every opening Joined, no longer open), so the
     * people left on them move too. Returns a line for Scheduled jobs.
     */
    public function filledBefore(): string
    {
        $db = $this->app->db;
        $uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        $roles = $n = 0;
        foreach ($db->all("SELECT r.id, r.positions, (SELECT COUNT(*) FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.role_id = r.id AND s.kind = 'success') AS joined
                FROM roles r WHERE r.is_pool = 0 AND r.status NOT IN ('open','on_hold','draft')") as $r) {
            if ((int) $r['joined'] >= max(1, (int) $r['positions'])) {
                $m = $this->positionFilled((int) $r['id'], $uid);
                $roles += $m ? 1 : 0;
                $n += $m;
            }
        }
        return $n ? "$n people on $roles filled positions moved on" : '';
    }
}
