<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Routing by field of work, experience and location (Benjamin, 13 Nov 2026), replacing "half the
 * must-have words appear in the CV".
 *
 * A candidate goes on a position's pipeline when:
 *  - their field (or second field) is one the position takes;
 *  - their experience is inside the position's band or allowance;
 *  - the position takes them from where they live:
 *      "Local candidates only" (junior posts: clients won't pay to relocate, and the salary doesn't
 *      justify a move) takes the position's city, its localities and the other places listed on it,
 *      plus anyone whose CV names that city as a preferred location;
 *      "Open to other cities" (senior posts) takes anyone, marked "from another city";
 *      "Remote" takes anyone.
 * A city that isn't known never keeps anyone out: the details form asks.
 *
 * Someone who applied for a local-only position from another city is not put on its pipeline: they are
 * moved to "Future requirement" on it, with the reason, and filed in the talent pool for their field
 * and city ("Accounts, Tax & Audit · Chennai"), so they are found when a position opens there.
 * Nothing here emails anyone or asks Claude for anything; the assessment follows as before.
 */
final class FunctionRouting
{
    public const RESULTS = [
        'pipeline' => 'On the pipeline', 'other_city' => 'Parked: lives elsewhere', 'other_field' => 'Different field',
        'outside_band' => 'Outside the experience range', 'experience_unknown' => 'Experience not known', 'not_categorised' => 'Not categorised yet',
        'blocked' => 'Do not contact, or marked unreliable', 'no_cv_text' => 'No readable CV yet',
        'band_elsewhere' => "Fits another position's band instead", 'no_routing' => "Position doesn't take routed CVs",
        'not_qualified' => 'Not qualified (B.Com or branch rule)', 'client_rejected' => 'Turned down by this client before',
    ];

    /**
     * The checks the free check makes before anything else (FitAssessor::relevance): not to be contacted,
     * marked unreliable, or no readable CV. Null when none applies.
     * @return array{0: string, 1: string}|null
     */
    public function gate(array $cand): ?array
    {
        if (Contact::silenced($cand)) {
            return ['blocked', 'do not contact'];
        }
        if (!empty($cand['unreliable_at'])) {
            return ['blocked', 'marked unreliable'];
        }
        if (!empty($cand['red_listed_at'])) {
            return ['blocked', 'red-listed'];
        }
        $text = (string) $this->app->db->col('SELECT text FROM cv_files WHERE candidate_id = ? AND text IS NOT NULL ORDER BY id DESC LIMIT 1', [(int) $cand['id']]);
        return preg_match_all('/\p{L}/u', $text) < 200 ? ['no_cv_text', 'no readable CV yet'] : null;
    }
    public const SCOPES = ['local' => 'Local candidates only', 'radius' => 'Within a distance of the office', 'tiers' => 'By region, in tiers', 'open' => 'Open to other cities', 'remote' => 'Remote: anywhere'];
    /** The distance a "within N km" position uses when none is set. */
    public const DEFAULT_RADIUS_KM = 100;

    private Categoriser $cat;
    private ?Skills $skills = null;
    /** @var array<int, list<string>> role id => the places that count as local, lower case */
    private array $places = [];

    public function __construct(private readonly App $app, ?Categoriser $cat = null)
    {
        $this->cat = $cat ?? new Categoriser($app);
    }

    /** The suggested choice for a new position: junior posts local only, senior ones open, remote anywhere. */
    public static function defaultScope(?float $expMin, ?float $expMax, ?string $workMode): string
    {
        return match (true) {
            $workMode === 'remote' => 'remote',
            $expMin !== null && $expMin >= 8 => 'open',
            default => 'local',
        };
    }

