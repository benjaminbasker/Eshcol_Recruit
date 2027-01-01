<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;

/**
 * The WABridge webhook (28 Nov 2026): https://recruit.../hooks/wabridge/<secret>. WABridge's payload is not
 * documented, so every call is stored as it came and read the common shapes: Meta's own
 * (entry[].changes[].value.messages[] / statuses[]) and flat ones (from / mobile / sender, message / text / body).
 * A reply is matched to a candidate by the last 10 digits of the mobile; "STOP" turns their WhatsApp off.
 */
final class WaInbox
{
    private const STOP = ['stop', 'unsubscribe', 'stop all', 'opt out', 'optout'];

    public function __construct(private readonly App $app)
    {
    }

    public function token(): string
    {
        $t = (string) $this->app->setting('wabridge_webhook_token', '');
        if (strlen($t) < 32) {
            $t = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
            $this->app->db->run("INSERT INTO settings (k, v) VALUES ('wabridge_webhook_token', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$t]);
        }
        return $t;
    }

    public function webhookUrl(): string
    {
        return rtrim((string) ($this->app->config['app']['url'] ?? ''), '/') . '/hooks/wabridge/' . $this->token();
    }

    public function validToken(string $t): bool
    {
        $mine = (string) $this->app->setting('wabridge_webhook_token', '');
        return strlen($mine) >= 32 && hash_equals($mine, $t);
    }

    /** Store one webhook call. Returns how many rows were recorded (a Meta-style call can hold several). */
    public function record(string $raw): int
    {
        $p = json_decode($raw, true);
        if (!is_array($p)) {
            parse_str($raw, $p); // form-encoded, just in case
        }
        $items = is_array($p) && $p ? $this->items($p) : [];
        if (!$items) {
            $items = [['kind' => 'unknown', 'from' => null, 'body' => null, 'id' => null]];
        }
        $db = $this->app->db;
        $n = 0;
        foreach ($items as $i => $it) {
            $from = FieldExtractor::normalisePhone($it['from'] ?? null);
            $cand = $from ? $db->col('SELECT id FROM candidates WHERE phone_norm = ? ORDER BY updated_at DESC LIMIT 1', [$from]) : null;
            $body = $it['body'] !== null ? mb_substr(trim((string) $it['body']), 0, 1000) : null;
            // The same message posted twice (a retry) is kept once more but acted on only once.
            $seen = $it['id'] !== null && in_array($it['kind'], ['text', 'button'], true) && $db->col('SELECT 1 FROM whatsapp_inbox WHERE message_id = ? AND kind IN ("text", "button") LIMIT 1', [mb_substr((string) $it['id'], 0, 120)]);
            $rowId = $db->insert('whatsapp_inbox', ['kind' => $it['kind'], 'from_number' => $from, 'candidate_id' => $cand ?: null, 'body' => $body,
                'message_id' => $it['id'] !== null ? mb_substr((string) $it['id'], 0, 120) : null, 'payload' => $i === 0 ? mb_substr($raw, 0, 200000) : null]);
            $n++;
            if ($it['kind'] === 'status' && $body && ($it['id'] !== null || !empty($it['ref']))) {
                // Matched by Meta's wamid or by WABridge's own id (which is what we keep from createmessage).
                $db->run('UPDATE whatsapp_queue SET dlr_status = ?, dlr_at = NOW(), last_error = COALESCE(?, last_error) WHERE message_id IN (?, ?)',
                    [mb_substr(strtolower($body), 0, 20), !empty($it['error']) ? mb_substr((string) $it['error'], 0, 500) : null, (string) ($it['id'] ?? ''), (string) ($it['ref'] ?? '')]);
            }
            $typed = in_array($it['kind'], ['text', 'button'], true) && $body !== null && $body !== '';
            if ($cand && in_array($it['kind'], ['text', 'button'], true) && in_array(strtolower(trim((string) $body, " .!\t\n")), self::STOP, true)) {
                $db->run('UPDATE candidates SET whatsapp_off = 1 WHERE id = ?', [$cand]);
                $this->listReply((string) $from, 'text', 'stop', $rowId);
                $db->insert('notes', ['entity_type' => 'candidate', 'entity_id' => $cand, 'body' => 'Replied STOP on WhatsApp: WhatsApp messages turned off.']);
                !$seen && $this->autoReply((string) $from, (int) $cand, (string) $it['kind'], (string) $body, $rowId, '', true);
            } elseif ($cand && $it['kind'] === 'echo' && $body !== null && $body !== '' && !($it['id'] !== null && $db->col("SELECT 1 FROM whatsapp_inbox WHERE message_id = ? AND kind = 'echo' AND id <> ? LIMIT 1", [mb_substr((string) $it['id'], 0, 120), $rowId]))) {
                // Your reply from the phone: into their conversation as yours, and their messages count as read.
                $db->insert('candidate_messages', ['candidate_id' => (int) $cand, 'direction' => 'out', 'source' => 'whatsapp', 'body' => mb_substr($body, 0, 5000),
                    'received_at' => date('Y-m-d H:i:s'), 'read_at' => date('Y-m-d H:i:s')]);
                (new CandidateMessages($this->app))->markRead((int) $cand, 'whatsapp');
                $db->run('UPDATE whatsapp_inbox SET handled = ? WHERE id = ?', ['phone_reply', $rowId]);
            } elseif ($cand && !$seen && in_array($it['kind'], ['text', 'button'], true) && $body !== null && $body !== '') {
                // What the reply does (30 Nov 2026): into their conversation, buttons acted on, "remove me" answered. WaReplies.
                $done = (new WaReplies($this->app))->handle((int) $cand, (string) $it['kind'], $body, $from !== null ? '91' . $from : null);
                $done !== '' && $db->run('UPDATE whatsapp_inbox SET handled = ? WHERE id = ?', [$done, $rowId]);
                $this->listReply((string) $from, (string) $it['kind'], $body, $rowId) || $this->autoReply((string) $from, (int) $cand, (string) $it['kind'], $body, $rowId, $done);
            } elseif (!$cand && $from !== null && !$seen && $typed) {
                // Someone not in Recruit yet (12 Dec 2026): the welcome message or a keyword reply (WaAutoReply).
                $this->listReply($from, (string) $it['kind'], $body, $rowId) || $this->autoReply($from, null, (string) $it['kind'], $body, $rowId);
            }
        }
        $db->run('DELETE FROM whatsapp_inbox WHERE received_at < NOW() - INTERVAL 1 YEAR');
        return $n;
    }

    /** Someone on an Excel list we messaged (1 Jan 2027)? Then their answer goes to that list, with its own reply. */
    private function listReply(string $from, string $kind, string $body, int $rowId): bool
    {
        try {
            return (new WaLists($this->app))->reply($from, $kind, $body, $rowId);
        } catch (\Throwable $e) {
            App::logError('wa list reply', $e);
            return false;
        }
    }

    /** The approved welcome / keyword reply (12 Dec 2026). Never stops the webhook: a failure is only logged. */
    private function autoReply(string $from, ?int $cand, string $kind, string $body, int $rowId, string $done = '', bool $stopped = false): void
    {
        if ($from === '') {
            return;
        }
        try {
            (new WaAutoReply($this->app))->handle($from, $cand, $kind, $body, $rowId, $done, $stopped);
        } catch (\Throwable $e) {
            App::logError('wa auto reply', $e);
        }
    }

    /** @return list<array{kind: string, from: ?string, body: ?string, id: ?string}> */
    private function items(array $p): array
    {
        $out = [];
        // Meta's shape. WABridge (sample, 30 Nov 2026) sends one entry on its own, without Meta's "entry" list around it:
        // {"id": "<waba>", "changes": [{"value": {...}, "field": "messages"}], "message_id": <WABridge's own id>}.
        $entries = (array) ($p['entry'] ?? []);
        if (!$entries && isset($p['changes'])) {
            $entries = [$p];
        }
        // WABridge's own id for the message we sent (what createmessage gave us), for matching a delivery status.
        $ref = isset($p['message_id']) && is_scalar($p['message_id']) ? (string) $p['message_id'] : null;
        foreach ($entries as $e) {
            foreach ((array) ($e['changes'] ?? []) as $c) {
                $v = (array) ($c['value'] ?? []);
                // Our own number writing (1 Dec 2026): a reply sent from the WhatsApp Business app on the phone. Meta's
                // coexistence sends these as "message_echoes" (field smb_message_echoes); some providers put them in
                // "messages" with our number as the sender. Either way it is an echo, filed under the person written to.
                $ours = preg_replace('/\D/', '', (string) ($v['metadata']['display_phone_number'] ?? ''));
                foreach ((array) ($v['message_echoes'] ?? []) as $m) {
                    $out[] = ['kind' => 'echo', 'from' => isset($m['to']) ? (string) $m['to'] : null] + array_diff_key($this->message((array) $m), ['kind' => 1, 'from' => 1]);
                }
                foreach ((array) ($v['messages'] ?? []) as $m) {
                    $m = (array) $m;
                    if ($ours !== '' && preg_replace('/\D/', '', (string) ($m['from'] ?? '')) === $ours && isset($m['to'])) {
                        $out[] = ['kind' => 'echo', 'from' => (string) $m['to']] + array_diff_key($this->message($m), ['kind' => 1, 'from' => 1]);
                        continue;
                    }
                    $out[] = $this->message($m);
                }
                foreach ((array) ($v['statuses'] ?? []) as $s) {
                    // Meta gives the reason for a failure in errors[] (4 Dec 2026: e.g. 131049, held back by Meta's per-person limit).
                    $e = (array) ($s['errors'][0] ?? []);
                    $why = $e ? trim((isset($e['code']) ? 'Error ' . $e['code'] . ': ' : '') . (string) ($e['error_data']['details'] ?? $e['message'] ?? $e['title'] ?? ''), ': ') : null;
                    $out[] = ['kind' => 'status', 'from' => $s['recipient_id'] ?? null, 'body' => isset($s['status']) ? (string) $s['status'] : null, 'id' => $s['id'] ?? null, 'ref' => $ref, 'error' => $why ?: null];
                }
            }
        }
        if ($out) {
            return $out;
        }
        // Flat shapes, possibly wrapped in "data"
        $d = isset($p['data']) && is_array($p['data']) ? $p['data'] + $p : $p;
        if (isset($d['messages']) && is_array($d['messages'])) {
            foreach ($d['messages'] as $m) {
                is_array($m) && $out[] = $this->message($m);
            }
            return $out;
        }
        $from = $d['from'] ?? $d['mobile'] ?? $d['sender'] ?? $d['phone'] ?? $d['wa_id'] ?? $d['source_number'] ?? $d['number'] ?? null;
        $text = $d['button_text'] ?? $d['button'] ?? $d['message'] ?? $d['text'] ?? $d['body'] ?? $d['content'] ?? null;
        if (is_array($text)) {
            $text = $text['body'] ?? $text['text'] ?? $text['title'] ?? null;
        }
        $status = $d['status'] ?? $d['dlr_status'] ?? null;
        $isButton = isset($d['button_text']) || isset($d['button']) || ($d['type'] ?? '') === 'button' || ($d['type'] ?? '') === 'interactive';
        if ($text !== null || $from !== null) {
            $out[] = ['kind' => $text !== null ? ($isButton ? 'button' : 'text') : (is_string($status) ? 'status' : 'unknown'),
                'from' => is_scalar($from) ? (string) $from : null, 'body' => is_scalar($text) ? (string) $text : (is_string($status) ? $status : null),
                'id' => isset($d['messageid']) ? (string) $d['messageid'] : (isset($d['message_id']) ? (string) $d['message_id'] : (isset($d['id']) && is_scalar($d['id']) ? (string) $d['id'] : null))];
        }
        return $out;
    }

    private function message(array $m): array
    {
        $body = $m['button']['text'] ?? $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? $m['text']['body'] ?? (is_string($m['text'] ?? null) ? $m['text'] : null);
        // A file (7 Dec 2026): its name, so the inbox shows what came; WaCvIntake takes CVs in.
        $body ??= isset($m['document']) ? (string) ($m['document']['filename'] ?? $m['document']['caption'] ?? 'file') : null;
        $kind = isset($m['button']) || isset($m['interactive']) ? 'button' : (isset($m['text']) ? 'text' : (string) ($m['type'] ?? 'unknown'));
        return ['kind' => mb_substr($kind, 0, 20), 'from' => isset($m['from']) ? (string) $m['from'] : null, 'body' => $body !== null ? (string) $body : null, 'id' => isset($m['id']) ? (string) $m['id'] : null];
    }

    /**
     * Messages from numbers that are on no candidate (2 Dec 2026, Benjamin: "add them" to the WhatsApp page), newest first,
     * one entry per number: the WhatsApp profile name, the last few messages, and the candidate if one has that number now.
     * @return list<array{number: string, name: ?string, last_at: string, count: int, messages: list<array{body: string, at: string}>, candidate_id: ?int, candidate_name: ?string}>
     */
    public function unknownSenders(int $days = 30): array
    {
        $db = $this->app->db;
        $rows = $db->all("SELECT from_number, body, received_at, payload FROM whatsapp_inbox
            WHERE candidate_id IS NULL AND from_number IS NOT NULL AND kind IN ('text', 'button') AND body IS NOT NULL AND body <> ''
              AND received_at >= NOW() - INTERVAL " . max(1, $days) . ' DAY ORDER BY id DESC LIMIT 500');
        $out = [];
        foreach ($rows as $r) {
            $n = (string) $r['from_number'];
            if (preg_match('/^0+$/', $n)) {
                continue; // not a real number (a test call)
            }
            if (!isset($out[$n])) {
                $out[$n] = ['number' => $n, 'name' => null, 'last_at' => (string) $r['received_at'], 'count' => 0, 'messages' => [], 'candidate_id' => null, 'candidate_name' => null];
            }
            $out[$n]['count']++;
            count($out[$n]['messages']) < 50 && $out[$n]['messages'][] = ['body' => (string) $r['body'], 'at' => (string) $r['received_at']];
            if ($out[$n]['name'] === null && $r['payload']) {
                $p = json_decode((string) $r['payload'], true);
                foreach ((array) ($p['entry'][0]['changes'] ?? $p['changes'] ?? []) as $c) {
                    foreach ((array) ($c['value']['contacts'] ?? []) as $ct) {
                        if (FieldExtractor::normalisePhone((string) ($ct['wa_id'] ?? '')) === $n && trim((string) ($ct['profile']['name'] ?? '')) !== '') {
                            $out[$n]['name'] = mb_substr(trim((string) $ct['profile']['name']), 0, 80);
                        }
                    }
                }
            }
        }
        // What Recruit sent them by itself (12 Dec 2026): the welcome message or a keyword reply, between their messages.
        try {
            foreach ($out as $n => $x) {
                foreach ($db->all("SELECT keyword, created_at FROM wa_auto_replies WHERE from_number = ? AND status = 'sent' AND created_at >= NOW() - INTERVAL " . max(1, $days) . ' DAY ORDER BY id DESC LIMIT 20', [$n]) as $a) {
                    $out[$n]['messages'][] = ['body' => 'Recruit replied automatically: ' . WaAutoReply::label((string) $a['keyword']), 'at' => (string) $a['created_at'], 'auto' => true];
                }
                usort($out[$n]['messages'], fn ($a, $b) => strcmp($b['at'], $a['at']));
            }
        } catch (\PDOException) {
            // before update 109
        }
        // Someone added since (a CV uploaded later): link to them.
        foreach ($out as $n => $x) {
            $c = $db->one('SELECT id, full_name FROM candidates WHERE phone_norm = ? ORDER BY updated_at DESC LIMIT 1', [$n]);
            if ($c) {
                $out[$n]['candidate_id'] = (int) $c['id'];
                $out[$n]['candidate_name'] = (string) $c['full_name'];
            }
        }
        return array_values($out);
    }

    /** When the last reply or button tap came in (Settings shows it, so you can see the webhook still works). */
    public function lastReply(): ?string
    {
        $t = $this->app->db->col("SELECT MAX(received_at) FROM whatsapp_inbox WHERE kind IN ('text', 'button')");
        return $t ? (string) $t : null;
    }

    /**
     * Delivery reports (19 Dec 2026): the latest report for each message in the last 7 days, newest first, with Meta's
     * reason when one failed. Meta sends every report for the number here, so HRMS's messages show too ("Not from Recruit").
     * @return list<array{at: string, status: string, to: ?string, what: string, error: ?string}>
     */
    public function deliveryReports(int $limit = 30): array
    {
        $db = $this->app->db;
        $rows = $db->all("SELECT i.id, i.received_at, i.body, i.from_number, i.message_id, i.payload FROM whatsapp_inbox i
            JOIN (SELECT MAX(id) AS id FROM whatsapp_inbox WHERE kind = 'status' AND message_id IS NOT NULL AND received_at >= NOW() - INTERVAL 7 DAY
                  GROUP BY message_id ORDER BY MAX(id) DESC LIMIT " . (int) $limit . ") t ON t.id = i.id ORDER BY i.id DESC");
        $out = [];
        foreach ($rows as $r) {
            $error = null;
            $p = $r['payload'] !== null ? json_decode((string) $r['payload'], true) : null;
            if (is_array($p)) {
                foreach ($this->items($p) as $it) {
                    if (($it['kind'] ?? '') === 'status' && (string) ($it['id'] ?? '') === (string) $r['message_id'] && !empty($it['error'])) {
                        $error = (string) $it['error'];
                    }
                }
            }
            // Recruit keeps WABridge's own id for what WABridge sent, which comes beside Meta's in the report (19 Dec 2026).
            $ref = is_array($p) && isset($p['message_id']) && is_scalar($p['message_id']) ? (string) $p['message_id'] : '';
            $q = $db->one('SELECT q.template, q.last_error, c.full_name FROM whatsapp_queue q LEFT JOIN candidates c ON c.id = q.candidate_id WHERE q.message_id IN (?, ?) LIMIT 1', [(string) $r['message_id'], $ref !== '' ? $ref : (string) $r['message_id']]);
            if ($error === null && $q && strtolower((string) $r['body']) === 'failed' && $q['last_error']) {
                $error = (string) $q['last_error'];
            }
            $n = (string) ($r['from_number'] ?? '');
            $out[] = ['at' => (string) $r['received_at'], 'status' => strtolower((string) $r['body']),
                'to' => $n !== '' ? substr($n, 0, 2) . 'xxxxx' . substr($n, -3) : null,
                'what' => $q ? trim((string) $q['template'] . ($q['full_name'] ? ' to ' . $q['full_name'] : '')) : 'Not from Recruit (HRMS, or the phone)',
                'error' => $error];
        }
        return $out;
    }

    /**
     * WhatsApp dashboard (19 Dec 2026, like WABridge's): every message from the company number in the period, by its best
     * report (read, delivered, failed, sent), per day, per sender (Recruit, or HRMS and the phone), per Recruit template,
     * Meta's reasons for failures and its billing categories. Meta reports every message on the number to Recruit's webhook,
     * so HRMS's show too. Recruit's sends Meta refused outright (no report) count as failed.
     * @return array{days: int, totals: array<string,int>, by_day: array<string,array<string,int>>, by_source: array<string,array<string,int>>,
     *   by_template: array<string,array<string,int>>, reasons: array<string,int>, categories: array<string,int>}
     */
    public function dashboard(int $days = 7): array
    {
        $days = max(1, min(90, $days));
        $db = $this->app->db;
        $since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $look = date('Y-m-d H:i:s', strtotime($since . ' -2 days'));
        $rank = ['accepted' => 0, 'sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4];
        $msgs = [];
        $info = [];
        $wamidOf = [];
        foreach ($db->all("SELECT message_id, LOWER(body) AS st, received_at, payload FROM whatsapp_inbox WHERE kind = 'status' AND message_id IS NOT NULL AND received_at >= ? ORDER BY id", [$look]) as $r) {
            $id = (string) $r['message_id'];
            $st = (string) $r['st'];
            if (!isset($msgs[$id])) {
                $msgs[$id] = ['first' => (string) $r['received_at'], 'st' => $st];
            } elseif (($rank[$st] ?? -1) > ($rank[$msgs[$id]['st']] ?? -1)) {
                $msgs[$id]['st'] = $st;
            }
            if ($r['payload'] === null) {
                continue;
            }
            $p = json_decode((string) $r['payload'], true);
            // WABridge puts its own id for the message (the one Recruit keeps) beside Meta's statuses (19 Dec 2026 fix:
            // without this, Recruit's WABridge sends showed as "no report" and their reports as HRMS's).
            $ref = is_array($p) && isset($p['message_id']) && is_scalar($p['message_id']) ? (string) $p['message_id'] : null;
            foreach (is_array($p) ? (array) ($p['entry'] ?? (isset($p['changes']) ? [$p] : [])) : [] as $e) {
                foreach ((array) ($e['changes'] ?? []) as $c) {
                    foreach ((array) ($c['value']['statuses'] ?? []) as $s) {
                        $sid = (string) ($s['id'] ?? '');
                        if ($sid === '') {
                            continue;
                        }
                        $ref !== null && $ref !== '' && $wamidOf[$ref] = $sid;
                        if (!empty($s['pricing']['category'])) {
                            $info[$sid]['cat'] = (string) $s['pricing']['category'];
                        }
                        $er = (array) ($s['errors'][0] ?? []);
                        if ($er) {
                            $info[$sid]['error'] = trim((isset($er['code']) ? 'Error ' . $er['code'] . ': ' : '') . (string) ($er['error_data']['details'] ?? $er['message'] ?? $er['title'] ?? ''), ': ');
                        }
                    }
                }
            }
        }
        $queue = [];
        foreach ($db->all('SELECT message_id, template, status, dlr_status, last_error, created_at FROM whatsapp_queue WHERE created_at >= ? AND status NOT IN (\'held\', \'cancelled\', \'outbox\', \'queued\')', [$look]) as $q) {
            if ($q['message_id'] !== null && $q['message_id'] !== '') {
                $mid = (string) $q['message_id'];
                $mid = isset($msgs[$mid]) ? $mid : ($wamidOf[$mid] ?? $mid); // Meta's id, or WABridge's matched to Meta's
                $queue[$mid] = $q;
                if (!isset($msgs[$mid]) && $q['status'] === 'sent') {
                    // No report here: what the outbox heard (WABridge's polling), else accepted with no report yet.
                    $d = strtolower((string) ($q['dlr_status'] ?? ''));
                    $msgs[$mid] = ['first' => (string) $q['created_at'], 'st' => in_array($d, ['delivered', 'read', 'failed'], true) ? $d : 'sent'];
                    $d === 'failed' && $q['last_error'] && $info[$mid]['error'] = (string) $q['last_error'];
                }
            } elseif ($q['status'] === 'failed') {
                $key = 'q:' . md5(json_encode($q));
                $queue[$key] = $q;
                $msgs[$key] = ['first' => (string) $q['created_at'], 'st' => 'failed'];
                $info[$key]['error'] = (string) ($q['last_error'] ?: 'Not accepted');
            }
        }
        $zero = ['total' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'pending' => 0];
        $add = static function (?array &$a, string $st) use ($zero): void {
            $a ??= [];
            $a += $zero;
            $a['total']++;
            match ($st) {
                'read' => [$a['delivered']++, $a['read']++],
                'delivered' => $a['delivered']++,
                'failed' => $a['failed']++,
                default => $a['pending']++,
            };
        };
        $out = ['days' => $days, 'totals' => $zero, 'by_day' => [], 'by_source' => [], 'by_template' => [], 'reasons' => [], 'categories' => []];
        for ($d = 0; $d < $days; $d++) {
            $out['by_day'][date('Y-m-d', strtotime($since . " +$d days"))] = $zero;
        }
        foreach ($msgs as $id => $m) {
            if ($m['first'] < $since) {
                continue;
            }
            $st = isset($rank[$m['st']]) ? $m['st'] : 'sent';
            $q = $queue[$id] ?? null;
            $add($out['totals'], $st);
            $add($out['by_day'][substr($m['first'], 0, 10)], $st);
            $add($out['by_source'][$q ? 'Recruit' : 'HRMS, or the phone'], $st);
            $q && $add($out['by_template'][(string) $q['template']], $st);
            if ($st === 'failed') {
                $why = (string) ($info[$id]['error'] ?? ($q['last_error'] ?? '') ?: 'No reason given');
                $why = trim((string) preg_replace('/\s*Visit https?:\S+.*$/s', '', $why));
                $out['reasons'][$why] = ($out['reasons'][$why] ?? 0) + 1;
            }
            if (!empty($info[$id]['cat'])) {
                $out['categories'][$info[$id]['cat']] = ($out['categories'][$info[$id]['cat']] ?? 0) + 1;
            }
        }
        arsort($out['reasons']);
        arsort($out['categories']);
        uasort($out['by_template'], fn ($a, $b) => $b['total'] <=> $a['total']);
        return $out;
    }

    public function recent(int $limit = 25): array
    {
        return $this->app->db->all('SELECT i.id, i.received_at, i.kind, i.body, i.candidate_id, i.handled, c.full_name,
            CASE WHEN i.from_number IS NULL THEN NULL ELSE CONCAT(LEFT(i.from_number, 2), "xxxxx", RIGHT(i.from_number, 3)) END AS from_masked
            FROM whatsapp_inbox i LEFT JOIN candidates c ON c.id = i.candidate_id WHERE i.kind <> "status" ORDER BY i.id DESC LIMIT ' . (int) $limit);
    }
}
