<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Db;

/**
 * WhatsApp to an Excel list (Benjamin, 1 Jan 2027: forklift operators from the Tamil Nadu Private Jobs portal). People on
 * the list are not candidates. Each number gets one message per template, ever, in batches the owner sends himself; a
 * Meta-approved template only. Left out: wrong numbers, repeats, anyone who replied STOP or Not interested before, and
 * anyone in Recruit who is not to be contacted. Their answers show on the list; STOP always works.
 */
final class WaLists
{
    public const BATCH = 25;
    public const BATCH_MAX = 50;
    /** Batches go out between these hours only. */
    public const FROM_HOUR = 9;
    public const TO_HOUR = 19;
    /** How long after our message a reply still belongs to the list. */
    public const REPLY_DAYS = 14;
    public const REPLY_MAX = 900;

    /** Tests: the free-text sender, in place of WhatsApp. @var ?callable(string, string): ?string */
    public static $sender = null;
    /** Tests: the time now. */
    public static ?int $now = null;

    public function __construct(private readonly App $app)
    {
    }

    private static function hash(string $number): string
    {
        return hash('sha256', 'wa-off|' . $number);
    }

    public static function turnOff(Db $db, string $number, string $reason): void
    {
        $db->run('INSERT IGNORE INTO wa_number_off (number_hash, reason) VALUES (?, ?)', [self::hash($number), $reason]);
    }

    /**
     * Templates that suit a list: Marketing, at most the name to fill in. Approved ones can be sent; the others are shown
     * with their status.
     * @return array<string, array>
     */
    public function templates(): array
    {
        $buttons = json_decode((string) $this->app->setting('meta_template_buttons', '{}'), true) ?: [];
        $out = [];
        foreach ($this->app->db->all("SELECT * FROM whatsapp_templates WHERE category = 'MARKETING' ORDER BY name, language = 'en'") as $t) {
            preg_match_all('/\{\{\s*(\w+)\s*\}\}/', (string) $t['body'], $m);
            if (array_diff($m[1], ['1']) || !empty($buttons[$t['name'] . '|' . $t['template_id']])) {
                continue;
            }
            $out[$t['name']] = $t + ['takes_name' => (bool) $m[1]];
        }
        return $out;
    }

    /** "KUMAR S" as "Kumar S"; "there" when the sheet has no name, so the message still reads "Hello there". */
    public static function niceName(string $n): string
    {
        $n = trim((string) preg_replace(['/^(mr|mrs|ms|miss|thiru|tmt|selvan|selvi)\b[.\s]+/iu', '/[^\p{L}\p{M}.\' ]+/u', '/\s+/u'], ['', ' ', ' '], $n));
        if ($n === '' || $n === '.') {
            return 'there';
        }
        $n = $n === mb_strtoupper($n) || $n === mb_strtolower($n) ? mb_convert_case($n, MB_CASE_TITLE, 'UTF-8') : $n;
        return mb_substr($n, 0, 60);
    }

    /**
     * Keep a list. Nothing is sent. @param list<array{name: string, number: string, area: string}> $people
     */
    public function create(string $name, ?int $roleId, string $template, string $source, string $reply, array $people, int $userId): int
    {
        $db = $this->app->db;
        $id = $db->tx(function () use ($db, $name, $roleId, $template, $source, $reply, $people, $userId): int {
            $id = $db->insert('wa_lists', ['name' => mb_substr($name, 0, 120), 'role_id' => $roleId, 'template' => $template, 'source' => mb_substr($source, 0, 160),
                'reply_text' => mb_substr($reply, 0, self::REPLY_MAX), 'created_by' => $userId]);
            $seen = [];
            foreach ($people as $p) {
                $full = WaBridge::number($p['number']);
                $num = $full ? substr($full, -10) : mb_substr($p['number'], 0, 20);
                $why = $full === null ? 'Not an Indian mobile number' : (isset($seen[$num]) ? 'Same number twice in the sheet' : $this->keepOut($num, $template));
                $full && $seen[$num] = true;
                $db->insert('wa_list_people', ['list_id' => $id, 'name' => mb_substr($p['name'], 0, 120), 'number' => $num,
                    'area' => $p['area'] !== '' ? mb_substr($p['area'], 0, 120) : null, 'skip_reason' => $why]);
            }
            return $id;
        });
        Audit::log('wa_list_added', 'wa_list', $id, ['people' => count($people)]);
        return $id;
    }

