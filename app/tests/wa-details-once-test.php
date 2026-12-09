<?php
/**
 * 9 Dec 2026: one candidate got the same "add your details" WhatsApp three times in four days (the thank-you, then
 * reminders). Now one per person, ever, whatever sends it, checked when it is queued and again before it goes.
 * Nothing is sent: queue rows only. LOCAL ONLY. Run: php tests/wa-details-once-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\WaBridge;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $info = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what" . (!$cond && $info !== '' ? "  [$info]" : '') . "\n";
};
$tag = substr(bin2hex(random_bytes(3)), 0, 6);
$mk = fn (string $n, string $ph) => $db->insert('candidates', ['full_name' => "Zz $n $tag", 'email' => strtolower($n) . ".$tag@example.test", 'phone' => $ph, 'source' => 'manual']);
$a = $mk('Once', '98765 1' . random_int(1000, 9999));
$b = $mk('Other', '98765 2' . random_int(1000, 9999));
$W = new WaBridge($app);
$rows = fn (int $cid, ?string $status = null) => (int) $db->col('SELECT COUNT(*) FROM whatsapp_queue WHERE candidate_id = ? AND template LIKE ?' . ($status ? ' AND status = ?' : ''),
    array_merge([$cid, 'questions_request%'], $status ? [$status] : []));

try {
    echo "Queued\n";
    $first = $W->toCandidate($a, 'questions_request', ['Once', 'Accounts Associate'], 'questionnaire', 1, null, ['tok1']);
    $check('the first details request is queued', $first !== null);
    $check('a reminder the same day is not queued', $W->toCandidate($a, 'questions_request', ['Once', 'Accounts Associate'], 'details_reminder', 1, null, ['tok1']) === null);
    $db->run("UPDATE whatsapp_queue SET status = 'sent', sent_at = NOW() - INTERVAL 3 DAY, created_at = NOW() - INTERVAL 3 DAY WHERE id = ?", [$first]);
    $check('…nor 3 days after the first went (Hemant: Saturday, Monday, Wednesday)', $W->toCandidate($a, 'questions_request', ['Once', 'Accounts Associate'], 'details_reminder', 2, null, ['tok2']) === null);
    $check('only one row for them', $rows($a) === 1);
    $check('other messages are not affected', $W->toCandidate($a, 'application_received', ['Once', 'Accounts Associate'], 'ack', 1) !== null);
    $check('another person is not affected', $W->toCandidate($b, 'questions_request', ['Other', 'Accounts Associate'], 'questionnaire', 3, null, ['tok3']) !== null);
    $db->run("UPDATE whatsapp_queue SET sent_at = NOW() - INTERVAL 200 DAY, created_at = NOW() - INTERVAL 200 DAY WHERE id = ?", [$first]);
    $check('never asked again, even 200 days later', $W->toCandidate($a, 'questions_request', ['Once', 'Accounts Associate'], 'details_reminder', 4, null, ['tok4']) === null);

    echo "\nAlready waiting before the update\n";
    $db->run('DELETE FROM whatsapp_queue WHERE candidate_id IN (?, ?)', [$a, $b]);
    $mkRow = fn (int $cid, string $status, string $tpl = 'questions_request') => $db->insert('whatsapp_queue', ['to_number' => '919876500000', 'template' => $tpl, 'language' => 'en',
        'candidate_id' => $cid, 'variables' => '[]', 'status' => $status, 'not_before' => date('Y-m-d H:i:s', time() + 3600)]);
    $sentRow = $mkRow($a, 'sent');
    $db->run('UPDATE whatsapp_queue SET sent_at = NOW() - INTERVAL 2 DAY WHERE id = ?', [$sentRow]);
    $late1 = $mkRow($a, 'queued');
    $late2 = $mkRow($a, 'held', 'questions_request_v2');
    $own1 = $mkRow($b, 'queued');
    $own2 = $mkRow($b, 'queued');
    $W->processQueue(0);
    $st = fn (int $id) => (string) $db->col('SELECT status FROM whatsapp_queue WHERE id = ?', [$id]);
    $check('queued and held repeats for someone already asked are cancelled before they go', $st($late1) === 'cancelled' && $st($late2) === 'cancelled');
    $check('…with the reason written', str_contains((string) $db->col('SELECT last_error FROM whatsapp_queue WHERE id = ?', [$late1]), 'never asked twice'));
    $check('two queued for someone not yet asked: the first stays, the second is cancelled', $st($own1) === 'queued' && $st($own2) === 'cancelled');
} finally {
    $db->run('DELETE FROM whatsapp_queue WHERE candidate_id IN (?, ?)', [$a, $b]);
    $db->run('DELETE FROM candidates WHERE id IN (?, ?)', [$a, $b]);
    echo "\n$ok passed, $bad failed\n";
}
exit($bad ? 1 : 0);
