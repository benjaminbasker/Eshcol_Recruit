<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Learning from your thumbs (10 Dec 2026, plan 9.1): each month, which screening rule you overruled most, and a change
 * to it that would have matched your decisions. Two sources: a Recruit decision you reversed (someone it took off the
 * position that you brought back, or one it approved that you turned down) and your thumbs down on a checklist. A rule
 * is counted against each person once. Nothing changes by itself: the suggestion is for you to accept or not.
 */
final class RuleLessons
{
    /** The checklist's words for each rule, as they appear in Recruit's notes and in the checklist. */
    public const RULES = [
        'salary' => 'Lowest salary', 'notice' => 'Notice period', 'place' => 'Location', 'exp' => 'Experience',
        'qual' => 'Qualification', 'work' => 'Kind of work', 'reqs' => 'Requirements', 'lenient' => 'Approved, but you turned them down',
    ];

    public function __construct(private readonly App $app)
    {
    }

    /** The last full calendar month before $today: [from, to]. Pure. */
    public static function lastMonth(?string $today = null): array
    {
        $first = date('Y-m-01', strtotime(($today ?? date('Y-m-d')) . ' -1 month'));
        return [$first, date('Y-m-t', strtotime($first))];
    }

    /** The rules a "taken off" note names ("By Recruit: Expected salary: 9 L…; Not able to work in Pune"). Pure. */
    public static function rulesInNote(string $note): array
    {
        $keys = [];
        foreach (self::RULES as $k => $label) {
            if ($k !== 'lenient' && (str_contains($note, $label . ':') || ($k === 'salary' && str_contains($note, 'Expected salary:')))) { // notes before 15 Dec 2026 say "Expected salary"
                $keys[] = $k;
            }
        }
        if (str_contains($note, 'Not able to work in')) {
            $keys[] = 'place';
        }
        return array_values(array_unique($keys));
    }

