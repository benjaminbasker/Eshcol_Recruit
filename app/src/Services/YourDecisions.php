<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * Learning from your decisions (A5, Benjamin 11 Dec 2026: "Build A1 to A9"). Each time Claude reads a CV for a
 * position (the full assessment and the kind-of-work check), it also sees Benjamin's recent decisions on that
 * position where the screening and he disagreed, or where he gave a reason:
 *  - a Recruit decision he reversed (someone it took off that he brought back, or one it approved that he turned down);
 *  - his own turn-downs with his remark;
 *  - his thumbs up / down on a checklist, with his note.
 * Blind, like everything Claude sees: no names or contact details, only the kind of work, years and qualification.
 * The list is frozen at the start of each week (Monday 00:00), so Claude's instructions change at most once a week
 * and assessments already sent are not redone because of a new decision.
 */
final class YourDecisions
{
    public const MAX = 20;
    public const NOTE_CHARS = 200;

    public function __construct(private readonly App $app)
    {
    }

    /** Monday 00:00 of the week $today falls in. Pure. */
    public static function weekStart(?string $today = null): string
    {
        $t = strtotime(($today ?? date('Y-m-d')) . ' 00:00:00');
        return date('Y-m-d 00:00:00', strtotime('-' . ((int) date('N', $t) - 1) . ' days', $t));
    }

