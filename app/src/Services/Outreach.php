<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * Emails to people who are not candidates or client contacts on file: college placement cells, polytechnics and
 * others (Benjamin, 6 Dec 2026). Each recipient gets their own email, with their own greeting and Cc, from your own
 * address (Settings › Email, "Clients and colleges"), with a copy to you, your signature and the files you attach.
 * Replies come to you in Outlook, not into Recruit. You choose when they go: now, or a date and time.
 * Kept in the email queue (kind 'outreach'); until it goes, each one can be cancelled. No database change.
 */
final class Outreach
{
    public const KIND = 'outreach';
    public const MAX_RECIPIENTS = 60;
    public const MAX_FILES = 3;
    private const TYPES = ['pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * The recipients box, one per line: "email | greeting | cc" (greeting and cc optional; the greeting defaults to
     * "Dear Sir or Madam,"). Pure. Returns [recipients, problems].
     * @return array{0: list<array{email:string, greeting:string, cc:string}>, 1: list<string>}
     */
    public static function parseRecipients(string $box): array
    {
        $out = $bad = [];
        $seen = [];
        foreach (preg_split('/\R/', $box) as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $email = mb_strtolower($parts[0]);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $bad[] = 'Line ' . ($i + 1) . ': "' . mb_substr($parts[0], 0, 60) . '" is not an email address.';
                continue;
            }
            $cc = [];
            foreach (preg_split('/[,;\s]+/', mb_strtolower($parts[2] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $c) {
                if (!filter_var($c, FILTER_VALIDATE_EMAIL)) {
                    $bad[] = 'Line ' . ($i + 1) . ': Cc "' . mb_substr($c, 0, 60) . '" is not an email address.';
                    continue 2;
                }
                $cc[] = $c;
            }
            if (isset($seen[$email])) {
                $bad[] = 'Line ' . ($i + 1) . ": $email is already on the list.";
                continue;
            }
            $seen[$email] = true;
            $g = trim($parts[1] ?? '');
            $g = $g === '' ? 'Dear Sir or Madam,' : (str_ends_with($g, ',') ? $g : "$g,");
            $out[] = ['email' => $email, 'greeting' => mb_substr($g, 0, 120), 'cc' => implode(', ', $cc)];
        }
        if (count($out) > self::MAX_RECIPIENTS) {
            $bad[] = 'At most ' . self::MAX_RECIPIENTS . ' people at a time.';
        }
        return [$out, $bad];
    }

    /**
     * The send time: "now" (null) or a date and time in India, at least 2 minutes ahead and within 30 days. Pure apart
     * from the clock ($now). Returns [Y-m-d H:i:s or null, problem or null].
     * @return array{0: ?string, 1: ?string}
     */
    public static function parseWhen(string $date, string $time, ?int $now = null): array
    {
        $now ??= time();
        $date = trim($date);
        $time = trim($time);
        if ($date === '' && $time === '') {
            return [null, null];
        }
        $ts = strtotime("$date $time");
        if ($date === '' || $time === '' || $ts === false) {
            return [null, 'Give both a date and a time, or leave both blank to send now.'];
        }
        if ($ts < $now + 120) {
            return [null, 'That time has passed. Choose a later time, or leave both blank to send now.'];
        }
        if ($ts > $now + 30 * 86400) {
            return [null, 'Choose a time within the next 30 days.'];
        }
        return [date('Y-m-d H:i:s', $ts), null];
    }

    /** The message as HTML: plain text with **bold**, "- " bullets, links, then your signature. Pure apart from the signature. */
    public static function bodyHtml(string $greeting, string $body, string $signature): string
    {
        $p = 'margin:0 0 14px 0;font-family:Calibri,Arial,Helvetica,sans-serif;font-size:15px;line-height:22px;color:#1A1A1A;';
        $html = '<p style="' . $p . '">' . CandidateEmail::h($greeting) . '</p>';
        foreach (preg_split('/\n\s*\n/', trim(str_replace("\r\n", "\n", $body))) as $para) {
            $x = CandidateEmail::plainHtml($para);
            $x = (string) preg_replace('/\*\*(.+?)\*\*/s', '<b>$1</b>', $x);
            $html .= '<p style="' . $p . '">' . $x . '</p>';
        }
        return '<div>' . $html . '<div style="margin-top:18px">' . $signature . '</div></div>';
    }

    /** The plain-text part: greeting, the message without the ** marks, the signature lines. Pure. */
    public static function bodyText(string $greeting, string $body, array $sigLines): string
    {
        return $greeting . "\n\n" . trim(str_replace(['**', "\r\n"], ['', "\n"], $body)) . "\n\nWarm regards,\n\n" . implode("\n", $sigLines) . "\n";
    }

    /** Checks and stores an uploaded file under storage/outreach. Returns [{path, name}, null] or [null, message]. */
    public function storeFile(array $file): array
    {
        if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            return [null, 'A file did not arrive. Please choose it again.'];
        }
        $name = basename(str_replace('\\', '/', (string) $file['name']));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$ext])) {
            return [null, "\"$name\": attach PDF, Word, JPG or PNG files."];
        }
        if ((int) $file['size'] > 5 * 1048576) {
            return [null, "\"$name\" is larger than 5 MB."];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
        $ok = match ($ext) {
            'pdf' => $mime === 'application/pdf',
            'jpg', 'jpeg' => $mime === 'image/jpeg',
            'png' => $mime === 'image/png',
            default => in_array($mime, ['application/msword', 'application/zip', 'application/octet-stream', self::TYPES['docx'], 'application/vnd.ms-office'], true),
        };
        if (!$ok) {
            return [null, "\"$name\" does not look like a real " . strtoupper($ext) . ' file.'];
        }
        $dir = $this->app->storage('outreach');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $rel = 'outreach/' . bin2hex(random_bytes(16)) . ".$ext";
        if (!move_uploaded_file($file['tmp_name'], $this->app->storage($rel))) {
            return [null, "\"$name\" could not be saved."];
        }
        return [['path' => $rel, 'name' => mb_substr($name, 0, 120)], null];
    }

    /**
     * Queues one email per recipient. $files: [{path, name}] already stored. $when: null = now.
     * @return int how many were queued
     */
    public function queue(array $recipients, string $subject, string $body, array $files, ?string $when, int $userId): int
    {
        $owner = $this->app->db->one("SELECT * FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1") ?: [];
        $sigHtml = signature_html($owner, 'Warm regards,');
        $sigLines = signature_lines($owner);
        $m = new Mailer($this->app);
        $batch = bin2hex(random_bytes(6));
        $n = 0;
        foreach ($recipients as $r) {
            $m->enqueue(['kind' => self::KIND, 'to_email' => $r['email'], 'subject' => $subject,
                'html' => self::bodyHtml($r['greeting'], $body, $sigHtml), 'text' => self::bodyText($r['greeting'], $body, $sigLines),
                'meta' => array_filter(['personal' => true, 'cc' => $r['cc'], 'attachments' => $files, 'batch' => $batch]),
                'not_before' => $when ?? date('Y-m-d H:i:s'), 'created_by' => $userId]);
            $n++;
        }
        Audit::log('outreach_queued', 'email', null, ['n' => $n, 'when' => $when, 'files' => count($files)]);
        return $n;
    }

    /** The emails, newest first. */
    public function list(int $limit = 200): array
    {
        return $this->app->db->all("SELECT id, to_email, subject, status, not_before, sent_at, last_error, meta FROM email_queue
            WHERE kind = ? ORDER BY id DESC LIMIT " . (int) $limit, [self::KIND]);
    }

    /** Cancels emails that have not gone yet. Returns how many. */
    public function cancel(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $n = $this->app->db->run("UPDATE email_queue SET status = 'cancelled', last_error = 'Cancelled by you' WHERE kind = ? AND status IN ('pending','held') AND id IN ($in)",
            [self::KIND, ...$ids])->rowCount();
        if ($n) {
            Audit::log('outreach_cancelled', 'email', null, ['n' => $n]);
        }
        return $n;
    }
}
