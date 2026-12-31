<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Controllers\DecisionController;

/**
 * The one way an application changes stage (audit S3, 16 Nov 2026): the offer and joining approvals, the stage
 * history, the HRMS joining record and the placement all happen here, whichever button moved it.
 */
final class StageMover
{
    public function __construct(private App $app) {}

    /** Why this move is not allowed yet (offer or joining approval), or null. */
    public function blocked(int $appId, int $to): ?string
    {
        // A talent pool is not a job (9 Dec 2026: an offer message went out naming "Eshcol talent pool"): nobody is
        // sent, interviewed, offered or joined from one. Put them on the position first.
        if ($this->app->db->col('SELECT r.is_pool FROM applications a JOIN roles r ON r.id = a.role_id WHERE a.id = ?', [$appId])
            && array_filter([Stages::SUBMITTED, Stages::INTERVIEW, Stages::OFFER, Stages::JOINED, Stages::CLIENT_REJECTED], fn ($k) => Stages::is($this->app, $to, $k))) {
            return 'This is a talent pool, not a position, so nobody can be sent, interviewed, offered or joined from it. Put them on the position (Move to, below) and change the stage there.';
        }
        return DecisionController::offerBlocked($this->app, $appId, $to) ?? DecisionController::joinBlocked($this->app, $appId, $to);
    }

    /**
     * Moves it (callers check blocked() first). Returns messages worth showing the person who moved it.
     * @return list<string>
     */
    /**
     * The same decision on the candidate's other positions with the same client (Benjamin, 17 Nov 2026: "when I review
     * a CV I check for both jobs"). Future requirement on one → Future requirement on the others, with the same note.
     * Under review, Shortlisted or later on one → Not suitable on the others ("taken forward for X instead").
     * Only positions still in play there (an active stage before Shortlisted) change; nobody is emailed.
     * Returns the messages to show.
     */
    public function mirror(array $a, int $to, ?string $note, int $userId, bool $byOwner): array
    {
        $db = $this->app->db;
        $toStage = $db->one('SELECT id, name, kind FROM stages WHERE id = ?', [$to]);
        if (!$toStage) {
            return [];
        }
        $role = $db->one('SELECT id, title, client_id FROM roles WHERE id = ?', [$a['role_id']]);
        if (!$role) {
            return [];
        }
        $future = Stages::is($this->app, $to, Stages::FUTURE);
        $forward = !$future && $toStage['kind'] === 'active'
            && (Shortlists::isShortlisted($this->app, $to) || Stages::is($this->app, $to, Stages::RECOMMENDED) || (Stages::id($this->app, Stages::REVIEW) !== null ? Stages::is($this->app, $to, Stages::REVIEW) : (bool) preg_match('/review|screen/i', (string) $toStage['name'])));
        if (!$future && !$forward) {
            return [];
        }
        // Taken forward on one: the others at this client wait as backups (15 Dec 2026), no longer Not suitable.
        $target = $future ? $to : (int) (Stages::id($this->app, Stages::BACKUP) ?? Stages::id($this->app, Stages::NOT_SUITABLE) ?? 0);
        if (!$target) {
            return [];
        }
        $isBackup = Stages::is($this->app, $target, Stages::BACKUP);
        $why = $future ? ('Same as for ' . $role['title'] . ($note !== null && trim($note) !== '' ? ': ' . trim($note) : ''))
            : ($isBackup ? 'Also fits: taken forward for ' . $role['title'] . ' instead' : 'Taken forward for ' . $role['title'] . ' instead');
        $msgs = [];
        foreach ($db->all("SELECT a.*, r.title FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
                WHERE a.candidate_id = ? AND a.id <> ? AND r.client_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold')
                  AND (s.kind = 'active' OR (? = 1 AND s.code = ?))",
                [$a['candidate_id'], $a['id'], $role['client_id'], $future ? 1 : 0, Stages::BACKUP]) as $other) {
            if (Shortlists::isShortlisted($this->app, (int) $other['stage_id']) || (int) $other['stage_id'] === $target) {
                continue; // already taken forward there: you decide that one yourself
            }
            $this->move($other, $target, mb_substr($why, 0, 255), $userId, $byOwner);
            $msgs[] = 'Also on ' . $other['title'] . ': ' . ($future ? 'Future requirement (same as here)' : ($isBackup ? 'a backup' : 'Not suitable') . ' (taken forward for ' . $role['title'] . ' instead)') . '.';
        }
        if ($msgs) {
            Audit::log('stage_mirrored', 'candidate', (int) $a['candidate_id'], ['from_role' => (int) $role['id'], 'to' => $target, 'n' => count($msgs)]);
        }
        return $msgs;
    }