    /** The client's name when this candidate was turned down by the client of this position, else null. */
    private function rejectedBy(int $candidateId, int $roleId): ?string
    {
        if (!ClientRejections::ready($this->app)) {
            return null;
        }
        $name = $this->app->db->col('SELECT cl.name FROM roles r JOIN client_rejections cr ON cr.client_id = r.client_id JOIN clients cl ON cl.id = r.client_id
            WHERE r.id = ? AND cr.candidate_id = ? LIMIT 1', [$roleId, $candidateId]);
        return $name !== false && $name !== null ? (string) $name : null;
    }

    public static function scopeOf(array $role): string
    {
        $s = (string) ($role['location_scope'] ?? '');
        return isset(self::SCOPES[$s]) ? $s : self::defaultScope(
            $role['exp_min'] !== null && $role['exp_min'] !== '' ? (float) $role['exp_min'] : null,
            ($role['exp_max'] ?? null) !== null && $role['exp_max'] !== '' ? (float) $role['exp_max'] : null,
            $role['work_mode'] ?? null);
    }

    /**
     * Would the new rules put this candidate on this position's pipeline? Pure apart from reading the
     * position's places: tested directly.
     * @param array|null $cat the current categorisation (candidate_categories row), or null
     * @return array{0: string, 1: string} [one of RESULTS, the reason in plain words]
     */
    /** Their latest answered details request for this position said "No" to working there / moving closer. */
    private function saidNoToMoving(array $cand, array $role): bool
    {
        if (empty($cand['id']) || empty($role['id'])) {
            return false;
        }
        return $this->app->db->col("SELECT qa.answer FROM questionnaires q JOIN questionnaire_answers qa ON qa.questionnaire_id = q.id AND qa.qkey = 'relocate'
            WHERE q.candidate_id = ? AND q.role_id = ? AND q.status = 'answered' ORDER BY q.id DESC LIMIT 1", [(int) $cand['id'], (int) $role['id']]) === 'No';
    }

    public function decide(array $cand, ?array $cat, array $role): array
    {
        // The client turned them down before (20 Nov 2026): never sent to that client again, on any position.
        if (!empty($cand['id']) && !empty($role['id']) && ($by = $this->rejectedBy((int) $cand['id'], (int) $role['id'])) !== null) {
            return ['client_rejected', "turned down by $by before; not sent to them again"];
        }
        if (!$cat) {
            return ['not_categorised', 'not categorised yet'];
        }
        $fns = $this->cat->roleFunctions($role);
        $mine = array_filter([(string) $cat['function_code'], (string) ($cat['secondary_code'] ?? '')]);
        // A fresher (under a year) on a position that sets engineering branches: the branch decides, not the field
        // (21 Nov 2026: a fresh graduate's CV rarely shows a field of work; projects read as design or "other").
        $fresherByBranch = EngineeringBranches::fromRole($role) && (exp_now($cand) ?? 0) < 12;
        if ($fns && !$fresherByBranch && !array_intersect($mine, $fns)) {
            return ['other_field', 'works in ' . Categoriser::functionName($this->app, $cat['function_code'])
                . '; this position takes ' . implode(', ', array_map(fn ($c) => Categoriser::functionName($this->app, $c), $fns))];
        }
        // The branch rule (21 Nov 2026): an engineering degree or diploma in a branch the position takes.
        [$bv, $bwhy, $level] = self::branchVerdict($role, $cand);
        if ($bv === 'fail') {
            return ['not_qualified', $bwhy];
        }
        $qualNote = $bv === 'confirm' ? $bwhy : '';
        // Experience by qualification (21 Nov 2026: a B.E. up to 6 years, a diploma 2 to 7).
        if (self::windowFor($role, $level) === false) {
            return ['outside_band', 'a ' . EngineeringBranches::LEVELS[$level === 'diploma' ? 'diploma' : 'degree'] . ' holder: this position takes ' . self::windowsText($role)];
        }
        $byQual = (bool) self::byQual($role);
        $role = self::withWindow($role, $level);
        if ($role['exp_min'] !== null || $role['exp_max'] !== null) {
            $m = exp_now($cand);
            if ($m === null) {
                if ((float) ($role['exp_min'] ?? 0) > 1) {
                    return ['experience_unknown', 'experience not known (no dates or total in the CV)'];
                }
            } elseif (!RoleRouter::inWindow($role, $m / 12)) {
                // Benjamin, 4 Dec 2026: more experience than the position asks for, but within its salary and notice,
                // goes on the position flagged, for him to decide. Never routed away on experience alone.
                [$keep, $flag] = self::overBand($role, $cand, $m / 12);
                if (!$keep) {
                    return ['outside_band', round($m / 12, 1) . " yrs: outside this position's experience range" . ($byQual ? ' (' . self::windowsText($role) . ')' : '') . ($flag !== '' ? "; $flag" : '')];
                }
                $qualNote = implode('; ', array_filter([$flag, $qualNote]));
            }
        }
        // The B.Com rule (17 Nov 2026) on positions that require B.Com: a known non-commerce degree is out.
        if (QualificationGate::requiresBcom($this->qualCriteria((int) ($role['id'] ?? 0)))) {
            [$qv, $qwhy] = QualificationGate::verdict($cand['qualifications'] ?? null);
            if ($qv === 'fail') {
                return ['not_qualified', $qwhy . '; this position needs B.Com'];
            }
            $qualNote = $qv === 'confirm' ? $qwhy : $qualNote;
        }
        // By region, in tiers (21 Nov 2026): placed outside every tier is Not suitable; an unknown district keeps no one out.
        if (($tiers = Regions::tiersOf($role)) !== null) {
            [$tier, $region] = $this->tierOf($role, $cand);
            // Outside every tier (15 Dec 2026, Benjamin: candidates from other districts come too): kept, to be asked
            // whether they will move closer; only a "No" to moving keeps them out.
            if ($tier === 0) {
                if ($this->saidNoToMoving($cand, $role)) {
                    return ['other_city', 'lives in ' . self::regionText($region) . ' and will not move closer; this position takes candidates from ' . Regions::covered($tiers)];
                }
                return ['pipeline', implode('; ', array_filter(['lives in ' . self::regionText($region) . ', outside ' . Regions::covered($tiers) . ': ask if they would move closer', $qualNote]))];
            }
            $km = $tier !== null && !empty($role['id']) ? $this->kmToOffice($role, $cand) : null;
            return ['pipeline', implode('; ', array_filter([Regions::label($tier, $region) . ($km !== null ? ', about ' . $km . ' km' : ''), $qualNote]))];
        }
        [$where, $city] = $this->whereFrom($role, $cand, $cat);
        $scope = self::scopeOf($role);
        $place = trim((string) $role['location']);
        if ($scope === 'local' && $where === 'no') {
            return ['other_city', "lives in $city; this position takes local candidates only"];
        }
        // "Within N km of the office" (17 Nov 2026): the job's city always; another town when it's within the distance.
        if ($scope === 'radius' && $where !== 'yes') {
            $radius = self::radiusOf($role);
            $km = $this->kmToOffice($role, $cand);
            if ($km !== null && $km > $radius) {
                return ['other_city', "lives in $city, about $km km from the office; this position takes candidates within $radius km"];
            }
            $qualNote = implode('; ', array_filter([$km !== null ? "lives in $city, about $km km from the office" : ($where === 'unknown' ? 'city not known' : "lives in $city, distance not known"), $qualNote]));
            return ['pipeline', $qualNote];
        }
        $note = match (true) {
            $scope === 'remote' => '',
            $where === 'unknown' => 'city not known',
            $where === 'prefers' => "lives in $city, prefers $place",
            $where === 'no' => "from another city ($city)",
            default => '',
        };
        return ['pipeline', implode('; ', array_filter([$note, $qualNote]))];
    }

    /** Salary leeway over the position's budget before someone over-experienced is left out (Benjamin, 4 Dec 2026). */
    public const BUDGET_LEEWAY = ScreeningRules::BUDGET_LEEWAY;

    /**
     * The over-experience rule (Benjamin, 4 Dec 2026): someone with more experience than the position's range is kept
     * on it, flagged, when their salary and notice fit. Salary = the lowest they'll accept, else what they expect, up
     * to the budget + 35% ("Above budget" is flagged; candidates often come down when asked). Notice within the
     * position's limit. Not known yet = kept, with "not known yet". Below the range is unchanged (the allowance).
     * Pure: tested directly.
     * @return array{0: bool, 1: string} [keep, the flag or the reason it isn't kept]
     */
    public static function overBand(array $role, array $cand, float $years): array
    {
        $min = $role['exp_min'] !== null && $role['exp_min'] !== '' ? (float) $role['exp_min'] : null;
        $max = $role['exp_max'] !== null && $role['exp_max'] !== '' ? (float) $role['exp_max'] : null;
        if ($max === null || $years <= $max || ($min !== null && $years < $min)) {
            return [false, ''];
        }
        $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
        $band = ($min !== null ? $f($min) . ' to ' : 'up to ') . $f($max);
        $parts = ['Over-experienced: ' . $f(round($years, 1)) . " yrs against $band"];
        $budget = isset($role['ctc_max_lpa']) && $role['ctc_max_lpa'] !== null && $role['ctc_max_lpa'] !== '' ? (float) $role['ctc_max_lpa'] : null;
        $low = isset($cand['ctc_min_lpa']) && $cand['ctc_min_lpa'] !== null && $cand['ctc_min_lpa'] !== '' ? (float) $cand['ctc_min_lpa'] : null;
        $exp = isset($cand['ctc_expected_lpa']) && $cand['ctc_expected_lpa'] !== null && $cand['ctc_expected_lpa'] !== '' ? (float) $cand['ctc_expected_lpa'] : null;
        $pay = $low ?? $exp;
        $lpa = fn ($v) => '₹' . $f($v) . ' L';
        if ($budget !== null) {
            $cur = isset($cand['ctc_current_lpa']) && $cand['ctc_current_lpa'] !== null && $cand['ctc_current_lpa'] !== '' ? (float) $cand['ctc_current_lpa'] : null;
            if ($pay === null) {
                $parts[] = 'salary not known yet';
            } elseif (ScreeningRules::looksMonthly($pay, $budget, $cur)) {
                // A monthly figure typed as lakhs (D1, 9 Dec 2026): kept, to ask them, never left out.
                $parts[] = 'salary ' . $lpa($pay) . ' looks like a monthly figure: ask them';
            } elseif (!ScreeningRules::withinLeeway($pay, $budget)) {
                return [false, ($low !== null ? 'lowest acceptable ' : 'expects ') . $lpa($pay) . ', more than ' . (int) round(self::BUDGET_LEEWAY * 100) . '% over the budget of ' . $lpa($budget)];
            } elseif ($pay > $budget + 0.001) {
                $parts[] = 'Above budget: ' . $lpa($pay) . ' vs ' . $lpa($budget);
            }
        }
        $limit = isset($role['notice_max_days']) && $role['notice_max_days'] !== null && $role['notice_max_days'] !== '' ? (int) $role['notice_max_days'] : null;
        $notice = isset($cand['notice_days']) && $cand['notice_days'] !== null && $cand['notice_days'] !== '' ? (int) $cand['notice_days'] : null;
        if ($limit !== null) {
            if ($notice === null) {
                $parts[] = 'notice not known yet';
            } elseif ($notice > $limit) {
                return [false, "notice $notice days, more than the $limit allowed"];
            }
        }
        return [true, implode('; ', $parts)];
    }

    /**
     * Does the candidate live where the position is? 'yes' (the city, one of its localities, or a place
     * listed on the position), 'prefers' (lives elsewhere but their CV names the position's city),
     * 'no', or 'unknown' (no city on file).
     * @return array{0: string, 1: string} [status, their city as shown]
     */
    public function whereFrom(array $role, array $cand, ?array $cat): array
    {
        $places = $this->placesOf($role);
        if (!$places) {
            return ['yes', ''];
        }
        $skills = $this->skills();
        $city = trim((string) ($cand['location'] ?? ''));
        if ($city === '' && !empty($cand['locality']) && ($info = $skills->localityOf((string) $cand['locality']))) {
            $city = (string) $info['city'];
        }
        $prefs = array_map(fn ($p) => mb_strtolower(trim($p)), array_filter(explode(',', (string) ($cat['preferred_cities'] ?? ''))));
        if ($city === '') {
            return [array_intersect($prefs, $places) ? 'prefers' : 'unknown', ''];
        }
        $lc = mb_strtolower($skills->canonical($city, 'location'));
        if (in_array($lc, $places, true) || in_array(mb_strtolower($city), $places, true)) {
            return ['yes', $city];
        }
        // A suburb given as the city ("Chinchwad", "Wanowrie, Pune").
        if (($info = $skills->localityOf($city)) && in_array(mb_strtolower((string) $info['city']), $places, true)) {
            return ['yes', $city];
        }
        foreach ($places as $p) {
            if (mb_strlen($p) >= 3 && preg_match('/(?<![\p{L}])' . preg_quote($p, '/') . '(?![\p{L}])/iu', $city)) {
                return ['yes', $city];
            }
        }
        return [array_intersect($prefs, $places) ? 'prefers' : 'no', $city];
    }

    /** @var array<int, list<string>> role id => its qualification criteria */
    private array $quals = [];

    /** A position's qualification criteria ("BCom"), remembered for the request. */
    private function qualCriteria(int $roleId): array
    {
        if ($roleId <= 0) {
            return [];
        }
        return $this->quals[$roleId] ??= array_column($this->app->db->all("SELECT value FROM role_criteria WHERE role_id = ? AND kind = 'qualification'", [$roleId]), 'value');
    }

    /**
     * The screening rules on one application (17 Nov 2026): the B.Com rule and "local candidates only".
     * [result, reason] when it fails one ('not_qualified' or 'other_city'), else null.
     */
    public function screenFail(array $cand, ?array $cat, array $role): ?array
    {
        if (self::model($this->app) === 'checklist') {
            return $this->screenOut($this->misses($cand, $cat, $role));
        }        // The branch rule and the tiers (21 Nov 2026).
        [$bv, $bwhy] = self::branchVerdict($role, $cand);
        if ($bv === 'fail') {
            return ['not_qualified', ucfirst($bwhy)];
        }
        if (($tiers = Regions::tiersOf($role)) !== null) {
            [$tier, $region] = $this->tierOf($role, $cand);
            // Other districts are kept to be asked about moving closer (15 Dec 2026); only a "No" screens them out.
            if ($tier === 0 && $this->saidNoToMoving($cand, $role)) {
                return ['other_city', 'Lives in ' . self::regionText($region) . ' and will not move closer; this position takes candidates from ' . Regions::covered($tiers)];
            }
        }
        if (QualificationGate::requiresBcom($this->qualCriteria((int) $role['id']))) {
            [$qv, $qwhy] = QualificationGate::verdict($cand['qualifications'] ?? null);
            if ($qv === 'fail') {
                return ['not_qualified', ucfirst($qwhy) . '; this position needs B.Com'];
            }
        }
        return $this->placeFail($cand, $cat, $role, false);
    }

    /** "checklist" (4 Dec 2026, the default) or "rules" (the old way: any one rule missed is Not suitable). Settings › Screening. */
    public static function model(App $app): string
    {
        return $app->setting('screening_model', 'checklist') === 'rules' ? 'rules' : 'checklist';
    }

    /** Within this many km of the office, living in another town is a point to check, not a reason to screen out. */
    public static function nearKm(App $app): int
    {
        return max(0, (int) $app->setting('screening_near_km', '100'));
    }

    /**
     * Every screening rule the candidate misses on this position, not only the first (4 Dec 2026): the branch, B.Com and
     * where they live. [[rule, reason, km to the office or null, hard], ...]. A branch the client doesn't take is hard:
     * it screens out on its own (a Civil engineer on a mechanical technician post is not a near miss).
     * @return list<array{0: string, 1: string, 2: ?int, 3: bool}>
     */
    public function misses(array $cand, ?array $cat, array $role): array
    {
        $out = [];
        [$bv, $bwhy] = self::branchVerdict($role, $cand);
        if ($bv === 'fail') {
            $out[] = ['not_qualified', ucfirst($bwhy), null, true];
        } elseif (QualificationGate::requiresBcom($this->qualCriteria((int) ($role['id'] ?? 0)))) {
            [$qv, $qwhy] = QualificationGate::verdict($cand['qualifications'] ?? null);
            if ($qv === 'fail') {
                $out[] = ['not_qualified', ucfirst($qwhy) . '; this position needs B.Com', null, false];
            }
        }
        if ($p = $this->placeFail($cand, $cat, $role, true)) {
            $out[] = ['other_city', $p[1], !empty($role['id']) ? $this->kmToOffice($role, $cand) : null, false];
        }
        return $out;
    }

    /**
     * The checklist model (Benjamin, 4 Dec 2026, after the AI review found suitable accountants screened out for one point):
     * Not suitable only for two or more misses, a branch the client doesn't take, or for living far away (more than nearKm from the office, or the distance
     * not known). One point missed on its own (a B.A. Commerce where B.Com is asked; a town 70 km away on a local post)
     * stays in the pipeline with the point shown in red, for you to judge. [rule, reason] or null.
     */
    public function screenOut(array $misses): ?array
    {
        if (!$misses) {
            return null;
        }
        if (count($misses) >= 2 || !empty($misses[0][3])) {
            return [$misses[0][0], implode('; and ', array_map(fn ($m, $i) => $i ? lcfirst($m[1]) : $m[1], $misses, array_keys($misses)))];
        }
        [$rule, $why, $km] = $misses[0];
        if ($rule === 'other_city' && ($km === null || $km > self::nearKm($this->app))) {
            return [$rule, $why];
        }
        return null;
    }

    /** One point missed but kept in (the checklist model): its reason, for the note on the application. Else null. */
    public function softMiss(array $cand, ?array $cat, array $role): ?string
    {
        if (self::model($this->app) !== 'checklist') {
            return null;
        }
        $m = $this->misses($cand, $cat, $role);
        return $m && !$this->screenOut($m) ? $m[0][1] : null;
    }

    /**
     * The place rules alone (tiers, local only, within N km): ['other_city', reason] when the candidate lives outside
     * the position's area, else null. The database search uses this on its own (30 Nov 2026): screenFail stops at the
     * first rule broken, so someone failing the B.Com rule would otherwise hide that they also live in another city.
     */
    public function placeFail(array $cand, ?array $cat, array $role, bool $withTiers = true): ?array
    {
        if ($withTiers && ($tiers = Regions::tiersOf($role)) !== null) {
            [$tier, $region] = $this->tierOf($role, $cand);
            if ($tier === 0 && $this->saidNoToMoving($cand, $role)) { // other districts kept unless they won't move (15 Dec 2026)
                return ['other_city', 'Lives in ' . self::regionText($region) . ' and will not move closer; this position takes candidates from ' . Regions::covered($tiers)];
            }
        }
        if (self::scopeOf($role) === 'local') {
            [$where, $city] = $this->whereFrom($role, $cand, $cat);
            if ($where === 'no') {
                return ['other_city', "Lives in $city; this position takes local candidates only"];
            }
        }
        if (self::scopeOf($role) === 'radius') {
            [$where, $city] = $this->whereFrom($role, $cand, $cat);
            $radius = self::radiusOf($role);
            if ($where === 'no' && ($km = $this->kmToOffice($role, $cand)) !== null && $km > $radius) {
                return ['other_city', "Lives in $city, about $km km from the office; this position takes candidates within $radius km"];
            }
        }
        return null;
    }

    /**
     * For the database search only (30 Nov 2026): someone with no city on file who has applied only to positions in
     * other cities (the Pune applicants with no address on their CV) is taken as living there. Screening is unchanged.
     */
    public function onlyAppliedElsewhere(array $cand, ?array $cat, array $role): bool
    {
        if (!in_array(self::scopeOf($role), ['local', 'radius'], true) || $this->whereFrom($role, $cand, $cat)[0] !== 'unknown') {
            return false;
        }
        $places = $this->placesOf($role);
        $locs = array_column($this->app->db->all('SELECT DISTINCT r.location FROM applications a JOIN roles r ON r.id = a.role_id
            WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.id <> ? AND r.location IS NOT NULL AND r.location <> \'\'', [(int) $cand['id'], (int) ($role['id'] ?? 0)]), 'location');
        if (!$locs || !$places) {
            return false;
        }
        foreach ($locs as $loc) {
            if ($this->whereFrom($role, ['location' => $loc] + $cand, null)[0] === 'yes') {
                return false; // applied for something in this city
            }
        }
        return true;
    }

    /**
     * Everyone still being considered on a position (an active stage before Shortlisted: Applied, Under review,
     * Awaiting their reply) who fails the screening rules. With $apply, each is moved to Not suitable with the reason
     * (no email goes to anyone). Returns [app, candidate, name, stage, reason, rule] for each.
     */
    public function screenPosition(int $roleId, bool $apply, int $userId): array
    {
        $db = $this->app->db;
        $role = $db->one('SELECT * FROM roles WHERE id = ? AND is_pool = 0', [$roleId]);
        $ns = FutureMoves::stage($this->app); // Future requirement since 9 Dec 2026, or another open position that suits
        if (!$role || !$ns) {
            return [];
        }
        $out = [];
        $moves = new FutureMoves($this->app);
        foreach ($db->all("SELECT a.*, s.name AS stage_name, c.full_name FROM applications a JOIN stages s ON s.id = a.stage_id JOIN candidates c ON c.id = a.candidate_id
                WHERE a.role_id = ? AND s.kind = 'active' ORDER BY c.full_name", [$roleId]) as $a) {
            if (Shortlists::isShortlisted($this->app, (int) $a['stage_id'])) {
                continue;
            }
            $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$a['candidate_id']]);
            $fail = $this->screenFail($cand, $this->cat->current((int) $a['candidate_id']), $role);
            if (!$fail) {
                continue;
            }
            $out[] = ['app' => (int) $a['id'], 'candidate' => (int) $a['candidate_id'], 'name' => (string) $a['full_name'], 'stage' => (string) $a['stage_name'], 'reason' => $fail[1], 'rule' => $fail[0]];
            if ($apply) {
                $moves->takeOff($a, $fail[1], $userId);
                $db->run('UPDATE applications SET fit_note = ? WHERE id = ?', [mb_substr('Screened out: ' . $fail[1], 0, 255), $a['id']]);
            }
        }
        if ($apply && $out) {
            Audit::log('screening_applied', 'role', $roleId, ['moved' => count($out)]);
        }
        return $out;
    }

    /**
     * People the screening rules moved to Not suitable on a position (the note "Screened out: ..."), with what the
     * checklist model says now: [app id => ['keep' => bool, 'misses' => [[rule, reason, km]], 'why' => reason]]. 4 Dec 2026.
     */
    public function screenedOut(int $roleId): array
    {
        $db = $this->app->db;
        $role = $db->one('SELECT * FROM roles WHERE id = ?', [$roleId]);
        if (!$role) {
            return [];
        }
        $out = [];
        foreach ($db->all("SELECT a.id, a.candidate_id FROM applications a JOIN stages s ON s.id = a.stage_id
                WHERE a.role_id = ? AND s.kind IN ('fail', 'hold') AND a.fit_note LIKE 'Screened out%'", [$roleId]) as $a) {
            $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$a['candidate_id']]);
            if (!$cand) {
                continue;
            }
            $misses = $this->misses($cand, $this->cat->current((int) $a['candidate_id']), $role);
            $o = $this->screenOut($misses);
            $out[(int) $a['id']] = ['keep' => $o === null, 'misses' => $misses, 'why' => $o[1] ?? ($misses[0][1] ?? '')];
        }
        return $out;
    }

