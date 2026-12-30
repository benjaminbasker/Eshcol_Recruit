<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

/**
 * The free scorecard. 100 points split by the role's weights (default: must-haves 50,
 * experience 15, qualification 10, location 10, notice 10, CTC 5).
 *
 * Rules worth knowing:
 *  - A criterion the role doesn't use (e.g. no CTC budget set) scores full for everyone,
 *    so it neither helps nor hurts the ranking.
 *  - A detail missing from the candidate scores half and is listed as unknown, so a
 *    sparse CV is neither rewarded nor thrown out. Confirming it fixes the score.
 *  - Nice-to-haves earn no points; they are shown and break ties.
 */
final class Scorer
{
    public const DEFAULT_WEIGHTS = ['must' => 50, 'experience' => 15, 'qualification' => 10, 'location' => 10, 'notice' => 10, 'ctc' => 5];
    /** Qualification can earn up to double its points (13 Dec 2026), so a score can pass 100. */
    public const MAX_SCORE = 120;
    /** Beyond this many km from a region-wide position's site, the candidate is asked whether they will move closer (15 Dec 2026). */
    public const RELOCATE_KM = 60;
    /** A fresher with no experience yet earns this share of the must-have points (15 Dec 2026: 40 of 50). */
    public const FRESHER_MUST = 0.8;
    /** Where each rung of the ladder sits, as a share of the qualification points. */
    public const QUAL_TIERS = ['top' => 2.0, 'higher' => 1.5, 'base' => 1.0];

    public function __construct(private readonly Skills $skills)
    {
    }

