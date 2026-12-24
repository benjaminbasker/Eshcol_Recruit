<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * CVs sent on WhatsApp (7 Dec 2026). WABridge passes a file on with its own direct link ("media_link", on
 * web.wabridge.com, no sign-in needed) next to Meta's message (type "document", with the file name). The webhook
 * only records it; this job, every 5 minutes, downloads the file and imports it like a CV emailed to resume@:
 * read by Claude, matched to anyone we already have, routed to the positions that fit, thanked.
 *
 * Who sent it: when the CV's own phone number is the sender's, it is the candidate. When it differs, someone
 * forwarded it (a friend, or Benjamin from his phone): the CV is imported but the sender is not messaged and never
 * becomes the candidate's number. A CV with no phone takes the sender's number unless the message was forwarded.
 */
final class WaCvIntake
{
    /** Word processor and text files. Photos of a CV are skipped for now (and listed). */
    public const FILE_TYPES = ['pdf', 'docx', 'doc', 'rtf', 'txt'];
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const LINK_HOST = 'web.wabridge.com';

    /** For tests: fn (string $url): array{0: ?string, 1: ?string} bytes, error. */
    public static $fetch = null;

    public function __construct(private readonly App $app)
    {
    }

    /** Files waiting to be taken in (the cron job's check). */
    public function waiting(): bool
    {
        return (bool) $this->app->db->col("SELECT 1 FROM whatsapp_inbox WHERE kind = 'document' AND handled IS NULL AND id > ? LIMIT 1", [$this->since()]);
    }