    /**
     * Brings screened-out people back to the first stage (Applied), with the point they miss noted as "To check". Only
     * people the rules screened out on this position; nobody is emailed. Returns how many came back. Owner only (the controller checks).
     */
    public function bringBack(int $roleId, array $appIds, int $userId): int
    {
        $db = $this->app->db;
        $first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        $now = $this->screenedOut($roleId);
        $n = 0;
        $mover = new StageMover($this->app);
        foreach (array_unique(array_map('intval', $appIds)) as $id) {
            if (!isset($now[$id]) || !$first) {
                continue;
            }
            $a = $db->one('SELECT * FROM applications WHERE id = ? AND role_id = ?', [$id, $roleId]);
            if (!$a) {
                continue;
            }
            $mover->move($a, $first, 'Brought back from Not suitable: the screening rules screened them out on one point', $userId, true);
            $why = $now[$id]['misses'] ? implode('; ', array_map(fn ($m) => $m[1], $now[$id]['misses'])) : '';
            $db->run('UPDATE applications SET fit_note = ? WHERE id = ?', [$why !== '' ? mb_substr('To check: ' . $why, 0, 255) : null, $id]);
            $n++;
        }
        if ($n) {
            Audit::log('screening_brought_back', 'role', $roleId, ['n' => $n]);
        }
        return $n;
    }

