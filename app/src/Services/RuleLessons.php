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
        'salary' => 'Expected salary', 'notice' => 'Notice period', 'place' => 'Location', 'exp' => 'Experience',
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
            if ($k !== 'lenient' && str_contains($note, $label . ':')) {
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
        $out = [];
        foreach ($hits as $k => $apps) {
            $people = [];
            foreach ($apps as $appId => $h) {
                $row = $db->one('SELECT a.id AS application_id, a.candidate_id, c.*, r.title, r.exp_min, r.exp_max, r.ctc_max_lpa, r.notice_max_days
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
}