    /**
     * Each rule you overruled in the period, most first: key, label, count, the people (application ids), what they
     * were, and the suggested change.
     * @return list<array{key: string, label: string, count: int, people: list<array>, suggestion: string}>
     */
    public function lessons(string $from, string $to): array
    {
        $db = $this->app->db;
        $hits = []; // key => application id => ['how' => ..., 'note' => ...]
        [, $reversed] = (new AutoReview($this->app))->reversals($from, $to);
        foreach ($reversed as $r) {
            $id = (int) $r['application_id'];
            if ($r['recruit'] === 'approved') {
                $hits['lenient'][$id] = ['how' => 'Recruit approved; you moved them to ' . $r['now'], 'note' => $r['changed_note']];
                continue;
            }
            foreach (self::rulesInNote((string) $r['note']) as $k) {
                $hits[$k][$id] = ['how' => 'Recruit took them off; you brought them back', 'note' => $r['changed_note']];
            }
        }
        $downs = $db->all("SELECT application_id, note, snapshot FROM screening_feedback WHERE verdict = 'down'
            AND COALESCE(updated_at, created_at) >= ? AND COALESCE(updated_at, created_at) < ? + INTERVAL 1 DAY", [$from, $to]);
        foreach ($downs as $d) {
            $lines = json_decode((string) $d['snapshot'], true) ?: [];
            $missed = array_values(array_unique(array_filter(array_map(fn ($l) => ($l['state'] ?? '') === ScreeningChecklist::MISS ? (string) ($l['key'] ?? '') : '', $lines),
                fn ($k) => isset(self::RULES[$k]))));
            foreach ($missed ?: ['lenient'] as $k) {
                $hits[$k][(int) $d['application_id']] ??= ['how' => 'Your thumbs down on the checklist', 'note' => (string) $d['note']];
            }
        }
        // 12 Dec 2026: 👎 on one point. On a missed point the rule was too strict (counts for A4's small change); on a
        // point marked as met or to check, it is a lesson only ("strict" false), listed under that point.
        try {
            foreach ($db->all("SELECT application_id, point, state, note, line_text FROM screening_point_feedback WHERE verdict = 'down'
                    AND COALESCE(updated_at, created_at) >= ? AND COALESCE(updated_at, created_at) < ? + INTERVAL 1 DAY", [$from, $to]) as $d) {
                $k = isset(self::RULES[$d['point']]) ? (string) $d['point'] : 'lenient';
                $miss = $d['state'] === ScreeningChecklist::MISS;
                $hits[$k][(int) $d['application_id']] = ['how' => 'Your thumbs down on "' . mb_strimwidth((string) $d['line_text'], 0, 110, '…') . '"' . ($miss ? '' : ' (it was not a miss)'),
                    'note' => (string) $d['note'], 'strict' => $miss];
            }
        } catch (\PDOException) {
            // before update 108
        }
        $out = [];
        foreach ($hits as $k => $apps) {
            $people = [];
            foreach ($apps as $appId => $h) {
                $row = $db->one('SELECT a.id AS application_id, a.candidate_id, c.*, a.role_id, r.title, r.exp_min, r.exp_max, r.ctc_max_lpa, r.notice_max_days
                    FROM applications a JOIN candidates c ON c.id = a.candidate_id JOIN roles r ON r.id = a.role_id WHERE a.id = ?', [$appId]);
                if ($row) {
                    $people[] = $row + $h;
                }
            }
            if ($people) {
                $out[] = ['key' => $k, 'label' => self::RULES[$k], 'count' => count($people), 'people' => $people, 'suggestion' => $this->suggest($k, $people)];
            }
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['key'], $b['key']));
        return $out;
    }

    /** A change to the rule that would have matched your decisions, in words. */
    public function suggest(string $k, array $people): string
    {
        $n = count($people);
        $them = $n === 1 ? 'this person' : "these $n";
        switch ($k) {
            case 'salary':
                $over = [];
                foreach ($people as $p) {
                    $pay = (float) (($p['ctc_min_lpa'] ?? 0) ?: ($p['ctc_expected_lpa'] ?? 0));
                    if ($pay > 0 && (float) $p['ctc_max_lpa'] > 0) {
                        $over[] = ($pay / (float) $p['ctc_max_lpa'] - 1) * 100;
                    }
                }
                if (!$over) {
                    break;
                }
                $need = (int) (ceil(max($over) / 5) * 5);
                $now = (int) round(ScreeningRules::BUDGET_LEEWAY * 100);
                return $need > $now
                    ? "Up to $need% over the budget. Recruit allows $now% over the budget before taking someone off; $need% would have kept $them."
                    : "They were within the $now% Recruit already allows, so the salary figures they gave may have been wrong (for example a monthly figure). Check those before changing the rule.";
            case 'notice':
                $over = array_filter(array_map(fn ($p) => $p['notice_days'] !== null && $p['notice_max_days'] !== null ? (int) $p['notice_days'] - (int) $p['notice_max_days'] : null, $people), fn ($v) => $v !== null);
                if (!$over) {
                    break;
                }
                $need = (int) (ceil(max($over) / 15) * 15);
                $now = ScreeningRules::NOTICE_LEEWAY_DAYS;
                return $need > $now
                    ? "Up to $need days over the client's notice limit. Recruit allows $now days over; $need would have kept $them. Or ask the client whether a longer notice is acceptable on this position."
                    : "They were within the $now days Recruit already allows over the limit. Check their notice figures.";
            case 'place':
                $fr = new FunctionRouting($this->app);
                $kms = [];
                foreach ($people as $p) {
                    $role = $this->app->db->one('SELECT * FROM roles WHERE id = (SELECT role_id FROM applications WHERE id = ?)', [$p['application_id']]);
                    if ($role && ($km = $fr->kmToOffice($role, $p)) !== null) {
                        $kms[] = $km;
                    }
                }
                $near = FunctionRouting::nearKm($this->app);
                if ($kms) {
                    $need = (int) (ceil(max($kms) / 25) * 25);
                    return "Take people living up to about $need km in a straight line from the office" . ($need > $near ? " (Recruit now treats more than $near km as too far)" : '')
                        . ', or set the position to "Within N km" with that distance.';
                }
                return 'Their distance to the office is not known. Make sure the office and their area have map points, or widen where the position takes people from.';
            case 'exp':
                $outside = [];
                foreach ($people as $p) {
                    $m = exp_now($p);
                    if ($m !== null) {
                        $y = $m / 12;
                        if ($p['exp_min'] !== null && $y < (float) $p['exp_min']) {
                            $outside[] = 'below by ' . round((float) $p['exp_min'] - $y, 1);
                        } elseif ($p['exp_max'] !== null && $y > (float) $p['exp_max']) {
                            $outside[] = 'above by ' . round($y - (float) $p['exp_max'], 1);
                        }
                    }
                }
                return $outside
                    ? 'Widen the experience allowance on the position: you kept people ' . implode(', ', array_unique($outside)) . ' years outside the band.'
                    : 'Their experience was inside the band, so the years Recruit read from the CV may be wrong. Check those CVs.';
            case 'qual':
                $q = array_values(array_unique(array_filter(array_map(fn ($p) => trim((string) $p['qualifications']), $people))));
                return 'Add the qualifications you accepted to the position (' . mb_strimwidth(preg_replace('/\s+/', ' ', implode('; ', array_slice($q, 0, 3))), 0, 160, '…') . ').';
            case 'work':
                return 'Claude\'s reading of the kind of work disagreed with you. Add a line to the position\'s description saying which backgrounds you accept.';
            case 'reqs':
                return 'One of the position\'s requirements was marked critical where you did not need it. Mark it as nice to have.';
            case 'lenient':
                return 'Recruit approved people you then turned down. Your notes say why; if one reason keeps coming up, it can become a rule.';
        }
        return 'Look at these people and tell me what the rule should be.';
    }

    // ---------------------------------------------------------------- A4: small changes made by themselves

    /** A4 (11 Dec 2026): how many people on one position, overruled the same way in the last LOOK_DAYS, before a rule moves by itself. */
    public const AUTO_PEOPLE = 3;
    public const LOOK_DAYS = 30;
    public const MAX_CHANGE = 0.20;

    /**
     * A small change to one position's rule that would have kept these people, or null when it isn't a small number
     * change (salary is the client's budget, and qualification, kind of work and requirements need your words).
     * Returns [column => new value], with the old values. Pure.
     * @return array{0: array, 1: array, 2: string}|null [before, after, summary]
     */
    public static function smallChange(string $k, array $role, array $people, ?callable $km = null): ?array
    {
        $within = fn (float $old, float $new) => $old > 0 && abs($new - $old) / $old <= self::MAX_CHANGE + 1e-9;
        switch ($k) {
            case 'notice':
                $old = $role['notice_max_days'] ?? null;
                $need = max(array_map(fn ($p) => (int) ($p['notice_days'] ?? 0), $people));
                if ($old === null || $need <= (int) $old) {
                    return null;
                }
                $new = (int) (ceil($need / 15) * 15);
                $new = $within((float) $old, (float) $new) ? $new : ($within((float) $old, (float) $need) ? $need : null);
                return $new === null ? null : [['notice_max_days' => (int) $old], ['notice_max_days' => $new], "Notice limit {$old} → {$new} days"];
            case 'exp':
                $before = $after = [];
                $ys = array_values(array_filter(array_map(fn ($p) => ($m = exp_now($p)) === null ? null : $m / 12, $people), fn ($v) => $v !== null));
                if (!$ys) {
                    return null;
                }
                if ($role['exp_max'] !== null && max($ys) > (float) $role['exp_max']) {
                    $new = ceil(max($ys) * 2) / 2;
                    if ($within((float) $role['exp_max'], $new)) {
                        [$before['exp_max'], $after['exp_max']] = [$role['exp_max'], $new];
                    }
                }
                if ($role['exp_min'] !== null && (float) $role['exp_min'] > 0 && min($ys) < (float) $role['exp_min']) {
                    $new = floor(min($ys) * 2) / 2;
                    if ($within((float) $role['exp_min'], $new)) {
                        [$before['exp_min'], $after['exp_min']] = [$role['exp_min'], $new];
                    }
                }
                if (!$after) {
                    return null;
                }
                $txt = 'Experience ' . ($role['exp_min'] ?? '0') . '–' . ($role['exp_max'] ?? 'any') . ' → ' . ($after['exp_min'] ?? $role['exp_min'] ?? '0') . '–' . ($after['exp_max'] ?? $role['exp_max'] ?? 'any') . ' years';
                return [$before, $after, str_replace('–', ' to ', $txt)];
            case 'place':
                if (FunctionRouting::scopeOf($role) !== 'radius' || !$km || (int) ($role['location_radius_km'] ?? 0) <= 0) {
                    return null;
                }
                $kms = array_values(array_filter(array_map($km, $people), fn ($v) => $v !== null));
                $old = (int) $role['location_radius_km'];
                if (!$kms || max($kms) <= $old) {
                    return null;
                }
                $need = (int) ceil(max($kms));
                $new = (int) (ceil($need / 5) * 5);
                $new = $within((float) $old, (float) $new) ? $new : ($within((float) $old, (float) $need) ? $need : null);
                return $new === null ? null : [['location_radius_km' => $old], ['location_radius_km' => $new], "Distance limit {$old} → {$new} km"];
        }
        return null;
    }

    /**
     * A4: once a week, each position where you overruled the same rule for AUTO_PEOPLE or more people in the last
     * LOOK_DAYS gets that rule moved, when a small change (MAX_CHANGE) would have kept them. Listed with an Undo, and
     * not moved again for LOOK_DAYS. Bigger changes stay as suggestions on Reports. Returns a line for the job log.
     */
    public function autoApply(?string $today = null): string
    {
        $db = $this->app->db;
        $to = date('Y-m-d', strtotime($today ?? 'today'));
        $from = date('Y-m-d', strtotime("$to -" . self::LOOK_DAYS . ' days'));
        $fr = new FunctionRouting($this->app);
        $done = [];
        foreach ($this->lessons($from, $to) as $l) {
            $byRole = [];
            foreach ($l['people'] as $p) {
                if (($p['strict'] ?? true) === false) {
                    continue; // a 👎 on a point that was not a miss: a lesson, not a reason to loosen the rule
                }
                $byRole[(int) $p['role_id']][(int) $p['application_id']] = $p;
            }
            foreach ($byRole as $roleId => $people) {
                if (count($people) < self::AUTO_PEOPLE) {
                    continue;
                }
                $recent = $db->col("SELECT 1 FROM auto_changes WHERE kind = 'rule_change' AND role_id = ? AND summary LIKE ? AND created_at > NOW() - INTERVAL " . self::LOOK_DAYS . ' DAY',
                    [$roleId, '%[' . $l['key'] . ']%']);
                $role = $db->one('SELECT * FROM roles WHERE id = ?', [$roleId]);
                if ($recent || !$role || $role['status'] !== 'open') {
                    continue;
                }
                $ch = self::smallChange($l['key'], $role, array_values($people), fn ($p) => $fr->kmToOffice($role, $p));
                if (!$ch) {
                    continue;
                }
                [$before, $after, $what] = $ch;
                $db->update('roles', $after, $roleId);
                $summary = "$what on {$role['title']}: you overruled it for " . count($people) . " people in the last " . self::LOOK_DAYS . " days [{$l['key']}]";
                (new AutoChanges($this->app))->record('rule_change', $summary, ['role_id' => $roleId, 'before' => $before, 'after' => $after], $roleId);
                $done[] = "$what (#$roleId)";
            }
        }
        return $done ? 'Screening rules changed by themselves: ' . implode('; ', $done) : '';
    }
}