    /**
     * The branch rule on a position that sets branches: [verdict, reason, level], or [null, '', null] when it sets none. Pure.
     * @return array{0: ?string, 1: string, 2: ?string}
     */
    public static function branchVerdict(array $role, array $cand): array
    {
        $codes = EngineeringBranches::fromRole($role);
        return $codes ? EngineeringBranches::verdict($cand['qualifications'] ?? null, $codes) : [null, '', null];
    }

    /** The experience windows by qualification ('degree' => [0, 6], 'diploma' => [2, 7]), or [] when the position has one band. Pure. */
    public static function byQual(array $role): array
    {
        $w = json_decode((string) ($role['exp_by_qual'] ?? ''), true);
        $out = [];
        foreach (['degree', 'diploma'] as $k) {
            if (isset($w[$k][0], $w[$k][1]) && is_numeric($w[$k][0]) && is_numeric($w[$k][1])) {
                $out[$k] = [(float) $w[$k][0], (float) $w[$k][1]];
            }
        }
        return $out;
    }

    /** The window for a level: [min, max]; null when the position has none by qualification; false when it doesn't take that level. Pure. */
    public static function windowFor(array $role, ?string $level): array|false|null
    {
        $w = self::byQual($role);
        if (!$w) {
            return null;
        }
        if ($level === null) {
            // Not known yet (the form asks): the widest window, so nobody is kept out on a guess.
            return [min(array_column($w, 0)), max(array_column($w, 1))];
        }
        return $w[$level] ?? false;
    }

