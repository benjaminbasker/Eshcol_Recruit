<?php
/**
 * WhatsApp to an Excel list (1 Jan 2027): reading .xlsx, .csv and a portal's web-page ".xls"; wrong, repeated and stopped
 * numbers left out; only an approved template; one message per number; batches; the hours; STOP, Not interested and
 * Interested; no welcome or keyword reply to people on a list; deleting. LOCAL ONLY, with a stand-in for Meta and
 * "Zz" people. Run: php tests/wa-lists-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Secrets;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\SheetReader;
use Eshcol\Ats\Services\StrangerAnswers;
use Eshcol\Ats\Services\WaAutoReply;
use Eshcol\Ats\Services\WaBridge;
use Eshcol\Ats\Services\WaInbox;
use Eshcol\Ats\Services\WaLists;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
(new Migrator($app))->run();
$db = $app->db;
$ok = $bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$saved = [];
foreach (['wa_provider', 'meta_phone_number_id', 'meta_waba_id', 'meta_template_buttons', 'wa_live', 'wa_auto_reply'] as $k) {
    $saved[$k] = $app->setting($k);
}
$savedToken = Secrets::get($app, 'meta_wa_token');
$set = fn (string $k, string $v) => $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
$tmp = sys_get_temp_dir() . '/zz-walist-' . getmypid();
$clean = function () use ($db): void {
    $db->run("DELETE FROM wa_lists WHERE name LIKE 'Zz%'");
    $db->run("DELETE FROM whatsapp_queue");
    $db->run('DELETE FROM wa_number_off');
    $db->run("DELETE FROM wa_auto_replies WHERE from_number LIKE '98765129%'");
    $db->run("DELETE FROM whatsapp_inbox WHERE from_number LIKE '98765129%'");
    $db->run("DELETE FROM candidates WHERE email LIKE 'zz.walist%'");
    $db->run("DELETE FROM whatsapp_templates WHERE name LIKE 'zz_%'");
};
$clean();

try {
    // ---- reading
    $x = new ZipArchive();
    $x->open("$tmp.xlsx", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $x->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>S.No</t></si><si><t>Candidate Name</t></si><si><t>Father Name</t></si><si><t>Mobile Number</t></si><si><t>District</t></si><si><r><t>KUMAR </t></r><r><t>S</t></r></si></sst>');
    $x->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c><c r="E1" t="s"><v>4</v></c></row>'
        . '<row r="2"><c r="A2"><v>1</v></c><c r="B2" t="s"><v>5</v></c><c r="C2" t="inlineStr"><is><t>Zz Father</t></is></c><c r="D2"><v>9.876512901E9</v></c><c r="E2" t="inlineStr"><is><t>Tiruvallur</t></is></c></row>'
        . '<row r="3"><c r="B3" t="inlineStr"><is><t>Zz Mani</t></is></c><c r="D3"><v>9876512902</v></c></row></sheetData></worksheet>');
    $x->close();
    [$rows, $err] = SheetReader::rows("$tmp.xlsx", 'list.xlsx');
    [$p, $err2] = SheetReader::people($rows);
    $check('xlsx: name (not the father), number kept as 9.87E9, district, and a skipped cell', $err === null && $err2 === null && $p === [
        ['name' => 'KUMAR S', 'number' => '9876512901', 'area' => 'Tiruvallur'], ['name' => 'Zz Mani', 'number' => '9876512902', 'area' => '']]);
    file_put_contents("$tmp.csv", "\xEF\xBB\xBFபெயர்,Contact No,City\r\n\"Ravi, K\",+91 98765 12903,Avadi\r\nZz Two,\"044-2222 / 9876512904\",\r\n");
    [$p] = SheetReader::people(SheetReader::rows("$tmp.csv", 'a.csv')[0]);
    $check('csv: Tamil heading, a comma inside quotes, and the mobile beside a landline', $p[0]['name'] === 'Ravi, K' && $p[0]['number'] === '+91 98765 12903' && $p[1]['number'] === '9876512904');
    file_put_contents("$tmp.xls", '<html><table><tr><th>Name</th><th>Mobile</th></tr><tr><td>Zz&nbsp;Web</td><td>9876512905</td></tr></table></html>');
    [$p] = SheetReader::people(SheetReader::rows("$tmp.xls", 'export.xls')[0]);
    $check('a portal ".xls" that is a web page', ($p[0]['number'] ?? '') === '9876512905');
    [$p] = SheetReader::people([['1', 'Zz Nohead', '9876512906'], ['2', 'Zz Other', '9876512907']]);
    $check('no headings: the columns are found from what is in them', count($p) === 2 && $p[0]['name'] === 'Zz Nohead' && $p[0]['number'] === '9876512906');
    file_put_contents("$tmp.old", "\xD0\xCF\x11\xE0old");
    $check('an old .xls says what to do', str_contains((string) SheetReader::rows("$tmp.old", 'o.xls')[1], 'Save As'));
    $check('no numbers: said plainly', str_contains((string) SheetReader::people([['a', 'b']])[1], 'No mobile numbers'));
    $check('too many rows: refused', str_contains((string) (function () use ($tmp) { file_put_contents("$tmp.big", "Name,Mobile\n" . str_repeat("Zz,9876512901\n", SheetReader::MAX_ROWS + 5)); return SheetReader::rows("$tmp.big", 'b.csv')[1]; })(), 'Split the file'));
    $check('names tidied', WaLists::niceName('KUMAR S') === 'Kumar S' && WaLists::niceName('Mr. ravi') === 'Ravi' && WaLists::niceName('') === 'there' && WaLists::niceName('S. McArthur') === 'S. McArthur');

    // ---- a list
    $calls = [];
    WaBridge::$metaTransport = function (string $m, string $url, ?array $body) use (&$calls): array {
        $calls[] = $body;
        return [200, json_encode(['messages' => [['id' => 'wamid.ZZL' . count($calls)]]])];
    };
    $said = [];
    WaLists::$sender = function (string $to, string $text) use (&$said): ?string { $said[] = [$to, $text]; return null; };
    $auto = [];
    WaAutoReply::$sender = function (string $to, string $text) use (&$auto): ?string { $auto[] = [$to, $text]; return null; };
    Secrets::put($app, 'meta_wa_token', str_repeat('Zz', 30));
    foreach (['wa_provider' => 'meta', 'meta_phone_number_id' => '1444391038768287', 'meta_waba_id' => '2275354576359398', 'wa_live' => '1', 'wa_auto_reply' => '1', 'meta_template_buttons' => '{"zz_link|en":[0]}'] as $k => $v) {
        $set($k, $v);
    }
    $tpl = fn (string $n, string $s, string $c, string $b) => $db->run('INSERT INTO whatsapp_templates (name, language, template_id, status, category, body, synced_at) VALUES (?, "en", "en", ?, ?, ?, NOW())', [$n, $s, $c, $b]);
    $tpl('zz_job', 'PENDING', 'MARKETING', 'Hello {{1}}, a job.');
    $tpl('zz_util', 'APPROVED', 'UTILITY', 'Hello {{1}}');
    $tpl('zz_two', 'APPROVED', 'MARKETING', 'Hello {{1}}, {{2}}');
    $tpl('zz_link', 'APPROVED', 'MARKETING', 'Hello {{1}}');
    $L = new WaLists($app);
    $names = array_keys($L->templates());
    $check('only marketing templates that need no more than the name', in_array('zz_job', $names, true) && !array_intersect(['zz_util', 'zz_two', 'zz_link'], $names));

    $cand = $db->insert('candidates', ['full_name' => 'Zz Walist Off', 'first_name' => 'Off', 'email' => 'zz.walist.off@example.test', 'phone' => '9876512915', 'phone_norm' => '9876512915', 'source' => 'manual', 'do_not_contact' => 1]);
    $good = $db->insert('candidates', ['full_name' => 'Zz Walist In', 'first_name' => 'In', 'email' => 'zz.walist.in@example.test', 'phone' => '9876512916', 'phone_norm' => '9876512916', 'source' => 'manual']);
    WaLists::turnOff($db, '9876512914', 'stop');
    $mk = fn (string $n, string $num) => ['name' => $n, 'number' => $num, 'area' => ''];
    $id = $L->create('Zz List', null, 'zz_job', 'Zz portal', 'Zz send your area.', [$mk('ZZ ONE', '98765 12911'), $mk('Zz Two', '+919876512912'), $mk('Zz Again', '9876512911'), $mk('Zz Wrong', '12345'),
        $mk('Zz Stopped', '9876512914'), $mk('Zz Off', '9876512915'), $mk('Zz In', '9876512916'), $mk('Zz Three', '9876512913')], 1);
    $why = array_column($db->all('SELECT name, skip_reason FROM wa_list_people WHERE list_id = ?', [$id]), 'skip_reason', 'name');
    $check('left out: repeated, wrong, stopped, not to be contacted', str_contains((string) $why['Zz Again'], 'twice') && str_contains((string) $why['Zz Wrong'], 'Not an Indian') && str_contains((string) $why['Zz Stopped'], 'no more') && str_contains((string) $why['Zz Off'], 'not to be contacted'));
    $list = $L->find($id);
    $ids = fn (int $n) => array_map(fn ($p) => (int) $p['id'], $L->next($L->find($id), $n));
    $check('four are ready', count($ids(50)) === 4 && $why['ZZ ONE'] === null);
    $check('adding a list sends nothing', (int) $db->col('SELECT COUNT(*) FROM whatsapp_queue') === 0);
    [$n, $err] = $L->sendBatch($list, $ids(2), 1);
    $check('not approved by Meta: nothing goes', $n === 0 && str_contains((string) $err, 'not approved') && (int) $db->col('SELECT COUNT(*) FROM whatsapp_queue') === 0);

    $db->run("UPDATE whatsapp_templates SET status = 'APPROVED' WHERE name = 'zz_job'");
    [$n, $err] = $L->sendBatch($list, array_reverse($ids(2)), 1);
    $check('a batch that is not the one shown: nothing goes', $n === 0 && str_contains((string) $err, 'changed'));
    WaLists::$now = strtotime('2027-01-01 21:30:00');
    $check('at night: the next morning at 9', WaLists::goesAt() === '2027-01-02 09:00:00');
    WaLists::$now = strtotime('2027-01-01 06:00:00');
    $check('early: 9 the same day', WaLists::goesAt() === '2027-01-01 09:00:00');
    WaLists::$now = strtotime(date('Y-m-d 12:00:00')) > time() ? strtotime(date('Y-m-d 12:00:00', strtotime('-1 day'))) : strtotime(date('Y-m-d 12:00:00'));
    [$n, $err] = $L->sendBatch($list, $ids(3), 1);
    $check('a batch of 3 is queued', $n === 3 && $err === null && $L->waiting($id) === 3);
    $check('no second batch while one is going out', str_contains((string) $L->sendBatch($list, $ids(1), 1)[1], 'still going out'));
    WaLists::turnOff($db, '9876512912', 'stop');
    (new WaBridge($app))->processQueue();
    $sentTo = array_column(array_filter($calls), 'to');
    $check('sent to two; the one who said stop meanwhile got nothing', $sentTo === ['919876512911', '919876512916']);
    $check('with the name tidied', ($calls[0]['template']['name'] ?? '') === 'zz_job' && ($calls[0]['template']['components'][0]['parameters'][0]['text'] ?? '') === 'Zz One');

    // ---- their answers
    $in = function (string $num, string $type, string $text) use ($app): void {
        static $i = 0;
        $i++;
        $m = ['from' => "91$num", 'id' => 'wamid.ZZIN' . getmypid() . $i, 'type' => $type] + ($type === 'button' ? ['button' => ['text' => $text]] : ['text' => ['body' => $text]]);
        (new WaInbox($app))->record(json_encode(['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [$m]]]]]]]));
    };
    $ans = fn (string $num) => $db->col('SELECT answer FROM wa_list_people WHERE list_id = ? AND number = ? AND queue_id IS NOT NULL', [$id, $num]);
    $in('9876512911', 'button', 'Interested / விருப்பம்');
    $check('Interested: marked, with the list\'s own reply and no welcome', $ans('9876512911') === 'interested' && count($said) === 1 && $said[0] === ['919876512911', 'Zz send your area.'] && $auto === []);
    $in('9876512911', 'text', 'Avadi, 7 years experience, contract work');
    $in('9876512911', 'button', 'Interested / விருப்பம்');
    $check('their details: kept under Interested, no keyword reply, the reply not sent twice', $ans('9876512911') === 'interested' && count($said) === 1 && $auto === []);
    $db->run("UPDATE whatsapp_inbox SET received_at = NOW() - INTERVAL 1 HOUR WHERE from_number = '9876512911'");
    $check('Claude does not answer them either', !in_array('9876512911', array_column((new StrangerAnswers($app))->waiting(100), 'from_number'), true));
    $row = array_values(array_filter($L->people($id), fn ($p) => $p['number'] === '9876512911' && $p['queue_id']))[0];
    $db->run("UPDATE whatsapp_queue SET sent_at = NOW() - INTERVAL 2 HOUR WHERE id = ?", [$row['queue_id']]);
    $row = array_values(array_filter($L->people($id), fn ($p) => $p['number'] === '9876512911' && $p['queue_id']))[0];
    $check('what they wrote shows on the list', in_array('Avadi, 7 years experience, contract work', array_column($row['wrote'], 'body'), true));
    $in('9876512916', 'text', 'When is my interview?');
    $check('someone in Recruit who types something else: not taken as the list\'s answer', $ans('9876512916') === null);
    $in('9876512916', 'button', 'Not interested');
    $check('Not interested: marked, nothing sent, no more lists', $ans('9876512916') === 'not_interested' && count($said) === 1 && (int) $db->col('SELECT COUNT(*) FROM wa_number_off') === 3);
    $in('9876512911', 'text', 'STOP');
    $check('STOP: marked, the usual confirmation goes, no more lists', $ans('9876512911') === 'stop' && count($auto) === 1 && (int) $db->col('SELECT COUNT(*) FROM wa_number_off') === 4);
    $in('9876512917', 'text', 'hello');
    $check('someone on no list still gets the welcome', count($auto) === 2);

    // ---- again
    $id2 = $L->create('Zz List two', null, 'zz_job', 'Zz', '', [$mk('Zz Three', '9876512913'), $mk('Zz One', '9876512911')], 1);
    $check('ready on the second list: only who was never messaged', count($L->next($L->find($id2), 50)) === 1);
    [$n] = $L->sendBatch($L->find($id2), array_map(fn ($p) => (int) $p['id'], $L->next($L->find($id2), 5)), 1);
    $check('one number, one message, across lists', $n === 1 && $ids(50) === []);
    $check('stopped before it goes: ready again', $L->cancelWaiting($id2) === 1 && count($L->next($L->find($id2), 5)) === 1);
    $calls = [];
    (new WaBridge($app))->processQueue();
    $check('and nothing went', $calls === []);
    Retention::eraseTraces($db, $db->one('SELECT * FROM candidates WHERE id = ?', [$good]));
    $check('a candidate\'s deletion takes them off the lists; their no still holds', !$db->col("SELECT 1 FROM wa_list_people WHERE number = '9876512916'") && (int) $db->col('SELECT COUNT(*) FROM wa_number_off') === 4);
    $L->delete($id);
    $check('deleting a list: names and numbers gone, STOP remembered', !$db->col('SELECT 1 FROM wa_list_people WHERE list_id = ?', [$id]) && !$L->find($id) && (int) $db->col('SELECT COUNT(*) FROM wa_number_off') === 4);
} finally {
    $clean();
    WaBridge::$metaTransport = WaLists::$sender = WaAutoReply::$sender = WaLists::$now = null;
    foreach ($saved as $k => $v) {
        $v === null ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $set($k, (string) $v);
    }
    $savedToken !== null && $savedToken !== '' ? Secrets::put($app, 'meta_wa_token', $savedToken) : Secrets::forget($app, 'meta_wa_token');
    array_map('unlink', glob("$tmp.*") ?: []);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
