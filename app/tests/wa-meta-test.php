<?php
/**
 * WhatsApp through Meta direct (19 Dec 2026), against a stand-in for Meta's Graph API: the provider switch, templates
 * read from Meta with their exact language code and URL-button positions, a template sent with body values and the
 * button value at the right index, a free text inside the 24 hours, Meta's errors in plain words, no delivery polling
 * (the webhook brings it), a delivery status matched by wamid, the webhook signature, a CV's media id, and going back
 * to WABridge. LOCAL ONLY: throwaway keys and "Zz" candidates. Run: php tests/wa-meta-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Controllers\WaBridgeController;
use Eshcol\Ats\Secrets;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\WaBridge;
use Eshcol\Ats\Services\WaCvIntake;
use Eshcol\Ats\Services\WaInbox;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$keys = ['k' => ['wa_provider', 'meta_phone_number_id', 'meta_waba_id', 'meta_template_buttons', 'wa_live'], 's' => ['meta_wa_token', 'meta_app_secret']];
$saved = [];
foreach ($keys['k'] as $k) {
    $saved[$k] = $app->setting($k);
}
foreach ($keys['s'] as $k) {
    $saved['secret_' . $k] = Secrets::get($app, $k);
}
$set = fn (string $k, string $v) => $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
$db->run('DELETE FROM whatsapp_queue');
$db->run('DELETE FROM whatsapp_templates');
$calls = [];
$fail = null;
WaBridge::$metaTransport = function (string $method, string $url, ?array $body) use (&$calls, &$fail): array {
    $calls[] = [$method, $url, $body];
    if ($fail) {
        return [400, json_encode(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026, 'error_data' => ['details' => 'Message undeliverable']]])];
    }
    if ($method === 'GET' && str_contains($url, '/message_templates')) {
        return [200, json_encode(['data' => [
            ['name' => 'application_received', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, thanks for applying for {{2}}.']]],
            ['name' => 'questions_request', 'language' => 'en_US', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Not interested'], ['type' => 'URL', 'text' => 'Answer', 'url' => 'https://recruit.example/q/{{1}}']]]]],
        ]])];
    }
    if ($method === 'POST' && str_ends_with($url, '/subscribed_apps')) {
        return [200, json_encode(['success' => true])];
    }
    if ($method === 'POST' && str_ends_with($url, '/messages')) {
        return [200, json_encode(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.ZZ' . count($calls)]]])];
    }
    return [404, '{}'];
};
$a = $db->insert('candidates', ['full_name' => 'Zz Meta Arun', 'first_name' => 'Arun', 'email' => 'zz.meta.arun@example.test', 'phone' => '98765 12801', 'source' => 'manual']);
$W = new WaBridge($app);

try {
    $set('wa_provider', 'wabridge');
    $check('WABridge is the way until changed', $W->provider() === 'wabridge');
    $set('wa_provider', 'meta');
    Secrets::forget($app, 'meta_wa_token');
    $set('meta_phone_number_id', '');
    $check('Meta without its keys: not configured, nothing goes', !$W->configured() && !$W->live());

    Secrets::put($app, 'meta_wa_token', str_repeat('Zz', 30));
    $set('meta_phone_number_id', '1444391038768287');
    $set('meta_waba_id', '2275354576359398');
    $set('wa_live', '1');
    $check('Meta with token, phone number ID and account ID: configured and live', $W->configured() && $W->live() && $W->providerName() === 'Meta');

    [$n, $err] = $W->syncTemplates();
    $check('templates read from Meta', $n === 2 && $err === null && str_contains((string) $calls[0][1], '2275354576359398/message_templates'));
    $check('the exact language code is kept (en_US), shown as en', $db->col("SELECT template_id FROM whatsapp_templates WHERE name = 'questions_request' AND language = 'en'") === 'en_US');
    $btn = json_decode((string) $app->setting('meta_template_buttons', '{}'), true);
    $check('the URL button that takes a value is found at position 1', ($btn['questions_request|en_US'] ?? null) === [1]);

    $calls = [];
    $q = $W->toCandidate($a, 'questions_request', ['Projects', 'Trainee Technician'], 'questionnaire', 1, null, ['tok123']);
    $out = $W->processQueue();
    $send = $calls[0] ?? [null, '', []];
    $tpl = $send[2]['template'] ?? [];
    $check('sent to Meta: POST <phone id>/messages, to 919876512801', $send[0] === 'POST' && str_ends_with((string) $send[1], '1444391038768287/messages') && ($send[2]['to'] ?? '') === '919876512801');
    $check('template by name and language en_US', ($tpl['name'] ?? '') === 'questions_request' && ($tpl['language']['code'] ?? '') === 'en_US');
    $check('body values, with the name looked up again (Arun, not Projects)', ($tpl['components'][0]['parameters'] ?? []) === [['type' => 'text', 'text' => 'Arun'], ['type' => 'text', 'text' => 'Trainee Technician']]);
    $check('button value at index 1', ($tpl['components'][1] ?? []) === ['type' => 'button', 'sub_type' => 'url', 'index' => '1', 'parameters' => [['type' => 'text', 'text' => 'tok123']]]);
    $check('marked sent with Meta\'s wamid', $db->col('SELECT message_id FROM whatsapp_queue WHERE id = ?', [$q]) === 'wamid.ZZ1' && str_contains($out, '1 sent'));

    $calls = [];
    $check('no delivery polling with Meta', $W->pollDelivery() === '' && !$calls);
    $wamid = 'wamid.ZZ1';
    (new WaInbox($app))->record(json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2275354576359398', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15558438856', 'phone_number_id' => '1444391038768287'],
        'statuses' => [['id' => $wamid, 'status' => 'delivered', 'recipient_id' => '919876512801', 'timestamp' => (string) time()]]]]]]]]));
    $check('Meta\'s delivered status on the webhook is matched by wamid', $db->col('SELECT dlr_status FROM whatsapp_queue WHERE id = ?', [$q]) === 'delivered');
    (new WaInbox($app))->record(json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2275354576359398', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15558438856', 'phone_number_id' => '1444391038768287'],
        'statuses' => [['id' => 'wamid.ZZHRMS1', 'status' => 'failed', 'recipient_id' => '919876512801', 'timestamp' => (string) time(),
            'errors' => [['code' => 131049, 'title' => 'Not delivered', 'error_data' => ['details' => 'Held back to keep engagement healthy']]]]]]]]]]]));
    $rep = (new WaInbox($app))->deliveryReports();
    $byWhat = [];
    foreach ($rep as $r) {
        $byWhat[$r['what']] = $r;
    }
    $h = $byWhat['Not from Recruit (HRMS, or the phone)'] ?? null;
    $check('delivery reports: a message not sent by Recruit, failed, with Meta\'s reason', $h !== null && $h['status'] === 'failed' && $h['error'] === 'Error 131049: Held back to keep engagement healthy' && $h['to'] === '98xxxxx801');
    $r1 = $byWhat['questions_request to Zz Meta Arun'] ?? null;
    $check('delivery reports: Recruit\'s own message, by template and candidate, delivered', $r1 !== null && $r1['status'] === 'delivered' && $r1['error'] === null);
    $dash = (new WaInbox($app))->dashboard(7);
    $check('dashboard: Recruit\'s message counted as delivered, by template', ($dash['by_template']['questions_request']['delivered'] ?? 0) >= 1 && ($dash['by_source']['Recruit']['total'] ?? 0) >= 1);
    $check('dashboard: HRMS or phone message counted as failed, with Meta\'s reason', ($dash['by_source']['HRMS, or the phone']['failed'] ?? 0) >= 1 && ($dash['reasons']['Error 131049: Held back to keep engagement healthy'] ?? 0) >= 1);
    $check('dashboard: totals add up and today is in the days', $dash['totals']['total'] === $dash['totals']['delivered'] + $dash['totals']['failed'] + $dash['totals']['pending'] && isset($dash['by_day'][date('Y-m-d')]) && count($dash['by_day']) === 7);
    // A message WABridge sent for Recruit (19 Dec 2026): Recruit keeps WABridge's id; the report has Meta's beside it.
    $db->insert('whatsapp_queue', ['to_number' => '919876512801', 'template' => 'call_request', 'status' => 'sent', 'message_id' => 'zzwbref1', 'created_at' => date('Y-m-d H:i:s')]);
    (new WaInbox($app))->record(json_encode(['id' => '919791783338556', 'changes' => [['value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '918122812340'],
        'statuses' => [['id' => 'wamid.ZZWB1', 'status' => 'delivered', 'recipient_id' => '919876512801', 'timestamp' => (string) time()]]], 'field' => 'messages']], 'message_id' => 'zzwbref1']));
    $dash2 = (new WaInbox($app))->dashboard(7);
    $check('dashboard: a WABridge send is Recruit\'s, delivered, counted once (not also as HRMS\'s)', ($dash2['by_template']['call_request']['total'] ?? 0) === 1 && ($dash2['by_template']['call_request']['delivered'] ?? 0) === 1
        && $dash2['totals']['total'] === $dash['totals']['total'] + 1);
    $wb = array_values(array_filter((new WaInbox($app))->deliveryReports(), fn ($r) => str_starts_with($r['what'], 'call_request')));
    $check('delivery reports: a WABridge send shows as Recruit\'s template', count($wb) === 1 && $wb[0]['status'] === 'delivered');

    $calls = [];
    $err = $W->sendText('919876512801', 'Hello from the test');
    $check('a free text goes as type text', $err === null && ($calls[0][2]['type'] ?? '') === 'text' && ($calls[0][2]['text']['body'] ?? '') === 'Hello from the test');

    $fail = true;
    $q2 = $W->enqueue('9876512801', 'application_received', ['Arun', 'Trainee Technician']);
    $W->processQueue();
    $check('Meta\'s error is kept in plain words', str_contains((string) $db->col('SELECT last_error FROM whatsapp_queue WHERE id = ?', [$q2]), 'Meta said: Error 131026: Message undeliverable'));
    $fail = null;

    $raw = '{"entry":[]}';
    $check('webhook: no app secret saved yet, taken', WaBridgeController::signatureOk($raw, 'sha256=00', null));
    $check('webhook: Meta\'s signature matching the app secret, taken', WaBridgeController::signatureOk($raw, 'sha256=' . hash_hmac('sha256', $raw, 'zzsecret'), 'zzsecret'));
    $check('webhook: a wrong signature, refused', !WaBridgeController::signatureOk($raw, 'sha256=' . hash_hmac('sha256', $raw . 'x', 'zzsecret'), 'zzsecret'));

    $doc = WaCvIntake::document(json_encode(['entry' => [['changes' => [['value' => ['messages' => [['id' => 'wamid.D1', 'type' => 'document', 'from' => '919876512801',
        'document' => ['id' => '987654321012345', 'filename' => 'Arun CV.pdf', 'mime_type' => 'application/pdf']]]]]]]]]), 'wamid.D1');
    $check('a CV from Meta: its media id is read (no link)', ($doc['media_id'] ?? '') === '987654321012345' && ($doc['link'] ?? 'x') === '' && $doc['filename'] === 'Arun CV.pdf');
    $check('only Meta\'s file host is fetched', WaCvIntake::metaLinkOk('https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1') && !WaCvIntake::metaLinkOk('https://evil.example/x') && !WaCvIntake::metaLinkOk('http://lookaside.fbsbx.com/x'));

    $calls = [];
    $check('connecting the app: POST <account>/subscribed_apps, confirmed', $W->connectApp() === null && ($calls[0][0] ?? '') === 'POST' && str_ends_with((string) ($calls[0][1] ?? ''), '2275354576359398/subscribed_apps'));
    $fail = true;
    $check('connecting the app: a refusal from Meta comes back in plain words', str_starts_with((string) $W->connectApp(), 'Meta said: Error'));
    $fail = null;
    $set('meta_waba_id', '');
    $check('connecting the app: no account ID, nothing sent', $W->connectApp() === 'The WhatsApp account ID is missing.');
    $set('meta_waba_id', '2275354576359398');
    $set('wa_provider', 'wabridge');
    $check('back to WABridge is one setting', $W->provider() === 'wabridge' && $W->providerName() === 'WABridge');
} finally {
    WaBridge::$metaTransport = null;
    foreach ($keys['k'] as $k) {
        $saved[$k] !== null ? $set($k, (string) $saved[$k]) : $db->run('DELETE FROM settings WHERE k = ?', [$k]);
    }
    foreach ($keys['s'] as $k) {
        $saved['secret_' . $k] !== null ? Secrets::put($app, $k, $saved['secret_' . $k]) : Secrets::forget($app, $k);
    }
    $db->run('DELETE FROM whatsapp_inbox WHERE from_number LIKE ?', ['%9876512801']);
    $db->run('DELETE FROM whatsapp_queue');
    $db->run('DELETE FROM whatsapp_templates');
    $db->run("DELETE FROM candidates WHERE full_name LIKE 'Zz Meta%'");
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
