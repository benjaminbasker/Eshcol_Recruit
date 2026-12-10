<?php
/**
 * Red list review (plan 2.3, 10 Dec 2026): a mark is lifted 12 months after it was set, unless "Permanent" is ticked;
 * the person then shows "red-listed before" and can be put forward again.
 * LOCAL ONLY: throwaway "Zz Redlist" records. Run: php tests/red-list-review-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Contact;
use Eshcol\Ats\Services\RedList;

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
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$ids = [];
$person = function (string $name, string $markedAgo, int $permanent) use ($db, $tag, &$ids): int {
    $id = $db->insert('candidates', ['full_name' => "Zz Redlist $name $tag", 'email' => "zz.redlist.$name.$tag@example.test",
        'red_listed_at' => date('Y-m-d H:i:s', strtotime("-$markedAgo")), 'red_listed_reason' => 'insufficient information', 'red_list_permanent' => $permanent]);
    $ids[] = $id;
    return $id;
};
$canPut = fn (int $id) => (bool) $db->col('SELECT 1 FROM candidates c WHERE c.id = ? AND ' . Contact::putForwardSql('c'), [$id]);
try {
    $old = $person('old', '13 months', 0);
    $kept = $person('kept', '13 months', 1);
    $recent = $person('recent', '2 months', 0);
    $rl = new RedList($app);

    $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$recent]);
    $check('review date is 12 months after the mark', RedList::reviewOn($c) === date('Y-m-d', strtotime((string) $c['red_listed_at'] . ' +12 months')));
    $check('a permanent mark has no review date', RedList::reviewOn($db->one('SELECT * FROM candidates WHERE id = ?', [$kept])) === null);

    $n = $rl->reviewDue();
    $o = $db->one('SELECT * FROM candidates WHERE id = ?', [$old]);
    $check('the 13-month-old mark is lifted', $o['red_listed_at'] === null && $n >= 1);
    $check('…and "red-listed before" keeps the reason and date', str_contains((string) $o['red_listed_before'], 'insufficient information'));
    $check('…and they can be put forward again', $canPut($old) || (bool) $o['do_not_contact']);
    $check('the review is in the audit trail', (bool) $db->col("SELECT 1 FROM audit_log WHERE action = 'candidate_red_list_reviewed' AND entity_id = ?", [$old]));
    $check('a permanent mark stays, however old', $db->col('SELECT red_listed_at FROM candidates WHERE id = ?', [$kept]) !== null && !$canPut($kept));
    $check('a 2-month-old mark stays', $db->col('SELECT red_listed_at FROM candidates WHERE id = ?', [$recent]) !== null);

    $rl->setPermanent($recent, true);
    $check('the Permanent tick saves', (int) $db->col('SELECT red_list_permanent FROM candidates WHERE id = ?', [$recent]) === 1);
    $rl->clear($recent, null);
    $check('clearing the mark also clears Permanent', (int) $db->col('SELECT red_list_permanent FROM candidates WHERE id = ?', [$recent]) === 0);
} finally {
    foreach ($ids as $id) {
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
        $db->run('DELETE FROM candidates WHERE id = ?', [$id]);
    }
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