    /** Why this number gets nothing, or null. Checked when the list is added and again when a batch is sent. */
    private function keepOut(string $num, string $template): ?string
    {
        $db = $this->app->db;
        if ($db->col('SELECT 1 FROM wa_number_off WHERE number_hash = ?', [self::hash($num)])) {
            return 'Asked for no more messages';
        }
        if ($db->col("SELECT 1 FROM wa_list_people p JOIN wa_lists l ON l.id = p.list_id WHERE p.number = ? AND l.template = ? AND p.queue_id IS NOT NULL LIMIT 1", [$num, $template])) {
            return 'Already messaged with this template';
        }
        foreach ($db->all('SELECT do_not_contact, removal_requested_at, whatsapp_off, unreliable_at, red_listed_at FROM candidates WHERE phone_norm = ?', [$num]) as $c) {
            if (!Contact::canPutForward($c) || !empty($c['whatsapp_off'])) {
                return 'In Recruit, not to be contacted';
            }
        }
        return null;
    }

    public function find(int $id): ?array
    {
        return $this->app->db->one('SELECT l.*, r.title AS role_title, r.code AS role_code FROM wa_lists l LEFT JOIN roles r ON r.id = l.role_id WHERE l.id = ?', [$id]);
    }

    /** All lists with their counts, newest first. */
    public function all(): array
    {
        return $this->app->db->all("SELECT l.*, r.title AS role_title, COUNT(p.id) AS people, SUM(p.queue_id IS NULL AND p.skip_reason IS NULL AND p.answer IS NULL) AS ready,
                SUM(q.status = 'sent') AS sent, SUM(p.answer = 'interested') AS interested
            FROM wa_lists l LEFT JOIN roles r ON r.id = l.role_id LEFT JOIN wa_list_people p ON p.list_id = l.id LEFT JOIN whatsapp_queue q ON q.id = p.queue_id
            GROUP BY l.id ORDER BY l.id DESC");
    }

    /** Everyone on a list, with what happened, and what they wrote since our message. */
    public function people(int $listId): array
    {
        $db = $this->app->db;
        $rows = $db->all("SELECT p.*, q.status AS q_status, q.dlr_status, q.sent_at, q.not_before, q.last_error,
                (SELECT c.id FROM candidates c WHERE c.phone_norm = p.number ORDER BY c.updated_at DESC LIMIT 1) AS candidate_id
            FROM wa_list_people p LEFT JOIN whatsapp_queue q ON q.id = p.queue_id WHERE p.list_id = ?
            ORDER BY FIELD(COALESCE(p.answer, ''), 'interested', 'replied', '', 'not_interested', 'stop'), p.skip_reason IS NOT NULL, p.queue_id IS NULL, p.id", [$listId]);
        foreach ($rows as &$r) {
            $r['wrote'] = $r['sent_at'] === null ? [] : $db->all("SELECT kind, body, received_at FROM whatsapp_inbox WHERE from_number = ? AND received_at >= ?
                AND kind NOT IN ('status', 'echo', 'reaction', 'unknown') ORDER BY id LIMIT 30", [$r['number'], $r['sent_at']]);
        }
        unset($r);
        return $rows;
    }

    /** The next people to message, still allowed. Anyone no longer allowed is marked with the reason. */
    public function next(array $list, int $n): array
    {
        $db = $this->app->db;
        $out = [];
        foreach ($db->all('SELECT * FROM wa_list_people WHERE list_id = ? AND queue_id IS NULL AND skip_reason IS NULL AND answer IS NULL ORDER BY id', [$list['id']]) as $p) {
            if ($why = $this->keepOut((string) $p['number'], (string) $list['template'])) {
                $db->run('UPDATE wa_list_people SET skip_reason = ? WHERE id = ?', [$why, $p['id']]);
                continue;
            }
            $out[] = $p;
            if (count($out) >= $n) {
                break;
            }
        }
        return $out;
    }

    public function waiting(int $listId): int
    {
        return (int) $this->app->db->col("SELECT COUNT(*) FROM wa_list_people p JOIN whatsapp_queue q ON q.id = p.queue_id WHERE p.list_id = ? AND q.status IN ('queued', 'held')", [$listId]);
    }

    /** When a batch sent now goes out: now, or 9 am when it is evening or night. */
    public static function goesAt(): string
    {
        $t = self::$now ?? time();
        $h = (int) date('G', $t);
        return match (true) {
            $h < self::FROM_HOUR => date('Y-m-d', $t) . sprintf(' %02d:00:00', self::FROM_HOUR),
            $h >= self::TO_HOUR => date('Y-m-d', strtotime('+1 day', $t)) . sprintf(' %02d:00:00', self::FROM_HOUR),
            default => date('Y-m-d H:i:s', $t),
        };
    }

    /**
     * Send the batch he was shown. $ids: exactly those people; if the next batch is no longer the same, nothing goes.
     * @param list<int> $ids @return array{0: int, 1: ?string} how many, error
     */
    public function sendBatch(array $list, array $ids, int $userId): array
    {
        $t = $this->templates()[$list['template']] ?? null;
        if (!$t || $t['status'] !== 'APPROVED') {
            return [0, 'Nothing was sent: Meta has not approved the template "' . $list['template'] . '" yet. Press "Check with Meta" to look again.'];
        }
        $W = new WaBridge($this->app);
        if (!$W->live() && !$this->app->isLocal()) {
            return [0, 'Nothing was sent: WhatsApp sending is switched off in Settings.'];
        }
        $db = $this->app->db;
        $key = 'wa_list_' . (int) $list['id'];
        if (!(int) $db->col('SELECT GET_LOCK(?, 5)', [$key])) {
            return [0, 'This list is being sent in another window.'];
        }
        try {
            if ($this->waiting((int) $list['id']) > 0) {
                return [0, 'The last batch is still going out. Send the next one when it has gone.'];
            }
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (!$ids || count($ids) > self::BATCH_MAX) {
                return [0, 'Choose between 1 and ' . self::BATCH_MAX . ' people.'];
            }
            $batch = $this->next($list, count($ids));
            if (array_map(fn ($p) => (int) $p['id'], $batch) !== $ids) {
                return [0, 'Nothing was sent: the list changed since you opened the page. Check the batch below and press Send again.'];
            }
            $at = self::goesAt();
            $n = $db->tx(function () use ($db, $W, $list, $batch, $t, $at): int {
                $n = 0;
                foreach ($batch as $p) {
                    $q = $W->enqueue('91' . $p['number'], (string) $list['template'], $t['takes_name'] ? [self::niceName((string) $p['name'])] : [], [], 'wa_list', (int) $p['id'], 'en', null, $at);
                    if ($q) {
                        $db->run('UPDATE wa_list_people SET queue_id = ?, queued_at = NOW() WHERE id = ?', [$q, $p['id']]);
                        $n++;
                    }
                }
                return $n;
            });
            Audit::log('wa_list_batch', 'wa_list', (int) $list['id'], ['people' => $n, 'by' => $userId]);
            return [$n, null];
        } finally {
            $db->run('DO RELEASE_LOCK(?)', [$key]);
        }
    }

    /** Stop what has not gone yet: those people are ready again. */
    public function cancelWaiting(int $listId): int
    {
        $db = $this->app->db;
        $n = 0;
        foreach ($db->all("SELECT p.id, q.id AS qid FROM wa_list_people p JOIN whatsapp_queue q ON q.id = p.queue_id WHERE p.list_id = ? AND q.status IN ('queued', 'held')", [$listId]) as $r) {
            if ($db->run("UPDATE whatsapp_queue SET status = 'cancelled', last_error = 'Stopped by you' WHERE id = ? AND status IN ('queued', 'held')", [$r['qid']])->rowCount() > 0) {
                $db->run('UPDATE wa_list_people SET queue_id = NULL, queued_at = NULL WHERE id = ?', [$r['id']]);
                $n++;
            }
        }
        $n && Audit::log('wa_list_stopped', 'wa_list', $listId, ['people' => $n]);
        return $n;
    }

    /** Delete a list and the names and numbers on it. Who said STOP is remembered. */
    public function delete(int $listId): void
    {
        $this->cancelWaiting($listId);
        $db = $this->app->db;
        $db->tx(function () use ($db, $listId): void {
            $db->run("DELETE q FROM whatsapp_queue q JOIN wa_list_people p ON q.id = p.queue_id WHERE p.list_id = ?", [$listId]);
            $db->run("DELETE FROM whatsapp_queue WHERE related_type = 'wa_list' AND status = 'cancelled' AND related_id IN (SELECT id FROM wa_list_people WHERE list_id = ?)", [$listId]);
            $db->run('DELETE FROM wa_lists WHERE id = ?', [$listId]);
        });
        Audit::log('wa_list_deleted', 'wa_list', $listId);
    }

    /** Before each send: list messages to anyone who has said stop since, or is now not to be contacted, are dropped. */
    public static function cancelStopped(Db $db): void
    {
        if (!$db->col("SELECT 1 FROM whatsapp_queue WHERE related_type = 'wa_list' AND status IN ('queued', 'held') LIMIT 1")) {
            return;
        }
        $db->run("UPDATE whatsapp_queue q SET q.status = 'cancelled', q.last_error = 'Asked for no more messages, or not to be contacted'
            WHERE q.related_type = 'wa_list' AND q.status IN ('queued', 'held') AND (
                EXISTS (SELECT 1 FROM wa_number_off o WHERE o.number_hash = SHA2(CONCAT('wa-off|', RIGHT(q.to_number, 10)), 256))
                OR EXISTS (SELECT 1 FROM candidates c WHERE c.phone_norm = RIGHT(q.to_number, 10)
                    AND (c.do_not_contact = 1 OR c.removal_requested_at IS NOT NULL OR c.whatsapp_off = 1 OR c.unreliable_at IS NOT NULL OR c.red_listed_at IS NOT NULL)))");
    }

    /**
     * A message or button tap from a number (last 10 digits). True when it belongs to a list and is dealt with here, so
     * no welcome or keyword reply goes. STOP returns false on purpose: the usual STOP confirmation still goes.
     */
    public function reply(string $number, string $kind, string $body, int $inboxId): bool
    {
        $db = $this->app->db;
        $key = WaAutoReply::match($body, $kind, true);
        $stop = in_array($key, ['STOP', 'REMOVE'], true);
        if ($number === '') {
            return false;
        }
        $stop && self::turnOff($db, $number, 'stop');
        $p = $db->one("SELECT p.*, l.reply_text, q.sent_at FROM wa_list_people p JOIN wa_lists l ON l.id = p.list_id JOIN whatsapp_queue q ON q.id = p.queue_id
            WHERE p.number = ? AND q.status = 'sent' AND q.sent_at >= NOW() - INTERVAL " . self::REPLY_DAYS . ' DAY ORDER BY q.sent_at DESC, p.id DESC LIMIT 1', [$number]);
        if (!$p) {
            return false;
        }
        // Someone who is also in Recruit: only a tap on this message's own buttons (or STOP) is the list's; what they type, and
        // our other templates' buttons, go the usual way.
        if (!$stop && (($kind !== 'button' && $db->col('SELECT 1 FROM candidates WHERE phone_norm = ? LIMIT 1', [$number])) || str_starts_with((string) $key, 'BUTTON:'))) {
            return false;
        }
        $said = mb_strtolower(trim($body, " .!\t\n"));
        $no = (bool) preg_match('/^(no|not interested|no thanks|no thank you|not now|விருப்பம் இல்லை|வேண்டாம்)$/u', $said);
        $yes = !$no && (bool) preg_match('/^(yes|interested|i am interested|i\'m interested|yes interested|விருப்பம்|interested \/ விருப்பம்)( sir| madam)?$/u', $said);
        $answer = $stop ? 'stop' : ($no ? 'not_interested' : ($yes ? 'interested' : 'replied'));
        // Details after "Interested" keep the answer; a later no or STOP replaces it.
        if (!($answer === 'replied' && $p['answer'] !== null)) {
            $db->run('UPDATE wa_list_people SET answer = ?, answered_at = NOW() WHERE id = ?', [$answer, $p['id']]);
        }
        if ($stop) {
            return false;
        }
        $no && self::turnOff($db, $number, 'not_interested');
        $db->run("UPDATE whatsapp_inbox SET handled = 'list_reply' WHERE id = ? AND handled IS NULL", [$inboxId]);
        if ($yes && $p['answer'] !== 'interested' && trim((string) $p['reply_text']) !== '') {
            $W = new WaBridge($this->app);
            $err = self::$sender ? (self::$sender)('91' . $number, (string) $p['reply_text']) : ($W->live() ? $W->sendText('91' . $number, (string) $p['reply_text']) : null);
            $err !== null && App::logError('wa list reply', new \RuntimeException($err));
        }
        return true;
    }
}
