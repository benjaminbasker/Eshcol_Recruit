<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * How long candidate data is kept, and how it is deleted.
 *
 * Rolling period: the clock restarts whenever the candidate is in contact (applies
 * again, sends a new CV, has details confirmed with them). Someone active stays;
 * someone silent for the whole period comes up for deletion.
 *
 * Nobody is deleted silently: candidates whose time is up go to a review list, and
 * anyone in an active stage on an open role is never due.
 */
final class Retention
{
    public function __construct(private readonly App $app)
    {
    }

    public function months(): int
    {
        return max(6, min(120, (int) $this->app->setting('retention_months', '60')));
    }

    /** Restart a candidate's clock after contact with them. */
    public function touch(int $candidateId): void
    {
        $this->app->db->run('UPDATE candidates SET last_activity_at = NOW(), purge_after = DATE_ADD(CURDATE(), INTERVAL ? MONTH) WHERE id = ?',
            [$this->months(), $candidateId]);
    }

    /** Recalculate every candidate's date, e.g. after the period is changed in Settings. */
    public function recalculateAll(): int
    {
        return $this->app->db->run('UPDATE candidates SET purge_after = DATE_ADD(DATE(COALESCE(last_activity_at, created_at)), INTERVAL ? MONTH)
                                    WHERE retention_note IS NULL', [$this->months()])->rowCount();
    }

    /** Candidates whose time is up and who are not currently in play on an open role. */
    public function due(int $limit = 500): array
    {
        return $this->app->db->all("
            SELECT c.id, c.full_name, c.purge_after, c.last_activity_at, c.created_at, c.do_not_contact
            FROM candidates c
            WHERE c.purge_after < CURDATE()
              AND NOT EXISTS (
                SELECT 1 FROM applications a JOIN stages s ON s.id = a.stage_id JOIN roles r ON r.id = a.role_id
                WHERE a.candidate_id = c.id AND s.kind = 'active' AND r.status IN ('open','on_hold') AND r.is_pool = 0)
            ORDER BY c.purge_after LIMIT " . (int) $limit);
    }

    public function dueCount(): int
    {
        return count($this->due(5000));
    }

    /** Keeps someone for another full period, with a reason (e.g. they asked to stay on file). */
    public function extend(int $candidateId, string $reason): void
    {
        $this->app->db->run('UPDATE candidates SET purge_after = DATE_ADD(CURDATE(), INTERVAL ? MONTH), retention_note = ? WHERE id = ?',
            [$this->months(), mb_substr($reason, 0, 255), $candidateId]);
        Audit::log('retention_extended', 'candidate', $candidateId, ['reason' => $reason]);
    }

    /**
     * Permanently deletes a candidate: database rows, stored CV files, and their copies
     * in the off-site backup. With $suppress, keeps one-way hashes of their email and
     * phone so a future CV from them is flagged "asked to be removed".
     */
    public function delete(int $candidateId, string $reason, bool $suppress = false): void
    {
        $db = $this->app->db;
        $c = $db->one('SELECT id, email_norm, phone_norm, phone, unreliable_at, unreliable_reason FROM candidates WHERE id = ?', [$candidateId]);
        if (!$c) {
            return;
        }
        $files = $db->all('SELECT storage_path, sha256, ext, backed_up_at FROM cv_files WHERE candidate_id = ?', [$candidateId]);
        // Branded copies made for client shortlists hold the same personal data, so they go too.
        $branded = array_column($db->all('SELECT i.branded_path FROM shortlist_items i JOIN applications a ON a.id = i.application_id
                                          WHERE a.candidate_id = ? AND i.branded_path IS NOT NULL', [$candidateId]), 'branded_path');
        if ($suppress) {
            foreach (['email' => $c['email_norm'], 'phone' => $c['phone_norm']] as $kind => $v) {
                if ($v) {
                    $db->run('INSERT IGNORE INTO suppression (hash, kind, reason) VALUES (?, ?, ?)', [self::hash($v), $kind, mb_substr($reason, 0, 40)]);
                }
            }
        }
        if ($c['unreliable_at']) {
            foreach (['email' => $c['email_norm'], 'phone' => $c['phone_norm']] as $kind => $v) {
                if ($v) {
                    $db->run('INSERT IGNORE INTO suppression (hash, kind, reason) VALUES (?, ?, ?)', [self::hash($v), $kind, 'unreliable:' . ($c['unreliable_reason'] ?: 'other') . ':' . substr((string) $c['unreliable_at'], 0, 7)]);
                }
            }
        }
        // Audit R4 (16 Nov 2026): the off-site copies to delete are written down first, and crossed off only when the
        // off-site store confirms, so a failure (or no connection right now) is retried by the off-site job.
        $keys = array_map(fn ($f) => Backup::cvKey($f['sha256'], $f['ext']), array_filter($files, fn ($f) => $f['backed_up_at']));
        $listed = !(new Migrator($this->app))->pending(); // the list exists from update 060
        $db->tx(function () use ($db, $keys, $candidateId, $listed, $c) {
            foreach ($listed ? $keys : [] as $k) {
                $db->run('INSERT IGNORE INTO remote_deletions (remote_key) VALUES (?)', [$k]);
            }
            self::eraseTraces($db, $c);
            $db->run('DELETE FROM notes WHERE entity_type = \'candidate\' AND entity_id = ?', [$candidateId]);
            $db->run('DELETE FROM candidates WHERE id = ?', [$candidateId]);
        });
        foreach ($branded as $p) {
            @unlink($this->app->storage($p));
        }
        foreach ($files as $f) {
            @unlink($this->app->storage($f['storage_path']));
        }
        if ($keys && $listed) {
            (new Backup($this->app))->retryDeletions($keys);
        } elseif ($keys && ($remote = Backup::remote($this->app))) {
            foreach ($keys as $k) {
                try {
                    $remote->delete($k);
                } catch (\Throwable $e) {
                    \Eshcol\Ats\App::logError('old backup removal', $e);
                }
            }
        }
        // Only the id and reason are logged: no name, email or file name survives deletion.
        Audit::log('candidate_deleted', 'candidate', $candidateId, ['reason' => $reason, 'suppressed' => $suppress]);
    }

    /** A joining record with nobody in it, in the shape the HRMS expects. */
    public const EMPTY_JOINING = '{"format":"eshcol.joining","version":1,"person":{"full_name":"(removed)"},"job":{},"source_ref":{}}';

    /**
     * Stage 4 (9 Dec 2026, DPDP): the rows that are not removed with the person by the database itself. WhatsApp messages
     * both ways, email delivery records, the CV-inbox log (kept only as "an email was read", so it is never imported again),
     * upload lists, client turn-downs, the AI's suitability checks and the website form's answers. An HRMS exit record is
     * an employment record: it stays, without the link to them. A placement (invoice) record keeps its name for the accounts.
     * Audit H2 (24 Dec 2026): also the automatic WhatsApp replies, what they asked before we knew them, the answer trial,
     * what Recruit changed by itself on their record, and the copy of a joining record made for the HRMS.
     * tests/erasure-test.php fails when a new table holds a person's number, email or id and is not cleared here.
     */
    public static function eraseTraces(\Eshcol\Ats\Db $db, array $c): void
    {
        $id = (int) $c['id'];
        $wa = WaBridge::number((string) ($c['phone'] ?? '')) ?? WaBridge::number((string) ($c['phone_norm'] ?? ''));
        $db->run('DELETE FROM whatsapp_queue WHERE candidate_id = ?' . ($wa ? ' OR to_number = ?' : ''), $wa ? [$id, $wa] : [$id]);
        // Before the inbox goes: these point to its messages.
        foreach (['wa_auto_replies', 'stranger_answers'] as $t) {
            $db->run("DELETE FROM $t WHERE inbox_id IN (SELECT id FROM whatsapp_inbox WHERE candidate_id = ?)" . ($wa ? ' OR from_number = ?' : ''), $wa ? [$id, $wa] : [$id]);
        }
        $db->run('DELETE FROM wa_auto_replies WHERE candidate_id = ?', [$id]);
        $db->run('DELETE FROM answer_trials WHERE candidate_id = ?' . ($wa ? ' OR from_number = ?' : ''), $wa ? [$id, $wa] : [$id]);
        $db->run('DELETE FROM auto_changes WHERE candidate_id = ?', [$id]);
        $wa && $db->run('DELETE FROM wa_list_people WHERE number = ?', [substr($wa, -10)]); // on an Excel list messaged on WhatsApp (1 Jan 2027)
        // The HRMS reads this record: emptied but still valid, so one it has not imported yet is marked withdrawn there and its copy emptied too.
        $db->run("UPDATE joinings SET full_name = '(removed)', payload = ?, status = IF(status IN ('ready', 'downloaded'), 'withdrawn', status) WHERE candidate_id = ?", [self::EMPTY_JOINING, $id]);
        $db->run('DELETE FROM whatsapp_inbox WHERE candidate_id = ?' . ($wa ? ' OR from_number = ?' : ''), $wa ? [$id, $wa] : [$id]);
        $email = (string) ($c['email_norm'] ?? '');
        $db->run('DELETE FROM email_events WHERE candidate_id = ?' . ($email !== '' ? ' OR to_email = ?' : ''), $email !== '' ? [$id, $email] : [$id]);
        $db->run("UPDATE mail_intake SET from_email = NULL, from_name = NULL, subject = NULL, detail = '(details removed)', candidate_ids = NULL
            WHERE FIND_IN_SET(?, candidate_ids)" . ($email !== '' ? ' OR from_email = ?' : ''), $email !== '' ? [$id, $email] : [$id]);
        $db->run("UPDATE upload_items SET filename = '(removed)', message = NULL, candidate_id = NULL, cv_file_id = NULL WHERE candidate_id = ?", [$id]);
        $db->run('DELETE FROM client_rejections WHERE candidate_id = ?', [$id]);
        $db->run('DELETE FROM suitability_checks WHERE candidate_id = ?', [$id]);
        $db->run('UPDATE dictionary_suggestions SET candidate_id = NULL WHERE candidate_id = ?', [$id]);
        $db->run('UPDATE hrms_exits SET candidate_id = NULL, application_id = NULL WHERE candidate_id = ?', [$id]);
    }

    /** Was this email or phone on file for someone who asked to be removed? */
    public function isSuppressed(?string $email, ?string $phone): bool
    {
        $hashes = array_filter([$email ? self::hash(mb_strtolower($email)) : null, $phone ? self::hash($phone) : null]);
        if (!$hashes) {
            return false;
        }
        $in = implode(',', array_fill(0, count($hashes), '?'));
        return (bool) $this->app->db->col("SELECT 1 FROM suppression WHERE hash IN ($in) AND reason NOT LIKE 'unreliable:%' LIMIT 1", array_values($hashes));
    }

    /** Was this email or phone on file for someone marked unreliable whose record was since deleted? Returns e.g. "unreliable:no_show:2026-11". */
    public function pastUnreliable(?string $email, ?string $phone): ?string
    {
        $hashes = array_filter([$email ? self::hash(mb_strtolower($email)) : null, $phone ? self::hash($phone) : null]);
        if (!$hashes) {
            return null;
        }
        $in = implode(',', array_fill(0, count($hashes), '?'));
        $r = $this->app->db->col("SELECT reason FROM suppression WHERE hash IN ($in) AND reason LIKE 'unreliable:%' LIMIT 1", array_values($hashes));
        return $r ? (string) $r : null;
    }

    private static function hash(string $v): string
    {
        return hash('sha256', 'eshcol-suppression|' . $v);
    }
}