    /**
     * The decisions on a position up to $before, newest first.
     * @return list<array{kind: string, application_id: int, candidate_id: int, note: string, recruit: string, when: string}>
     */
    public function forRole(int $roleId, ?string $before = null): array
    {
        $before ??= self::weekStart();
        $db = $this->app->db;
        $tag = AutoReview::TAG . ':%';
        $out = [];
        // Decisions by hand on this position (not Recruit's own), with what Recruit had decided before, if anything.
        foreach ($db->all("SELECT h.id, h.application_id, h.note, h.created_at, s.kind, a.candidate_id
                FROM stage_history h JOIN applications a ON a.id = h.application_id JOIN stages s ON s.id = h.to_stage_id
                WHERE a.role_id = ? AND h.user_id IS NOT NULL AND (h.note IS NULL OR h.note NOT LIKE ?) AND h.created_at < ?
                  AND s.kind IN ('fail', 'hold', 'active')
                ORDER BY h.id DESC LIMIT 200", [$roleId, $tag, $before]) as $h) {
            $prior = $db->one("SELECT h2.note, s2.kind FROM stage_history h2 JOIN stages s2 ON s2.id = h2.to_stage_id
                WHERE h2.application_id = ? AND h2.id < ? AND h2.note LIKE ? ORDER BY h2.id DESC LIMIT 1", [$h['application_id'], $h['id'], $tag]);
            $note = trim((string) $h['note']);
            $own = $note !== '' && !self::systemNote($note);
            $by =$prior ? (str_contains((string) $prior['note'], 'nothing flagged') ? 'approved' : ($prior['kind'] === 'active' ? null : 'took off')) : null;
            if ($by === 'took off' && $h['kind'] === 'active') {
                $out[] = ['kind' => 'brought_back', 'recruit' => self::recruitWhy((string) $prior['note'])] + self::row($h, $own ? $note : '');
            } elseif ($by === 'approved' && $h['kind'] !== 'active') {
                $out[] = ['kind' => 'turned_down', 'recruit' => 'approved them'] + self::row($h, $own ? $note : '');
            } elseif ($h['kind'] !== 'active' && $own) {
                $out[] = ['kind' => 'turned_down', 'recruit' => ''] + self::row($h, $note);
            }
        }
        // Thumbs on the screening checklist.
        try {
            foreach ($db->all("SELECT f.application_id, f.verdict, f.note, COALESCE(f.updated_at, f.created_at) AS created_at, a.candidate_id
                    FROM screening_feedback f JOIN applications a ON a.id = f.application_id
                    WHERE a.role_id = ? AND COALESCE(f.updated_at, f.created_at) < ? AND (f.verdict = 'down' OR f.note IS NOT NULL)
                    ORDER BY f.id DESC LIMIT 100", [$roleId, $before]) as $f) {
                $out[] = ['kind' => $f['verdict'] === 'down' ? 'checklist_wrong' : 'checklist_right', 'recruit' => '']
                    + self::row($f, trim((string) $f['note']));
            }
        } catch (\PDOException) {
            // screening_feedback arrives with update 089
        }
        // 12 Dec 2026: thumbs and comments on single points, one decision per person listing each point.
        try {
            $pts = [];
            foreach ($db->all("SELECT f.application_id, f.point, f.verdict, f.note, f.state, f.line_text, COALESCE(f.updated_at, f.created_at) AS created_at, a.candidate_id
                    FROM screening_point_feedback f JOIN applications a ON a.id = f.application_id
                    WHERE a.role_id = ? AND COALESCE(f.updated_at, f.created_at) < ? AND (f.verdict = 'down' OR f.note IS NOT NULL)
                    ORDER BY f.id DESC LIMIT 200", [$roleId, $before]) as $f) {
                $id = (int) $f['application_id'];
                $pts[$id] ??= ['kind' => 'points', 'recruit' => '', 'points' => []] + self::row($f, '');
                $pts[$id]['points'][] = ['said' => (string) $f['line_text'], 'verdict' => (string) $f['verdict'], 'note' => trim((string) $f['note'])];
                $pts[$id]['when'] = max($pts[$id]['when'], (string) $f['created_at']);
            }
            // Point comments are the most specific: they come before a whole-list thumb on the same person.
            foreach ($pts as $p) {
                $p['when'] .= '~';
                $out[] = $p;
            }
        } catch (\PDOException) {
            // screening_point_feedback arrives with update 108
        }
        usort($out, fn ($a, $b) => strcmp($b['when'], $a['when']));
        // One line per person: the newest decision on them, carrying any point comments on them too.
        $keep = [];
        foreach ($out as $d) {
            $id = $d['application_id'];
            if (!isset($keep[$id])) {
                $keep[$id] = $d;
            } elseif (!empty($d['points']) && empty($keep[$id]['points'])) {
                $keep[$id]['points'] = $d['points'];
            }
        }
        return array_slice(array_values($keep), 0, self::MAX);
    }

    private static function row(array $h, string $note): array
    {
        return ['application_id' => (int) $h['application_id'], 'candidate_id' => (int) $h['candidate_id'], 'note' => $note, 'when' => (string) $h['created_at']];
    }

    /** Notes Recruit writes itself on a hand move ("Moved by the client", "Bulk: ..."), not a reason of his. Pure. */
    public static function systemNote(string $note): bool
    {
        return (bool) preg_match('/^(Bulk|Moved|Auto|Client|Portal|Shortlist|Imported|Merged|Added$|Round \d|Kept for future requirements$|Details reviewed and approved|From Recruit|Said they are no longer interested|Brought back from|Rejected: insufficient information)/i', $note);
    }

    /** What Recruit's own note gave as the reason ("By Recruit: Expected salary: 9 L ..." → "Expected salary: 9 L ..."). Pure. */
    public static function recruitWhy(string $note): string
    {
        $why = trim(preg_replace('/^' . preg_quote(AutoReview::TAG, '/') . ':\s*/', '', $note));
        return 'took them off (' . mb_strimwidth($why, 0, 140, '…') . ')';
    }

    /** The block Claude sees, or '' when there is nothing yet. */
    public function block(int $roleId, ?string $before = null): string
    {
        $rows = $this->forRole($roleId, $before);
        if (!$rows) {
            return '';
        }
        $db = $this->app->db;
        $lines = [];
        foreach ($rows as $i => $d) {
            $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$d['candidate_id']]);
            if (!$c) {
                continue;
            }
            $lines[] = ($i + 1) . '. ' . self::line($d, $c, $this->workOf($d['application_id']));
        }
        if (!$lines) {
            return '';
        }
        return "THE RECRUITER'S OWN RECENT DECISIONS ON THIS POSITION\n"
            . "Where the recruiter disagreed with the screening, or gave a reason. Learn the pattern they show (what they accept and what they don't), "
            . "then judge this candidate on their own CV. These are other people, not this candidate.\n" . implode("\n", $lines);
    }

    /** One decision as Claude reads it: blind. Pure. */
    public static function line(array $d, array $c, string $work = ''): string
    {
        $m = exp_now($c);
        $who = trim(implode('; ', array_filter([
            $work !== '' ? 'background: ' . $work : null,
            $m !== null ? 'experience: ' . round($m / 12, 1) . ' years' : null,
            trim((string) ($c['qualifications'] ?? '')) !== '' ? 'qualification: ' . mb_strimwidth(trim((string) $c['qualifications']), 0, 80, '…') : null,
        ])));
        $what = match ($d['kind']) {
            'brought_back' => 'Recruit ' . $d['recruit'] . '; the recruiter BROUGHT THEM BACK',
            'turned_down' => ($d['recruit'] !== '' ? 'Recruit ' . $d['recruit'] . '; ' : '') . 'the recruiter TURNED THEM DOWN',
            'checklist_wrong' => 'the recruiter said the screening checklist was WRONG for them',
            'points' => 'the recruiter marked points of the screening checklist',
            default => 'the recruiter said the screening checklist was RIGHT for them',
        };
        $note = $d['note'] !== '' ? FitAssessor::blind(mb_strimwidth($d['note'], 0, self::NOTE_CHARS, '…'), $c) : '';
        $pts = [];
        foreach (array_slice((array) ($d['points'] ?? []), 0, 7) as $p) {
            $pn = $p['note'] !== '' ? FitAssessor::blind(mb_strimwidth($p['note'], 0, self::NOTE_CHARS, '…'), $c) : '';
            $pts[] = '"' . FitAssessor::blind(mb_strimwidth($p['said'], 0, 160, '…'), $c) . '" was '
                . ($p['verdict'] === 'down' ? 'WRONG' : ($p['verdict'] === 'up' ? 'RIGHT' : 'commented on')) . ($pn !== '' ? ' ("' . $pn . '")' : '');
        }
        return ($who !== '' ? "A candidate ($who): " : 'A candidate: ') . $what . ($note !== '' ? '. Their reason: "' . $note . '"' : '')
            . ($pts ? '. Checklist points: ' . implode('; ', $pts) : '') . '.';
    }

    private function workOf(int $applicationId): string
    {
        try {
            return trim((string) $this->app->db->col("SELECT cv_work FROM suitability_checks WHERE application_id = ? AND status = 'done'", [$applicationId]));
        } catch (\PDOException) {
            return '';
        }
    }
}
