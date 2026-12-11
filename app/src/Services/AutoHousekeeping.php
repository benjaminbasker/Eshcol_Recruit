<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * The routine steps Recruit now does by itself (5 Dec 2026, audit items B2-B10, approved by Benjamin: "All B items yes").
 * Each method is one scheduled job and returns a line for Scheduled jobs. Every action is in the audit trail.
 */
final class AutoHousekeeping
{
    /** B2: at most this many details requests to people added from the database, per hourly run. */
    public const ASK_PER_RUN = 40;
    /** B7: a removal request waits this many days before the details are deleted (time to catch a mistake). */
    public const REMOVAL_GRACE_DAYS = 7;

    public function __construct(private readonly App $app)
    {
    }

    private function inHours(?int $hour = null): bool
    {
        $h = $hour ?? (int) date('G');
        return $h >= 9 && $h < 19;
    }

    /**
     * B2: someone added from the database (by the sweep, or by you) whose salary or notice is not known is sent the
     * details request (email; the WhatsApp reminder follows with the day-2 email reminder), once in 30 days.
     */
    public function askDatabaseAdds(?int $hour = null): string
    {
        if (!$this->inHours($hour)) {
            return '';
        }
        $db = $this->app->db;
        $rows = $db->all("SELECT a.id, a.candidate_id FROM applications a JOIN roles r ON r.id = a.role_id JOIN stages s ON s.id = a.stage_id JOIN candidates c ON c.id = a.candidate_id
            WHERE a.source = 'database' AND r.is_pool = 0 AND r.status = 'open' AND s.kind = 'active' AND a.applied_at >= NOW() - INTERVAL 14 DAY
              AND (c.ctc_expected_lpa IS NULL AND c.ctc_min_lpa IS NULL OR c.notice_days IS NULL)
              AND c.email IS NOT NULL AND " . Contact::putForwardSql('c') . "
              AND NOT EXISTS (SELECT 1 FROM questionnaires q WHERE q.candidate_id = a.candidate_id AND q.created_at >= NOW() - INTERVAL 30 DAY)
              AND NOT EXISTS (SELECT 1 FROM questionnaires q WHERE q.application_id = a.id)
            ORDER BY a.id LIMIT 400");
        $byCand = [];
        foreach ($rows as $r) {
            $byCand[(int) $r['candidate_id']][] = (int) $r['id'];
        }
        $q = new Questionnaires($this->app);
        $sent = 0;
        foreach (array_slice($byCand, 0, self::ASK_PER_RUN, true) as $cid => $apps) {
            $res = $q->inviteCandidate($cid, $apps, null);
            if (in_array($res['status'], ['queued', 'held'], true)) {
                $sent++;
            }
        }
        if ($sent) {
            Audit::log('auto_details_requests', 'setting', null, ['sent' => $sent]);
        }
        return $sent ? "$sent details request(s) sent to people added from the database" . (count($byCand) > $sent ? '; ' . (count($byCand) - $sent) . ' next hour' : '') : '';
    }

    /**
     * B3: the WhatsApp reminder goes with each automatic email reminder (day 2 and the final one, day 4), using the
     * person's own link. Once per email step; never after they answered.
     */
    public function whatsAppDetailsReminders(?int $hour = null): string
    {
        if (!$this->inHours($hour)) {
            return '';
        }
        $db = $this->app->db;
        $rows = $db->all("SELECT q.id, q.candidate_id, c.full_name, c.first_name, r.title,
                (q.reminded_at IS NOT NULL) + (q.final_at IS NOT NULL) AS steps,
                (SELECT COUNT(*) FROM whatsapp_queue w WHERE w.related_type = 'details_reminder' AND w.related_id = q.id AND w.status <> 'cancelled') AS sent
            FROM questionnaires q JOIN candidates c ON c.id = q.candidate_id LEFT JOIN roles r ON r.id = q.role_id
            WHERE q.parent_id IS NULL AND q.status IN ('sent','opened') AND q.expires_at > NOW() AND q.reminded_at IS NOT NULL
              -- Only with an email step of the last day, never catching up on old ones (5 Dec 2026: people whose
              -- reminders went days ago got two WhatsApps an hour apart).
              AND GREATEST(q.reminded_at, COALESCE(q.final_at, q.reminded_at)) >= NOW() - INTERVAL 1 DAY
              -- Not once they have given their details another way (Hashar Basha answered another link).
              AND NOT ((c.ctc_expected_lpa IS NOT NULL OR c.ctc_min_lpa IS NOT NULL) AND c.notice_days IS NOT NULL)
              AND NOT EXISTS (SELECT 1 FROM questionnaires q2 WHERE q2.candidate_id = q.candidate_id AND q2.status = 'answered' AND q2.answered_at >= q.created_at)
              -- At most one details WhatsApp a day to a person, whatever sent it.
              AND NOT EXISTS (SELECT 1 FROM whatsapp_queue w2 WHERE w2.candidate_id = q.candidate_id AND w2.template LIKE 'questions_request%'
                              AND w2.status <> 'cancelled' AND w2.created_at >= NOW() - INTERVAL 20 HOUR)
              AND " . Contact::putForwardSql('c') . "
            HAVING sent < steps LIMIT 100");
        $Q = new Questionnaires($this->app);
        $W = new WaBridge($this->app);
        $n = 0;
        foreach ($rows as $r) {
            $link = $Q->link((int) $r['id']);
            $token = substr($link, strrpos($link, '/') + 1);
            $first = Questionnaires::firstName($r);
            if ($token !== '' && $W->toCandidate((int) $r['candidate_id'], 'questions_request', [$first !== '' ? $first : 'there', wa_role((string) $r['title'])], 'details_reminder', (int) $r['id'], null, [$token]) !== null) {
                $n++;
            }
        }
        // A8 (11 Dec 2026): everyone else still waiting gets one WhatsApp reminder too, in place of the box you used to
        // fill in Settings › WhatsApp: the form sent 2+ days ago, still open, and no WhatsApp reminder for it yet.
        $late = $db->all("SELECT q.id, q.candidate_id, c.full_name, c.first_name, r.title
            FROM questionnaires q JOIN candidates c ON c.id = q.candidate_id LEFT JOIN roles r ON r.id = q.role_id
            JOIN applications a ON a.id = q.application_id JOIN stages s ON s.id = a.stage_id AND s.kind = 'active'
            WHERE q.parent_id IS NULL AND q.status IN ('sent','opened') AND q.expires_at > NOW() + INTERVAL 1 DAY
              AND q.created_at < NOW() - INTERVAL 2 DAY AND q.token_enc <> '-'
              AND c.whatsapp_off = 0 AND c.phone_norm IS NOT NULL
              AND NOT ((c.ctc_expected_lpa IS NOT NULL OR c.ctc_min_lpa IS NOT NULL) AND c.notice_days IS NOT NULL)
              AND NOT EXISTS (SELECT 1 FROM questionnaires q2 WHERE q2.candidate_id = q.candidate_id AND q2.status = 'answered' AND q2.answered_at >= q.created_at)
              AND NOT EXISTS (SELECT 1 FROM whatsapp_queue w WHERE w.related_type = 'details_reminder' AND w.related_id = q.id AND w.status <> 'cancelled')
              AND NOT EXISTS (SELECT 1 FROM whatsapp_queue w2 WHERE w2.candidate_id = q.candidate_id AND w2.template LIKE 'questions_request%'
                              AND w2.status <> 'cancelled' AND w2.created_at >= NOW() - INTERVAL 20 HOUR)
              AND " . Contact::putForwardSql('c') . '
            ORDER BY q.id LIMIT 40');
        $m = 0;
        $seen = [];
        foreach ($late as $r) {
            if (isset($seen[$r['candidate_id']])) {
                continue; // one a run per person
            }
            $seen[$r['candidate_id']] = true;
            $link = $Q->link((int) $r['id']);
            $token = substr($link, strrpos($link, '/') + 1);
            $first = Questionnaires::firstName($r);
            if ($token !== '' && $W->toCandidate((int) $r['candidate_id'], 'questions_request', [$first !== '' ? $first : 'there', wa_role((string) $r['title'])], 'details_reminder', (int) $r['id'], null, [$token]) !== null) {
                $m++;
            }
        }
        return $n || $m ? ($n + $m) . ' WhatsApp details reminder(s) queued' . ($m ? " ($m for forms waiting 2+ days)" : '') : '';
    }

    /**
     * B4: "hasn't picked an interview time": the invitation again (email and WhatsApp, the same link) at 24 and 48 hours.
     * After both, and a day more, it shows on My day.
     */
    public function interviewPickReminders(?int $hour = null): string
    {
        if (!$this->inHours($hour)) {
            return '';
        }
        $db = $this->app->db;
        $iv = new Interviews($this->app);
        $n = 0;
        foreach ($db->all("SELECT * FROM interviews WHERE status = 'choosing'
                AND ((pick_reminders = 0 AND created_at < NOW() - INTERVAL 24 HOUR) OR (pick_reminders = 1 AND created_at < NOW() - INTERVAL 48 HOUR)) LIMIT 50") as $i) {
            $a = $iv->application((int) $i['application_id']);
            $token = Secrets::open($this->app, (string) $i['token_enc'], 'interview');
            $db->run('UPDATE interviews SET pick_reminders = pick_reminders + 1, pick_reminded_at = NOW() WHERE id = ?', [$i['id']]);
            if (!$a || !$token || Contact::silenced($a) || !empty($a['unreliable_at'])) {
                continue;
            }
            $iv->pickReminder($i, $a, $token);
            $n++;
        }
        return $n ? "$n interview-time reminder(s) sent" : '';
    }

    /** B6: thank-you and details emails held for the address: sent if the address now works, otherwise not sent. */
    public function heldEmails(?callable $dns = null): string
    {
        $db = $this->app->db;
        $sent = $dropped = 0;
        foreach ($db->all("SELECT * FROM email_queue WHERE status = 'held' AND created_at < NOW() - INTERVAL 1 HOUR LIMIT 100") as $e) {
            $own = str_contains((string) $e['hold_reason'], 'your own addresses');
            $ok = !$own && Mailer::deliverable((string) $e['to_email'], $dns);
            if ($ok) {
                $db->run("UPDATE email_queue SET status = 'pending', hold_reason = NULL, not_before = NOW() WHERE id = ? AND status = 'held'", [$e['id']]);
                if ($e['kind'] === 'ack') {
                    (new Acknowledger($this->app))->rerender((int) $e['id']);
                }
                $sent++;
            } else {
                $why = $own ? 'Not sent: the address was one of ours, not the candidate\'s' : 'Not sent: the address cannot receive email';
                $db->run("UPDATE email_queue SET status = 'cancelled', last_error = ? WHERE id = ? AND status = 'held'", [$why, $e['id']]);
                $dropped++;
            }
            Audit::log('held_email_auto', 'email', (int) $e['id'], ['sent' => $ok]);
        }
        return $sent || $dropped ? "$sent held email(s) sent, $dropped not sent (address can't receive email)" : '';
    }

    /**
     * B7: people who asked us not to keep their details are deleted after 7 days, unless they are in a live process
     * with a client (those still come to you: the client must be told) or still on an open position.
     */
    public function removals(): string
    {
        $db = $this->app->db;
        $sr = new SelfRemoval($this->app);
        $n = 0;
        foreach ($db->all("SELECT c.id FROM candidates c WHERE c.removal_requested_at IS NOT NULL AND c.removal_requested_at < NOW() - INTERVAL " . self::REMOVAL_GRACE_DAYS . " DAY
                AND NOT EXISTS (SELECT 1 FROM applications a JOIN stages s ON s.id = a.stage_id JOIN roles r ON r.id = a.role_id
                                WHERE a.candidate_id = c.id AND s.kind = 'active' AND r.status IN ('open','on_hold') AND r.is_pool = 0)
                ORDER BY c.removal_requested_at LIMIT 100") as $c) {
            if ($sr->liveProcess((int) $c['id'])) {
                continue;
            }
            (new Retention($this->app))->delete((int) $c['id'], 'requested', true);
            $n++;
        }
        if ($n) {
            Audit::log('removals_auto_deleted', 'setting', null, ['deleted' => $n]);
        }
        return $n ? "$n person(s) who asked to be removed deleted" : '';
    }

    /** B8: the end of the keeping period: deleted, unless on a live position or marked to keep (the same rules as the list). */
    public function retention(): string
    {
        $r = new Retention($this->app);
        $n = 0;
        foreach ($r->due(200) as $c) {
            $r->delete((int) $c['id'], 'retention', false);
            $n++;
        }
        if ($n) {
            Audit::log('retention_auto_deleted', 'setting', null, ['deleted' => $n]);
        }
        return $n ? "$n person(s) at the end of the keeping period deleted" : '';
    }

    /** B10: a CV Claude declined in the half-price batch is tried once more at the full price (about ₹3). */
    public function retryDeclined(?FitAssessor $fit = null): string
    {
        $db = $this->app->db;
        $fit ??= new FitAssessor($this->app);
        $n = $again = 0;
        foreach ($db->all("SELECT id FROM fit_assessments WHERE status = 'failed' AND error = ? ORDER BY id LIMIT 5", [FitAssessor::DECLINED]) as $f) {
            $db->update('fit_assessments', ['status' => 'reading', 'error' => 'Retrying at the full price', 'updated_at' => date('Y-m-d H:i:s')], (int) $f['id']);
            try {
                $fit->assess((int) $f['id']);
                $n++;
            } catch (\RuntimeException $e) {
                if (preg_match('/^(busy|stop):/', $e->getMessage())) {
                    $db->update('fit_assessments', ['status' => 'failed', 'error' => FitAssessor::DECLINED], (int) $f['id']);
                    break;
                }
                $db->update('fit_assessments', ['status' => 'failed', 'error' => mb_substr(FitAssessor::DECLINED_AGAIN . ' ' . $e->getMessage(), 0, 300), 'updated_at' => date('Y-m-d H:i:s')], (int) $f['id']);
                $again++;
            }
        }
        return $n || $again ? "$n declined CV(s) assessed at the full price" . ($again ? ", $again declined again" : '') : '';
    }

    /**
     * C3 (5 Dec 2026, Benjamin: "If there are already time slots Recruit can invite directly"): everyone ready for a
     * round (round 1 = the client marked them Shortlist; later rounds = through the previous one) is sent the link to
     * choose one of the client's times, as soon as the position has open times for that round. 8 am to 8 pm.
     * Only people never invited to that round: an invitation you cancelled, or one they answered "none of these work",
     * is not sent again by itself (the invite button on the position stays for those).
     */
    public function interviewInvites(?int $hour = null): string
    {
        $h = $hour ?? (int) date('G');
        if ($h < 8 || $h >= 20) {
            return '';
        }
        $db = $this->app->db;
        $iv = new Interviews($this->app);
        $uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        $n = 0;
        foreach ($db->all("SELECT DISTINCT s.role_id, s.round FROM interview_slots s JOIN roles r ON r.id = s.role_id
                WHERE r.status = 'open' AND r.is_pool = 0 AND s.interview_id IS NULL AND s.starts_at > NOW() + INTERVAL 30 MINUTE ORDER BY s.role_id, s.round") as $rr) {
            foreach (self::neverInvited($this->app, $iv->readyFor((int) $rr['role_id'], (int) $rr['round']), (int) $rr['round']) as $p) {
                if (!$iv->openSlots((int) $rr['role_id'], (int) $rr['round'])) {
                    break; // every time taken
                }
                [$ok] = $iv->invite($p['application_id'], (int) $rr['round'], $uid);
                $n += $ok ? 1 : 0;
            }
        }
        if ($n) {
            Audit::log('interview_auto_invited', 'setting', null, ['invited' => $n]);
        }
        return $n ? "$n candidate(s) invited to choose an interview time" : '';
    }

    /**
     * Of those ready for a round, the ones with no invitation to it at all (any status), so automatic invites go once.
     * @param list<array{application_id:int}> $ready
     */
    public static function neverInvited(App $app, array $ready, int $round): array
    {
        return array_values(array_filter($ready, fn ($p) => !$app->db->col('SELECT 1 FROM interviews WHERE application_id = ? AND round = ?', [$p['application_id'], $round])));
    }
}
