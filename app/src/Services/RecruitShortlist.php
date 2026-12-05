<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Recruit's shortlist for you (audit C2, 5 Dec 2026, Benjamin: "instead of a draft to the client, give your shortlist to
 * me / the recruiter. I will review and then decide"). For each open position, the best of the approved candidates
 * (Under review): checklist with no misses, fewest points to check, highest score. Nothing goes to the client: you
 * move the ones you agree with to Shortlisted, and the usual "Send a shortlist" picks them up.
 */
final class RecruitShortlist
{
    public function __construct(private readonly App $app)
    {
    }

    /** How many to offer: three per opening, at least 3, at most 10. */
    public static function size(array $role): int
    {
        return max(3, min(10, 3 * max(1, (int) ($role['positions'] ?? 1))));
    }

    /**
     * The picks for a position, best first.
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
        $db = $this->app->db;
        $role = $db->one("SELECT * FROM roles WHERE id = ? AND is_pool = 0 AND status = 'open'", [$roleId]);
        $review = Stages::id($this->app, Stages::REVIEW);
        if (!$role || !$review) {
            return [];
        }
        $rows = $db->all("SELECT a.id, a.candidate_id, COALESCE(a.override_score, a.score) AS eff, c.full_name
            FROM applications a JOIN candidates c ON c.id = a.candidate_id
            WHERE a.role_id = ? AND a.stage_id = ? AND " . Contact::putForwardSql('c') . "
              AND " . ClientRejections::notRejectedSql($this->app, 'c', (string) (int) $role['client_id']) . "
              AND NOT EXISTS (SELECT 1 FROM shortlist_items i WHERE i.application_id = a.id)
            ORDER BY eff DESC LIMIT 80", [$roleId, $review]);
        $ck = new ScreeningChecklist($this->app);
        $out = [];
        foreach ($rows as $r) {
            $c = $ck->forApplication((int) $r['id']);
            if (!$c || $c['misses'] > 0) {
                continue;
            }
            $ok = $check = [];
            foreach ($c['lines'] as $l) {
                if ($l['state'] === ScreeningChecklist::OK) {
                    $ok[] = $l['label'];
                } elseif ($l['state'] !== ScreeningChecklist::MISS) {
                    $check[] = $l['label'] . ': ' . $l['text'];
                }
            }
            $out[] = ['application_id' => (int) $r['id'], 'candidate_id' => (int) $r['candidate_id'], 'full_name' => (string) $r['full_name'],
                'score' => (int) $r['eff'], 'checks' => count($check), 'why' => 'Meets ' . count($ok) . ' of ' . count($c['lines']) . ($ok ? ': ' . implode(', ', $ok) : ''),
                'to_check' => $check];
        }
        usort($out, fn ($x, $y) => [$x['checks'], -$x['score']] <=> [$y['checks'], -$y['score']]);
        return array_slice($out, 0, self::size($role));
    }

    /**
     * Open positions with picks waiting, for My day: [role id, title, client, count]. $scope limits to the user's own
     * positions the same way as the rest of My day.
     */
    public function waiting(string $scope = '1=1'): array
    {
        $out = [];
        foreach ($this->app->db->all("SELECT r.id, r.title, cl.name AS client FROM roles r JOIN clients cl ON cl.id = r.client_id
                WHERE r.status = 'open' AND r.is_pool = 0 AND $scope ORDER BY r.id") as $r) {
            $n = count($this->picks((int) $r['id']));
            if ($n) {
                $out[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'client' => (string) $r['client'], 'count' => $n];
            }
        }
        return $out;
    }
}
