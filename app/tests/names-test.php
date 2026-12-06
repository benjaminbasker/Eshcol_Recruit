<?php
/**
 * Greeting people by their name, not their initials (Benjamin, 6 Dec 2026: "Dear B" for "B Benjamin"), and the
 * WhatsApp "{{2}} role" with no position ("the suitable role", not "the a role role"). Pure: no database.
 * Run: php tests/names-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$cases = [
    ['B', 'B Benjamin', 'Benjamin', 'stored first name an initial: the name from the full name'],
    [null, 'B. Benjamin', 'Benjamin', 'initial with a dot'],
    [null, 'S.K. Arun', 'Arun', 'two initials with dots'],
    [null, 'K.S.Ravi', 'Ravi', 'initials joined to the name'],
    [null, 'BK Benjamin', 'Benjamin', 'two capital letters before a name'],
    [null, 'Benjamin B', 'Benjamin', 'initial at the end'],
    [null, 'L. Mohammed Asan Bazeer', 'Mohammed', 'initial, then a long name'],
    [null, 'OM PRAKASH', 'Om', 'all capitals: a short first name is a name, not initials'],
    [null, 'Om Prakash', 'Om', 'a short first name in normal case'],
    [null, 'MARY SHIVANI S', 'Mary', 'all capitals, initial at the end'],
    ['Vishnu', 'Vishnu R', 'Vishnu', 'a stored real first name is used'],
    [null, 'B K', 'B K', 'nothing but initials: used whole'],
    [null, '', '', 'no name: empty (the caller says "there")'],
];
foreach ($cases as [$first, $full, $want, $what]) {
    $got = greeting_name($first, $full);
    $check("$what: \"$full\" -> \"$want\"", $got === $want);
}
$check('WhatsApp role: the position title when there is one', wa_role('Accounts Executive') === 'Accounts Executive');
$check('WhatsApp role: "suitable" with no position', wa_role('') === 'suitable' && wa_role(null) === 'suitable' && wa_role('  ') === 'suitable');

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
