<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Completed applications decided by Recruit (5 Dec 2026, Benjamin: "Applications to review 200? Why should I review
 * these?"). Audit item B1, approved the same day.
 *  - Nothing flagged and the screening checklist all green: approved, moved on from the first stage (e.g. to Screening).
 *  - A hard rule failed: Not suitable, with the reason written. The hard rules are the checklist's salary line (lowest
 *    acceptable more than 20% over the budget), notice line (longer than the position allows), "not able to work there",
 *    or two or more misses on the checklist (the checklist screening model's own rule).
 *  - Anything else ("points to check", one miss, Claude has not read the CV yet) stays for you.
 * Never decided here: someone with another live application at the same client (which position is your call), or
 * someone not in the first stage. Every decision is tagged "By Recruit" in the stage history and listed on Reports;
 * the stage can be changed back on their page as usual. Nobody is messaged by these moves.
 */
final class AutoReview
{
    public const TAG = 'By Recruit';

    public function __construct(private readonly App $app)
    {
    }

    /** The scheduled job: every completed application waiting for review. Returns a line for Scheduled jobs. */
    public function run(int $max = 300): string
    {
        $q = new Questionnaires($this->app);
        $n = ['approved' => 0, 'unsuitable' => 0, 'details' => 0, 'left' => 0];
        foreach ($q->pendingReviews($max) as $r) {
            if (!$r['application_id']) {
                // Details given with no position: nothing to decide; they are on file for the database search.
                $q->markReviewed(null, (int) $r['candidate_id'], null);
                $n['details']++;
                continue;
            }
            $d = $this->decide((int) $r['application_id'], json_decode((string) $r['flags'], true) ?: []);
            $d === null ? $n['left']++ : $n[$d]++;
        }
        $done = $n['approved'] + $n['unsuitable'] + $n['details'];
        return $done || $n['left'] ? "{$n['approved']} approved, {$n['unsuitable']} to Future requirement or another position, {$n['details']} details on file; {$n['left']} left for you" : '';
    }

    /**
     * Decides one application, or leaves it (null). Returns 'approved' or 'unsuitable' when it acted.
     * @param list<string> $flags the points the details form raised
     */
    public function decide(int $applicationId, array $flags): ?string
    {
        $db = $this->app->db;
        $a = $db->one('SELECT a.*, r.client_id, r.is_pool, r.status AS role_status FROM applications a JOIN roles r ON r.id = a.role_id WHERE a.id = ?', [$applicationId]);
        $first = $db->one("SELECT id, sort FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        if (!$a || $a['is_pool'] || !$first || (int) $a['stage_id'] !== (int) $first['id']) {
            return null;
        }
        if ($a['role_status'] === 'draft') {
            return null; // held for a draft position (6 Dec 2026): left as it is until the position opens
        }
        $other = (int) $db->col("SELECT COUNT(*) FROM applications x JOIN roles r ON r.id = x.role_id JOIN stages s ON s.id = x.stage_id
            WHERE x.candidate_id = ? AND x.id <> ? AND r.client_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') AND s.kind = 'active'",
            [$a['candidate_id'], $applicationId, $a['client_id']]);
        if ($other) {
            return null; // two positions at one client: which one is your call
        }
        $ck = (new ScreeningChecklist($this->app))->forApplication($applicationId);
        if (!$ck) {
            return null;
        }
        $by = [];
        foreach ($ck['lines'] as $l) {
            $by[$l['key']] = $l;
        }
        $hard = [];
        foreach ($flags as $f) {
            if (str_starts_with((string) $f, 'Not able to work in')) {
                $hard[] = (string) $f;
            }
        }
        foreach (['salary', 'notice'] as $k) {
            if (($by[$k]['state'] ?? null) === ScreeningChecklist::MISS) {
                $hard[] = $by[$k]['label'] . ': ' . $by[$k]['text'];
            }
        }
        if (!$hard && $ck['misses'] >= 2) {
            foreach ($ck['lines'] as $l) {
                if ($l['state'] === ScreeningChecklist::MISS) {
                    $hard[] = $l['label'] . ': ' . $l['text'];
                }
            }
        }
        $uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        $mover = new StageMover($this->app);
        if ($hard) {
            // Not this position: onto another open one that suits them, else Future requirement (9 Dec 2026). Not
            // suitable is kept for his own decisions.
            if (!FutureMoves::stage($this->app)) {
                return null;
            }
            (new FutureMoves($this->app))->takeOff($a, self::TAG . ': ' . implode('; ', array_unique($hard)), $uid);
            (new Questionnaires($this->app))->markReviewed($applicationId, (int) $a['candidate_id'], null);
            Audit::log('auto_review', 'candidate', (int) $a['candidate_id'], ['application' => $applicationId, 'decision' => 'unsuitable']);
            return 'unsuitable';
        }
        $workKnown = isset($by['work']) && $by['work']['state'] !== ScreeningChecklist::UNKNOWN;
        if ($flags || $ck['misses'] > 0 || $ck['checks'] > 0 || !$workKnown) {
            return null; // points to check, or Claude has not read the CV yet: you, or a later run
        }
        foreach ($ck['lines'] as $l) {
            if ($l['state'] === ScreeningChecklist::UNKNOWN && in_array($l['key'], ['place', 'salary', 'notice'], true)) {
                return null; // something the decision needs is not known
            }
        }
        $to = (int) ($db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 AND sort > ? ORDER BY sort LIMIT 1", [$first['sort']]) ?: 0);
        if (!$to) {
            return null;
        }
        $mover->move($a, $to, self::TAG . ': details complete, nothing flagged, screening checklist all green', $uid, true);
        (new Questionnaires($this->app))->markReviewed($applicationId, (int) $a['candidate_id'], null);
        Audit::log('auto_review', 'candidate', (int) $a['candidate_id'], ['application' => $applicationId, 'decision' => 'approved']);
        return 'approved';
    }

    /**
     * Screening vs you (5 Dec 2026): Recruit's decisions in the period that were later changed by hand, i.e. one it
     * approved that was then turned down, or one it turned down that was brought back. The measure of whether the rules
     * can be trusted. Returns [decided, changed rows].
     * @return array{0:int, 1:list<array>}
     */
    public function reversals(string $from, string $to): array
    {
        $db = $this->app->db;
        $decided = $this->recent($from, $to, 2000);
        $out = [];
        foreach ($decided as $d) {
            $approved = str_contains((string) $d['note'], 'nothing flagged');
            $later = $db->one("SELECT h.created_at, h.note, s.kind, s.name AS stage, u.name AS by_name FROM stage_history h JOIN stages s ON s.id = h.to_stage_id
                LEFT JOIN users u ON u.id = h.user_id
                WHERE h.application_id = ? AND h.created_at >= ? AND (h.note IS NULL OR h.note NOT LIKE ?)
                  AND " . ($approved ? "s.kind = 'fail'" : "s.kind = 'active'") . " ORDER BY h.id LIMIT 1",
                [$d['application_id'], $d['created_at'], self::TAG . ':%']);
            if ($later) {
                $out[] = $d + ['recruit' => $approved ? 'approved' : mb_strtolower((string) $d['stage']), 'now' => $later['stage'], 'changed_at' => $later['created_at'],
                    'changed_note' => (string) $later['note'], 'by' => (string) $later['by_name']];
            }
        }
        return [count($decided), $out];
    }

    /**
     * Everyone Recruit turned down for salary who is still Not suitable or Future requirement (test report S1, 9 Dec 2026), with the figures
     * they gave. Those whose figure looks like a monthly one typed as lakhs come first: bring them back from their page.
     * @return list<array>
     */
    public function salaryRejections(int $limit = 200): array
    {
        $rows = $this->app->db->all("SELECT h.created_at, h.note, a.id AS application_id, a.candidate_id, c.full_name, c.ctc_current_lpa, c.ctc_expected_lpa,
                c.ctc_min_lpa, r.title, r.ctc_max_lpa
            FROM stage_history h JOIN applications a ON a.id = h.application_id AND a.stage_id = h.to_stage_id
            JOIN stages s ON s.id = a.stage_id AND s.kind IN ('fail', 'hold')
            JOIN candidates c ON c.id = a.candidate_id JOIN roles r ON r.id = a.role_id
            WHERE h.note LIKE ? AND h.note LIKE ?
            ORDER BY h.id DESC LIMIT " . (int) $limit, [self::TAG . ':%', '%salary:%'] /* "Expected salary:" before 15 Dec 2026, "Lowest salary:" since */);
        foreach ($rows as &$x) {
            $num = fn ($v) => $v === null || $v === '' ? null : (float) $v;
            $budget = $num($x['ctc_max_lpa']);
            $x['looks_monthly'] = ScreeningRules::looksMonthly($num($x['ctc_expected_lpa']), $budget, $num($x['ctc_current_lpa']))
                || ScreeningRules::looksMonthly($num($x['ctc_min_lpa']), $budget, $num($x['ctc_current_lpa']));
        }
        unset($x);
        usort($rows, fn ($a, $b) => [$b['looks_monthly'], $b['created_at']] <=> [$a['looks_monthly'], $a['created_at']]);
        return $rows;
    }

    /** Decisions Recruit made between two dates, newest first, for Reports. */
    public function recent(string $from, string $to, int $limit = 300): array
    {
        return $this->app->db->all("SELECT h.created_at, h.note, a.id AS application_id, a.candidate_id, c.full_name, r.title, s.name AS stage
            FROM stage_history h JOIN applications a ON a.id = h.application_id JOIN candidates c ON c.id = a.candidate_id
            JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = h.to_stage_id
            WHERE h.note LIKE ? AND h.created_at >= ? AND h.created_at < ? + INTERVAL 1 DAY
            ORDER BY h.id DESC LIMIT " . (int) $limit, [self::TAG . ':%', $from, $to]);
    }
}