    /**
     * @param array $role      roles row
     * @param array $criteria  role_criteria rows
     * @param array $cand      candidates row
     * @return array{score:int, breakdown:array}
     */
    /** @param array<string,int|bool> $confirmed must-haves confirmed after a call: value => has it (13 Dec 2026) */
    /**
     * $ctx (15 Dec 2026, Benjamin: each position measured by its own criteria), worked out by CandidateImporter:
     * 'branch' => [verdict, why, level] from the position's engineering branches; 'km' road (else straight) km to the
     * office; 'tier' the region tier (0 outside); 'region_wide' a position by region; 'relocate' their Yes / No.
     */
    public function score(array $role, array $criteria, array $cand, string $cvText, array $confirmed = [], array $ctx = []): array
    {
        $byQual = FunctionRouting::byQual($role);
        [$bv, $bwhy, $level] = $ctx['branch'] ?? [null, '', null];
        $window = $byQual ? FunctionRouting::windowFor($role, $level) : null;
        // A fresher on a position that takes freshers at their level: experience is not expected of them.
        $fresher = is_array($window) && $window[0] <= 0 && ($m0 = exp_now($cand)) !== null && $m0 < 12;
        $w = self::DEFAULT_WEIGHTS;
        if (!empty($role['weights'])) {
            $w = array_merge($w, array_map('intval', (array) json_decode($role['weights'], true)));
        }
        $by = ['must' => [], 'nice' => [], 'qualification' => [], 'location' => [], 'knockout' => []];
        foreach ($criteria as $c) {
            $by[$c['kind']][] = $c['value'];
        }

        $b = [];
        $unknown = [];

        // Must-haves, with the sentence each one was found in.
        $matched = [];
        $missing = [];
        $said = [];
        foreach ($by['must'] as $v) {
            // Confirmed on the call counts over what the CV shows.
            if (array_key_exists($v, $confirmed)) {
                $said[$v] = (bool) $confirmed[$v];
                if ($said[$v]) {
                    $matched[] = ['value' => $v, 'snippet' => 'Confirmed on the call', 'confirmed' => true];
                } else {
                    $missing[] = $v;
                }
                continue;
            }
            $hit = $this->skills->locate($cvText, $v);
            if ($hit) {
                $matched[] = ['value' => $v, 'snippet' => Skills::snippet($cvText, $hit['offset'], strlen($hit['term']))];
            } else {
                $missing[] = $v;
            }
        }
        $b['must'] = [
            'label' => 'Must-haves',
            'max' => $w['must'],
            'points' => $by['must'] ? $w['must'] * count($matched) / count($by['must']) : $w['must'],
            'note' => $by['must'] ? count($matched) . ' of ' . count($by['must']) : 'none set',
            'matched' => $matched,
            'missing' => $missing,
            'confirmed' => $said,
        ];
        // "Any one of these is enough" (15 Dec 2026, HINE: Assembly, Quality, Testing or Warehouse): one earns full marks.
        if ($by['must'] && !empty($role['must_any']) && $matched) {
            $b['must']['points'] = $w['must'];
            $b['must']['note'] = implode(', ', array_column($matched, 'value')) . ' (any one of ' . count($by['must']) . ' is enough)';
            $b['must']['missing'] = [];
            $b['must']['any'] = true;
        } elseif ($by['must'] && $fresher) {
            // Benjamin, 15 Dec 2026: a fresher with no experience yet gets 40 of 50; a month or two of experience, 50.
            $mNow = (int) exp_now($cand);
            $b['must']['points'] = $w['must'] * ($mNow >= 1 ? 1.0 : self::FRESHER_MUST);
            $b['must']['note'] = $mNow >= 1 ? 'a fresher with ' . experience($mNow) . ' of experience' : 'a fresher: no experience yet';
            $b['must']['missing'] = [];
            $b['must']['fresher'] = true;
        }

        // Experience against the role's band.
        $min = $role['exp_min'] !== null ? (float) $role['exp_min'] : null;
        $max = $role['exp_max'] !== null ? (float) $role['exp_max'] : null;
        // Today's experience: the last known figure grown by the time since (see exp_now()).
        $months = exp_now($cand);
        $grown = exp_is_estimate($cand) ? ' (grown to today)' : '';
        if ($min === null && $max === null) {
            $b['experience'] = $this->part('Experience', $w['experience'], 1.0, 'not set');
        } elseif ($months === null) {
            $b['experience'] = $this->part('Experience', $w['experience'], 0.5, 'unknown');
            $unknown[] = 'experience';
        } elseif ($window === false) {
            $b['experience'] = $this->part('Experience', $w['experience'], 0.0, EngineeringBranches::LEVELS[$level === 'diploma' ? 'diploma' : 'degree'] . ': this position takes ' . FunctionRouting::windowsText($role));
        } elseif (is_array($window)) {
            // Experience by qualification (15 Dec 2026): inside the window for their qualification is full marks.
            $yrs = $months / 12;
            $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
            $wText = ($level ? EngineeringBranches::LEVELS[$level === 'diploma' ? 'diploma' : 'degree'] . ' ' : '') . $f($window[0]) . '–' . $f($window[1]) . ' yrs';
            if ($yrs >= $window[0] && $yrs <= $window[1]) {
                $b['experience'] = $this->part('Experience', $w['experience'], 1.0, round($yrs, 1) . " yrs$grown, in the window ($wText)");
            } else {
                [$frac, $where] = RoleRouter::expFit(FunctionRouting::withWindow($role, $level), $yrs);
                $b['experience'] = $this->part('Experience', $w['experience'], $frac, round($yrs, 1) . " yrs$grown, $where ($wText)");
            }
        } else {
            $yrs = $months / 12;
            $band = trim(($min !== null ? rtrim(rtrim(number_format($min, 1), '0'), '.') : '0') . '–' . ($max !== null ? rtrim(rtrim(number_format($max, 1), '0'), '.') : '+') . ' yrs');
            // One rule with Claude's score: rises through the band, low below it (RoleRouter::expFit).
            [$frac, $where] = RoleRouter::expFit($role, $yrs);
            $b['experience'] = $this->part('Experience', $w['experience'], $frac, round($yrs, 1) . " yrs$grown, $where ($band)");
        }

        // Qualification: the role's ladder (Benjamin, 13 Dec 2026): what the role needs is full marks; more study
        // is a reward on top (a level higher +50%, professional +100%: B.Com 10, M.Com 15, CA Inter 20), so a very
        // strong candidate can pass 100. Below the requirement 0.
        $ladder = FitAssessor::ladderFor($role, $by['qualification']);
        if (EngineeringBranches::fromRole($role)) {
            // Engineering positions (15 Dec 2026): a degree or diploma in a branch the position takes, at a level it takes, is full marks.
            [$frac, $note] = match (true) {
                $bv === 'fail' => [0.0, $bwhy],
                $window === false => [0.0, $bwhy . ': this position takes ' . FunctionRouting::windowsText($role)],
                $bv === 'pass' => [1.0, $bwhy . ', accepted'],
                default => [0.5, $bwhy ?: 'not known'],
            };
            if ($bv !== 'pass' && $bv !== 'fail') {
                $unknown[] = 'qualification';
            }
        } else {
            [$frac, $note] = $this->qualificationFit($ladder, (string) ($cand['qualifications'] ?? ''), $cvText);
        }
        $b['qualification'] = $this->part('Qualification', $w['qualification'], $frac, $note, self::QUAL_TIERS['top']);

        // Location: the role's own location plus any extra accepted locations.
        $places = $by['location'];
        if (!empty($role['location'])) {
            $places[] = $role['location'];
        }
        if (!empty($ctx['region_wide'])) {
            // Positions by region (15 Dec 2026, HINE): broad, not a city distance. Within 60 km is full marks; further
            // away, willing to move closer to the plant is full marks too. Outside the position's districts is 0.
            $km = $ctx['km'] ?? null;
            $rel = $ctx['relocate'] ?? null;
            $kmTxt = $km !== null ? "about $km km" : 'distance not known';
            // Outside the position's districts too: willing to move is full marks (Benjamin, 15 Dec 2026).
            $outside = ($ctx['tier'] ?? null) === 0 ? 'outside the districts this position takes, ' : '';
            [$frac, $note] = match (true) {
                $outside === '' && $km !== null && $km <= self::RELOCATE_KM => [1.0, $kmTxt],
                $rel === 'Yes' => [1.0, "$outside$kmTxt, will move closer"],
                $rel === 'No' => [0.0, "$outside$kmTxt, won't move closer"],
                default => [0.5, "$outside$kmTxt: ask if they would move closer"],
            };
            if ($frac === 0.5) {
                $unknown[] = 'location';
            }
            $b['location'] = $this->part('Location', $w['location'], $frac, $note);
        } elseif (!$places) {
            $b['location'] = $this->part('Location', $w['location'], 1.0, 'not set');
        } else {
            // Each part counts (13 Dec 2026: "T. Nagar, Chennai" never matched "Chennai", so everyone got 0 of 10).
            $canonPlaces = self::placeParts($places, fn ($p) => mb_strtolower($this->skills->canonical($p)));
            $candLoc = $cand['location'] ?? null;
            $candParts = $candLoc ? self::placeParts([$candLoc], fn ($p) => mb_strtolower($this->skills->canonical($p))) : [];
            if ($candLoc && array_intersect($candParts, $canonPlaces)) {
                $b['location'] = $this->part('Location', $w['location'], 1.0, $candLoc);
            } elseif (preg_match('/relocat/i', $cvText)) {
                $b['location'] = $this->part('Location', $w['location'], 0.6, ($candLoc ?: 'elsewhere') . ', open to relocating');
            } elseif (!$candLoc) {
                $b['location'] = $this->part('Location', $w['location'], 0.5, 'unknown');
                $unknown[] = 'location';
            } else {
                $b['location'] = $this->part('Location', $w['location'], 0.0, $candLoc);
            }
        }

        // Notice period.
        $nMax = $role['notice_max_days'] !== null ? (int) $role['notice_max_days'] : null;
        $notice = $cand['notice_days'] ?? null;
        if ($nMax === null) {
            $b['notice'] = $this->part('Notice', $w['notice'], 1.0, 'not set');
        } elseif ($notice === null) {
            $b['notice'] = $this->part('Notice', $w['notice'], 0.5, 'unknown');
            $unknown[] = 'notice period';
        } else {
            $n = (int) $notice;
            $frac = $n <= $nMax ? 1.0 : max(0, 1 - ($n - $nMax) / max(30, $nMax));
            $b['notice'] = $this->part('Notice', $w['notice'], $frac, ($n === 0 ? 'immediate' : "$n days") . " (max $nMax)");
        }

        // Salary against the budget: the lowest they would accept when they've told us, else what they expect.
        $cMax = $role['ctc_max_lpa'] !== null ? (float) $role['ctc_max_lpa'] : null;
        $useMin = ($cand['ctc_min_lpa'] ?? null) !== null && $cand['ctc_min_lpa'] !== '';
        $exp = $useMin ? $cand['ctc_min_lpa'] : ($cand['ctc_expected_lpa'] ?? null);
        if ($cMax === null) {
            $b['ctc'] = $this->part('CTC', $w['ctc'], 1.0, 'not set');
        } elseif ($exp === null) {
            $b['ctc'] = $this->part('CTC', $w['ctc'], 0.5, 'unknown');
            $unknown[] = 'lowest salary they would accept';
        } else {
            $e = (float) $exp;
            $frac = $e <= $cMax ? 1.0 : max(0, 1 - ($e - $cMax) / $cMax * 2);
            $b['ctc'] = $this->part('CTC', $w['ctc'], $frac, lpa($e) . ($useMin ? ' lowest they would accept' : ' expected') . ' (budget ' . lpa($cMax) . ')');
        }

        // Nice-to-haves: shown and used to break ties.
        $nice = [];
        foreach ($by['nice'] as $v) {
            if ($this->skills->locate($cvText, $v)) {
                $nice[] = $v;
            }
        }

        $total = 0.0;
        $maxTotal = 0;
        foreach ($b as $part) {
            $total += $part['points'];
            $maxTotal += $part['max'];
        }
        $score = $maxTotal > 0 ? (int) round($total * 100 / $maxTotal) : 0;

        return ['score' => max(0, min(self::MAX_SCORE, $score)), 'breakdown' => [
            'parts' => array_map(fn ($p) => ['points' => round($p['points'], 1)] + $p, $b),
            'nice' => $nice,
            'unknown' => $unknown,
        ]];
    }

