<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * The screening checklist for one candidate on one position (4 Dec 2026, after Apna's "AI Matching" panel):
 * each point the position asks for, in green (meets it), amber (check it), red (misses it) or grey (not known),
 * with a few words on why. It is built from what Recruit already knows, so it costs nothing:
 *  - same kind of work (Claude's whole-CV read), where they live, the qualification rule, experience,
 *    expected salary against the budget, notice against the joining time, and the requirements from Claude's assessment.
 * Your thumbs up / down on a checklist is kept (screening_feedback): where the screening is wrong, and the pilot's labels.
 */
final class ScreeningChecklist
{
    public const OK = 'ok';
    public const CHECK = 'check';
    public const MISS = 'miss';
    public const UNKNOWN = 'unknown';

    public function __construct(private readonly App $app)
    {
    }

    /**
     * The checklist for an application: [lines, misses, verdict text]. Lines are [key, label, state, text].
     * @return array{lines: list<array{key: string, label: string, state: string, text: string}>, misses: int, checks: int}
     */
    public function forApplication(int $applicationId): ?array
    {
        $db = $this->app->db;
        $a = $db->one('SELECT * FROM applications WHERE id = ?', [$applicationId]);
        $role = $a ? $db->one('SELECT * FROM roles WHERE id = ? AND is_pool = 0', [$a['role_id']]) : null;
        $cand = $a ? $db->one('SELECT * FROM candidates WHERE id = ?', [$a['candidate_id']]) : null;
        if (!$a || !$role || !$cand) {
            return null;
        }
        $fr = new FunctionRouting($this->app);
        $cat = (new Categoriser($this->app))->current((int) $cand['id']);
        $lines = [];

        // 1. Same kind of work: Claude's read of the whole CV against the whole job description.
        $sc = $db->one("SELECT verdict, reason FROM suitability_checks WHERE application_id = ? AND status = 'done'", [$applicationId]);
        $lines[] = $sc && $sc['verdict']
            ? self::line('work', 'Kind of work', ['yes' => self::OK, 'maybe' => self::CHECK, 'no' => self::MISS][$sc['verdict']], (string) $sc['reason'])
            : self::line('work', 'Kind of work', self::UNKNOWN, 'Claude has not read this CV against the position yet.');

        // 2. Where they live.
        $lines[] = $this->placeLine($fr, $cand, $cat, $role);

        // 3. The qualification rule (branch, or B.Com), when the position has one.
        if ($q = $this->qualLine($cand, $role)) {
            $lines[] = $q;
        }

        // 4. Experience against the band (and the allowance either side).
        $lines[] = self::experienceLine($cand, $role);

        // 5. Salary and 6. notice, when both sides are known.
        if (($role['ctc_max_lpa'] ?? null) !== null && $role['ctc_max_lpa'] !== '' && (float) $role['ctc_max_lpa'] > 0) {
            $lines[] = self::salaryLine($cand, (float) $role['ctc_max_lpa']);
        }
        if (($role['notice_max_days'] ?? null) !== null && $role['notice_max_days'] !== '') {
            $lines[] = self::noticeLine($cand, (int) $role['notice_max_days']);
        }

        // 7. The requirements, from Claude's assessment.
        if ($r = $this->requirementsLine($applicationId, $role)) {
            $lines[] = $r;
        }
        $states = array_count_values(array_column($lines, 'state'));
        return ['lines' => $lines, 'misses' => (int) ($states[self::MISS] ?? 0), 'checks' => (int) ($states[self::CHECK] ?? 0)];
    }

    /**
     * A point as a short chip text for lists (position page, 15 Dec 2026): "3 years", "Lowest 3 LPA", "Notice 15 days".
     * The full sentence goes in the chip's tooltip. Pure.
     */
    public static function short(array $line): string
    {
        if ($line['key'] === 'work') {
            return ['ok' => 'Same kind of work', 'check' => 'Related work: check', 'miss' => 'Different kind of work', 'unknown' => 'Kind of work: not read yet'][$line['state']] ?? 'Kind of work';
        }
        // The part before the first ";" (never split on "." : "B.E. Mechanical"), without the closing full stop.
        $t = str_replace([' from the office', ' (area not known, so no distance)'], ['', ', area not known'], rtrim(trim(explode(';', (string) $line['text'])[0]), '.'));
        if (mb_strlen($t) > 58) {
            $t = rtrim(mb_substr($t, 0, 56)) . '…';
        }
        $prefix = ['salary' => 'Lowest ', 'notice' => 'Notice ', 'reqs' => 'Must-haves: '][$line['key']] ?? '';
        if ($line['key'] === 'notice' && !preg_match('/\d/', $t) && !str_starts_with($t, 'Not known')) {
            $prefix = '';
        }
        if (in_array($line['key'], ['exp', 'qual', 'place'], true) && str_starts_with($t, 'Not known')) {
            $prefix = $line['label'] . ': ';
            $t = 'not known';
        }
        return $prefix . ($prefix !== '' && ($line['key'] !== 'salary' || str_starts_with($t, 'Not known')) ? lcfirst($t) : $t);
    }

    /** The row colour for a checklist: 'miss' when anything is missed, else 'check' when anything is to check, else 'ok'. Pure. */
    public static function tone(array $lines): string
    {
        $s = array_column($lines, 'state');
        return in_array(self::MISS, $s, true) ? self::MISS : (in_array(self::CHECK, $s, true) ? self::CHECK : self::OK);
    }

    /** "Meets 5 of 7" and what is left: [headline, "misses notice · check location · not known: lowest salary"]. Pure. */
    public static function verdict(array $lines): array
    {
        $by = [];
        foreach ($lines as $l) {
            $by[$l['state']][] = ['Requirements' => 'must-haves', 'Notice period' => 'notice'][$l['label']] ?? mb_strtolower($l['label']);
        }
        $rest = [];
        if (!empty($by[self::MISS])) { $rest[] = 'misses ' . implode(', ', $by[self::MISS]); }
        if (!empty($by[self::CHECK])) { $rest[] = 'check ' . implode(', ', $by[self::CHECK]); }
        if (!empty($by[self::UNKNOWN])) { $rest[] = 'not known: ' . implode(', ', $by[self::UNKNOWN]); }
        return ['Meets ' . count($by[self::OK] ?? []) . ' of ' . count($lines), $rest ? implode(' · ', $rest) : 'nothing to check'];
    }

    private static function line(string $key, string $label, string $state, string $text): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'text' => trim($text)];
    }

    private function placeLine(FunctionRouting $fr, array $cand, ?array $cat, array $role): array
    {
        $scope = FunctionRouting::scopeOf($role);
        if ($scope === 'remote') {
            return self::line('place', 'Location', self::OK, 'Remote position: anywhere.');
        }
        $km = $fr->kmToOffice($role, $cand);
        $dist = $km !== null ? $fr->distanceToOffice($role, $cand) : null;
        // By road when known (10 Dec 2026). Not when their area was not found: the middle of their town is not where they live (13 Dec 2026).
        // From another town the town's km is still a fair guide; within the same town it is not.
        $townGuess = $dist && !empty($dist['town_only']) && (int) $dist['km'] < 60;
        $kmText = $dist && !$townGuess ? ', ' . Commute::text($dist) . ' from the office' : ($townGuess ? ' (area not known, so no distance)' : '');
        if (Regions::tiersOf($role) !== null) {
            [$tier, $region] = $fr->tierOf($role, $cand);
            if ($tier === null) {
                return self::line('place', 'Location', self::UNKNOWN, 'Where they live is not known.');
            }
            return $tier === 0
                ? self::line('place', 'Location', self::MISS, 'Outside the regions this position takes' . $kmText . '.')
                : self::line('place', 'Location', $tier === 1 ? self::OK : self::CHECK, Regions::label($tier, $region) . $kmText . '.');
        }
        [$where, $city] = $fr->whereFrom($role, $cand, $cat);
        $place = trim((string) $role['location']);
        if ($where === 'unknown') {
            return self::line('place', 'Location', self::UNKNOWN, 'City not known.');
        }
        if ($where === 'yes') {
            return self::line('place', 'Location', self::OK, "Lives in $city" . $kmText . '.');
        }
        if ($where === 'prefers') {
            return self::line('place', 'Location', self::CHECK, "Lives in $city, prefers $place.");
        }
        $near = $km !== null && $km <= FunctionRouting::nearKm($this->app);
        if ($scope === 'open') {
            return self::line('place', 'Location', self::CHECK, "Lives in $city$kmText; would need to move or travel.");
        }
        if ($scope === 'radius' && $km !== null && $km <= FunctionRouting::radiusOf($role)) {
            return self::line('place', 'Location', self::OK, "Lives in $city$kmText.");
        }
        $rule = $scope === 'radius' ? 'within ' . FunctionRouting::radiusOf($role) . ' km' : 'local candidates only';
        return self::line('place', 'Location', $near ? self::CHECK : self::MISS, "Lives in $city$kmText; this position takes $rule" . ($near ? '. Close enough to ask.' : '.'));
    }

    private function qualLine(array $cand, array $role): ?array
    {
        [$bv, $bwhy] = FunctionRouting::branchVerdict($role, $cand);
        if ($bv !== null) {
            return self::line('qual', 'Qualification', ['pass' => self::OK, 'confirm' => self::CHECK, 'fail' => self::MISS][$bv] ?? self::UNKNOWN, ucfirst($bwhy) . '.');
        }
        $crit = array_column($this->app->db->all("SELECT value FROM role_criteria WHERE role_id = ? AND kind = 'qualification'", [$role['id']]), 'value');
        if (QualificationGate::requiresBcom($crit)) {
            [$qv, $qwhy] = QualificationGate::verdict($cand['qualifications'] ?? null);
            return self::line('qual', 'Qualification', ['pass' => self::OK, 'confirm' => self::CHECK, 'fail' => self::MISS][$qv], ucfirst($qwhy) . ($qv === 'fail' ? '; this position asks for B.Com.' : '.'));
        }
        return null;
    }

    /** Pure: tested directly. */
    public static function experienceLine(array $cand, array $role): array
    {
        // Each qualification is measured by its own window (15 Dec 2026): a Diploma on the freshers' position is 3 to 5 years, not 0 to 5.
        $qualText = null;
        if (FunctionRouting::byQual($role)) {
            $level = FunctionRouting::branchVerdict($role, $cand)[2] ?? null;
            $win = FunctionRouting::windowFor($role, $level);
            if (is_array($win) && $level !== null) {
                $role = FunctionRouting::withWindow($role, $level);
                $qualText = (EngineeringBranches::LEVELS[$level] ?? ucfirst($level)) . ' ';
            } elseif ($level === null) {
                $qualText = '';
            }
        }
        $min = $role['exp_min'] !== null && $role['exp_min'] !== '' ? (float) $role['exp_min'] : null;
        $max = $role['exp_max'] !== null && $role['exp_max'] !== '' ? (float) $role['exp_max'] : null;
        $m = exp_now($cand);
        $f = fn (float $v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
        $band = ($min !== null ? $f($min) : '0') . ($max !== null ? ' to ' . $f($max) : '+') . ' years';
        if ($qualText === '') {
            $band = FunctionRouting::windowsText($role);
        } elseif ($qualText !== null) {
            $band = $qualText . $band;
        }
        if ($min === null && $max === null) {
            return self::line('exp', 'Experience', $m === null ? self::UNKNOWN : self::OK, $m === null ? 'Not known.' : $f($m / 12) . ' years.');
        }
        if ($m === null) {
            return self::line('exp', 'Experience', self::UNKNOWN, "Not known; the position asks for $band.");
        }
        $y = $m / 12;
        if (($min === null || $y >= $min) && ($max === null || $y <= $max + ScreeningRules::BAND_TOP_GRACE)) {
            return self::line('exp', 'Experience', self::OK, $f($y) . " years; the position asks for $band.");
        }
        // Over the range but within salary and notice (Benjamin, 4 Dec 2026): for you to decide, not a miss.
        [$keep, $flag] = FunctionRouting::overBand($role, $cand, $y);
        if ($keep) {
            return self::line('exp', 'Experience', self::CHECK, $f($y) . " years; the position asks for $band. Over-experienced: kept for you to decide.");
        }
        // Above the range is never a miss (Benjamin, 7 Dec 2026): salary has its own line. Below the allowance still is.
        if ($max !== null && $y > $max) {
            return self::line('exp', 'Experience', self::CHECK, $f($y) . " years; the position asks for $band. More experience than asked: check salary and fit.");
        }
        return self::line('exp', 'Experience', RoleRouter::inWindow($role, $y) ? self::CHECK : self::MISS,
            $f($y) . " years; the position asks for $band" . (RoleRouter::inWindow($role, $y) ? ', within the allowance.' : '.'));
    }

    /** Pure: tested directly. */
    public static function salaryLine(array $cand, float $budget): array
    {
        // The lowest they would accept, else an expected figure from before 9 Dec 2026 (Benjamin: the lowest is the
        // only salary we ask; 15 Dec 2026: it decides everywhere).
        $exp = $cand['ctc_min_lpa'] ?? null;
        if ($exp === null || $exp === '' || (float) $exp <= 0) {
            $exp = $cand['ctc_expected_lpa'] ?? null;
        }
        if ($exp === null || $exp === '' || (float) $exp <= 0) {
            return self::line('salary', 'Lowest salary', self::UNKNOWN, 'Not known; the budget is up to ' . lpa($budget) . '.');
        }
        // 100 LPA or more is a typing slip ("400" for 4 LPA, 5 Dec 2026): to check, never a reason to turn someone down.
        foreach ([$exp, $cand['ctc_min_lpa'] ?? null] as $v) {
            if ($v !== null && $v !== '' && (float) $v > Questionnaires::SALARY_MAX_LPA) {
                return self::line('salary', 'Lowest salary', self::CHECK, lpa((float) $v) . ' looks like a typing slip (lakhs per annum); ask them. The budget is up to ' . lpa($budget) . '.');
            }
        }
        $e = (float) $exp;
        $min = $cand['ctc_min_lpa'] ?? null;
        // A monthly figure typed as lakhs ("18" for ₹18,000 a month, D1 9 Dec 2026): to ask about, never a miss.
        $cur = isset($cand['ctc_current_lpa']) && $cand['ctc_current_lpa'] !== '' && $cand['ctc_current_lpa'] !== null ? (float) $cand['ctc_current_lpa'] : null;
        foreach ([$e, $min !== null && $min !== '' ? (float) $min : null] as $v) {
            if ($v !== null && ScreeningRules::looksMonthly($v, $budget, $cur)) {
                return self::line('salary', 'Lowest salary', self::CHECK, self::monthlyText($v) . ' The budget is up to ' . lpa($budget) . '.');
            }
        }
        // The lowest they would take counts, with 35% leeway over the budget (Benjamin, 4 Dec 2026; 35% since 31 Dec 2026): above the budget is to check, not a miss.
        $pay = $min !== null && $min !== '' && (float) $min > 0 ? (float) $min : $e;
        $state = $e <= $budget ? self::OK : (ScreeningRules::withinLeeway($pay, $budget) ? self::CHECK : self::MISS);
        return self::line('salary', 'Lowest salary', $state, lpa($e) . ($state === self::CHECK && $min !== null && $min !== '' && (float) $min <= $budget ? ' (would take ' . lpa($min) . ')' : '') . '; the budget is up to ' . lpa($budget) . '.');
    }

    /** "18 L a year looks like a monthly figure (did they mean ₹18,000 a month?); ask them." Pure. */
    public static function monthlyText(float $lpa): string
    {
        $guess = $lpa < 100 ? ' (did they mean ' . ScreeningRules::rupees($lpa * 1000) . ' a month?)' : '';
        return lpa($lpa) . ' a year looks like a monthly figure' . $guess . '; ask them.';
    }

    /** Pure: tested directly. */
    public static function noticeLine(array $cand, int $maxDays): array
    {
        $n = $cand['notice_days'] ?? null;
        if ($n === null || $n === '') {
            return self::line('notice', 'Notice period', self::UNKNOWN, "Not known; the client needs someone within $maxDays days.");
        }
        $n = (int) $n;
        $state = ScreeningRules::noticeState($n, $maxDays);
        return self::line('notice', 'Notice period', $state, ($n === 0 ? 'Can join straight away' : "$n days") . "; the client needs someone within $maxDays days.");
    }

    private function requirementsLine(int $applicationId, array $role = []): ?array
    {
        $f = (new FitAssessor($this->app))->forApplication($applicationId);
        if (!$f || $f['status'] !== 'done' || !$f['requirements']) {
            return null;
        }
        $shown = 0;
        foreach ($f['requirements'] as $i => $r) {
            $v = 'not_mentioned';
            foreach ((array) ($f['result']['requirements'] ?? []) as $x) {
                if ((int) ($x['number'] ?? 0) === $i + 1) {
                    $v = FitAssessor::verdict($x['verdict'] ?? null);
                    // Its matching words are in the CV (7 Dec 2026): shown, as in the score.
                    $v = FitAssessor::withWords($v, !empty($x['words_found']));
                }
            }
            if (in_array($v, ['proven', 'partly'], true)) {
                $shown++;
            }
        }
        $n = count($f['requirements']);
        // No critical knock-out since 7 Dec 2026: requirements are amber at worst, never a miss.
        // "Any one is enough" on the position (15 Dec 2026): one shown meets it, as in the score.
        if (!empty($role['must_any']) && $shown > 0) {
            return self::line('reqs', 'Requirements', self::OK, "$shown of $n shown in the CV; any one is enough.");
        }
        return self::line('reqs', 'Requirements', $shown === $n ? self::OK : self::CHECK, "$shown of $n shown in the CV.");
    }

    // ---------------------------------------------------------------- your thumbs up / down

    /** Saves (or changes) your verdict on a checklist, with the checklist as it was, so later changes don't rewrite it. */
    public function feedback(int $applicationId, int $userId, string $verdict, string $note = ''): void
    {
        if (!in_array($verdict, ['up', 'down'], true)) {
            return;
        }
        $snap = $this->forApplication($applicationId);
        $this->app->db->run('INSERT INTO screening_feedback (application_id, user_id, verdict, note, snapshot, created_at) VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE verdict = VALUES(verdict), note = VALUES(note), snapshot = VALUES(snapshot), updated_at = NOW()',
            [$applicationId, $userId, $verdict, mb_substr(trim($note), 0, 300) ?: null, $snap ? json_encode($snap['lines'], JSON_UNESCAPED_UNICODE) : null]);
    }

    /** Your verdict on this application's checklist, or null. */
    public function feedbackOf(int $applicationId, int $userId): ?array
    {
        try {
            return $this->app->db->one('SELECT verdict, note FROM screening_feedback WHERE application_id = ? AND user_id = ?', [$applicationId, $userId]) ?: null;
        } catch (\Throwable $e) {
            \Eshcol\Ats\App::logError('checklist thumbs', $e);
            return null;
        }
    }

    /**
     * 12 Dec 2026: 👍 / 👎 and a comment on one point of the checklist. $verdict '' keeps the verdict already given (a
     * comment on its own). The point as it read then is kept, so the lesson stays right after the checklist changes.
     * Returns false when the point is not on this application's checklist.
     */
    public function pointFeedback(int $applicationId, int $userId, string $point, string $verdict, ?string $note): bool
    {
        $line = null;
        foreach (($this->forApplication($applicationId)['lines'] ?? []) as $l) {
            if ($l['key'] === $point) {
                $line = $l;
            }
        }
        if (!$line || !in_array($verdict, ['', 'up', 'down'], true)) {
            return false;
        }
        $note = $note === null ? null : (mb_substr(trim($note), 0, 300) ?: '');
        $this->app->db->run('INSERT INTO screening_point_feedback (application_id, user_id, point, verdict, note, state, line_text, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE verdict = COALESCE(VALUES(verdict), verdict), note = IF(? IS NULL, note, NULLIF(VALUES(note), \'\')),
                state = VALUES(state), line_text = VALUES(line_text), updated_at = NOW()',
            [$applicationId, $userId, $point, $verdict ?: null, $note === '' ? null : $note, $line['state'], mb_substr($line['label'] . ': ' . $line['text'], 0, 400), $note]);
        return true;
    }

    /** Your 👍 / 👎 and comment on each point of this application's checklist: point => [verdict, note]. */
    public function pointsOf(int $applicationId, int $userId): array
    {
        try {
            $out = [];
            foreach ($this->app->db->all('SELECT point, verdict, note FROM screening_point_feedback WHERE application_id = ? AND user_id = ?', [$applicationId, $userId]) as $r) {
                $out[$r['point']] = $r;
            }
            return $out;
        } catch (\PDOException) {
            return []; // before update 108
        }
    }

    /** For the Reports page: thumbs up and down in the period, and the latest "down"s with your note. */
    public function feedbackSummary(string $from, string $to): array
    {
        try {
            $db = $this->app->db;
            $n = $db->one("SELECT SUM(verdict = 'up') AS up, SUM(verdict = 'down') AS down FROM screening_feedback WHERE DATE(COALESCE(updated_at, created_at)) BETWEEN ? AND ?", [$from, $to]);
            $down = $db->all("SELECT f.application_id, f.note, a.candidate_id, a.role_id, c.full_name, r.title FROM screening_feedback f
                JOIN applications a ON a.id = f.application_id JOIN candidates c ON c.id = a.candidate_id JOIN roles r ON r.id = a.role_id
                WHERE f.verdict = 'down' AND DATE(COALESCE(f.updated_at, f.created_at)) BETWEEN ? AND ? ORDER BY COALESCE(f.updated_at, f.created_at) DESC LIMIT 20", [$from, $to]);
            $up = (int) ($n['up'] ?? 0);
            $dn = (int) ($n['down'] ?? 0);
            try {
                // 12 Dec 2026: thumbs on single points count too, and the 👎 ones are listed with the point.
                $p = $db->one("SELECT SUM(verdict = 'up') AS up, SUM(verdict = 'down') AS down FROM screening_point_feedback WHERE DATE(COALESCE(updated_at, created_at)) BETWEEN ? AND ?", [$from, $to]);
                $up += (int) ($p['up'] ?? 0);
                $dn += (int) ($p['down'] ?? 0);
                $pd = $db->all("SELECT f.application_id, f.note, f.line_text, a.candidate_id, a.role_id, c.full_name, r.title, COALESCE(f.updated_at, f.created_at) AS at
                    FROM screening_point_feedback f JOIN applications a ON a.id = f.application_id JOIN candidates c ON c.id = a.candidate_id JOIN roles r ON r.id = a.role_id
                    WHERE f.verdict = 'down' AND DATE(COALESCE(f.updated_at, f.created_at)) BETWEEN ? AND ? ORDER BY at DESC LIMIT 30", [$from, $to]);
                foreach ($pd as &$x) {
                    $x['note'] = '"' . mb_strimwidth((string) $x['line_text'], 0, 120, '…') . '"' . ($x['note'] ? ': ' . $x['note'] : '');
                }
                unset($x);
                $down = array_slice(array_merge($pd, $down), 0, 30);
            } catch (\PDOException) {
                // before update 108
            }
            return ['up' => $up, 'down' => $dn, 'downs' => $down];
        } catch (\Throwable $e) {
            \Eshcol\Ats\App::logError('checklist thumbs report', $e);
            return ['up' => 0, 'down' => 0, 'downs' => []];
        }
    }
}
