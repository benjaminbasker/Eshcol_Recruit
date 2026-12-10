<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Interview scorecards (10 Dec 2026, plan 9.3). Each position has 3 to 5 criteria, filled in by themselves from the
 * position's requirements the first time they are needed (changeable on the position). Each interview is scored 1 to 5
 * on each criterion, by Eshcol on the candidate's page and by the client in the portal, side by side.
 */
final class Scorecards
{
    public const MIN = 3;
    public const MAX = 5;
    public const SCALE = [1 => 'Poor', 2 => 'Below what we need', 3 => 'Meets what we need', 4 => 'Good', 5 => 'Excellent'];

    public function __construct(private readonly App $app)
    {
    }

    /** The position's criteria, made from its requirements the first time. @return list<array{id:int, label:string}> */
    public function criteria(int $roleId): array
    {
        $db = $this->app->db;
        $rows = $db->all('SELECT id, label FROM role_score_criteria WHERE role_id = ? ORDER BY sort, id', [$roleId]);
        if ($rows) {
            return $rows;
        }
        foreach ($this->suggested($roleId) as $i => $label) {
            $db->run('INSERT INTO role_score_criteria (role_id, label, sort) VALUES (?, ?, ?)', [$roleId, $label, $i]);
        }
        return $db->all('SELECT id, label FROM role_score_criteria WHERE role_id = ? ORDER BY sort, id', [$roleId]);
    }

    /** Criteria from the position: its critical requirements, then its must-haves, then the general ones, 3 to 5. */
    public function suggested(int $roleId): array
    {
        $db = $this->app->db;
        $own = array_merge(
            array_column($db->all('SELECT text FROM role_requirements WHERE role_id = ? ORDER BY critical DESC, sort, id LIMIT 3', [$roleId]), 'text'),
            array_column($db->all("SELECT value FROM role_criteria WHERE role_id = ? AND kind = 'must' ORDER BY sort, id LIMIT 3", [$roleId]), 'value'));
        $out = [];
        foreach ($own as $t) {
            $t = self::short((string) $t);
            if ($t !== '' && !in_array(mb_strtolower($t), array_map('mb_strtolower', $out), true) && count($out) < 3) {
                $out[] = $t;
            }
        }
        // Then the general ones: two more, at least three in all, at most five.
        $target = max(self::MIN, min(self::MAX, count($out) + 2));
        foreach (['Communication', 'Attitude and fit with the team', 'Knowledge of the work'] as $g) {
            if (count($out) < $target) {
                $out[] = $g;
            }
        }
        return $out;
    }

    /** A requirement as a short criterion: its first clause, at most 80 characters. Pure. */
    public static function short(string $t): string
    {
        $t = trim(preg_replace('/\s+/', ' ', $t));
        $t = preg_split('/[.;:(]| - /', $t)[0] ?? $t;
        return mb_strimwidth(trim($t, " ,"), 0, 80, '…');
    }

