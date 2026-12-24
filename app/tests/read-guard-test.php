<?php
/**
 * One bad file can't stop Recruit again and again (audit H1, 24 Dec 2026): the PDF whose page calls itself is read
 * without a crash; a file that did stop the reader is not opened a second time; an email or WhatsApp that stopped the
 * whole job twice is put aside; and the five-minute job records what stopped it and runs that task last.
 * LOCAL ONLY: made-up files and one made-up WhatsApp row, removed at the end. Run: php tests/read-guard-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\JobsHealth;
use Eshcol\Ats\Services\ReadGuard;
use Eshcol\Ats\Services\TextExtractor;
use Eshcol\Ats\Services\WaCvIntake;

// The child runs: a read that uses up the memory, and the self-calling PDF read as a CV.
if (($argv[1] ?? '') === 'die') {
    App::boot(cli: true);
    ini_set('memory_limit', '24M');
    ReadGuard::read($argv[2], function () { $s = 'x'; while (true) { $s .= $s; } });
    exit(0);
}
if (($argv[1] ?? '') === 'read') {
    App::boot(cli: true);
    echo (new TextExtractor())->extract($argv[2], 'pdf')['status'];
    exit(0);
}

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$tag = bin2hex(random_bytes(4));
$dir = $app->storage('uploads-tmp');
$txt = "$dir/zz-guard-$tag.txt";
$pdf = "$dir/zz-guard-$tag.pdf";
$mark = fn (string $f): string => $app->storage('reading/' . hash_file('sha256', $f));
$child = function (string $what, string $file): array {
    exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=256M -d display_errors=0 -d log_errors=0 ' . escapeshellarg(__FILE__) . " $what " . escapeshellarg($file) . ' 2>&1', $out, $code);
    return [$code, implode("\n", $out)];
};
$was = [];
foreach (['cron_running', 'reading_wa_cv', 'reading_zz_test', 'wa_cv_since'] as $k) {
    $was[$k] = $db->col('SELECT v FROM settings WHERE k = ?', [$k]);
}
$runs = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM job_runs');
$inboxMax = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
try {
    echo "Reading a file\n";
    file_put_contents($txt, "Zz Guard $tag\nAccounts executive with three years of experience in Tally, GST returns, bank reconciliation and payroll at two companies in Chennai.\n");
    $T = new TextExtractor();
    $check('a good file is read', $T->extract($txt, 'txt')['status'] === 'ok');
    $check('and leaves no mark behind', !is_file($mark($txt)));
    try {
        ReadGuard::read($txt, fn () => throw new RuntimeException('ordinary'));
    } catch (RuntimeException) {
    }
    $check('an ordinary error leaves no mark either', !is_file($mark($txt)));

    echo "\nA file that stops the reader\n";
    [$code] = $child('die', $txt);
    $check('running out of memory stops the program (nothing can catch it)', $code !== 0, "exit $code");
    $check('its mark stays', ReadGuard::stopped($txt));
    $check('the next read does not open it', $T->extract($txt, 'txt') === ['text' => '', 'status' => 'failed'] && $T->links($txt, 'txt') === []);
    copy($txt, $pdf);
    $check('a PDF goes on as a scan does, for Claude or a person to read; known by its contents, whatever its name', $T->extract($pdf, 'pdf')['status'] === 'needs_ocr');
    $h = fopen($mark($txt), 'c+');
    flock($h, LOCK_EX);
    $check('a file being read right now elsewhere is not mistaken for one that failed', $T->extract($txt, 'txt')['status'] === 'ok');
    flock($h, LOCK_UN);
    fclose($h);
    touch($mark($txt), time() - (ReadGuard::KEEP_DAYS + 1) * 86400);
    ReadGuard::prune($app);
    $check('after 30 days it gets another try', !ReadGuard::stopped($txt) && $T->extract($txt, 'txt')['status'] === 'ok');

    echo "\nThe PDF from the security notice (its page calls itself)\n";
    $s = "/F1 Do\n";
    $obj = [1 => '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /XObject << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($s) . " >>\nstream\n$s\nendstream",
        '<< /Type /XObject /Subtype /Form /BBox [0 0 100 100] /Resources << /XObject << /F1 5 0 R >> >> /Length ' . strlen($s) . " >>\nstream\n$s\nendstream"];
    $b = "%PDF-1.4\n% $tag\n";
    $at = [];
    foreach ($obj as $i => $v) {
        $at[$i] = strlen($b);
        $b .= "$i 0 obj\n$v\nendobj\n";
    }
    $x = strlen($b);
    $b .= "xref\n0 6\n0000000000 65535 f \n" . implode('', array_map(fn ($p) => sprintf("%010d 00000 n \n", $p), $at)) . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
    file_put_contents($pdf, $b);
    $t = microtime(true);
    [$code, $out] = $child('read', $pdf);
    $check('it is read without a crash, in seconds', $code === 0 && $out === 'needs_ocr' && microtime(true) - $t < 10, "exit $code: $out");

    echo "\nOne email or WhatsApp at a time\n";
    $seen = null;
    ReadGuard::item($app, 'zz_test', 'a', function () use ($app, &$seen) { $seen = ReadGuard::stops($app, 'zz_test', 'a'); });
    $check('noted while it runs, cleared after', $seen === 1 && ReadGuard::stops($app, 'zz_test', 'a') === 0);
    try {
        ReadGuard::item($app, 'zz_test', 'a', fn () => throw new RuntimeException('Microsoft is not answering'));
    } catch (RuntimeException) {
    }
    $check('an ordinary error (the mail server not answering) never counts against it', ReadGuard::stops($app, 'zz_test', 'a') === 0);
    $db->run("INSERT INTO settings (k, v) VALUES ('wa_cv_since', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [(string) $inboxMax]);
    $msg = ['type' => 'document', 'id' => "wamid.zz$tag", 'document' => ['filename' => 'Bad.pdf', 'mime_type' => 'application/pdf']];
    $row = $db->insert('whatsapp_inbox', ['received_at' => date('Y-m-d H:i:s'), 'kind' => 'document', 'from_number' => '919000000001', 'message_id' => "wamid.zz$tag",
        'payload' => json_encode(['changes' => [['value' => ['messages' => [$msg]]]], 'media_link' => 'https://web.wabridge.com/api/uploads/zz.pdf'])]);
    $db->run("INSERT INTO settings (k, v) VALUES ('reading_wa_cv', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", ["$row|" . ReadGuard::MAX_STOPS]);
    $fetched = 0;
    WaCvIntake::$fetch = function () use (&$fetched) { $fetched++; return [null, null]; };
    (new WaCvIntake($app))->run();
    $h = (string) $db->col('SELECT handled FROM whatsapp_inbox WHERE id = ?', [$row]);
    $check('a WhatsApp file that stopped the job twice is put aside, not opened', $h === 'cv_failed_stopped' && $fetched === 0, $h);
    $check('and its line says what to do', str_contains(WaCvIntake::outcome($h), 'put aside'));
    $check('My day names it', in_array(['a WhatsApp file from +919000000001', '/whatsapp'], (new JobsHealth($app))->putAside(), true));

    echo "\nThe five-minute job\n";
    $J = new JobsHealth($app);
    $J->starting('mail_intake');
    $check('the task that stopped the last run is found', $J->recordStopped() === 'mail_intake');
    $r = $db->one('SELECT * FROM job_runs WHERE id > ? ORDER BY id DESC LIMIT 1', [$runs]);
    $check('recorded as a failure, so two in a row show on My day', $r && $r['task'] === 'mail_intake' && (int) $r['ok'] === 0 && $r['message'] === JobsHealth::STOPPED);
    $check('once only', $J->recordStopped() === null);
    $J->starting('fit');
    $J->finished();
    $check('a run that finished leaves nothing', $J->recordStopped() === null);
    $t = ['backup' => 1, 'mail_intake' => 2, 'mail' => 3, 'retention' => 4];
    $check('emails go first', array_keys(JobsHealth::order($t, null)) === ['mail', 'backup', 'mail_intake', 'retention']);
    $check('the one that stopped the last run goes last, so the rest are done', array_keys(JobsHealth::order($t, 'mail_intake')) === ['mail', 'backup', 'retention', 'mail_intake']);
    $check('even emails, and a task that no longer exists changes nothing', array_keys(JobsHealth::order($t, 'mail')) === ['backup', 'mail_intake', 'retention', 'mail']
        && array_keys(JobsHealth::order($t, 'gone')) === ['mail', 'backup', 'mail_intake', 'retention']);
    $cron = (string) file_get_contents(dirname(__DIR__) . '/bin/cron.php');
    $check('the job uses all three', str_contains($cron, 'recordStopped(') && str_contains($cron, '->starting($name)') && str_contains($cron, '->finished()'));
} finally {
    foreach ([$txt, $pdf] as $f) {
        if (is_file($f)) {
            @unlink($mark($f));
            @unlink($f);
        }
    }
    $db->run('DELETE FROM job_runs WHERE id > ? AND message = ?', [$runs, JobsHealth::STOPPED]);
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ? AND message_id = ?', [$inboxMax, "wamid.zz$tag"]);
    foreach ($was as $k => $v) {
        $v === false || $v === null ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
    }
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
