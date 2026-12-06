<?php
/**
 * Emails to colleges and others, and clients from your own address (Benjamin, 6 Dec 2026): the recipients box, the
 * send time, how the message reads, and the copy to you. Pure: no database.
 * Run: php tests/outreach-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\Services\Mailer;
use Eshcol\Ats\Services\Outreach;

$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};

// Recipients
[$r, $p] = Outreach::parseRecipients("placement@svce.ac.in | Dear Placement Officer,\n\nSairamPlacement@sairam.edu.in | Dear Dr Arunachalam | dean.tap@sairam.edu.in\nplacements@grt.edu.in");
$check('three recipients read, blank line skipped', count($r) === 3 && $p === []);
$check('greeting kept as written', $r[0]['greeting'] === 'Dear Placement Officer,' && $r[0]['cc'] === '');
$check('greeting gets its comma; cc read; address in small letters', $r[1]['greeting'] === 'Dear Dr Arunachalam,' && $r[1]['cc'] === 'dean.tap@sairam.edu.in' && $r[1]['email'] === 'sairamplacement@sairam.edu.in');
$check('no greeting: "Dear Sir or Madam,"', $r[2]['greeting'] === 'Dear Sir or Madam,');
[$r, $p] = Outreach::parseRecipients("not-an-email | Dear X\na@b.in | Dear A | wrong-cc\nc@d.in\nC@D.in");
$check('a bad address, a bad cc and a repeat are reported, the rest kept', count($r) === 1 && count($p) === 3 && $r[0]['email'] === 'c@d.in');
[$r] = Outreach::parseRecipients('a@b.in | Dear A | x@y.in, z@y.in');
$check('several cc addresses', $r[0]['cc'] === 'x@y.in, z@y.in');

// Send time
$now = strtotime('2026-12-06 18:00:00');
$check('blank date and time: now', Outreach::parseWhen('', '', $now) === [null, null]);
$check('tomorrow 11:30', Outreach::parseWhen('2026-12-07', '11:30', $now) === ['2026-12-07 11:30:00', null]);
$check('a time that has passed is refused', Outreach::parseWhen('2026-12-06', '17:00', $now)[1] !== null);
$check('a date without a time is refused', Outreach::parseWhen('2026-12-07', '', $now)[1] !== null);
$check('more than 30 days ahead is refused', Outreach::parseWhen('2027-02-01', '10:00', $now)[1] !== null);

// How it reads
$body = "**About us.** Eshcol Global Services (P) Ltd is a Chennai-based HR company.\n\n- **Pay:** Rs 3 LPA CTC.\n- **Hours:** **5 days a week**\n\nApply at https://www.eshcolglobal.com/jobs/trainee-technicians/ today.";
$html = Outreach::bodyHtml('Dear Prof Kanagadurai,', $body, '<i>SIG</i>');
$check('greeting first', str_contains($html, 'Dear Prof Kanagadurai,</p>'));
$check('**bold** becomes bold', str_contains($html, '<b>About us.</b>') && str_contains($html, '<b>5 days a week</b>') && !str_contains($html, '**'));
$check('"- " lines become bullets', substr_count($html, '&bull;') === 2);
$check('the link is clickable', str_contains($html, 'href="https://www.eshcolglobal.com/jobs/trainee-technicians/"'));
$check('signature at the end', str_ends_with($html, '<i>SIG</i></div></div>'));
$check('greeting is escaped', str_contains(Outreach::bodyHtml('Dear <b>X</b>,', 'Hi', ''), 'Dear &lt;b&gt;X&lt;/b&gt;,'));
$text = Outreach::bodyText('Dear Sir or Madam,', $body, ['Benjamin Basker', 'Director']);
$check('plain text: no ** marks, signed as Director', !str_contains($text, '**') && str_contains($text, "Warm regards,\n\nBenjamin Basker\nDirector"));

// Who sends what, and the copy to you
$check('client and college emails go from your own address', array_intersect(['shortlist', 'client_interview', 'agreement', 'portal', 'outreach'], Mailer::OWN_SENDER_KINDS) === ['shortlist', 'client_interview', 'agreement', 'portal', 'outreach']);
$check('candidate emails never do', !array_intersect(['ack', 'message', 'questionnaire', 'cv_request', 'interview', 'rejection', 'removal_done'], Mailer::OWN_SENDER_KINDS));
$row = ['to_email' => 'placement@svce.ac.in'];
$check('from your own address: a copy to you', Mailer::selfCopy('benjamin@eshcolglobal.com', $row, [], 'resume@eshcolglobal.com') === 'benjamin@eshcolglobal.com');
$check('no second copy when you are already on Cc (client emails)', Mailer::selfCopy('benjamin@eshcolglobal.com', $row, ['benjamin@eshcolglobal.com'], 'resume@eshcolglobal.com') === null);
$check('from the main address (own address not set): no copy', Mailer::selfCopy('resume@eshcolglobal.com', $row, [], 'resume@eshcolglobal.com') === null);
$check('an email to yourself: no copy', Mailer::selfCopy('benjamin@eshcolglobal.com', ['to_email' => 'benjamin@eshcolglobal.com'], [], 'resume@eshcolglobal.com') === null);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