    /** Changes the position's criteria (3 to 5 lines). A line kept in its place keeps its scores. @return ?string an error */
    public function setCriteria(int $roleId, array $labels, int $userId): ?string
    {
        $labels = array_values(array_filter(array_map(fn ($l) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $l)), 0, 80), $labels), fn ($l) => $l !== ''));
        if (count($labels) < self::MIN || count($labels) > self::MAX) {
            return 'Give ' . self::MIN . ' to ' . self::MAX . ' things to score.';
        }
        $db = $this->app->db;
        $have = $db->all('SELECT id, label FROM role_score_criteria WHERE role_id = ? ORDER BY sort, id', [$roleId]);
        $db->tx(function () use ($db, $have, $labels, $roleId) {
            foreach ($labels as $i => $label) {
                if (isset($have[$i])) {
                    $db->run('UPDATE role_score_criteria SET label = ?, sort = ? WHERE id = ?', [$label, $i, $have[$i]['id']]);
                } else {
                    $db->run('INSERT INTO role_score_criteria (role_id, label, sort) VALUES (?, ?, ?)', [$roleId, $label, $i]);
                }
            }
            foreach (array_slice($have, count($labels)) as $gone) {
                $db->run('DELETE FROM role_score_criteria WHERE id = ?', [$gone['id']]);
            }
        });
        Audit::log('scorecard_criteria_saved', 'role', $roleId, ['labels' => $labels, 'by' => $userId]);
        return null;
    }

    /**
     * Saves one scorer's scores for an interview: criterion id => 1..5 (empty or 0 clears it).
     * @return int how many scores were saved
     */
    public function score(int $interviewId, string $byType, int $byId, array $scores): int
    {
        $db = $this->app->db;
        $roleId = (int) $db->col('SELECT a.role_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$interviewId]);
        if (!$roleId || !in_array($byType, ['eshcol', 'client'], true)) {
            return 0;
        }
        $valid = array_map('intval', array_column($this->criteria($roleId), 'id'));
        $n = 0;
        foreach ($scores as $crit => $v) {
            $crit = (int) $crit;
            $v = (int) $v;
            if (!in_array($crit, $valid, true)) {
                continue;
            }
            if ($v < 1 || $v > 5) {
                $db->run('DELETE FROM interview_scores WHERE interview_id = ? AND criterion_id = ? AND by_type = ? AND by_id = ?', [$interviewId, $crit, $byType, $byId]);
                continue;
            }
            $db->run('INSERT INTO interview_scores (interview_id, criterion_id, by_type, by_id, score) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE score = VALUES(score)', [$interviewId, $crit, $byType, $byId, $v]);
            $n++;
        }
        if ($n) {
            Audit::log('interview_scored', 'interview', $interviewId, ['by' => $byType, 'n' => $n]);
        }
        return $n;
    }

    /** One scorer's own scores for an interview: criterion id => score. */
    public function mine(int $interviewId, string $byType, int $byId): array
    {
        return array_map('intval', array_column($this->app->db->all('SELECT criterion_id, score FROM interview_scores WHERE interview_id = ? AND by_type = ? AND by_id = ?',
            [$interviewId, $byType, $byId]), 'score', 'criterion_id'));
    }

    /**
     * The interview's scores side by side: each criterion with Eshcol's and the client's average (null when not scored),
     * and the overall average of each.
     * @return array{rows: list<array{label:string, eshcol:?float, client:?float}>, eshcol:?float, client:?float}
     */
    public function summary(int $interviewId): array
    {
        $db = $this->app->db;
        $roleId = (int) $db->col('SELECT a.role_id FROM interviews i JOIN applications a ON a.id = i.application_id WHERE i.id = ?', [$interviewId]);
        $avg = [];
        foreach ($db->all('SELECT criterion_id, by_type, AVG(score) AS s FROM interview_scores WHERE interview_id = ? GROUP BY criterion_id, by_type', [$interviewId]) as $r) {
            $avg[(int) $r['criterion_id']][$r['by_type']] = round((float) $r['s'], 1);
        }
        $rows = [];
        foreach ($roleId ? $this->criteria($roleId) : [] as $c) {
            $rows[] = ['label' => $c['label'], 'eshcol' => $avg[(int) $c['id']]['eshcol'] ?? null, 'client' => $avg[(int) $c['id']]['client'] ?? null];
        }
        $mean = function (string $k) use ($rows): ?float {
            $v = array_filter(array_column($rows, $k), fn ($x) => $x !== null);
            return $v ? round(array_sum($v) / count($v), 1) : null;
        };
        return ['rows' => $rows, 'eshcol' => $mean('eshcol'), 'client' => $mean('client')];
    }

    /** Can this interview be scored yet: held, or its time has passed. Pure. */
    public static function scorable(array $iv): bool
    {
        return in_array($iv['status'] ?? '', ['done'], true)
            || (($iv['status'] ?? '') === 'booked' && !empty($iv['starts_at']) && strtotime((string) $iv['starts_at']) <= time());
    }
}