    /**
     * A hard rejection ("Rejected: insufficient information") is a verdict on the person, not the role
     * (Benjamin, 18 Nov 2026: profile won't help us at all, insufficient details, or an attitude problem).
     * It red-lists them (kept off every future position, any client - see Contact::canPutForward) and
     * closes every other OPEN application they have with any client, not just this one. An application
     * already Shortlisted or further is left for you to decide, since a client may already be in process.
     * Returns the messages to show.
     */
    public function redList(array $a, int $to, ?string $note, int $userId, bool $byOwner): array
    {
        if (!Stages::is($this->app, $to, Stages::REJECTED)) {
            return [];
        }
        $db = $this->app->db;
        $cand = $db->one('SELECT id, red_listed_at FROM candidates WHERE id = ?', [$a['candidate_id']]);
        if (!$cand) {
            return [];
        }
        if (!$cand['red_listed_at']) {
            (new RedList($this->app))->mark((int) $cand['id'], (string) $note, $userId);
        }
        $why = mb_substr('Red-listed' . ($note !== null && trim($note) !== '' ? ': ' . trim($note) : ''), 0, 255);
        $msgs = [];
        foreach ($db->all("SELECT a.*, r.title FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
                WHERE a.candidate_id = ? AND a.id <> ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') AND s.kind = 'active'",
                [$a['candidate_id'], $a['id']]) as $other) {
            if (Shortlists::isShortlisted($this->app, (int) $other['stage_id'])) {
                $msgs[] = 'Also on ' . $other['title'] . ': already Shortlisted or further - decide that one yourself.';
                continue;
            }
            $this->move($other, $to, $why, $userId, $byOwner);
            $msgs[] = 'Also closed on ' . $other['title'] . ': red-listed.';
        }
        return $msgs;
    }

    /**
     * "Rejected by client" (Benjamin, 20 Nov 2026): recorded on the candidate, so their CV is never sent to that
     * client again. Their other open applications with the same client close too (same stage); one already
     * Shortlisted or further there is left for you to decide. Other clients are not affected.
     * Returns the messages to show.
     */
    public function clientRejected(array $a, int $to, ?string $note, int $userId, bool $byOwner): array
    {
        if (!Stages::is($this->app, $to, Stages::CLIENT_REJECTED)) {
            return [];
        }
        $db = $this->app->db;
        $role = $db->one('SELECT r.id, r.title, r.client_id, cl.name AS client FROM roles r JOIN clients cl ON cl.id = r.client_id WHERE r.id = ?', [$a['role_id']]);
        if (!$role) {
            return [];
        }
        (new ClientRejections($this->app))->fromStage($a, $note, $userId);
        $msgs = ['Recorded: ' . $role['client'] . ' turned them down. Their CV won\'t be sent to ' . $role['client'] . ' again.'];
        $why = mb_substr('Rejected by ' . $role['client'] . ' for ' . $role['title'], 0, 255);
        foreach ($db->all("SELECT a.*, r.title FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id
                WHERE a.candidate_id = ? AND a.id <> ? AND r.client_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') AND (s.kind = 'active' OR s.code = ?)",
                [$a['candidate_id'], $a['id'], $role['client_id'], Stages::BACKUP]) as $other) {
            if (Shortlists::isShortlisted($this->app, (int) $other['stage_id'])) {
                $msgs[] = 'Also on ' . $other['title'] . ': already Shortlisted or further - decide that one yourself.';
                continue;
            }
            $this->move($other, $to, $why, $userId, $byOwner);
            $msgs[] = 'Also closed on ' . $other['title'] . ': rejected by the same client.';
        }
        // Straight on to other clients' open positions they fit (15 Dec 2026).
        if ($put = (new FutureMoves($this->app))->elsewhere((int) $a['candidate_id'], (int) $a['role_id'], 'turned down by ' . $role['client'], $userId, (int) $role['client_id'])) {
            (new BestFit($this->app))->settle((int) $a['candidate_id'], $userId);
            $msgs[] = 'Put on ' . implode(', ', $put) . ' with other clients.';
        }
        return $msgs;
    }

