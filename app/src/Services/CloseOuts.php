<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * The close-out email (plan 2.1, Benjamin 11 Dec 2026: "we can send a nicely drafted mail. no need WhatsApp").
 * When Recruit's own rules take someone off a position (salary, notice, place, qualification, kind of work, two misses)
 * and they are not put on another open position, a short, kind email goes 3 days later: "not this time; we keep your
 * CV on file". The 3 days leave time for Benjamin to bring them back; then nothing is sent.
 *
 * Never sent when, at the time of sending:
 *   - they are no longer at Future requirement on that position (he brought them back or moved them);
 *   - they are on any other position still in play, or joined through us in the last 12 months;
 *   - they are red-listed, marked unreliable, asked not to be contacted or to be removed;
 *   - there is no working email address;
 *   - a close-out went to them in the last 30 days (one email covers several positions).
 * Not for people moved because a position was filled (his 9 Dec decision: no message), and never by WhatsApp.
 */
final class CloseOuts
{
    public const KIND = 'closeout';
    public const DELAY_DAYS = 3;
    public const GAP_DAYS = 30;

    public const SETTING = 'closeouts';

    public function __construct(private readonly App $app)
    {
    }

    /** Benjamin put close-out emails on hold on 13 Dec 2026 (update 115 sets this off). */
    public static function enabled(App $app): bool
    {
        return $app->setting(self::SETTING, '1') === '1';
    }

    /** Records a close-out to go in 3 days for application $a (taken off by a rule, not put anywhere else). */
    public function plan(array $a): void
    {
        $this->app->db->run('INSERT IGNORE INTO closeouts (application_id, candidate_id, role_id, due_at) VALUES (?, ?, ?, ?)',
            [(int) $a['id'], (int) $a['candidate_id'], (int) $a['role_id'], date('Y-m-d H:i:s', time() + self::DELAY_DAYS * 86400)]);
    }

