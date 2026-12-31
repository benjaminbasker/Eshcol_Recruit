<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Candidates already on file who fit a role, best first (design doc §2.11). Used by the matches page, the weekly summary,
 * "Add all relevant", the morning sweep and the search that runs when a position is created. On a position limited by
 * place, people who live outside it are left out (30 Nov 2026).
 */
final class Matcher
{
    public function __construct(private readonly App $app)
    {
    }

    /** @return array<int, array{cand: array, score: int, breakdown: array}> */
    public function forRole(array $role, int $limit = 30, ?string $addedSince = null): array
    {
        $db = $this->app->db;
        $id = (int) $role['id'];
        $criteria = $db->all('SELECT kind, value FROM role_criteria WHERE role_id = ?', [$id]);
        $importer = new CandidateImporter($this->app);
        $skills = $importer->skills();

        // Narrow the field cheaply first: anyone with a must-have skill, or whose CV mentions one.
        $musts = array_column(array_filter($criteria, fn ($c) => $c['kind'] === 'must'), 'value');
        // Where they live (30 Nov 2026, Benjamin: "already in database but local candidate"). On a position that takes
        // local candidates, people within N km, or tiers, those who live elsewhere are left out BEFORE ranking, and the
        // narrowing reads the whole database rather than the first 400: with hundreds of Pune accountants on file,
        // the Chennai ones for a Chennai position were being cut off before they were ever scored.
        $routing = new FunctionRouting($this->app);
        $scope = empty($role['is_pool']) ? FunctionRouting::scopeOf($role) : 'open';
        $byPlace = in_array($scope, ['local', 'radius', 'tiers'], true) || Regions::tiersOf($role) !== null;
        $cap = $byPlace ? 5000 : 400;
        $pool = [];
        $base = 'SELECT DISTINCT c.id FROM candidates c
                 WHERE ' . Contact::putForwardSql('c') . ' AND (c.purge_after IS NULL OR c.purge_after >= CURDATE())
                   AND c.id NOT IN (SELECT candidate_id FROM applications WHERE role_id = ?)
                   AND ' . ClientRejections::notRejectedSql($this->app, 'c', '(SELECT client_id FROM roles WHERE id = ' . $id . ')')
                 . ($addedSince ? ' AND c.created_at >= ?' : '');
        $args = $addedSince ? [$id, $addedSince] : [$id];
        if ($musts) {
            $canon = array_unique(array_map(fn ($m) => $skills->canonical($m), $musts));
            $in = implode(',', array_fill(0, count($canon), '?'));
            foreach ($db->all("$base AND c.id IN (SELECT candidate_id FROM candidate_skills WHERE skill IN ($in)) LIMIT $cap", [...$args, ...$canon]) as $r) {
                $pool[$r['id']] = true;
            }
            $terms = [];
            foreach ($musts as $m) {
                foreach ($skills->termsFor($m) as $t) {
                    if (mb_strlen($t) >= 3) {
                        $terms[] = '"' . str_replace('"', '', $t) . '"';
                    }
                }
            }
            // Then the words that count beside another ("sales engineers" for sales team leadership, 30 Dec 2026), in the
            // room that is left: the scorer below decides whether the other half is there.
            $beside = [];
            foreach ($musts as $m) {
                foreach ($skills->rulesFor($m) as $rule) {
                    foreach ((array) ($rule['b'] ?? []) as $t) {
                        if (mb_strlen($t) >= 3) {
                            $beside[] = '"' . str_replace('"', '', $t) . '"';
                        }
                    }
                }
            }
            foreach ([$terms, $beside] as $words) {
                $room = $cap - count($pool);
                if (!$words || ($words === $beside && $room <= 0)) {
                    continue;
                }
                foreach ($db->all("$base AND c.id IN (SELECT candidate_id FROM cv_files WHERE MATCH(text) AGAINST (? IN BOOLEAN MODE)) LIMIT " . ($words === $beside ? $room : $cap), [...$args, implode(' ', array_unique($words))]) as $r) {
                    $pool[$r['id']] = true;
                }
            }
        } else {
            foreach ($db->all("$base ORDER BY c.created_at DESC LIMIT $cap", $args) as $r) {
                $pool[$r['id']] = true;
            }
        }

        $results = [];
        $categoriser = $byPlace ? new Categoriser($this->app) : null;
        foreach (array_keys($pool) as $cid) {
            $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$cid]);
            if ($categoriser) {
                $cat = $categoriser->current((int) $cid);
                if ($routing->placeFail($cand, $cat, $role) !== null || $routing->onlyAppliedElsewhere($cand, $cat, $role)) {
                    continue; // lives outside the position's area, or (no city on file) applied only to jobs elsewhere
                }
            }
            $text = (string) $db->col('SELECT text FROM cv_files WHERE candidate_id = ? AND text IS NOT NULL ORDER BY id DESC LIMIT 1', [$cid]);
            $s = $importer->scorer()->score($role, $criteria, $cand, $text, [], $importer->scoreContext($role, $cand));
            $results[] = ['cand' => $cand, 'score' => $s['score'], 'breakdown' => $s['breakdown']];
        }
        usort($results, fn ($a, $b) => [$b['score'], count($b['breakdown']['nice'])] <=> [$a['score'], count($a['breakdown']['nice'])]);
        return array_slice($results, 0, $limit);
    }
}
