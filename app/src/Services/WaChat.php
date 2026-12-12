<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;

/**
 * A candidate's WhatsApp conversation in Recruit (1 Dec 2026), like a chat, separate from email.
 *
 *  - Their messages and button taps (from the webhook), what you wrote here, what you wrote on the phone (when WABridge
 *    passes on Meta's "message echoes" for the WhatsApp Business app), and the template messages Recruit sent, in
 *    time order.
 *  - You can write freely only within 24 hours of their last message: WhatsApp's own rule. After that only an approved
 *    template can go (Ask for a call, We tried to call you), from the Call back menu on their page.
 */
final class WaChat
{
    public const WINDOW_HOURS = 24;

    public function __construct(private readonly App $app)
    {
    }

    /** Everything in time order: [when, dir in|out, text, kind message|template|phone, status]. */
    public function conversation(int $candidateId): array
    {
        $db = $this->app->db;
        $items = [];
        // Recruit's own welcome / keyword replies (12 Dec 2026) are shown as such, not as yours.
        $auto = [];
        try {
            foreach ($db->all('SELECT reply_message_id, keyword FROM wa_auto_replies WHERE candidate_id = ? AND reply_message_id IS NOT NULL', [$candidateId]) as $a) {
                $auto[(int) $a['reply_message_id']] = WaAutoReply::label((string) $a['keyword']);
            }
        } catch (\PDOException) {
            // before update 109
        }
        foreach ($db->all("SELECT m.*, u.name AS by_name FROM candidate_messages m LEFT JOIN users u ON u.id = m.sent_by WHERE m.candidate_id = ? AND m.source = 'whatsapp' ORDER BY m.received_at, m.id", [$candidateId]) as $m) {
            $isAuto = isset($auto[(int) $m['id']]);
            $items[] = ['when' => $m['received_at'], 'dir' => $m['direction'], 'text' => (string) $m['body'],
                'kind' => $m['direction'] === 'out' ? ($isAuto ? 'auto' : ($m['sent_by'] ? 'message' : 'phone')) : 'message',
                'by' => $isAuto ? $auto[(int) $m['id']] : $m['by_name'], 'status' => null];
        }
        $bodies = [];
        foreach ($db->all('SELECT name, body FROM whatsapp_templates') as $t) {
            $bodies[$t['name']] = (string) $t['body'];
        }
        foreach ($db->all("SELECT * FROM whatsapp_queue WHERE candidate_id = ? AND template <> '' ORDER BY id", [$candidateId]) as $q) {
            $vars = json_decode((string) $q['variables'], true) ?: [];
            $text = $bodies[$q['template']] ?? '';
            foreach ($vars as $i => $v) {
                $text = str_replace('{{' . ($i + 1) . '}}', (string) $v, $text);
            }
            $items[] = ['when' => $q['sent_at'] ?: $q['created_at'], 'dir' => 'out', 'text' => $text !== '' ? $text : '(' . $q['template'] . ')', 'kind' => 'template',
                'by' => null, 'status' => $q['dlr_status'] ?: $q['status']];
        }
        // Times are to the second. Within the same second a template comes first: Recruit's templates open a
        // conversation, and the replies follow (11 Dec 2026; before, templates were always placed last on a tie).
        usort($items, fn ($a, $b) => [(string) $a['when'], $a['kind'] === 'template' ? 0 : 1]
            <=> [(string) $b['when'], $b['kind'] === 'template' ? 0 : 1]);
        return $this->withDid($candidateId, $items);
    }

    /** What Recruit did with a reply (the webhook's "handled"), shown under their message. */
    public const DID = ['call' => 'noted: call them', 'attend' => 'interview confirmed', 'interested' => 'noted: interested',
        'removal_link_sent' => 'removal link sent', 'removal_asked' => 'asked to be removed: send the link'];

    private function withDid(int $candidateId, array $items): array
    {
        $acts = $this->app->db->all("SELECT body, received_at, handled FROM whatsapp_inbox WHERE candidate_id = ? AND handled IN ('" . implode("','", array_keys(self::DID)) . "') ORDER BY id", [$candidateId]);
        foreach ($acts as $a) {
            $t = strtotime((string) $a['received_at']);
            $body = trim((string) $a['body']);
            foreach ($items as $i => $it) {
                if ($it['dir'] === 'in' && empty($it['did']) && abs(strtotime((string) $it['when']) - $t) <= 300
                    && in_array(trim($it['text']), [$body, 'Tapped on WhatsApp: "' . $body . '"'], true)) {
                    $items[$i]['did'] = self::DID[$a['handled']];
                    break;
                }
            }
        }
        return $items;
    }

    /** When their last message came, or null. */
    public function lastIn(int $candidateId): ?string
    {
        $t = $this->app->db->col("SELECT MAX(received_at) FROM candidate_messages WHERE candidate_id = ? AND source = 'whatsapp' AND direction = 'in'", [$candidateId]);
        return $t ? (string) $t : null;
    }

    /** Can a free message go now? (within 24 hours of their last message) */
    public function open(int $candidateId): bool
    {
        $t = $this->lastIn($candidateId);
        return $t !== null && strtotime($t) > time() - self::WINDOW_HOURS * 3600;
    }

    /** Send a free WhatsApp from Recruit. Returns null, or why not. */
    public function send(int $candidateId, int $userId, string $text): ?string
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return 'Write a message first.';
        }
        $c = $this->app->db->one('SELECT * FROM candidates WHERE id = ?', [$candidateId]);
        if (!$c || Contact::silenced($c) || !empty($c['whatsapp_off'])) {
            return 'Not sent: they are marked do not contact, asked to be removed, or turned WhatsApp off.';
        }
        $to = WhatsApp::number($c);
        if (!$to) {
            return 'Not sent: no mobile number WhatsApp can use.';
        }
        if (!$this->open($candidateId)) {
            return 'Not sent: it is more than 24 hours since they last wrote, so WhatsApp allows only an approved template. Use "Call back" on their page.';
        }
        $err = (new WaBridge($this->app))->sendText($to, $text);
        if ($err) {
            return "Not sent: $err";
        }
        $this->app->db->insert('candidate_messages', ['candidate_id' => $candidateId, 'direction' => 'out', 'source' => 'whatsapp', 'body' => mb_substr($text, 0, 5000),
            'received_at' => date('Y-m-d H:i:s'), 'read_at' => date('Y-m-d H:i:s'), 'sent_by' => $userId]);
        (new CandidateMessages($this->app))->markRead($candidateId, 'whatsapp');
        Audit::log('wa_chat_sent', 'candidate', $candidateId, []);
        return null;
    }
}
