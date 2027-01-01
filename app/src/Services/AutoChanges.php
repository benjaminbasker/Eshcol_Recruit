<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * What Recruit changed by itself instead of asking (A1-A4, Benjamin 11 Dec 2026: "Why should I interfere?"), each with
 * an Undo on Reports › Changed by Recruit:
 *  - new_word:      a job title or software 3+ CVs use, added to the dictionary (A1);
 *  - wording:       Claude's other wordings for a position's must-have, added to the dictionary (A2);
 *  - cv_correction: a candidate's details corrected from Claude's re-reading of their CV (A3);
 *  - rule_change:   a small screening-rule change your own decisions pointed to (A4);
 *  - facts:         facts for candidates filled from a position's job description (12 Dec 2026).
 * Undo puts back what was there, unless that detail was changed again since (then it says so and leaves it).
 */
final class AutoChanges
{
    public const KINDS = [
        'new_word' => 'New word', 'wording' => 'Other wording', 'cv_correction' => 'CV detail corrected', 'rule_change' => 'Screening rule changed', 'facts' => 'Facts from a job description',
        'same_person' => 'Same person joined',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function record(string $kind, string $summary, array $undo, ?int $roleId = null, ?int $candidateId = null): int
    {
        $id = $this->app->db->insert('auto_changes', ['kind' => $kind, 'summary' => mb_substr($summary, 0, 400),
            'undo_data' => json_encode($undo, JSON_UNESCAPED_UNICODE), 'role_id' => $roleId, 'candidate_id' => $candidateId]);
        Audit::log('auto_change', $candidateId ? 'candidate' : ($roleId ? 'role' : null), $candidateId ?? $roleId, ['kind' => $kind, 'id' => $id]);
        return $id;
    }

    /** Newest first, for Reports. */
    public function recent(int $limit = 100, ?string $kind = null): array
    {
        return $this->app->db->all('SELECT a.*, c.full_name, r.title AS role_title FROM auto_changes a
            LEFT JOIN candidates c ON c.id = a.candidate_id LEFT JOIN roles r ON r.id = a.role_id'
            . ($kind ? ' WHERE a.kind = ?' : '') . ' ORDER BY a.id DESC LIMIT ' . (int) $limit, $kind ? [$kind] : []);
    }

    /** Counts in the last $days, by kind (for the line on My day and Reports). */
    public function counts(int $days = 7): array
    {
        $out = [];
        foreach ($this->app->db->all('SELECT kind, COUNT(*) n FROM auto_changes WHERE undone_at IS NULL AND created_at > NOW() - INTERVAL ? DAY GROUP BY kind', [$days]) as $r) {
            $out[$r['kind']] = (int) $r['n'];
        }
        return $out;
    }

    /** Puts back what was there. Returns a line for the flash message. */
    public function undo(int $id, int $userId): string
    {
        $db = $this->app->db;
        $a = $db->one('SELECT * FROM auto_changes WHERE id = ?', [$id]);
        if (!$a) {
            return 'That change is no longer on record.';
        }
        if ($a['undone_at']) {
            return 'Already undone.';
        }
        $u = json_decode((string) $a['undo_data'], true) ?: [];
        $msg = match ($a['kind']) {
            'new_word', 'wording' => isset($u['phrase_key']) ? (new RequirementTerms($this->app))->undoLearnt($u, (int) ($a['role_id'] ?? 0)) : $this->undoWords($u),
            'cv_correction' => $this->undoColumns('candidates', (int) ($u['candidate_id'] ?? 0), $u),
            'rule_change' => $this->undoColumns('roles', (int) ($u['role_id'] ?? 0), $u),
            'facts' => $this->undoFacts($u),
            'best_fit' => $this->undoStage($u, $userId),
            default => 'Nothing to undo.',
        };
        $db->run('UPDATE auto_changes SET undone_at = NOW(), undone_by = ? WHERE id = ?', [$userId, $id]);
        Audit::log('auto_change_undone', null, null, ['id' => $id, 'kind' => $a['kind'], 'by' => $userId]);
        return $msg;
    }

    private function undoWords(array $u): string
    {
        $db = $this->app->db;
        $terms = array_values(array_filter(array_map('strval', (array) ($u['terms'] ?? []))));
        $n = 0;
        foreach ($terms as $t) {
            $n += $db->run("DELETE FROM skills_dictionary WHERE term = ? AND source IN ('learnt', 'claude')", [mb_strtolower($t)])->rowCount();
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($u['suggestion_ids'] ?? []))));
        if ($ids) {
            // Ignored, so it isn't added again by itself.
            $db->run("UPDATE dictionary_suggestions SET status = 'ignored', updated_at = NOW() WHERE id IN (" . implode(',', $ids) . ')');
        }
        return "Undone: $n word(s) taken out of the dictionary; they won't be added again by themselves.";
    }

    /** Facts filled from a job description: taken out again, and the ones they replaced put back. */
    /** A best-fit move (15 Dec 2026): the application goes back to the stage it was at. */
    private function undoStage(array $u, int $userId): string
    {
        $a = $this->app->db->one('SELECT * FROM applications WHERE id = ?', [(int) ($u['application_id'] ?? 0)]);
        if (!$a || empty($u['stage_id'])) {
            return 'Not undone: the record is no longer there.';
        }
        (new StageMover($this->app))->move($a, (int) $u['stage_id'], 'Undone from Reports › Changed by Recruit', $userId, true);
        return 'Put back where it was.';
    }

    private function undoFacts(array $u): string
    {
        $db = $this->app->db;
        $new = array_values(array_filter(array_map('intval', (array) ($u['fact_ids'] ?? []))));
        $old = array_values(array_filter(array_map('intval', (array) ($u['restore_ids'] ?? []))));
        $n = $new ? $db->run('UPDATE fact_items SET active = 0 WHERE active = 1 AND id IN (' . implode(',', $new) . ')')->rowCount() : 0;
        $b = $old ? $db->run('UPDATE fact_items SET active = 1 WHERE active = 0 AND id IN (' . implode(',', $old) . ')')->rowCount() : 0;
        return "Undone: $n fact(s) taken out" . ($b ? ", $b earlier one(s) put back" : '') . '.';
    }

    /** $u: ['before' => [col => value], 'after' => [col => value]]. A column changed again since is left as it is. */
    private function undoColumns(string $table, int $id, array $u): string
    {
        $db = $this->app->db;
        $row = $id ? $db->one("SELECT * FROM `$table` WHERE id = ?", [$id]) : null;
        if (!$row) {
            return 'Not undone: the record is no longer there.';
        }
        $put = [];
        $kept = [];
        foreach ((array) ($u['before'] ?? []) as $col => $old) {
            if (!array_key_exists($col, $row)) {
                continue;
            }
            $after = $u['after'][$col] ?? null;
            if ((string) $row[$col] === (string) $after || ($row[$col] === null && $after === null)) {
                $put[$col] = $old;
            } else {
                $kept[] = $col;
            }
        }
        if ($put) {
            $db->update($table, $put, $id);
        }
        return 'Undone: ' . count($put) . ' detail(s) put back' . ($kept ? '; ' . count($kept) . ' left as they are, because they were changed again since' : '') . '.';
    }

    /** The columns of a row that differ between two snapshots: [before, after]. Pure. */
    public static function diff(array $before, array $after, array $cols): array
    {
        $b = $a = [];
        foreach ($cols as $c) {
            $x = $before[$c] ?? null;
            $y = $after[$c] ?? null;
            if ((string) $x !== (string) $y || ($x === null) !== ($y === null)) {
                $b[$c] = $x;
                $a[$c] = $y;
            }
        }
        return [$b, $a];
    }
}