    /** Sends the close-outs that are due (from the scheduled job, in the daytime). Returns a line for Scheduled jobs. */
    public function sendDue(int $max = 40): string
    {
        $db = $this->app->db;
        $sent = 0;
        $skipped = 0;
        if (!self::enabled($this->app)) {
            // On hold (13 Dec 2026): close-outs that fall due are set aside, so none pile up to go at once later.
            $n = $db->run("UPDATE closeouts SET status = 'skipped', skip_reason = 'Close-out emails on hold', done_at = NOW() WHERE status = 'waiting' AND due_at <= NOW()")->rowCount();
            return $n ? "on hold: $n set aside" : 'on hold';
        }
        foreach ($db->all("SELECT * FROM closeouts WHERE status = 'waiting' AND due_at <= NOW() ORDER BY due_at LIMIT " . max(1, $max)) as $row) {
            $why = $this->leaveOut($row);
            if ($why !== null) {
                $db->run("UPDATE closeouts SET status = 'skipped', skip_reason = ?, done_at = NOW() WHERE id = ?", [$why, $row['id']]);
                $skipped++;
                continue;
            }
            $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$row['candidate_id']]);
            $title = (string) $db->col('SELECT title FROM roles WHERE id = ?', [$row['role_id']]);
            [$subject, $html, $text] = self::render($c, $title, (new WaReplies($this->app))->removalLink((int) $c['id']));
            $emailId = (new Mailer($this->app))->enqueue(['kind' => self::KIND, 'candidate_id' => (int) $c['id'], 'to_email' => $c['email'],
                'to_name' => $c['full_name'], 'subject' => $subject, 'html' => $html, 'text' => $text,
                'meta' => ['closeout' => (int) $row['id'], 'role' => (int) $row['role_id']], 'priority' => 90]);
            $db->run("UPDATE closeouts SET status = 'sent', email_id = ?, done_at = NOW() WHERE id = ?", [$emailId, $row['id']]);
            Audit::log('closeout_sent', 'candidate', (int) $c['id'], ['role' => (int) $row['role_id'], 'email' => $emailId]);
            $sent++;
        }
        return $sent || $skipped ? "$sent sent, $skipped not needed" : 'none due';
    }

    /** Why this close-out should not go, or null. */
    public function leaveOut(array $row): ?string
    {
        $db = $this->app->db;
        $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$row['candidate_id']]);
        if (!$c) {
            return 'Candidate deleted';
        }
        $stage = $db->one('SELECT s.code FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.id = ?', [$row['application_id']]);
        if (!$stage || $stage['code'] !== Stages::FUTURE) {
            return 'No longer at Future requirement on that position';
        }
        if ($db->col("SELECT 1 FROM applications a JOIN stages s ON s.id = a.stage_id JOIN roles r ON r.id = a.role_id
                WHERE a.candidate_id = ? AND a.id <> ? AND r.is_pool = 0
                  AND (s.kind = 'active' OR (s.kind = 'success' AND a.updated_at > NOW() - INTERVAL 12 MONTH)) LIMIT 1",
                [$c['id'], $row['application_id']])) {
            return 'Still in play on another position';
        }
        return match (true) {
            !empty($c['red_listed_at']) => 'Red-listed',
            !empty($c['unreliable_at']) => 'Marked unreliable',
            Contact::silenced($c) => 'Do not contact, or asked to be removed',
            !$c['email'] || !filter_var($c['email'], FILTER_VALIDATE_EMAIL) => 'No email address',
            (new EmailHealth($this->app))->stopReason((string) $c['email'], (int) $c['id']) !== null => 'Email address does not work',
            (bool) $db->col("SELECT 1 FROM closeouts WHERE candidate_id = ? AND status = 'sent' AND done_at > NOW() - INTERVAL " . self::GAP_DAYS . ' DAY', [$c['id']])
                => 'A close-out went to them in the last ' . self::GAP_DAYS . ' days',
            default => null,
        };
    }

    /**
     * The email. @return array{0:string,1:string,2:string} subject, html, text
     */
    public static function render(array $c, string $roleTitle, ?string $link = null): array
    {
        $first = Questionnaires::firstName($c);
        $role = trim($roleTitle) !== '' ? trim($roleTitle) : 'the role you applied for';
        $h = fn (string $s) => CandidateEmail::h($s);
        $b = fn (string $s) => '<strong style="color:#320A67;">' . $h($s) . '</strong>';
        $subject = "Your application for $role";
        [$html, $text] = CandidateEmail::render([
            'title' => $subject,
            'preheader' => 'An update on your application, and what happens next.',
            'eyebrow' => 'Your application',
            'headline' => $first !== '' ? "Thank you, $first." : 'Thank you.',
            'sub_html' => 'Thank you for applying for the ' . $b($role) . ' role through Eshcol Global, and for the time you took over it.',
            'sub_text' => "Thank you for applying for the $role role through Eshcol Global, and for the time you took over it.",
            'action' => [
                'kicker' => 'An update on this role',
                'paras' => [
                    ['We have looked at your application carefully. On this occasion we will not be taking it further for this role, as it does not match all of the requirements our client has set for the position.',
                        'We have looked at your application carefully. On this occasion we will not be taking it further for this role, as it does not match all of the requirements our client has set for the position.'],
                    ['This is not a judgement of your abilities. ' . $b('We have kept your CV on file') . ', and we will get in touch when a role that suits your experience opens with one of our clients. There is no need to apply again: we look at the profiles we already hold first.',
                        'This is not a judgement of your abilities. We have kept your CV on file, and we will get in touch when a role that suits your experience opens with one of our clients. There is no need to apply again: we look at the profiles we already hold first.'],
                ],
            ],
            'after' => [
                [$b('Something changed?') . ' A new job, salary or phone number: simply reply to this email with your updated CV, and we will update your profile.',
                    'Something changed? A new job, salary or phone number: simply reply to this email with your updated CV, and we will update your profile.'],
                [$b('See our current openings') . ' at any time on <a href="' . CandidateEmail::LINKS['jobs'] . '" target="_blank" style="color:#7946B2;">our jobs page</a>.',
                    'See our current openings at any time on our jobs page: ' . CandidateEmail::LINKS['jobs']],
                $link !== null
                    ? [$b('Rather not hear from us?') . ' <a href="' . $h("$link/remove") . '" target="_blank" style="color:#7946B2;">Remove my details</a>, and we will delete them and not contact you again.',
                        "Rather not hear from us? Remove my details, and we will delete them and not contact you again:\n$link/remove"]
                    : [$b('Rather not hear from us?') . ' Reply with "remove me" and we will delete your details and not contact you again.',
                        'Rather not hear from us? Reply with "remove me" and we will delete your details and not contact you again.'],
            ],
            'about' => ['We keep your details only to consider you for suitable roles with our clients, as our <a href="' . CandidateEmail::LINKS['privacy'] . '" target="_blank" style="color:#7946B2;">privacy policy</a> explains.',
                'We keep your details only to consider you for suitable roles with our clients, as our privacy policy explains: ' . CandidateEmail::LINKS['privacy']],
            'footer_reason' => "You are receiving this email because you applied for the $role role, which Eshcol Global is recruiting for on behalf of a client.",
        ]);
        return [$subject, $html, $text];
    }
}