    /**
     * The score with his own points on some parts (14 Dec 2026): each part he set replaces Recruit's, up to
     * what that part can earn (qualification up to double); the rest stay. Pure.
     * @param array<string,array{max:int|float,points:int|float}> $parts
     * @param array<string,int|float> $own
     */
    public static function withOwnPoints(array $parts, array $own): int
    {
        $total = 0.0;
        $max = 0.0;
        foreach ($parts as $k => $p) {
            $cap = (float) $p['max'] * ($k === 'qualification' ? self::QUAL_TIERS['top'] : 1.0);
            $total += array_key_exists($k, $own) ? max(0.0, min($cap, (float) $own[$k])) : (float) $p['points'];
            $max += (float) $p['max'];
        }
        return $max > 0 ? max(0, min(self::MAX_SCORE, (int) round($total * 100 / $max))) : 0;
    }

    /** "T. Nagar, Chennai" as its parts, each as the dictionary names it (lower case), plus the whole. Pure but for $canon. */
    public static function placeParts(array $places, callable $canon): array
    {
        $out = [];
        foreach ($places as $p) {
            $out[] = $canon(trim((string) $p));
            foreach (preg_split('/\s*[,\/;]\s*/', (string) $p) as $part) {
                if (($part = trim($part)) !== '') {
                    $out[] = $canon($part);
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Where the candidate's qualification sits on the role's ladder, from the qualifications Claude
     * read (else the CV text). A level only pursued, appeared for or planned counts one step lower.
     * @param array{base:string, higher:string, top:string} $ladder
     * @return array{0: float, 1: string}
     */
    public function qualificationFit(array $ladder, string $quals, string $cvText): array
    {
        $tiers = self::QUAL_TIERS;
        $hasTiers = trim($ladder['higher'] ?? '') !== '' || trim($ladder['top'] ?? '') !== '';
        if (trim($ladder['base'] ?? '') === '' && !$hasTiers) {
            return [1.0, 'not set'];
        }
        $text = trim($quals) !== '' ? $quals : $cvText;
        // Each tier: [the item found, completed?]. Not completed ("CA Inter (pursuing)") counts one step lower.
        $found = [];
        foreach (array_keys($tiers) as $tier) {
            foreach (self::ladderItems((string) ($ladder[$tier] ?? '')) as $item) {
                if (Graduate::asks($item)) {
                    // "Any graduate": met by any degree they hold (30 Dec 2026).
                    $found[$tier] = $this->anyDegree($quals, $cvText) ?? $found[$tier] ?? null;
                    if ($found[$tier] === null) {
                        unset($found[$tier]);
                    } elseif ($found[$tier][1]) {
                        break;
                    }
                    continue;
                }
                if ($hit = $this->skills->locate($text, $item)) {
                    $cur = [$this->skills->canonical($item), !$this->notCompleted($text, $hit)];
                    if (!isset($found[$tier]) || $cur[1]) {
                        $found[$tier] = $cur; // the first one named, unless a later one is completed
                    }
                    if ($cur[1]) {
                        break;
                    }
                }
            }
        }
        $hasBase = trim($ladder['base'] ?? '') === '' || !empty($found['base'][1]);
        if (!empty($found['top'][1]) && $hasBase) {
            return [$tiers['top'], $found['top'][0] . ' (professional, reward +' . self::pct($tiers['top']) . ')'];
        }
        // A higher degree counts only on top of the requirement (an MBA after a BBM is not a B.Com).
        $higher = !empty($found['higher'][1]) ? $found['higher'][0] : (isset($found['top']) ? $found['top'][0] . ' (not completed)' : null);
        if ($higher !== null && $hasBase) {
            return [$tiers['higher'], $higher . ' (higher, reward +' . self::pct($tiers['higher']) . ')'];
        }
        if (!empty($found['base'][1])) {
            return [1.0, $found['base'][0] . ($hasTiers ? ' (meets the requirement)' : '')];
        }
        if (!empty($found['top'][1])) {
            return [1.0, $found['top'][0] . ' (professional)']; // a CA without the base degree named: full, no reward
        }
        return [0.0, 'below the requirement' . (isset($found['base']) ? ' (' . $found['base'][0] . ' not completed)' : '')];
    }

    /** The degree that meets "any graduate": [name, completed?], the completed one first; null when none is shown. */
    private function anyDegree(string $quals, string $cvText): ?array
    {
        $open = null;
        foreach ([[$quals, true], [$cvText, false]] as [$text, $loose]) {
            foreach (trim($text) === '' ? [] : Graduate::degrees($text, $loose) as $hit) {
                if (!$this->notCompleted($text, $hit)) {
                    return ['graduate (' . trim($hit['term']) . ')', true];
                }
                $open ??= ['graduate (' . trim($hit['term']) . ')', false];
            }
        }
        return $open;
    }

    /** "CA Inter (pursuing)", "appeared for CMA Inter", "aspiring CA": the qualification is not completed. */
    private function notCompleted(string $text, array $hit): bool
    {
        $around = substr($text, max(0, $hit['offset'] - 40), strlen($hit['term']) + 80);
        $lines = array_filter(preg_split('/[\n;,]/', $around), fn ($l) => stripos($l, $hit['term']) !== false);
        $near = implode(' ', $lines) ?: $around;
        return (bool) preg_match('/pursu|appear|aspir|ongoing|persu|attempt|preparing|registered|expected|awaited|in progress|\bfinal year\b|\bdropped\b/i', $near);
    }

    /** "CA Inter, CMA Inter or CS Executive (cleared), or a qualified CA, CMA, CS or ACCA" → its items. */
    public static function ladderItems(string $tier): array
    {
        $tier = preg_replace('/\([^)]*\)|\ba qualified\b|\bqualified\b/i', ' ', $tier);
        return array_values(array_filter(array_map('trim', preg_split('/,|\/|\bor\b|\band\b/i', (string) $tier)), fn ($x) => mb_strlen($x) >= 2));
    }

    private static function pct(float $tier): string
    {
        return round(($tier - 1) * 100) . '%';
    }

    /** $cap above 1 lets a part earn a reward on top (qualification). */
    private function part(string $label, int $max, float $fraction, string $note, float $cap = 1.0): array
    {
        return ['label' => $label, 'max' => $max, 'points' => $max * max(0, min($cap, $fraction)), 'note' => $note];
    }
}
