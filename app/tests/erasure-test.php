<?php
/**
 * Complete erasure (plan 4.3, 10 Dec 2026): one made-up person with records all over Recruit (CV, applications, the
 * thank-you email and WhatsApp, WhatsApp replies, delivery events, website answers, AI checks, a client's turn-down,
 * a note, an upload line, a mail-intake line, a placement), then deleted. Afterwards no table may hold a row for their
 * id, and no text column anywhere may contain their name, email or mobile, except the placement's name, which is kept
 * on purpose for the accounts (the privacy page says so).
 * LOCAL ONLY: a throwaway "Zz Erase" person. Run: php tests/erasure-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Audit;
use Eshcol\Ats\Services\Acknowledger;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\WebFormAnswers;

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
$tag = strtr(bin2hex(random_bytes(4)), '0123456789', 'ghijklmnop');
$name = 'Zz Erase ' . ucfirst($tag);
$email = "zzerase.$tag@candidates.test";
$mobile = '98' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
$owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$client = $db->insert('clients', ['name' => "ZZ Erase client " . strrev($tag)]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Erase Accountant ZZ" . strrev($tag), 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0,
    'ctc_max_lpa' => 6, 'notice_max_days' => 60, 'opened_at' => date('Y-m-d')]);
$tmp = $app->storage("uploads-tmp/zz-erase-$tag.txt");
$cand = 0;
try {
    echo "A person with records everywhere\n";
    file_put_contents($tmp, "$name\n$email | +91 $mobile\nChennai\nAccounts Executive, 3 years. Tally, GST. B.Com 2020.");
    $r = (new CandidateImporter($app))->import($tmp, "Zz_Erase_$tag.txt", $role, $owner, 'email', 'website');
    $cand = (int) ($r['candidate_id'] ?? 0);
    $check('on file, on the position', $cand > 0, $r['message'] ?? '');
    $c = $db->one('SELECT * FROM candidates WHERE id = ?', [$cand]);
    $app_ = (int) $db->col('SELECT id FROM applications WHERE candidate_id = ?', [$cand]);
    (new WebFormAnswers($app))->apply($cand, $role, WebFormAnswers::parse("Current CTC: ₹3,60,000 a year\nTime required to join: 30 days\nCan work at the job location: Yes\nLives in: Tambaram, Chennai\n"));
    (new Acknowledger($app))->acknowledge($cand, $role, $owner);
    $wa = '91' . $mobile;
    $db->insert('whatsapp_inbox', ['received_at' => date('Y-m-d H:i:s'), 'kind' => 'text', 'from_number' => $wa, 'candidate_id' => $cand, 'body' => "Hi, this is $name", 'message_id' => "zz-$tag"]);
    $db->insert('whatsapp_queue', ['candidate_id' => $cand, 'to_number' => $wa, 'template' => 'zz_template', 'status' => 'sent']);
    $db->insert('email_events', ['candidate_id' => $cand, 'to_email' => $email, 'event' => 'delivered', 'event_at' => date('Y-m-d H:i:s')]);
    $db->run("INSERT INTO suitability_checks (application_id, candidate_id, role_id, status, verdict, reason) VALUES (?, ?, ?, 'done', 'yes', ?) ON DUPLICATE KEY UPDATE reason = VALUES(reason)", [$app_, $cand, $role, "$name does accounts"]);
    $db->insert('client_rejections', ['candidate_id' => $cand, 'client_id' => $client, 'role_id' => $role, 'application_id' => $app_, 'source' => 'portal', 'note' => "Not $name"]);
    $db->insert('notes', ['entity_type' => 'candidate', 'entity_id' => $cand, 'user_id' => $owner, 'body' => "Called $name on $mobile"]);
    $db->insert('placements', ['application_id' => $app_, 'candidate_id' => $cand, 'candidate_name' => $name, 'role_id' => $role, 'client_id' => $client, 'status' => 'offer']);
    // Audit H2 (24 Dec 2026): the newer tables that were missed.
    $inbox = (int) $db->col('SELECT id FROM whatsapp_inbox WHERE candidate_id = ?', [$cand]);
    $db->insert('wa_auto_replies', ['from_number' => $wa, 'candidate_id' => $cand, 'inbox_id' => $inbox, 'keyword' => 'JOBS', 'status' => 'sent', 'their_text' => "I am $name"]);
    $db->insert('wa_auto_replies', ['from_number' => $wa, 'candidate_id' => null, 'inbox_id' => null, 'keyword' => 'CLAUDE', 'status' => 'sent', 'their_text' => "$name before we knew them"]);
    $db->insert('stranger_answers', ['inbox_id' => 4000000000 + random_int(1, 200000000), 'from_number' => $wa, 'sender' => 'job_seeker', 'outcome' => 'answered', 'their_text' => "This is $name", 'reply' => "Hello $name"]);
    $db->insert('answer_trials', ['run_id' => 0, 'kind' => 'candidate', 'source_id' => 4000000000 + random_int(1, 200000000), 'candidate_id' => $cand, 'from_number' => $wa, 'status' => 'done', 'their_text' => "$name asks", 'reply' => 'x']);
    $db->insert('auto_changes', ['kind' => 'best_fit', 'summary' => "$name: is a backup", 'undo_data' => json_encode(['before' => ['full_name' => $name]]), 'candidate_id' => $cand]);
    $join = $db->insert('joinings', ['application_id' => $app_, 'candidate_id' => $cand, 'full_name' => $name, 'engagement' => 'staffing', 'status' => 'ready', 'payload' => json_encode(['name' => $name, 'mobile' => $mobile, 'email' => $email])]);
    $x = (new \Eshcol\Ats\Services\Consents($app))->export($cand);
    $check('a copy of their data has the automatic replies, earlier questions, trial and corrections', count($x['whatsapp_automatic_replies']) === 2 && count($x['whatsapp_before_we_knew_them']) === 1
        && count($x['answer_trial_not_sent']) === 1 && count($x['changed_by_recruit']) >= 1);
    Audit::log('contact_change_accepted', 'candidate', $cand, ['old_email_code' => Audit::code($email), 'old_phone_code' => Audit::code($mobile), 'by' => 'test']);
    $check('their email and mobile are in the queues and inbox', (bool) $db->col('SELECT 1 FROM whatsapp_inbox WHERE candidate_id = ?', [$cand]) && (bool) $db->col('SELECT 1 FROM email_queue WHERE candidate_id = ?', [$cand]));

    echo "\nDeleted\n";
    (new Retention($app))->delete($cand, 'manual', false);
    $check('the person is gone', !$db->col('SELECT 1 FROM candidates WHERE id = ?', [$cand]));
    $left = [];
    foreach ($db->all("SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'candidate_id'") as $t) {
        if ($n = (int) $db->col("SELECT COUNT(*) FROM `{$t['t']}` WHERE candidate_id = ?", [$cand])) {
            $left[] = "{$t['t']} ($n)";
        }
    }
    $left = array_merge($left, $db->col("SELECT COUNT(*) FROM notes WHERE entity_type = 'candidate' AND entity_id = ?", [$cand]) ? ['notes'] : []);
    $check('no table has a row for their id', !$left, implode(', ', $left));
    $found = [];
    $cols = $db->all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json') AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')");
    foreach ($cols as $col) {
        foreach (['name' => $tag, 'mobile' => $mobile] as $what => $needle) {
            if ($col['t'] === 'placements' && $col['c'] === 'candidate_name') {
                continue;
            }
            if ($db->col("SELECT 1 FROM `{$col['t']}` WHERE `{$col['c']}` LIKE ? LIMIT 1", ['%' . $needle . '%'])) {
                $found[] = "{$col['t']}.{$col['c']} ($what)";
            }
        }
    }
    $check('no text anywhere holds their name, email or mobile', !$found, implode(', ', $found));
    $j = $db->one('SELECT * FROM joinings WHERE id = ?', [$join]);
    $check('the joining record for the HRMS is emptied and withdrawn', $j && $j['full_name'] === '(removed)' && json_decode($j['payload'], true) == json_decode(Retention::EMPTY_JOINING, true) && $j['status'] === 'withdrawn');

    echo "\nEvery table that can hold a person is accounted for\n";
    // Cleared by the database with the person, or by Retention::eraseTraces; the rest never hold a candidate's details.
    $cascades = array_column($db->all("SELECT DISTINCT k.TABLE_NAME AS t FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
        ON r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IN ('candidates', 'applications') AND r.DELETE_RULE = 'CASCADE'"), 't');
    $src = (string) file_get_contents(dirname(__DIR__) . '/src/Services/Retention.php');
    preg_match('/function eraseTraces.*?\n    }\n/s', str_replace("\r\n", "\n", $src), $body);
    $notTheirs = ['candidates' => 'the person', 'client_agreements' => 'our client', 'client_contacts' => 'our client', 'shortlists' => 'our client', 'users' => 'our team', 'placements' => 'the name stays for the accounts',
        'rule_suggestions' => 'a requirement number',
        'wa_number_off' => 'a one-way fingerprint, no number: kept so a STOP still holds after they are deleted'];
    $open = [];
    foreach ($db->all("SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME REGEXP 'candidate|application_id|number|phone|mobile|email'
        AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')") as $t) {
        if (!in_array($t['t'], $cascades, true) && !isset($notTheirs[$t['t']]) && !str_contains($body[0] ?? '', $t['t'])) {
            $open[] = $t['t'];
        }
    }
    $check('no table with a person in it is forgotten (clear it in Retention::eraseTraces, or say here why it is not theirs)', !$open, implode(', ', $open));
    $check('the placement keeps only the name, for the accounts', $db->col('SELECT candidate_name FROM placements WHERE application_id IS NULL AND role_id = ?', [$role]) === $name
        || $db->col('SELECT candidate_name FROM placements WHERE role_id = ?', [$role]) === $name);
    $cand = 0;
} finally {
    if ($cand) {
        (new Retention($app))->delete($cand, 'manual', false);
    }
    $db->run('DELETE FROM placements WHERE role_id = ?', [$role]);
    isset($join) && $db->run('DELETE FROM joinings WHERE id = ?', [$join]);
    $db->run('DELETE FROM roles WHERE id = ?', [$role]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    @unlink($tmp);
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