    /**
     * Your own Not suitable (Benjamin, 15 Dec 2026): about that job, not the person. The backups at this client close
     * (never the same client), and they go straight on to other clients' open positions they fit. A withdrawal or no
     * reply closes this client's backups too. Returns the messages to show.
     */
    public function closedByYou(array $a, int $to, int $userId): array
    {
        $codes = [Stages::NOT_SUITABLE, Stages::WITHDREW, Stages::NO_RESPONSE];
        if (!array_filter($codes, fn ($c) => Stages::is($this->app, $to, $c))) {
            return [];
        }
        $msgs = (new BestFit($this->app))->settle((int) $a['candidate_id'], $userId);
        if (Stages::is($this->app, $to, Stages::NOT_SUITABLE)) {
            $role = $this->app->db->one('SELECT id, title, client_id FROM roles WHERE id = ?', [$a['role_id']]);
            if ($role && ($put = (new FutureMoves($this->app))->elsewhere((int) $a['candidate_id'], (int) $role['id'], 'Not suitable for ' . $role['title'], $userId, (int) $role['client_id']))) {
                (new BestFit($this->app))->settle((int) $a['candidate_id'], $userId);
                $msgs[] = 'Put on ' . implode(', ', $put) . ' with other clients.';
            }
        }
        return $msgs;
    }

    public function move(array $a, int $to, ?string $note, int $userId, bool $byOwner): array
    {
        $db = $this->app->db;
        $appId = (int) $a['id'];
        if ($to === (int) $a['stage_id']) {
            return [];
        }
        $closing = (bool) $db->col("SELECT kind IN ('fail','hold') FROM stages WHERE id = ?", [$to]);
        // Analyser 5b: a reason for taking forward someone Claude called Weak (only while the extra analysers are on).
        $weakForward = !$closing && Agreement::extrasOn($this->app) && Agreement::isForward($this->app, $to) && Agreement::claudeWeak($this->app, $appId);
        $kept = Agreement::keptReason($closing, $weakForward, Agreement::isForward($this->app, (int) $a['stage_id']), $note, $a['stage_reason'] ?? null);
        $db->update('applications', ['stage_id' => $to, 'stage_reason' => $kept,
            'stage_reason_at' => $kept === null ? null : ($kept === ($a['stage_reason'] ?? null) ? ($a['stage_reason_at'] ?? date('Y-m-d H:i:s')) : date('Y-m-d H:i:s'))], $appId);
        $db->insert('stage_history', ['application_id' => $appId, 'from_stage_id' => $a['stage_id'], 'to_stage_id' => $to, 'user_id' => $userId, 'note' => $note]);
        Audit::log('stage_changed', 'candidate', (int) $a['candidate_id'], ['role' => $a['role_id'], 'to' => $to]);
        $msgs = [];
        if (!(new Migrator($this->app))->pending()) {
            // "Joined" writes the joining record for the HRMS; leaving it withdraws it.
            if (Stages::is($this->app, $to, Stages::JOINED)) {
                if ((new Joinings($this->app))->record($appId, $userId)) {
                    $msgs[] = 'Joined. Their joining record is ready for the HRMS (under Joinings).';
                }
            } else {
                $db->run("UPDATE joinings SET status = 'withdrawn' WHERE application_id = ? AND status IN ('ready', 'downloaded')", [$appId]);
            }
            (new WaMessages($this->app))->afterStage($appId, $to);
            $pid = (new Placements($this->app))->afterStage($appId, $to);
            // Every opening filled: the position is archived (1 Dec 2026); "Bring back" reopens it if it comes again.
            if (Stages::is($this->app, $to, Stages::JOINED)) {
                $r = $db->one('SELECT id, positions, status, is_pool FROM roles WHERE id = ?', [$a['role_id']]);
                $joined = (int) $db->col('SELECT COUNT(*) FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.role_id = ? AND s.kind = \'success\'', [$a['role_id']]);
                if ($r && !$r['is_pool'] && in_array($r['status'], ['open', 'on_hold'], true) && $joined >= max(1, (int) $r['positions'])) {
                    $db->run("UPDATE roles SET status = 'filled', closed_at = CURDATE() WHERE id = ?", [$r['id']]);
                    Audit::log('role_archived', 'role', (int) $r['id'], ['joined' => $joined, 'auto' => true]);
                    $msgs[] = 'Every opening on this position is filled, so the position is archived. Bring it back from Roles › Archived if it comes again.';
                    // Everyone else on it moves on by itself (9 Dec 2026): another open position that suits, else Future requirement.
                    if ($moved = (new FutureMoves($this->app))->positionFilled((int) $r['id'], $userId)) {
                        $msgs[] = $moved . ' other ' . ($moved === 1 ? 'person' : 'people') . ' on it moved to Future requirement (or to another open position that suits them). Nobody was sent a message.';
                    }
                }
            }
            if ($pid && $byOwner && in_array((string) $db->col('SELECT status FROM placements WHERE id = ?', [$pid]), ['offer', 'joined'], true)) {
                $msgs[] = 'Add the offer and joining details in the Placement box under this position.';
            }
        }
        return $msgs;
    }
}