    /** The position with its band (and no allowance) set from the candidate's qualification window. Pure. */
    public static function withWindow(array $role, ?string $level): array
    {
        $w = self::windowFor($role, $level);
        return is_array($w) ? ['exp_min' => $w[0], 'exp_max' => $w[1], 'exp_allow_below' => 0, 'exp_allow_above' => 0] + $role : $role;
    }

    /** "B.E. / B.Tech 0 to 6 years, Diploma 2 to 7 years". Pure. */
    public static function windowsText(array $role): string
    {
        $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
        $out = [];
        foreach (self::byQual($role) as $k => [$a, $b]) {
            $out[] = EngineeringBranches::LEVELS[$k] . ' ' . $f($a) . ' to ' . $f($b) . ' years';
        }
        return implode(', ', $out);
    }

    /** [tier (1 to 3; 0 outside every tier; null not known), region] for a candidate on a position by region. */
    public function tierOf(array $role, array $cand): array
    {
        $region = Regions::of($cand, null, $this->skills());
        return [Regions::tierFor(Regions::tiersOf($role) ?? Regions::DEFAULT_TIERS, $region), $region];
    }

    private static function regionText(?array $r): string
    {
        $parts = $r ? array_values(array_unique(array_filter([$r['district'] ?? null, $r['state'] ?? null]))) : [];
        return $parts ? implode(', ', $parts) : 'an unknown place';
    }

    /** The distance a "within N km" position takes (its own, else 100 km). Pure. */
    public static function radiusOf(array $role): int
    {
        $km = (int) ($role['location_radius_km'] ?? 0);
        return $km > 0 ? $km : self::DEFAULT_RADIUS_KM;
    }

    /**
     * Straight-line km from where the candidate lives (their locality, else their town) to the client's office (its
     * interview address or Maps link, else the job's city centre). Null when either place has no map point.
     */
    public function kmToOffice(array $role, array $cand): ?int
    {
        // By road once Google has answered for this pair, else the straight line (Benjamin, 10 Dec 2026: rules on distance).
        return $this->distanceToOffice($role, $cand)['km'] ?? null;
    }

    /** By road when known, else the straight line. @return array{km: int, straight: int, road: bool}|null */
    public function distanceToOffice(array $role, array $cand): ?array
    {
        $p = $this->pointsToOffice($role, $cand);
        // town_only: their area was not found, so this is from the middle of their town (13 Dec 2026).
        return $p ? Commute::distance($p[0], $p[1]) + ($p[2] ? [] : ['town_only' => true]) : null;
    }

    /** The candidate's map point, the office's, and whether their area (not just their town) was found. @return array{0: array, 1: array, 2: bool}|null */
    private function pointsToOffice(array $role, array $cand): ?array
    {
        $skills = $this->skills();
        $commute = new Commute($skills);
        $cl = $this->app->db->one('SELECT c.interview_address, c.maps_url FROM roles r JOIN clients c ON c.id = r.client_id WHERE r.id = ?', [(int) ($role['id'] ?? 0)]);
        $office = $cl ? $commute->localityIn($cl['interview_address'] ?? null, $cl['maps_url'] ?? null) : null;
        $officePoint = $office ? ($office['point'] ?? Commute::pointOf((string) $office['locality'])) : null;
        $officePoint ??= Commute::pointOf($skills->canonical(trim((string) ($role['location'] ?? '')), 'location'));
        $town = trim((string) ($cand['location'] ?? ''));
        $townPoint = null;
        if ($town !== '') {
            foreach (array_reverse(array_map('trim', explode(',', $town))) as $part) {
                if ($townPoint = Commute::pointOf($skills->canonical($part, 'location')) ?? Commute::pointOf($skills->canonical($part, 'locality'))) {
                    break;
                }
                // Another spelling of a district ("Kanchipuram" for Kancheepuram, 4 Dec 2026: Apsar R had no distance).
                if (($d = Regions::district($part)) !== null && $d !== $part && ($townPoint = Commute::pointOf($skills->canonical($d, 'location')) ?? Commute::pointOf($skills->canonical($d, 'locality')))) {
                    break;
                }
            }
        }
        // Their area: the localities list, told apart by their PIN and town (11 Dec 2026), else the nightly job's point.
        $loc = trim((string) ($cand['locality'] ?? ''));
        $areaPoint = $loc !== '' ? $commute->areaPoint($loc, $townPoint, $cand['pin_code'] ?? null) : null;
        // The area counts only when it is in the town they live in (4 Dec 2026: Sangaralingam, town Tenkasi, area
        // "Chennai" where he works, showed "about 6 km"; the rule and his profile go by Tenkasi, 532 km).
        if ($areaPoint && $townPoint && Commute::km($areaPoint, $townPoint) > 60) {
            $areaPoint = null;
        }
        $candPoint = $areaPoint ?? $townPoint;
        return $officePoint && $candPoint ? [$candPoint, $officePoint, $areaPoint !== null] : null;
    }

    /** The position's city and the other places listed on it, as the dictionary names them (lower case). */
    private function placesOf(array $role): array
    {
        $id = (int) ($role['id'] ?? 0);
        if ($id && isset($this->places[$id])) {
            return $this->places[$id];
        }
        $list = trim((string) ($role['location'] ?? '')) !== '' ? [(string) $role['location']] : [];
        if ($id) {
            foreach ($this->app->db->all("SELECT value FROM role_criteria WHERE role_id = ? AND kind = 'location'", [$id]) as $r) {
                $list[] = (string) $r['value'];
            }
        }
        $out = [];
        foreach ($list as $p) {
            foreach (preg_split('/\s*[,\/;]\s*/', $p) as $part) {
                if (($part = trim($part)) !== '') {
                    $out[] = mb_strtolower($this->skills()->canonical($part, 'location'));
                    $out[] = mb_strtolower($part);
                }
            }
        }
        $out = array_values(array_unique($out));
        if ($id) {
            $this->places[$id] = $out;
        }
        return $out;
    }

    // ---------------------------------------------------------------- routing (switched on)

    /**
     * Routes a categorised candidate (Settings › Categories: On). Returns the positions and pools they
     * were added to, as RoleRouter::route() does. Nothing happens before they are categorised.
     */
    public function route(int $candidateId, ?int $appliedRoleId, int $userId): array
    {
        $db = $this->app->db;
        if ($this->app->setting('routing_enabled', '1') !== '1' || Interest::blocked($this->app, $candidateId)) {
            return [];
        }
        $cat = $this->cat->current($candidateId);
        $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$cat || !$cand) {
            return [];
        }
        $first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
        $hold = (int) $db->col("SELECT id FROM stages WHERE kind = 'hold' AND is_active = 1 ORDER BY sort LIMIT 1");
        $notSuitable = (int) (Stages::id($this->app, Stages::NOT_SUITABLE) ?? 0);
        $future = FutureMoves::stage($this->app); // Recruit's own rules: Future requirement (9 Dec 2026); a client's no stays Not suitable

