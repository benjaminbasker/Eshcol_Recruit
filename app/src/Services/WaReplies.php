<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * What a candidate's WhatsApp reply does (30 Nov 2026, once WABridge's webhook worked).
 *
 *  - Every reply (typed, or a button) goes into their conversation like an email, so it shows on My day and Messages.
 *  - "Yes, please call me" / "Another time, please" (call_request): a note says so, for you to call.
 *  - "Yes, I will attend" (interview_invite / interview_rescheduled): their next booked interview is marked confirmed by
 *    them.
 *  - "Yes, I'm interested" (interest_profile_jd): a note says so.
 *  - "Remove me" (or "delete my details"): they get their own Remove my details link back on WhatsApp at once (a free
 *    message, allowed because they just wrote to us), and it is marked on the message for you. Nobody is deleted
 *    from the message itself: a number can be shared, so they confirm on the page, as from the email.
 * "STOP" is handled before this (WaInbox): WhatsApp is turned off for them.
 */
final class WaReplies
{
    public const CALL_ME = ['yes, please call me', 'another time, please'];
    public const ATTEND = 'yes, i will attend';
    public const INTERESTED = "yes, i'm interested";

    /** @var null|callable(string $to, string $text): ?string for tests: sends a free WhatsApp, returns an error or null */
    public static $sender = null;

    public function __construct(private readonly App $app)
    {
    }

    /** Handle one reply from a known candidate. Returns what was done, for the inbox row. */
    public function handle(int $candidateId, string $kind, string $body, ?string $fromNumber): string
    {
        $text = trim($body);
        if ($text === '') {
            return '';
        }
        $db = $this->app->db;
        $key = mb_strtolower(trim($text, " .!\t\n\u{2019}'"));
        $key = str_replace("\u{2019}", "'", $key);
        $isButton = $kind === 'button';
        $msgId = (new CandidateMessages($this->app))->record($candidateId, $isButton ? "Tapped on WhatsApp: \"$text\"" : $text, 'whatsapp', null, 'WhatsApp');
        $done = 'message';
        if ($isButton && in_array($key, self::CALL_ME, true)) {
            $this->note($candidateId, $key === 'yes, please call me' ? 'Asked on WhatsApp to be called at the time we offered.' : 'Asked on WhatsApp for another time for a call.');
            $done = 'call';
        } elseif ($isButton && $key === self::ATTEND) {
            $iv = $db->one("SELECT i.id, i.starts_at FROM interviews i JOIN applications a ON a.id = i.application_id WHERE a.candidate_id = ? AND i.status = 'booked'
                AND (i.starts_at IS NULL OR i.starts_at >= NOW() - INTERVAL 1 DAY) ORDER BY i.starts_at LIMIT 1", [$candidateId]);
            if ($iv) {
                $db->run('UPDATE interviews SET candidate_confirmed_at = NOW() WHERE id = ?', [$iv['id']]);
            }
            $this->note($candidateId, 'Confirmed on WhatsApp they will attend the interview' . ($iv && $iv['starts_at'] ? ' on ' . date('D j M, g:i A', strtotime((string) $iv['starts_at'])) : '') . '.');
            $done = 'attend';
        } elseif ($isButton && str_starts_with($key, 'yes, i') && str_contains($key, 'interested')) {
            $this->note($candidateId, 'Said on WhatsApp they are interested, after the company profile and job description.');
            $done = 'interested';
        } elseif (!$isButton && $msgId && in_array($rm = $db->col("SELECT removal FROM candidate_messages WHERE id = ?", [$msgId]), ['asked', 'confirmed'], true)) {
            // A plain request is already recorded by itself (audit B9, 5 Dec 2026): the link lets them delete at once.
            $done = $this->sendRemovalLink($candidateId, $fromNumber, $rm === 'confirmed') ? 'removal_link_sent' : 'removal_asked';
        }
        Audit::log('wa_reply', 'candidate', $candidateId, ['done' => $done]);
        return $done;
    }

    /** Their own Remove my details link, on WhatsApp, at once. False when it couldn't go (you are told on the message). */
    public function sendRemovalLink(int $candidateId, ?string $fromNumber, bool $recorded = false): bool
    {
        $link = $this->removalLink($candidateId);
        $c = $this->app->db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        $to = WhatsApp::number(['phone' => $fromNumber ? '+' . ltrim($fromNumber, '+') : null, 'phone_norm' => null]) ?? ($c ? WhatsApp::number($c) : null);
        if (!$link || !$to) {
            return false;
        }
        $first = $c ? Questionnaires::firstName($c) : '';
        $text = ($first !== '' ? "Hello $first, " : 'Hello, ') . ($recorded
                ? 'we have your message. Your details will be deleted from Eshcol Global within ' . AutoHousekeeping::REMOVAL_GRACE_DAYS . ' days. To delete them now, open your own link and confirm: '
                : 'we have your message. To delete your details from Eshcol Global, please open your own link and confirm: ')
            . "$link/remove\n\nIf you are in the middle of a process with one of our clients, we will close it first and confirm. Eshcol Global, Chennai";
        $err = self::$sender ? (self::$sender)($to, $text) : (new WaBridge($this->app))->sendText($to, $text);
        $this->note($candidateId, $err ? "Asked on WhatsApp to be removed. The link could not be sent on WhatsApp ($err): send it from their page." : 'Asked on WhatsApp to be removed: their Remove my details link was sent back on WhatsApp.');
        return $err === null;
    }

    /** A Remove my details link for them: an existing one that still works, or a new one (never sends anything else). */
    public function removalLink(int $candidateId): ?string
    {
        $R = new CvRequests($this->app);
        $db = $this->app->db;
        $r = $R->forCandidate($candidateId);
        if ($r && $r['token_enc'] && in_array($r['status'], ['sent', 'answered', 'no_answer'], true) && $r['answer'] !== 'remove'
            && $r['sent_at'] && strtotime((string) $r['sent_at']) > time() - (CvRequests::LINK_DAYS - 2) * 86400) {
            return $R->link($r);
        }
        if (!$db->col('SELECT 1 FROM candidates WHERE id = ?', [$candidateId])) {
            return null;
        }
        // A request that is only a link: "sent" now, with no reminders due, so the campaign never emails it.
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $id = $db->insert('cv_requests', ['candidate_id' => $candidateId, 'grp' => 3, 'rank_key' => 0, 'token_hash' => hash('sha256', $token),
            'token_enc' => Secrets::seal($this->app, $token, 'cv_request'), 'status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'next_at' => null]);
        return $R->link($db->one('SELECT * FROM cv_requests WHERE id = ?', [$id]));
    }

    private function note(int $candidateId, string $body): void
    {
        $this->app->db->insert('notes', ['entity_type' => 'candidate', 'entity_id' => $candidateId, 'body' => $body]);
    }
}
