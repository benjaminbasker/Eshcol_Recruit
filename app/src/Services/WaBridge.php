<?php
declare(strict_types=1);

namespace Eshcol\Ats\Services;

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Secrets;

/**
 * WhatsApp to candidates through WABridge (web.wabridge.com/api), the same code as the HRMS's. Each request carries the app key and the auth key (kept in
 * Secrets, typed in by the owner) and the device ID (Settings). Only Meta-approved templates are sent: our template
 * name is matched to WABridge's template ID by "Sync templates". Messages are queued and sent by the scheduled job;
 * delivery is fetched afterwards (getdlr). Not live on this PC, or until the owner switches sending on: messages are
 * then written to storage/wa-outbox instead.
 *
 * Meta direct (19 Dec 2026): Settings › WhatsApp can send through Meta's Cloud API instead (provider "meta", our own
 * Tech Provider app). Same queue, same templates by name, same webhook; only the call underneath changes, so going
 * back to WABridge is one setting. Meta keys: a system user token and the app secret (Secrets, typed in by the
 * owner), the phone number ID and the WhatsApp account ID (Settings). Delivery comes back on the webhook, not by asking.
 */
final class WaBridge
{
    public const BASE = 'https://web.wabridge.com/api/';
    public const GRAPH = 'https://graph.facebook.com/v23.0/';
    /** Final delivery states (no need to ask again). */
    private const FINAL = ['delivered', 'read', 'failed', 'deleted', 'undelivered'];
    /** Candidate templates whose {{1}} is not the first name. */
    private const NO_NAME = ['interview_reminder'];

    /** @var null|callable(string $endpoint, array $payload): array{0: int, 1: string} for tests */
    public static $transport = null;
    /** @var null|callable(string $method, string $url, ?array $body): array{0: int, 1: string} for tests (Meta) */
    public static $metaTransport = null;

    public function __construct(private readonly App $app)
    {
    }

    /** Which way messages go: 'wabridge' (as before) or 'meta' (Cloud API, direct). */
    public function provider(): string
    {
        return $this->app->setting('wa_provider', 'wabridge') === 'meta' ? 'meta' : 'wabridge';
    }

    public function providerName(): string
    {
        return $this->provider() === 'meta' ? 'Meta' : 'WABridge';
    }

    public function configured(): bool
    {
        if ($this->provider() === 'meta') {
            return self::metaConfigured($this->app);
        }
        return Secrets::has($this->app, 'wabridge_app_key') && Secrets::has($this->app, 'wabridge_auth_key') && trim((string) $this->app->setting('wa_device_id', '')) !== '';
    }

    public static function metaConfigured(App $app): bool
    {
        return Secrets::has($app, 'meta_wa_token') && preg_match('/^\d{6,25}$/', (string) $app->setting('meta_phone_number_id', '')) === 1
            && preg_match('/^\d{6,25}$/', (string) $app->setting('meta_waba_id', '')) === 1;
    }

    public function live(): bool
    {
        $stub = $this->provider() === 'meta' ? self::$metaTransport : self::$transport;
        return (!$this->app->isLocal() || $stub !== null) && $this->app->setting('wa_live', '0') === '1' && $this->configured();
    }

    /**
     * Connect our Meta app to the WhatsApp account (POST <account>/subscribed_apps), so Meta sends that account's
     * messages and delivery reports to our webhook. Safe to repeat. Done on switching to Meta. @return ?string an error
     */
    public function connectApp(): ?string
    {
        $waba = (string) $this->app->setting('meta_waba_id', '');
        if (!preg_match('/^\d{6,25}$/', $waba)) {
            return 'The WhatsApp account ID is missing.';
        }
        [$j, $err] = $this->meta('POST', $waba . '/subscribed_apps');
        if ($err !== null) {
            return $err;
        }
        return !empty($j['success']) ? null : 'Meta did not confirm the connection.';
    }