        // 1. Positions they applied for themselves: someone from another city on a local-only position is parked.
        $applied = $db->all("SELECT a.*, r.title, r.location, r.location_scope, r.location_radius_km, r.exp_min, r.exp_max, r.exp_allow_below, r.exp_allow_above, r.work_mode, r.function_codes, r.ctc_max_lpa, r.notice_max_days, r.id AS rid
            FROM applications a JOIN roles r ON r.id = a.role_id
            WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') AND (a.source IS NULL OR a.source NOT IN ('routed','database'))", [$candidateId]);
        if (!$applied && $appliedRoleId === null && $this->app->setting('auto_sort_unassigned', '1') !== '1') {
            return [];
        }
        // Settled: on a position that takes them, or already being taken forward on one (not filed in a pool).
        $settled = (bool) $db->col("SELECT 1 FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
            WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') AND s.kind = 'active'
              AND (a.stage_id <> ? OR a.source IN ('routed','database')) LIMIT 1", [$candidateId, $first]);
        foreach ($applied as $a) {
            // The whole position (5 Dec 2026): the partial row above had no engineering branches, tiers or experience by
            // qualification, so those rules were not applied when a CV first arrived.
            $role = $db->one('SELECT * FROM roles WHERE id = ?', [(int) $a['rid']]) ?: ['id' => (int) $a['rid']] + $a;
            [$res, $why] = $this->decide($cand, $cat, $role);
            $settled = $settled || $res === 'pipeline';
            // Benjamin, 17 Nov 2026: another city on a local-only position, or not a B.Com where B.Com is needed, is
            // Not suitable straight away (no longer parked as Future requirement). Still filed in their pool below.
            // The checklist model (4 Dec 2026): one point missed stays in, with the point noted; see screenOut().
            $soft = null;
            if (in_array($res, ['other_city', 'not_qualified'], true) && self::model($this->app) === 'checklist') {
                $full = $db->one('SELECT * FROM roles WHERE id = ?', [(int) $a['rid']]) ?: $role;
                $out = $this->screenOut($this->misses($cand, $cat, $full));
                if ($out) {
                    $why = lcfirst($out[1]);
                } else {
                    $soft = $why;
                }
            }
            if ($soft !== null) {
                $db->run('UPDATE applications SET fit_note = ? WHERE id = ?', [mb_substr('To check: ' . $soft, 0, 255), $a['id']]);
            } elseif (in_array($res, ['other_city', 'not_qualified', 'client_rejected'], true) && $notSuitable && (int) $a['stage_id'] === $first) {
                $reason = ucfirst($why) . '.';
                $out = $res === 'client_rejected' || !$future ? $notSuitable : $future;
                $db->update('applications', ['stage_id' => $out, 'stage_reason' => mb_substr($reason, 0, 255), 'stage_reason_at' => date('Y-m-d H:i:s'), 'fit_note' => mb_substr("Screened out: $why", 0, 255)], (int) $a['id']);
                $db->insert('stage_history', ['application_id' => $a['id'], 'from_stage_id' => $first, 'to_stage_id' => $out, 'user_id' => null, 'note' => mb_substr("Screened out automatically: $why", 0, 255)]);
                Audit::log('candidate_screened_out', 'candidate', $candidateId, ['role' => (int) $a['rid'], 'why' => $why]);
            } elseif (in_array($res, ['other_field', 'outside_band', 'experience_unknown'], true)) {
                $db->run('UPDATE applications SET fit_note = ? WHERE id = ?', [mb_substr(ucfirst($why), 0, 255), $a['id']]);
            }
        }

        // 2. Other open positions that take routed CVs, as plan() decides: those whose band they fit, else whose allowance takes them.
        $added = [];
        $m = exp_now($cand);
        $importer = new CandidateImporter($this->app);
        foreach ($this->plan($cand, $cat) as $p) {
            if ($p['on_role'] || $p['result'] !== 'pipeline') {
                continue;
            }
            [$r, $note] = [$p['role'], $p['why']];
            $yrs = $m === null ? 'experience not known' : round($m / 12, 1) . ' yrs ' . ($p['in_band'] ? "fits this position's band" : "is within this position's allowance");
            $text = 'Sorted in by field (' . Categoriser::functionName($this->app, $cat['function_code']) . "): $yrs" . ($note !== '' ? "; $note" : '');
            if (!$importer->attach($candidateId, (int) $r['id'], $userId, 'routed')) {
                continue; // they said "not now" to this position
            }
            $db->run('UPDATE applications SET fit_note = ? WHERE candidate_id = ? AND role_id = ?', [mb_substr($text, 0, 255), $candidateId, $r['id']]);
            $added[] = ['role_id' => (int) $r['id'], 'title' => $r['title']];
        }

        // 3. No open position takes them (a different field, another city, outside the range): filed in the pool
        //    for their field and city, so they are found when one does.
        if (!$added && !$settled && $this->app->setting('talent_pools_enabled', '1') === '1') {
            [$code, $city, $note] = $this->poolFor($cand, $cat);
            $poolId = $this->pool($code, $city);
            if (!$db->col('SELECT id FROM applications WHERE candidate_id = ? AND role_id = ?', [$candidateId, $poolId])) {
                $importer->attach($candidateId, $poolId, $userId, 'routed');
                $db->run('UPDATE applications SET fit_note = ? WHERE candidate_id = ? AND role_id = ?', [mb_substr($note, 0, 255), $candidateId, $poolId]);
                $added[] = ['role_id' => $poolId, 'title' => $this->poolTitle($code, $city), 'pool' => true];
            }
        }
        if ($added) {
            Audit::log('cv_routed', 'candidate', $candidateId, ['to' => array_column($added, 'role_id'), 'by' => 'field']);
        }
        return $added;
    }

    /**
     * What the new rules do with a candidate on every open client position: the result of decide(), with
     * the band preference for positions they would be added to. Someone whose experience fits one
     * position's band (one they're on, or one they'd be added to) is not also added where only the
     * allowance takes them: a 5-year accountant on Accounting Manager is not added to Accounting
     * Associate as well. Positions that don't take routed CVs add nobody. Used by route() and the trial,
     * so both always agree.
     * @return array<int, array{role: array, result: string, why: string, on_role: bool, in_band: bool}>
     */
    public function plan(array $cand, ?array $cat): array
    {
        $db = $this->app->db;
        $m = exp_now($cand);
        $on = array_map('intval', array_column($db->all('SELECT role_id FROM applications WHERE candidate_id = ?', [(int) $cand['id']]), 'role_id'));
        $out = [];
        foreach ($db->all("SELECT * FROM roles WHERE status = 'open' AND is_pool = 0 ORDER BY id") as $r) {
            [$res, $why] = $this->decide($cand, $cat, $r);
            $out[(int) $r['id']] = ['role' => $r, 'result' => $res, 'why' => $why, 'on_role' => in_array((int) $r['id'], $on, true),
                'in_band' => $m === null || RoleRouter::expFit(self::withWindow($r, self::branchVerdict($r, $cand)[2]), $m / 12)[1] === 'in band'];
        }
        $bandFit = null;
        foreach ($out as $p) {
            if ($p['result'] === 'pipeline' && $p['in_band'] && ($p['on_role'] || $p['role']['accepts_routed'])) {
                $bandFit = $p['role']['title'];
                break;
            }
        }
        foreach ($out as &$p) {
            if ($p['on_role'] || $p['result'] !== 'pipeline') {
                continue;
            }
            if (!$p['role']['accepts_routed']) {
                [$p['result'], $p['why']] = ['no_routing', "this position doesn't take CVs sent for others"];
            } elseif (!$p['in_band'] && $bandFit !== null) {
                [$p['result'], $p['why']] = ['band_elsewhere', "fits the band of $bandFit instead"];
            }
        }
        unset($p);
        return $out;
    }

    /** After categorisation (switched on): routing, then Claude's assessment as before (Sonnet re-reads a Haiku-read CV first). */
    public function afterCategorised(int $candidateId): void
    {
        $db = $this->app->db;
        $uid = (int) ($db->col('SELECT uploaded_by FROM cv_files WHERE candidate_id = ? ORDER BY id DESC LIMIT 1', [$candidateId])
            ?: $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1"));
        if ($uid) {
            $this->route($candidateId, null, $uid);
        }
        $fit = new FitAssessor($this->app);
        $model = (string) $db->col("SELECT model FROM cv_ai_reads WHERE candidate_id = ? AND status = 'done' ORDER BY id DESC LIMIT 1", [$candidateId]);
        if (str_contains($model, 'haiku') && $fit->relevantToOpenRole($candidateId)) {
            (new AiReading($this->app))->fullReadFirst($candidateId);
            return;
        }
        if (FitAssessor::enabled($this->app)) {
            $fit->queueForCandidate($candidateId);
        }
    }

    /**
     * Which pool a candidate nobody takes is filed in (17 Nov 2026, Benjamin): the job they applied for decides
     * when the email named one that isn't a position here ("Document Controller, EPC Projects (Chennai)" → the
     * document-control pool for Chennai); otherwise their own field, as Claude read it from their latest job, and
     * the city they live in. Returns [field code, city, the note on the application].
     * @return array{0: string, 1: string, 2: string}
     */
    public function poolFor(array $cand, array $cat): array
    {
        $applied = trim((string) ($cand['applied_for'] ?? ''));
        if ($applied !== '') {
            $code = $this->cat->guessFromTitle(trim((string) preg_replace('/\([^)]*\)\s*$/u', '', $applied)));
            if ($code !== null) {
                $city = MailIntake::cityInTitle($applied) ?: trim((string) $cand['location']);
                return [$code, $city, 'Filed by the job applied for: ' . $applied];
            }
        }
        return [(string) $cat['function_code'], trim((string) $cand['location']), 'Filed by field and city'];
    }

    public function poolTitle(string $code, string $city): string
    {
        return Categoriser::functionName($this->app, $code) . ' · ' . ($city !== '' ? $city : 'City not known');
    }

    /** The talent pool for a field and city, created the first time it is needed. */
    public function pool(string $code, string $city): int
    {
        $db = $this->app->db;
        $title = mb_substr($this->poolTitle($code, $city), 0, 160);
        $id = $db->col('SELECT id FROM roles WHERE is_pool = 1 AND title = ?', [$title]);
        if ($id) {
            return (int) $id;
        }
        $id = (new RoleRouter($this->app))->pool($title);
        $db->update('roles', ['function_codes' => $code, 'location' => $city !== '' ? mb_substr($city, 0, 160) : null], $id);
        return $id;
    }

    // ---------------------------------------------------------------- held for a draft position

    /**
     * People held for a client's draft position (Benjamin, 6 Dec 2026, "5b"): experienced Trainee Technicians apply
     * to the open freshers' position (269) and were turned down there for experience, while their own position
     * (270) waits as a draft for the client's pay. Each night, anyone on one of the client's open positions who fits
     * the draft by its own rules (field or branch, place, qualification, experience) is put on it at the first stage,
     * with a note. Nobody is messaged and nothing goes to the client; the automatic review leaves them alone while it
     * is a draft. When the position opens, they are already on it.
     * Only drafts that take CVs sent for others and have an experience band and a field or branch set, at a client
     * with an open position. Free: no Claude. One line for Scheduled jobs.
     */
    public function holdForDrafts(int $perDraft = 400): string
    {
        $db = $this->app->db;
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        if (!$owner) {
            return '';
        }
        $importer = new CandidateImporter($this->app);
        $out = [];
        foreach ($db->all("SELECT d.* FROM roles d WHERE d.status = 'draft' AND d.is_pool = 0 AND d.accepts_routed = 1
                AND (d.exp_min IS NOT NULL OR d.exp_max IS NOT NULL) AND (COALESCE(d.function_codes, '') <> '' OR COALESCE(d.eng_branches, '') <> '')
                AND EXISTS (SELECT 1 FROM roles o WHERE o.client_id = d.client_id AND o.status = 'open' AND o.is_pool = 0) ORDER BY d.id") as $d) {
            $n = 0;
            foreach ($db->all("SELECT c.* FROM candidates c WHERE c.unreliable_at IS NULL AND c.red_listed_at IS NULL
                    AND EXISTS (SELECT 1 FROM applications a JOIN roles o ON o.id = a.role_id WHERE a.candidate_id = c.id AND o.client_id = ? AND o.status = 'open' AND o.is_pool = 0)
                    AND NOT EXISTS (SELECT 1 FROM applications x WHERE x.candidate_id = c.id AND x.role_id = ?)
                    ORDER BY c.id DESC LIMIT " . (int) $perDraft, [(int) $d['client_id'], (int) $d['id']]) as $cand) {
                [$res, $why] = $this->decide($cand, $this->cat->current((int) $cand['id']), $d);
                if ($res !== 'pipeline' || !$importer->attach((int) $cand['id'], (int) $d['id'], $owner, 'routed')) {
                    continue;
                }
                $m = exp_now($cand);
                $note = 'Held for this position while it is a draft: ' . ($m === null ? 'experience not known' : round($m / 12, 1) . ' yrs') . ($why !== '' ? "; $why" : '');
                $db->run('UPDATE applications SET fit_note = ? WHERE candidate_id = ? AND role_id = ?', [mb_substr($note, 0, 255), $cand['id'], $d['id']]);
                Audit::log('cv_routed', 'candidate', (int) $cand['id'], ['to' => [(int) $d['id']], 'by' => 'draft_hold']);
                $n++;
            }
            if ($n) {
                $out[] = "$n held for {$d['title']}";
            }
        }
        return $out ? 'draft positions: ' . implode('; ', $out) : '';
    }

    // ---------------------------------------------------------------- found in your database

    /**
     * Everyone on file who fits a position by the new rules and isn't on it: 'fits' (the pipeline rules
     * pass) and 'elsewhere' (would fit, but lives in another city and the position is local-only).
     * Free: no Claude. Nobody is added until you say so.
     * @return array{fits: list<array>, elsewhere: list<array>, fields: list<string>}
     */
    public function suggestions(array $role, int $limit = 300): array
    {
        $out = ['fits' => [], 'elsewhere' => [], 'fields' => $this->cat->roleFunctions($role)];
        if (!$out['fields'] || !empty($role['is_pool']) || !in_array($role['status'] ?? 'open', ['open', 'on_hold', 'draft'], true)) {
            return $out;
        }
        $in = implode(',', array_fill(0, count($out['fields']), '?'));
        $rows = $this->app->db->all("SELECT c.*, cc.function_code, cc.secondary_code, cc.specialisation, cc.seniority, cc.preferred_cities, cc.relocation, cc.confidence, cc.source AS cat_source
            FROM candidate_categories cc JOIN candidates c ON c.id = cc.candidate_id
            WHERE cc.is_current = 1 AND (cc.function_code IN ($in) OR cc.secondary_code IN ($in))
              AND " . Contact::putForwardSql('c') . " AND (c.purge_after IS NULL OR c.purge_after >= CURDATE())
              AND c.id NOT IN (SELECT candidate_id FROM applications WHERE role_id = ?)
              AND c.id NOT IN (SELECT candidate_id FROM role_suggestions WHERE role_id = ? AND status = 'dismissed')
              AND c.id NOT IN (SELECT candidate_id FROM cv_requests WHERE status = 'no_answer')
              AND c.hold_campaign_id IS NULL
              AND c.id NOT IN (SELECT q.candidate_id FROM cv_requests q JOIN interest_campaigns ic ON ic.id = q.campaign_id WHERE q.answer = 'keep' AND ic.role_id = ?)
            ORDER BY c.created_at DESC LIMIT 3000", [...$out['fields'], ...$out['fields'], $role['id'], $role['id'], $role['id']]);
        $mid = $role['exp_min'] !== null && $role['exp_max'] !== null ? ((float) $role['exp_min'] + (float) $role['exp_max']) / 2 : null;
        foreach ($rows as $r) {
            [$res, $why] = $this->decide($r, $r, $role);
            if (($res === 'pipeline' || $res === 'other_city') && $this->gate($r) !== null) {
                continue; // no readable CV: nothing to go on yet
            }
            // Someone on another position whose band they fit isn't offered where only the allowance takes them (as routing does).
            if ($res === 'pipeline' && ($this->plan($r, $r)[(int) $role['id']]['result'] ?? 'pipeline') === 'band_elsewhere') {
                continue;
            }
            if ($res === 'pipeline' || $res === 'other_city') {
                $m = exp_now($r);
                $r['why'] = $why;
                $r['in_band'] = $m !== null && RoleRouter::expFit($role, $m / 12)[1] === 'in band';
                $r['distance'] = $m === null || $mid === null ? 99 : abs($m / 12 - $mid);
                $out[$res === 'pipeline' ? 'fits' : 'elsewhere'][] = $r;
            }
        }
        foreach (['fits', 'elsewhere'] as $k) {
            usort($out[$k], fn ($a, $b) => [!$a['in_band'], $a['distance']] <=> [!$b['in_band'], $b['distance']]);
            $out[$k] = array_slice($out[$k], 0, $limit);
        }
        return $out;
    }

    /** Adds people from "Found in your database" to the position (Claude assesses them in the next half-price batch). */
    public function add(int $roleId, array $candidateIds, int $userId): int
    {
        $imp = new CandidateImporter($this->app);
        $n = 0;
        foreach ($candidateIds as $cid) {
            if ($imp->attach((int) $cid, $roleId, $userId, 'database')) {
                $n++;
            }
            $this->app->db->run("INSERT INTO role_suggestions (role_id, candidate_id, status, decided_by) VALUES (?, ?, 'added', ?)
                ON DUPLICATE KEY UPDATE status = 'added', decided_by = VALUES(decided_by), decided_at = NOW()", [$roleId, (int) $cid, $userId]);
        }
        Audit::log('added_from_database', 'role', $roleId, ['n' => $n, 'by' => 'found']);
        return $n;
    }

    /** "Not this one": kept out of the position's list for good. */
    public function dismiss(int $roleId, int $candidateId, int $userId): void
    {
        $this->app->db->run("INSERT INTO role_suggestions (role_id, candidate_id, status, decided_by) VALUES (?, ?, 'dismissed', ?)
            ON DUPLICATE KEY UPDATE status = 'dismissed', decided_by = VALUES(decided_by), decided_at = NOW()", [$roleId, $candidateId, $userId]);
    }

    // ---------------------------------------------------------------- the trial

    /**
     * Records what the old rules did and what the new ones would do for one candidate on every open
     * position. Changes nothing else.
     */
    public function recordTrial(int $candidateId): int
    {
        $db = $this->app->db;
        $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$cand) {
            return 0;
        }
        $cat = $this->cat->current($candidateId);
        $fit = new FitAssessor($this->app);
        $n = 0;
        $plan = $this->plan($cand, $cat);
        $gate = $this->gate($cand);
        foreach ($plan as $p) {
            $role = $p['role'];
            $a = $db->one('SELECT a.id, s.kind FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.candidate_id = ? AND a.role_id = ?', [$candidateId, $role['id']]);
            if (!$a) {
                [$old, $oldWhy] = ['not_on_role', 'not added'];
            } elseif ($a['kind'] !== 'active') {
                [$old, $oldWhy] = ['closed', 'moved on, held or not suitable'];
            } else {
                [$ok, $why] = $fit->relevance((int) $a['id'], 'keywords');
                [$old, $oldWhy] = $ok ? ['pipeline', ''] : ['on_role', $why];
            }
            [$new, $newWhy] = $gate ?? [$p['result'], $p['why']];
            $db->run('INSERT INTO routing_trial (candidate_id, role_id, old_result, old_reason, new_result, new_reason, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE old_result = VALUES(old_result), old_reason = VALUES(old_reason), new_result = VALUES(new_result), new_reason = VALUES(new_reason), updated_at = NOW()',
                [$candidateId, $role['id'], $old, mb_substr($oldWhy, 0, 255), $new, mb_substr($newWhy, 0, 255)]);
            $n++;
        }
        return $n;
    }

    /** The trial for everyone categorised (after a position changes). Free. */
    public function recordTrialForAll(): int
    {
        $n = 0;
        foreach ($this->app->db->all('SELECT DISTINCT candidate_id FROM candidate_categories WHERE is_current = 1') as $r) {
            $this->recordTrial((int) $r['candidate_id']);
            $n++;
        }
        return $n;
    }

    /**
     * The trial in numbers, per open position: agree (both on the pipeline, or both not), would join,
     * would leave; with the people who differ. Ones already moved on are left out.
     */
    public function trialSummary(int $limit = 150): array
    {
        $db = $this->app->db;
        $out = [];
        foreach ($db->all("SELECT id, title, location, location_scope, location_radius_km, exp_min, exp_max, work_mode, function_codes FROM roles WHERE status = 'open' AND is_pool = 0 ORDER BY id") as $r) {
            $rows = $db->all("SELECT t.*, c.full_name, c.location FROM routing_trial t JOIN candidates c ON c.id = t.candidate_id WHERE t.role_id = ? AND t.old_result <> 'closed'", [$r['id']]);
            $s = ['role' => $r, 'both' => 0, 'neither' => 0, 'join' => [], 'leave' => [], 'by_reason' => []];
            foreach ($rows as $t) {
                $oldIn = $t['old_result'] === 'pipeline';
                $newIn = $t['new_result'] === 'pipeline';
                if ($oldIn && $newIn) {
                    $s['both']++;
                } elseif (!$oldIn && !$newIn) {
                    $s['neither']++;
                } elseif ($newIn) {
                    $s['join'][] = $t;
                } else {
                    $s['leave'][] = $t;
                    $s['by_reason'][$t['new_result']] = ($s['by_reason'][$t['new_result']] ?? 0) + 1;
                }
            }
            $s['join_n'] = count($s['join']);
            $s['leave_n'] = count($s['leave']);
            $s['join'] = array_slice($s['join'], 0, $limit);
            $s['leave'] = array_slice($s['leave'], 0, $limit);
            $out[] = $s;
        }
        return $out;
    }

    private function skills(): Skills
    {
        return $this->skills ??= new Skills($this->app->db);
    }
}