    /** Only files that arrive once this is live (the 7 Dec test and anything older stay as they are). */
    private function since(): int
    {
        $v = $this->app->setting('wa_cv_since');
        if ($v === null || $v === '') {
            $v = (string) (int) $this->app->db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
            $this->app->db->run("INSERT INTO settings (k, v) VALUES ('wa_cv_since', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$v]);
        }
        return (int) $v;
    }

    public function run(int $max = 10): string
    {
        return $this->take("id > ?", $max, false);
    }

    /**
     * The files that came before this was switched on (30 Nov to 7 Dec 2026, Benjamin's go, 7 Dec): taken in the same
     * way, once, but nobody is messaged, as they are days old. Then the job is marked done.
     */
    public function backfill(int $max = 50): string
    {
        $out = $this->take("id <= ?", $max, true);
        $this->app->db->run("INSERT INTO settings (k, v) VALUES ('wa_cv_backfill', 'done') ON DUPLICATE KEY UPDATE v = VALUES(v)");
        return 'older ' . $out;
    }

    private function take(string $where, int $max, bool $quiet): string
    {
        $db = $this->app->db;
        $counts = ['imported' => 0, 'skipped' => 0, 'failed' => 0];
        $owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
        foreach ($db->all("SELECT * FROM whatsapp_inbox WHERE kind = 'document' AND handled IS NULL AND $where ORDER BY id LIMIT " . (int) $max, [$this->since()]) as $row) {
            // Audit H1 (24 Dec 2026): a file that stopped the whole job twice is put aside, so it can't stop every run.
            [$handled, $cid] = ReadGuard::stops($this->app, 'wa_cv', (string) $row['id']) >= ReadGuard::MAX_STOPS ? ['cv_failed_stopped', null]
                : ReadGuard::item($this->app, 'wa_cv', (string) $row['id'], fn () => $this->one($row, $owner, $quiet));
            $db->run('UPDATE whatsapp_inbox SET handled = ?, candidate_id = COALESCE(?, candidate_id) WHERE id = ?', [mb_substr($handled, 0, 40), $cid, $row['id']]);
            $counts[str_starts_with($handled, 'cv_failed') ? 'failed' : (str_starts_with($handled, 'cv_skipped') ? 'skipped' : 'imported')]++;
        }
        return sprintf('WhatsApp CVs: %d taken in, %d skipped, %d could not be read', $counts['imported'], $counts['skipped'], $counts['failed']);
    }

    /** @return array{0: string, 1: ?int} what happened (whatsapp_inbox.handled), the candidate */
    private function one(array $row, int $owner, bool $quiet = false): array
    {
        $doc = self::document((string) ($row['payload'] ?? ''), (string) ($row['message_id'] ?? ''));
        if (!$doc) {
            return ['cv_failed_no_link', null];
        }
        $name = self::safeName($doc['filename'] ?: ('WhatsApp CV ' . $row['id'] . '.pdf'));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' && $doc['mime'] === 'application/pdf') {
            $name .= '.pdf';
            $ext = 'pdf';
        }
        if (!in_array($ext, self::FILE_TYPES, true)) {
            return ['cv_skipped_type', null];
        }
        if ($doc['link'] === '' && ($doc['media_id'] ?? '') !== '') {
            // Meta direct (19 Dec 2026): no link in the message, only Meta's media id. Ask Meta for the file's
            // short-lived address, then fetch it with our token.
            [$bytes, $err] = self::$fetch ? (self::$fetch)('meta:' . $doc['media_id']) : $this->downloadMeta((string) $doc['media_id']);
        } elseif (!self::linkOk($doc['link'])) {
            return ['cv_failed_link', null];
        } else {
            [$bytes, $err] = self::$fetch ? (self::$fetch)($doc['link']) : $this->download($doc['link']);
        }
        if ($bytes === null || $bytes === '') {
            return ['cv_failed_download', null];
        }
        $tmp = $this->app->storage('uploads-tmp/wa-' . bin2hex(random_bytes(8)));
        @mkdir(dirname($tmp), 0750, true);
        file_put_contents($tmp, $bytes);
        try {
            $r = (new CandidateImporter($this->app))->import($tmp, $name, null, $owner, 'whatsapp', 'whatsapp');
        } finally {
            @unlink($tmp);
        }
        $cid = !empty($r['candidate_id']) ? (int) $r['candidate_id'] : null;
        if (!$cid || !in_array($r['outcome'], ['new', 'updated', 'duplicate_file'], true)) {
            return ['cv_failed_read', $cid];
        }
        $db = $this->app->db;
        $from = FieldExtractor::normalisePhone($row['from_number'] ?? null);
        $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$cid]);
        if ($from && $c && empty($c['phone_norm']) && !$doc['forwarded']) {
            $db->run('UPDATE candidates SET phone = ?, phone_norm = ? WHERE id = ?', ['+91 ' . $from, $from, $cid]);
            $c['phone'] = '+91 ' . $from;
            $c['phone_norm'] = $from;
        }
        $theirs = $from && $c && $c['phone_norm'] === $from;
        $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'whatsapp',
            'body' => ($theirs ? 'Sent their CV on WhatsApp: ' : 'CV forwarded on WhatsApp from another number: ') . $name,
            'received_at' => (string) $row['received_at'], 'read_at' => date('Y-m-d H:i:s')]);
        if ($r['outcome'] !== 'duplicate_file' && $theirs && !$quiet) {
            // The usual thank-you (email + WhatsApp template, with their details link). No email address: a plain
            // WhatsApp thank-you instead, allowed because they have just written to us.
            $a = (new Acknowledger($this->app))->acknowledge($cid, null, $owner);
            if ($a['status'] === 'skipped' && empty($c['email']) && !Contact::silenced($c) && empty($c['whatsapp_off'])) {
                $this->thank($c, $from);
            }
        }
        return ['cv_' . $r['outcome'] . ($theirs ? '' : '_fwd') . ($quiet ? '_old' : ''), $cid];
    }

    private function thank(array $c, string $from): void
    {
        $first = Questionnaires::firstName($c);
        $text = ($first !== '' ? "Hello $first, " : 'Hello, ') . "thank you for sending your CV to Eshcol Global. Our team will read it and contact you when it matches one of our openings.\n\n"
            . "See all our jobs: https://www.eshcolglobal.com/jobs/\nFollow us on LinkedIn: https://www.linkedin.com/company/eshcolglobal/\n\nEshcol Global, Chennai";
        $err = (new WaBridge($this->app))->sendText('91' . $from, $text);
        $this->app->db->insert('notes', ['entity_type' => 'candidate', 'entity_id' => (int) $c['id'],
            'body' => $err ? "Sent their CV on WhatsApp; the WhatsApp thank-you could not go ($err)." : 'Sent their CV on WhatsApp; thanked on WhatsApp (no email address in the CV).']);
    }

    /**
     * The file in a WABridge webhook: WABridge's own link (media_link) and Meta's document (file name, type, forwarded).
     * @return array{link: string, filename: string, mime: string, forwarded: bool}|null
     */
    public static function document(string $raw, string $messageId = ''): ?array
    {
        $p = json_decode($raw, true);
        if (!is_array($p)) {
            return null;
        }
        $link = is_string($p['media_link'] ?? null) ? $p['media_link'] : (is_string($p['data']['media_link'] ?? null) ? $p['data']['media_link'] : '');
        $entries = (array) ($p['entry'] ?? []);
        if (!$entries && isset($p['changes'])) {
            $entries = [$p];
        }
        foreach ($entries as $e) {
            foreach ((array) ($e['changes'] ?? []) as $ch) {
                foreach ((array) ($ch['value']['messages'] ?? []) as $m) {
                    if (($m['type'] ?? '') !== 'document' || ($messageId !== '' && isset($m['id']) && (string) $m['id'] !== $messageId)) {
                        continue;
                    }
                    $d = (array) ($m['document'] ?? []);
                    // WABridge gives its own link; Meta direct gives only the media id (19 Dec 2026).
                    $media = preg_match('/^\d{5,30}$/', (string) ($d['id'] ?? '')) ? (string) $d['id'] : '';
                    return $link === '' && $media === '' ? null : ['link' => $link, 'media_id' => $media, 'filename' => (string) ($d['filename'] ?? ''), 'mime' => (string) ($d['mime_type'] ?? ''),
                        'forwarded' => !empty($m['context']['forwarded'])];
                }
            }
        }
        return null;
    }

    /** Only WABridge's own https file links are fetched (the webhook carries a secret, but never fetch anything else). */
    public static function linkOk(string $link): bool
    {
        $u = parse_url($link);
        return is_array($u) && ($u['scheme'] ?? '') === 'https' && strtolower($u['host'] ?? '') === self::LINK_HOST && empty($u['user']) && empty($u['port']);
    }

    /** A plain file name: no folders, no control characters, at most 150 characters. */
    public static function safeName(string $n): string
    {
        $n = basename(str_replace('\\', '/', $n));
        $n = trim((string) preg_replace('/[\x00-\x1f<>:"|?*]+/', ' ', $n));
        return mb_substr($n !== '' ? $n : 'WhatsApp CV.pdf', -150);
    }

    /** Meta's file host for media downloads (lookaside.fbsbx.com). */
    public static function metaLinkOk(string $link): bool
    {
        $u = parse_url($link);
        $h = strtolower((string) ($u['host'] ?? ''));
        return is_array($u) && ($u['scheme'] ?? '') === 'https' && ($h === 'lookaside.fbsbx.com' || str_ends_with($h, '.fbsbx.com')) && empty($u['user']) && empty($u['port']);
    }

    /** @return array{0: ?string, 1: ?string} bytes, error */
    private function downloadMeta(string $mediaId): array
    {
        [$j, $err] = (new WaBridge($this->app))->meta('GET', $mediaId);
        $url = (string) ($j['url'] ?? '');
        if ($err || !self::metaLinkOk($url)) {
            return [null, $err ?? 'Meta gave no file address'];
        }
        return $this->download($url, ['Authorization: Bearer ' . (string) \Eshcol\Ats\Secrets::get($this->app, 'meta_wa_token'), 'User-Agent: EshcolRecruit/1.0']);
    }

    /** @return array{0: ?string, 1: ?string} bytes, error */
    private function download(string $url, array $headers = []): array
    {
        $ch = curl_init($url);
        $headers && curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $bytes = '';
        $tooBig = false;
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => function ($h, $chunk) use (&$bytes, &$tooBig) {
                $bytes .= $chunk;
                if (strlen($bytes) > self::MAX_BYTES) {
                    $tooBig = true;
                    return 0;
                }
                return strlen($chunk);
            }]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($tooBig) {
            return [null, 'larger than 10 MB'];
        }
        return $code === 200 ? [$bytes, null] : [null, $code ? "WABridge said $code" : "could not reach WABridge: $err"];
    }

    /** CVs that came on WhatsApp lately, for Settings › WhatsApp. */
    public function recent(int $days = 30, int $limit = 30): array
    {
        $since = $this->since();
        $rows = $this->app->db->all("SELECT i.id, i.received_at, i.body, i.handled, i.candidate_id, i.message_id, i.payload, c.full_name
            FROM whatsapp_inbox i LEFT JOIN candidates c ON c.id = i.candidate_id
            WHERE i.kind = 'document' AND i.received_at >= NOW() - INTERVAL " . (int) $days . ' DAY ORDER BY i.id DESC LIMIT ' . (int) $limit);
        foreach ($rows as &$r) {
            // Files from before 7 Dec were kept without their name: read it from what WABridge sent.
            if (trim((string) $r['body']) === '') {
                $r['body'] = (string) (self::document((string) $r['payload'], (string) $r['message_id'])['filename'] ?? '');
            }
            $r['old'] = (int) $r['id'] <= $since;
            unset($r['payload'], $r['message_id']);
        }
        return $rows;
    }

    /** What a handled value means, in plain words. */
    public static function outcome(?string $h, bool $old = false): string
    {
        if ($h !== null && str_ends_with($h, '_old')) {
            return self::outcome(substr($h, 0, -4)) . ' (came before 7 Dec; nobody messaged)';
        }
        return match (true) {
            $h === null && $old => 'Came before 7 Dec: being taken in once, without messages',
            $h === null => 'Waiting (taken in within 5 minutes)',
            $h === 'cv_new' => 'New candidate added',
            $h === 'cv_updated' => 'Added as their latest CV',
            $h === 'cv_duplicate_file' => 'Same CV we already had',
            str_ends_with($h, '_fwd') => 'Forwarded by someone else: added, sender not messaged',
            $h === 'cv_skipped_type' => 'Not a CV file (photo or other type): open it on the phone',
            $h === 'cv_failed_read' => 'Could not be read: open it on the phone',
            $h === 'cv_failed_stopped' => 'The file stopped the reader twice, so it was put aside: open it on the phone',
            $h === 'cv_failed_download', $h === 'cv_failed_link', $h === 'cv_failed_no_link' => 'Could not be downloaded: open it on the phone',
            default => $h,
        };
    }
}