    /** One Graph API call. @return array{0: ?array, 1: ?string} the JSON reply, or an error in plain words */
    public function meta(string $method, string $path, ?array $body = null): array
    {
        $url = self::GRAPH . ltrim($path, '/');
        if (self::$metaTransport) {
            [$code, $raw] = (self::$metaTransport)($method, $url, $body);
        } else {
            $ch = curl_init($url);
            $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . (string) Secrets::get($this->app, 'meta_wa_token'), 'Content-Type: application/json', 'Accept: application/json']];
            if ($body !== null) {
                $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
            }
            curl_setopt_array($ch, $opt);
            $raw = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code === 0) {
                return [null, 'Meta could not be reached: ' . mb_substr(curl_error($ch), 0, 150)];
            }
        }
        $j = json_decode((string) $raw, true);
        if ($code >= 200 && $code < 300 && is_array($j) && !isset($j['error'])) {
            return [$j, null];
        }
        $e = is_array($j) ? (array) ($j['error'] ?? []) : [];
        $why = trim((string) ($e['error_data']['details'] ?? $e['error_user_msg'] ?? $e['message'] ?? "HTTP $code"));
        return [null, mb_substr('Meta said: ' . (isset($e['code']) ? 'Error ' . $e['code'] . ': ' : '') . $why, 0, 300)];
    }

    /** An Indian mobile as 91XXXXXXXXXX, or null. */
    public static function number(?string $raw): ?string
    {
        $d = preg_replace('/\D/', '', (string) $raw);
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        } elseif (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        return preg_match('/^[6-9]\d{9}$/', $d) ? '91' . $d : null;
    }

    /** @return array{0: ?array, 1: ?string} the JSON reply, or an error */
    private function call(string $endpoint, array $payload): array
    {
        $payload = ['app-key' => (string) Secrets::get($this->app, 'wabridge_app_key'), 'auth-key' => (string) Secrets::get($this->app, 'wabridge_auth_key'),
            'device_id' => trim((string) $this->app->setting('wa_device_id', ''))] + $payload;
        if (self::$transport) {
            [$code, $body] = (self::$transport)($endpoint, $payload);
        } else {
            $ch = curl_init(self::BASE . $endpoint);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            $body = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code === 0) {
                return [null, 'WABridge could not be reached: ' . mb_substr(curl_error($ch), 0, 150)];
            }
        }
        $j = json_decode((string) $body, true);
        if (!is_array($j) || empty($j['status'])) {
            return [null, 'WABridge said: ' . mb_substr(is_array($j) ? (string) ($j['message'] ?? 'refused') : "HTTP $code", 0, 300)];
        }
        return [$j, null];
    }

    /**
     * A free WhatsApp (not a template), allowed only within 24 hours of the person writing to us (30 Nov 2026: the
     * Remove my details link back to someone who asked). WABridge "createtextmessage". Returns an error, or null.
     */
    public function sendText(string $to, string $text): ?string
    {
        if (!$this->live()) {
            return 'WhatsApp sending is off in Settings';
        }
        if ($this->provider() === 'meta') {
            [, $err] = $this->meta('POST', $this->app->setting('meta_phone_number_id', '') . '/messages', ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
                'to' => $to, 'type' => 'text', 'text' => ['preview_url' => true, 'body' => mb_substr($text, 0, 4000)]]);
            return $err;
        }
        [, $err] = $this->call('createtextmessage', ['destination_number' => $to, 'message' => mb_substr($text, 0, 1000)]);
        return $err;
    }

    /** Fetch the approved templates and their WABridge IDs. @return array{0: int, 1: ?string} how many, error */
    public function syncTemplates(): array
    {
        if (!$this->configured()) {
            return [0, $this->provider() === 'meta' ? 'Enter the Meta token, phone number ID and WhatsApp account ID first.' : 'Enter the WABridge keys and the device ID first.'];
        }
        if ($this->provider() === 'meta') {
            return $this->syncMetaTemplates();
        }
        [$j, $err] = $this->call('gettemplate', ['limit' => 200]);
        if ($err) {
            return [0, $err];
        }
        $db = $this->app->db;
        $n = 0;
        $db->tx(function () use ($db, $j, &$n): void {
            $db->run('DELETE FROM whatsapp_templates');
            foreach ((array) ($j['data'] ?? []) as $t) {
                if (empty($t['name']) || empty($t['id'])) {
                    continue;
                }
                $body = '';
                foreach ((array) ($t['components'] ?? []) as $c) {
                    if (($c['type'] ?? '') === 'BODY') {
                        $body = (string) ($c['text'] ?? '');
                    }
                }
                $lang = strtolower(substr((string) ($t['language'] ?? 'en'), 0, 2));
                $db->run('INSERT INTO whatsapp_templates (name, language, template_id, status, category, body, synced_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE template_id = VALUES(template_id), status = VALUES(status), category = VALUES(category), body = VALUES(body), synced_at = NOW()',
                    [mb_substr((string) $t['name'], 0, 80), $lang, mb_substr((string) $t['id'], 0, 40), strtoupper((string) ($t['status'] ?? '')), mb_substr((string) ($t['category'] ?? ''), 0, 20) ?: null, $body ?: null]);
                $n++;
            }
        });
        Audit::log('whatsapp_templates_synced', 'settings', null, ['templates' => $n]);
        return [$n, null];
    }

    /**
     * Meta's templates for our WhatsApp account. Meta sends by name and exact language code (en, en_US), so the code goes
     * in template_id (where WABridge's own template number went); which buttons take a value goes in the setting
     * meta_template_buttons, for the send.
     */
    private function syncMetaTemplates(): array
    {
        $all = [];
        $path = $this->app->setting('meta_waba_id', '') . '/message_templates?fields=name,status,category,language,components&limit=200';
        for ($page = 0; $page < 10 && $path !== ''; $page++) {
            [$j, $err] = $this->meta('GET', $path);
            if ($err) {
                return [0, $err];
            }
            $all = array_merge($all, (array) ($j['data'] ?? []));
            $next = (string) ($j['paging']['next'] ?? '');
            $path = $next !== '' && str_starts_with($next, self::GRAPH) ? substr($next, strlen(self::GRAPH)) : '';
        }
        $db = $this->app->db;
        $n = 0;
        $buttons = [];
        $db->tx(function () use ($db, $all, &$n, &$buttons): void {
            $db->run('DELETE FROM whatsapp_templates');
            foreach ($all as $t) {
                if (empty($t['name']) || empty($t['language'])) {
                    continue;
                }
                $body = '';
                foreach ((array) ($t['components'] ?? []) as $c) {
                    if (($c['type'] ?? '') === 'BODY') {
                        $body = (string) ($c['text'] ?? '');
                    }
                    if (($c['type'] ?? '') === 'BUTTONS') {
                        foreach (array_values((array) ($c['buttons'] ?? [])) as $i => $b) {
                            if (($b['type'] ?? '') === 'URL' && str_contains((string) ($b['url'] ?? ''), '{{')) {
                                $buttons[$t['name'] . '|' . $t['language']][] = $i;
                            }
                        }
                    }
                }
                $code = (string) $t['language'];
                $db->run('INSERT INTO whatsapp_templates (name, language, template_id, status, category, body, synced_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE template_id = VALUES(template_id), status = VALUES(status), category = VALUES(category), body = VALUES(body), synced_at = NOW()',
                    [mb_substr((string) $t['name'], 0, 80), strtolower(substr($code, 0, 2)), mb_substr($code, 0, 40), strtoupper((string) ($t['status'] ?? '')),
                        mb_substr((string) ($t['category'] ?? ''), 0, 20) ?: null, $body ?: null]);
                $n++;
            }
            $db->run("INSERT INTO settings (k, v) VALUES ('meta_template_buttons', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [json_encode($buttons)]);
        });
        Audit::log('whatsapp_templates_synced', 'settings', null, ['templates' => $n, 'provider' => 'meta']);
        return [$n, null];
    }

    /** One template message through Meta. @return array{0: ?string, 1: ?string} message id (wamid), error */
    private function sendMetaTemplate(string $to, array $t, array $vars, array $buttonVars): array
    {
        $components = [];
        if ($vars) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], array_values($vars))];
        }
        if ($buttonVars) {
            $map = json_decode((string) $this->app->setting('meta_template_buttons', '{}'), true) ?: [];
            $idx = (array) ($map[$t['name'] . '|' . $t['template_id']] ?? []);
            foreach (array_values($buttonVars) as $i => $v) {
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) ($idx[$i] ?? $i), 'parameters' => [['type' => 'text', 'text' => (string) $v]]];
            }
        }
        $tpl = ['name' => $t['name'], 'language' => ['code' => $t['template_id'] ?: $t['language']]];
        $components && $tpl['components'] = $components;
        [$j, $err] = $this->meta('POST', $this->app->setting('meta_phone_number_id', '') . '/messages', ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
            'to' => $to, 'type' => 'template', 'template' => $tpl]);
        return $err ? [null, $err] : [(string) ($j['messages'][0]['id'] ?? '') ?: null, null];
    }

    public function templates(): array
    {
        return $this->app->db->all('SELECT * FROM whatsapp_templates ORDER BY name, language');
    }

    /** Queue a template message. Returns the queue id, or null when there is no usable number. */
    public function enqueue(?string $mobile, string $template, array $variables, array $buttonVars = [], ?string $relatedType = null, ?int $relatedId = null, string $language = 'en', ?int $candidateId = null, ?string $notBefore = null): ?int
    {
        $to = self::number($mobile);
        if (!$to) {
            return null;
        }
        return $this->app->db->insert('whatsapp_queue', ['to_number' => $to, 'template' => $template, 'language' => $language, 'candidate_id' => $candidateId,
            'not_before' => $notBefore ?? date('Y-m-d H:i:s'),
            'variables' => json_encode(array_map(fn ($v) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $v)), 0, 300), array_values($variables)), JSON_UNESCAPED_UNICODE),
            'button_vars' => $buttonVars ? json_encode(array_values(array_map('strval', $buttonVars)), JSON_UNESCAPED_UNICODE) : null,
            'related_type' => $relatedType, 'related_id' => $relatedId]);
    }

    /** For a candidate: their phone, unless they are not to be contacted or turned WhatsApp off. Checked again on sending. */
    public function toCandidate(int $candidateId, string $template, array $variables, ?string $relatedType = null, ?int $relatedId = null, ?string $notBefore = null, array $buttonVars = []): ?int
    {
        $c = $this->app->db->one('SELECT id, phone, do_not_contact, removal_requested_at, whatsapp_off FROM candidates WHERE id = ?', [$candidateId]);
        if (!$c || Contact::silenced($c) || !empty($c['whatsapp_off'])) {
            return null;
        }
        if ($this->detailsAskedRecently($candidateId, $template)) {
            return null; // one "add your details" WhatsApp per person, ever, whatever sends it (9 Dec 2026)
        }
        return $this->enqueue($c['phone'], $template, $variables, $buttonVars, $relatedType, $relatedId, 'en', $candidateId, $notBefore);
    }

    /**
     * True when $template is the details request and this person already has one that went, or is waiting to go, at any
     * time (Benjamin, 9 Dec 2026: three in four days to one candidate; "never ask anyone again if they have not answered").
     * ($exceptId: the row being sent now.) The thank-you, the email-step reminders, the
     * reminders you queue and a request sent by hand all ask the same thing, so only the first goes.
     */
    public function detailsAskedRecently(int $candidateId, string $template, int $exceptId = 0): bool
    {
        if (!str_starts_with($template, 'questions_request')) {
            return false;
        }
        return (bool) $this->app->db->col("SELECT 1 FROM whatsapp_queue WHERE candidate_id = ? AND template LIKE 'questions_request%' AND id <> ?
            AND status NOT IN ('cancelled','failed') LIMIT 1", [$candidateId, $exceptId]);
    }

    /** Send what is waiting (the scheduled job). */
    public function processQueue(int $max = 40): string
    {
        $db = $this->app->db;
        // Last-moment check (9 Dec 2026): a details request queued earlier is not sent if one already went to them at any
        // time (oldest first, so the first one queued is the one that goes).
        foreach ($db->all("SELECT id, candidate_id, template FROM whatsapp_queue WHERE status IN ('queued','held') AND template LIKE 'questions_request%' AND candidate_id IS NOT NULL ORDER BY id") as $d) {
            if ((bool) $db->col("SELECT 1 FROM whatsapp_queue WHERE candidate_id = ? AND template LIKE 'questions_request%' AND id <> ?
                    AND (status IN ('sent','outbox') OR (status IN ('queued','held') AND id < ?)) LIMIT 1",
                    [$d['candidate_id'], $d['id'], $d['id']])) {
                $db->run("UPDATE whatsapp_queue SET status = 'cancelled', last_error = ? WHERE id = ?", ['Already asked for their details on WhatsApp once: never asked twice', $d['id']]);
            }
        }
        // Last-moment check: anyone since marked do not contact, asking to be removed, or with WhatsApp off gets nothing.
        $db->run("UPDATE whatsapp_queue q JOIN candidates c ON c.id = q.candidate_id SET q.status = 'cancelled', q.last_error = 'Do not contact, removal asked, or WhatsApp turned off'
            WHERE q.status IN ('queued','held') AND (NOT (" . Contact::sql('c') . ') OR c.whatsapp_off = 1)');
        // A list (1 Jan 2027): anyone who replied STOP or Not interested since, or is now not to be contacted in Recruit.
        WaLists::cancelStopped($db);
        $rows = $db->all("SELECT * FROM whatsapp_queue WHERE status = 'queued' AND attempts < 5 AND not_before <= NOW() ORDER BY id LIMIT " . (int) $max);
        if (!$rows) {
            return '';
        }
        $live = $this->live();
        $sent = $held = $failed = 0;
        foreach ($rows as $r) {
            if (!$live) {
                $dir = $this->app->storage('wa-outbox');
                @mkdir($dir, 0750, true);
                file_put_contents($dir . '/' . date('Ymd-His') . '-' . $r['id'] . '.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $db->run("UPDATE whatsapp_queue SET status = 'outbox', sent_at = NOW() WHERE id = ?", [$r['id']]);
                continue;
            }
            // A newer wording of the same template ("questions_request_v2", 5 Dec 2026: friendlier, same variables and
            // buttons) is used once Meta approves it and it is synced; until then the original goes.
            $t = $db->one("SELECT * FROM whatsapp_templates WHERE name = ? AND status = 'APPROVED' ORDER BY language = ? DESC LIMIT 1", [$r['template'] . '_v2', $r['language']])
                ?? $db->one("SELECT * FROM whatsapp_templates WHERE name = ? AND language = ? AND status = 'APPROVED'", [$r['template'], $r['language']])
                ?? $db->one("SELECT * FROM whatsapp_templates WHERE name = ? AND status = 'APPROVED' ORDER BY language = 'en' DESC LIMIT 1", [$r['template']]);
            if (!$t) {
                $db->run("UPDATE whatsapp_queue SET status = 'held', last_error = ? WHERE id = ?", ['The template "' . $r['template'] . '" is not approved yet (or not synced). Sync templates on Settings once Meta approves it.', $r['id']]);
                $held++;
                continue;
            }
            // The name is looked up again now (28 Nov 2026): a quick CV read can take a heading ("Projects") for the
            // name, and Claude's fuller reading corrects it minutes later, after the message was queued.
            $vars = json_decode((string) $r['variables'], true) ?: [];
            if ($r['candidate_id'] && $vars && !in_array($r['template'], self::NO_NAME, true)) {
                $c = $db->one('SELECT first_name, full_name FROM candidates WHERE id = ?', [$r['candidate_id']]);
                $now = $c ? Questionnaires::firstName($c) : '';
                if ($now !== '' && $now !== $vars[0]) {
                    $vars[0] = $now;
                    $db->run('UPDATE whatsapp_queue SET variables = ? WHERE id = ?', [json_encode($vars, JSON_UNESCAPED_UNICODE), $r['id']]);
                }
            }
            $btns = json_decode((string) ($r['button_vars'] ?? '[]'), true) ?: [];
            if ($this->provider() === 'meta') {
                [$mid, $err] = $this->sendMetaTemplate((string) $r['to_number'], $t, $vars, $btns);
                $j = ['data' => ['messageid' => $mid]];
            } else {
                [$j, $err] = $this->call('createmessage', ['destination_number' => $r['to_number'], 'template_id' => $t['template_id'],
                    'variables' => $vars, 'button_variable' => $btns, 'media' => '', 'message' => '']);
            }
            if ($err) {
                $db->run("UPDATE whatsapp_queue SET attempts = attempts + 1, last_error = ?, status = IF(attempts + 1 >= 5, 'failed', 'queued') WHERE id = ?", [mb_substr($err, 0, 500), $r['id']]);
                $failed++;
                continue;
            }
            $db->run("UPDATE whatsapp_queue SET status = 'sent', sent_at = NOW(), message_id = ?, last_error = NULL WHERE id = ?", [mb_substr((string) ($j['data']['messageid'] ?? ''), 0, 80) ?: null, $r['id']]);
            $sent++;
        }
        return $live ? "$sent sent" . ($held ? ", $held waiting for an approved template" : '') . ($failed ? ", $failed failed" : '') : count($rows) . ' written to the outbox (not live)';
    }

    /** Messages held for a template that is now approved go back in the queue. */
    public function release(): int
    {
        return $this->app->db->run("UPDATE whatsapp_queue q JOIN whatsapp_templates t ON t.name = q.template AND t.status = 'APPROVED' SET q.status = 'queued', q.last_error = NULL
            WHERE q.status = 'held' AND q.created_at >= NOW() - INTERVAL 3 DAY")->rowCount();
    }

    /** Ask WABridge how the last few days' messages fared (delivered, read, failed). */
    public function pollDelivery(int $max = 60): string
    {
        if (!$this->live() || $this->provider() === 'meta') {
            // Meta tells us on the webhook (sent, delivered, read, or failed with the reason): nothing to ask.
            return '';
        }
        $db = $this->app->db;
        $n = 0;
        foreach ($db->all("SELECT id, message_id FROM whatsapp_queue WHERE status = 'sent' AND message_id IS NOT NULL AND sent_at >= NOW() - INTERVAL 3 DAY
            AND (dlr_status IS NULL OR dlr_status NOT IN ('" . implode("','", self::FINAL) . "')) ORDER BY id LIMIT " . (int) $max) as $r) {
            [$j, $err] = $this->call('getdlr', ['messageid' => $r['message_id']]);
            if ($err) {
                continue;
            }
            $st = strtolower(mb_substr((string) ($j['data']['status'] ?? ''), 0, 20));
            $db->run('UPDATE whatsapp_queue SET dlr_status = ?, dlr_at = NOW(), last_error = ? WHERE id = ?', [$st ?: null, mb_substr(trim((($c = trim((string) ($j['data']['error_code'] ?? ''))) !== '' && $c !== '0' ? "Error $c: " : '') . trim((string) ($j['data']['error_description'] ?? '')), ': '), 0, 500) ?: null, $r['id']]);
            $n++;
        }
        return $n ? "$n delivery reports" : '';
    }

    /**
     * How the last month's messages fared, with WABridge's reason for each failure (4 Dec 2026: the WABridge panel's
     * DLR reports show only messages sent from the panel, not these API sends, and its dashboard showed 60% delivered).
     * @return array{results: list<array{result: string, n: int}>, reasons: list<array{reason: string, n: int}>, total: int}
     */
    public function deliverySummary(int $days = 30): array
    {
        $db = $this->app->db;
        $where = "created_at >= NOW() - INTERVAL " . (int) $days . " DAY AND status NOT IN ('held','cancelled','outbox','queued')";
        $results = $db->all("SELECT COALESCE(NULLIF(dlr_status, ''), status) AS result, COUNT(*) AS n FROM whatsapp_queue WHERE $where GROUP BY result ORDER BY n DESC");
        $reasons = $db->all("SELECT last_error AS reason, COUNT(*) AS n FROM whatsapp_queue WHERE $where AND last_error IS NOT NULL AND last_error <> '' GROUP BY last_error ORDER BY n DESC LIMIT 12");
        return ['results' => $results, 'reasons' => $reasons, 'total' => array_sum(array_map(fn ($r) => (int) $r['n'], $results))];
    }

    /** Messages that did not go, in the last $days days: the only ones Settings lists (every sent one is in the candidate's chat). */
    public function failed(int $days = 30, int $limit = 50): array
    {
        return $this->app->db->all("SELECT q.id, q.candidate_id, c.full_name, CONCAT(LEFT(q.to_number, 4), 'xxxxx', RIGHT(q.to_number, 3)) AS to_masked, q.template, q.status, q.dlr_status, q.last_error, q.created_at
            FROM whatsapp_queue q LEFT JOIN candidates c ON c.id = q.candidate_id
            WHERE q.created_at >= NOW() - INTERVAL " . (int) $days . " DAY AND (q.status = 'failed' OR q.dlr_status = 'failed') ORDER BY q.id DESC LIMIT " . (int) $limit);
    }
}
