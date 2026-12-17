<?php

declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Undo after "Not suitable" (Benjamin, 17 Dec 2026; agreed 15 Dec with the position page rework).
 *
 * Not suitable can do more than move one row: this client's backups close and the candidate may be put on other
 * clients' positions (StageMover::closedByYou). So the moment before the move is marked, everything that happened to
 * this candidate's applications in that one request is collected, and Undo puts it all back:
 * - every stage move is reversed, newest first, but only where the application is still at the stage it was moved to;
 * - a position they were newly put on is taken off again, unless something has happened on it since;
 * - best-fit entries made in the same request are marked undone on Reports › Changed by Recruit.
 * Nothing is ever sent to the candidate by Not suitable or by this Undo. The offer lives in the session of the person
 * who moved it, for 15 minutes, and works once.
 */
final class StageUndo
{
    public const MINUTES = 15;

    /** The ids to compare against after the move. */
    public static function mark(App $app): array
    {
        $db = $app->db;
        $max = fn (string $t) => (int) ($db->col("SELECT COALESCE(MAX(id), 0) FROM `$t`") ?: 0);
        try {
            $ac = $max('auto_changes');
        } catch (\PDOException) {
            $ac = null; // before update 107
        }
        return ['hist' => $max('stage_history'), 'app' => $max('applications'), 'ac' => $ac];
    }

    /** What changed for this candidate since $mark, kept in the session with an Undo offer shown on the next page. */
    public static function offer(App $app, array $a, array $mark, string $back): void
    {
        $db = $app->db;
        $cid = (int) $a['candidate_id'];
        $moves = $db->all('SELECT h.id, h.application_id, h.from_stage_id, h.to_stage_id FROM stage_history h
            JOIN applications a ON a.id = h.application_id WHERE h.id > ? AND a.candidate_id = ? ORDER BY h.id', [$mark['hist'], $cid]);
        if (!$moves) {
            return;
        }
        $new = array_map('intval', array_column($db->all('SELECT id FROM applications WHERE id > ? AND candidate_id = ?', [$mark['app'], $cid]), 'id'));
        $ac = [];
        if ($mark['ac'] !== null) {
            $ac = array_map('intval', array_column($db->all("SELECT id FROM auto_changes WHERE id > ? AND candidate_id = ? AND kind = 'best_fit'", [$mark['ac'], $cid]), 'id'));
        }
        $name = (string) ($db->col('SELECT full_name FROM candidates WHERE id = ?', [$cid]) ?: 'the candidate');
        $_SESSION['stage_undo'] = [
            'token' => bin2hex(random_bytes(12)), 'at' => time(), 'show' => true,
            'app_id' => (int) $a['id'], 'candidate_id' => $cid, 'name' => $name, 'back' => $back,
            'moves' => array_map(fn ($m) => array_map('intval', $m), $moves),
            'new_apps' => $new, 'auto_changes' => $ac, 'hist_max' => (int) max(array_column($moves, 'id')),
        ];
    }

    /** The offer to show on this page, once. Null when there is none. */
    public static function toShow(): ?array
    {
        $u = $_SESSION['stage_undo'] ?? null;
        if (!is_array($u) || empty($u['show'])) {
            return null;
        }
        $_SESSION['stage_undo']['show'] = false;
        return self::fresh($u, time()) ? $u : null;
    }

    /** Still inside the 15 minutes. Pure. */
    public static function fresh(array $u, int $now): bool
    {
        return isset($u['at']) && $now - (int) $u['at'] <= self::MINUTES * 60;
    }

    /**
     * Puts it all back. Returns [ok, message, back path].
     * @return array{0: bool, 1: string, 2: string}
     */
    public static function undo(App $app, string $token, int $userId): array
    {
        $u = $_SESSION['stage_undo'] ?? null;
        if (!is_array($u) || !hash_equals((string) ($u['token'] ?? ''), $token)) {
            return [false, 'There is nothing to undo, or it was already undone.', ''];
        }
        unset($_SESSION['stage_undo']);
        $back = (string) ($u['back'] ?? '');
        if (!self::fresh($u, time())) {
            return [false, 'Too late to undo here (' . self::MINUTES . ' minutes have passed). Change the stage on the candidate page instead.', $back];
        }
        $db = $app->db;
        $mover = new StageMover($app);
        $new = array_map('intval', (array) ($u['new_apps'] ?? []));
        $after = (int) ($u['hist_max'] ?? 0);
        $kept = 0;
        $takenOff = 0;
        // A position they were newly put on: taken off again, unless something has happened on it since.
        foreach ($new as $appId) {
            if ($db->col('SELECT 1 FROM stage_history WHERE application_id = ? AND id > ?', [$appId, $after])) {
                $kept++;
                continue;
            }
            $takenOff += $db->run('DELETE FROM applications WHERE id = ? AND candidate_id = ?', [$appId, (int) $u['candidate_id']])->rowCount();
        }
        $put = 0;
        foreach (array_reverse((array) ($u['moves'] ?? [])) as $m) {
            if (in_array((int) $m['application_id'], $new, true) || empty($m['from_stage_id'])) {
                continue;
            }
            $a = $db->one('SELECT * FROM applications WHERE id = ?', [(int) $m['application_id']]);
            if (!$a || (int) $a['stage_id'] !== (int) $m['to_stage_id']) {
                $kept++;
                continue; // moved again since: left as it is
            }
            $mover->move($a, (int) $m['from_stage_id'], 'Undone: Not suitable taken back', $userId, true);
            $put++;
        }
        if ($ids = array_map('intval', (array) ($u['auto_changes'] ?? []))) {
            $db->run('UPDATE auto_changes SET undone_at = NOW(), undone_by = ? WHERE undone_at IS NULL AND id IN (' . implode(',', $ids) . ')', [$userId]);
        }
        Audit::log('stage_undone', 'candidate', (int) $u['candidate_id'], ['application' => (int) $u['app_id'], 'put_back' => $put, 'taken_off' => $takenOff, 'kept' => $kept]);
        if ($put === 0 && $takenOff === 0) {
            return [false, 'Nothing was undone: ' . $u['name'] . ' has been moved on since. Change the stage on the candidate page instead.', $back];
        }
        $msg = 'Undone: ' . $u['name'] . ' is back where they were' . ($takenOff ? ', and taken off the ' . $takenOff . ' other position' . ($takenOff === 1 ? '' : 's') . ' they had been put on' : '') . '.'
            . ($kept ? ' ' . $kept . ' change' . ($kept === 1 ? ' was' : 's were') . ' left as ' . ($kept === 1 ? 'it is' : 'they are') . ', because ' . ($kept === 1 ? 'it has' : 'they have') . ' moved on since.' : '');
        return [true, $msg, $back];
    }
}
