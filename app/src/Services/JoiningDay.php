<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The joining-day email (1 Dec 2026): on the morning someone starts, a short personal "all the best on your first
 * day" from you, with your signature and the LinkedIn button, kept in their conversation.
 *
 * Sent by date, from the scheduled job at HOUR, never when a date is typed in: a joining date often moves, and the
 * email must go on the real day. Client placements use the expected joining date (until Joined is recorded); our own
 * team and staffing use the joining record's date. Each goes once; a moved date clears it so the new day gets one.
 */
final class JoiningDay
{
    public const HOUR = 8;

    public function __construct(private readonly App $app)
    {
    }

    public function run(?string $today = null): string
    {
        $db = $this->app->db;
        $today ??= date('Y-m-d');
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        if (!$owner) {
            return '';
        }
        $n = 0;
        foreach ($db->all("SELECT p.id, p.application_id, p.candidate_id FROM placements p WHERE p.welcome_sent_at IS NULL AND p.candidate_id IS NOT NULL
                AND ((p.status = 'offer' AND p.expected_join = ?) OR (p.status = 'joined' AND p.joined_on = ?))", [$today, $today]) as $p) {
            $n += $this->send((int) $p['candidate_id'], (int) $p['application_id'], $owner) ? 1 : 0;
            $db->run('UPDATE placements SET welcome_sent_at = NOW() WHERE id = ?', [$p['id']]);
        }
        foreach ($db->all("SELECT j.id, j.application_id, j.candidate_id FROM joinings j WHERE j.welcome_sent_at IS NULL AND j.candidate_id IS NOT NULL
                AND j.joining_date = ? AND j.status IN ('ready','downloaded','imported')", [$today]) as $j) {
            $n += $this->send((int) $j['candidate_id'], (int) $j['application_id'], $owner) ? 1 : 0;
            $db->run('UPDATE joinings SET welcome_sent_at = NOW() WHERE id = ?', [$j['id']]);
        }
        return $n ? "$n joining-day email(s) sent" : '';
    }

    /** The email itself. False when it couldn't go (do not contact, no email). */
    private function send(int $candidateId, int $appId, int $userId): bool
    {
        $db = $this->app->db;
        $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        $a = $appId ? $db->one('SELECT r.title, r.engagement, cl.name AS client, cl.legal_name FROM applications a JOIN roles r ON r.id = a.role_id
            JOIN clients cl ON cl.id = r.client_id WHERE a.id = ?', [$appId]) : null;
        if (!$c || !$a) {
            return false;
        }
        $first = Questionnaires::firstName($c) ?: 'there';
        $where = Engagement::of($a) === 'inhouse' ? 'at Eshcol Global' : 'at ' . ($a['client'] ?: 'your new workplace');
        $title = trim((string) preg_replace('/\s*\([^)]*\)\s*/', ' ', (string) $a['title']));
        $body = "Dear $first,\n\nToday is your first day as $title $where. All of us at Eshcol Global wish you a very warm welcome and the very best in your new role.\n\n"
            . "If anything comes up today, on reporting, documents or anything else, please call or WhatsApp me; I'm glad to help.\n\nHave a great first day!";
        $r = (new CandidateMessages($this->app))->send($candidateId, $userId, "All the best on your first day, $first", $body, null, [], [], false);
        if ($r['ok']) {
            Audit::log('joining_day_email', 'candidate', $candidateId, ['application' => $appId]);
        }
        return $r['ok'];
    }
}
