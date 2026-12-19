<?php
/**
 * Tick boxes and "Mark all as read" on WhatsApp and Email inbox (Benjamin, 7 Dec 2026): ticked conversations become
 * read on that page's channel only, "Mark all as read" clears the channel and leaves the other one alone, and both
 * pages carry the form. LOCAL ONLY: throwaway "ZZ" records. Run: php tests/inbox-read-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\CandidateMessages as CM;
use Eshcol\Ats\Services\Migrator;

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
$tag = bin2hex(random_bytes(3));
$a = $db->insert('candidates', ['full_name' => "Zz Inbox Asha $tag", 'email' => "zz.inbox.a.$tag@example.test", 'source' => 'manual']);
$b = $db->insert('candidates', ['full_name' => "Zz Inbox Bala $tag", 'email' => "zz.inbox.b.$tag@example.test", 'source' => 'manual']);
$c = $db->insert('candidates', ['full_name' => "Zz Inbox Chitra $tag", 'email' => "zz.inbox.c.$tag@example.test", 'source' => 'manual']);
$now = date('Y-m-d H:i:s');
foreach ([$a, $b, $c] as $id) {
    $db->insert('candidate_messages', ['candidate_id' => $id, 'source' => 'whatsapp', 'direction' => 'in', 'body' => 'Hello on WhatsApp', 'received_at' => $now]);
    $db->insert('candidate_messages', ['candidate_id' => $id, 'source' => 'email', 'direction' => 'in', 'from_email' => "zz.$id@example.test", 'subject' => 'Re: job', 'body' => 'Hello by email', 'received_at' => $now]);
}
$unread = fn (int $id, string $ch): int => (int) $db->col('SELECT COUNT(*) FROM candidate_messages m2 WHERE candidate_id = ? AND read_at IS NULL AND ' . CM::channelSql($ch, 'm2'), [$id]);
$M = new CM($app);

try {
    echo "Mark ticked as read\n";
    $n = $M->markReadMany([$a, $b, 0, $a], 'whatsapp');
    $check('the two ticked WhatsApp conversations are read (' . $n . ')', $n === 2 && $unread($a, 'whatsapp') === 0 && $unread($b, 'whatsapp') === 0);
    $check('the one not ticked stays unread', $unread($c, 'whatsapp') === 1);
    $check('their emails stay unread (only this page\'s channel)', $unread($a, 'email') === 1 && $unread($b, 'email') === 1);
    $check('ticking them again: nothing more to mark', $M->markReadMany([$a, $b], 'whatsapp') === 0);
    $check('nothing ticked: nothing happens', $M->markReadMany([], 'whatsapp') === 0);

    echo "Mark all as read\n";
    $n = $M->markAllRead('email');
    $check('every unread email conversation is read (' . $n . ' incl. other test data)', $n >= 3 && $unread($a, 'email') === 0 && $unread($c, 'email') === 0
        && $M->unreadPeople('email') === 0);
    $check('WhatsApp is left alone', $unread($c, 'whatsapp') === 1);
    $check('all read: the email inbox shows no unread', !array_filter($M->inbox(500, 'email'), fn ($r) => (int) $r['unread'] > 0));

    echo "The message after it\n";
    $check('"2 conversations marked as read."', CM::readMessage(2, false) === '2 conversations marked as read.');
    $check('"1 conversation marked as read."', CM::readMessage(1, true) === '1 conversation marked as read.');
    $check('nothing unread: says so', CM::readMessage(0, true) === 'Nothing was unread.' && CM::readMessage(0, false) === 'Those were already read.');

    echo "The pages\n";
    $routes = (string) file_get_contents(dirname(__DIR__) . '/routes.php');
    $check('POST /whatsapp/read and /messages/read exist', str_contains($routes, "post('/whatsapp/read'") && str_contains($routes, "post('/messages/read'"));
    foreach (['whatsapp/index' => '/whatsapp/read', 'messages/index' => '/messages/read'] as $v => $action) {
        $html = (string) file_get_contents(dirname(__DIR__) . "/views/$v.php");
        $check("$v: a form to $action with a tick box per row, Tick all and both buttons", str_contains($html, "action=\"$action\"") && str_contains($html, 'name="c[]"')
            && str_contains($html, 'data-check-all="c[]"') && str_contains($html, 'Mark ticked as read') && str_contains($html, 'name="all" value="1"'));
    }
    $check('after marking, WhatsApp stays on its page (a working page)', \Eshcol\Ats\Back::safe('/whatsapp') === '/whatsapp'
        && (bool) preg_match('#whatsapp\$#', (string) file_get_contents(dirname(__DIR__) . '/src/Back.php')));

    echo "WhatsApp page periods (19 Dec 2026)\n";
    $check('the page starts at 3 days; See more goes 7, 15, 30, then all, then stops', CM::period(null) === 3 && CM::period('9') === 3
        && CM::nextPeriod(3) === 7 && CM::nextPeriod(7) === 15 && CM::nextPeriod(15) === 30 && CM::nextPeriod(30) === 0 && CM::nextPeriod(0) === null
        && CM::period('0') === 0);
    $rowsP = [['received_at' => date('Y-m-d H:i:s'), 'unread' => 0], ['received_at' => date('Y-m-d H:i:s', strtotime('-5 days')), 'unread' => 0], ['received_at' => date('Y-m-d H:i:s', strtotime('-20 days')), 'unread' => 2]];
    [$k3, $h3] = CM::withinDays($rowsP, 3, 'received_at', 'unread');
    $check('3 days: today\'s, plus an old unread one; the 5-day-old one is hidden and counted', count($k3) === 2 && $h3 === 1);
    [$k7, $h7] = CM::withinDays($rowsP, 7, 'received_at', 'unread');
    [$k0, $h0] = CM::withinDays($rowsP, 0, 'received_at', 'unread');
    $check('7 days shows it; all shows everything', count($k7) === 3 && $h7 === 0 && count($k0) === 3 && $h0 === 0);
} finally {
    $db->run('DELETE FROM candidate_messages WHERE candidate_id IN (?, ?, ?)', [$a, $b, $c]);
    $db->run('DELETE FROM candidates WHERE id IN (?, ?, ?)', [$a, $b, $c]);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
