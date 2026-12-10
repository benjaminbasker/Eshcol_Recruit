<?php
/**
 * 5 Dec 2026 (Benjamin: "If the candidate is changing his contact details, accept it as it is"): a new email or mobile
 * from the details form is saved by itself, with the old one kept in the audit trail. Only one another person on file
 * already has is left waiting, marked, for My day. LOCAL ONLY. Run: php tests/auto-contacts-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Questionnaires;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = substr(bin2hex(random_bytes(3)), 0, 6);
$d = fn () => (string) random_int(70000000, 79999999);
$mk = function (string $name, string $email, string $phone) use ($db, $tag): int {
    return $db->insert('candidates', ['full_name' => "Zz $name $tag", 'email' => $email, 'email_norm' => $email, 'phone' => $phone, 'phone_norm' => $phone, 'source' => 'manual']);
};
$p1 = '98' . $d();
$a = $mk('Asha', "asha.$tag@candidates.test", $p1);
$other = $mk('Other', "taken.$tag@candidates.test", '97' . $d());
$b = $mk('Bala', "bala.$tag@candidates.test", '96' . $d());
$newPhone = '95' . $d();
$db->run('UPDATE candidates SET pending_contact = ? WHERE id = ?', [json_encode(['email' => "asha.new.$tag@candidates.test", 'phone' => $newPhone, 'at' => date('Y-m-d H:i:s')]), $a]);
$db->run('UPDATE candidates SET pending_contact = ? WHERE id = ?', [json_encode(['email' => "taken.$tag@candidates.test", 'at' => date('Y-m-d H:i:s')]), $b]);

$q = new Questionnaires($app);
$n = $q->autoAcceptContacts();
$ra = $db->one('SELECT * FROM candidates WHERE id = ?', [$a]);
$rb = $db->one('SELECT * FROM candidates WHERE id = ?', [$b]);
$check('the new email and mobile are saved by themselves', $ra['email'] === "asha.new.$tag@candidates.test" && $ra['phone_norm'] !== $p1 && $ra['pending_contact'] === null);
$audit = $db->one("SELECT * FROM audit_log WHERE action = 'contact_change_accepted' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$a]);
$det = json_decode((string) ($audit['detail'] ?? '{}'), true) ?: [];
$check('the old email is kept in the audit trail only as a one-way code, marked automatic', ($det['old_email_code'] ?? '') === \Eshcol\Ats\Audit::code("asha.$tag@candidates.test") && !isset($det['old_email']) && !str_contains((string) $audit['detail'], "asha.$tag") && ($det['by'] ?? '') === 'automatic');
$check('one that another person already has is not saved', $rb['email'] === "bala.$tag@candidates.test");
$pb = json_decode((string) $rb['pending_contact'], true) ?: [];
$check('…it stays waiting, marked with who has it', ($pb['clash'] ?? '') === ref_candidate($other));
$check('counted: 1 saved', $n === 1);
$check('running again changes nothing and the clash still waits', $q->autoAcceptContacts() === 0 && $db->col('SELECT pending_contact FROM candidates WHERE id = ?', [$b]) !== null);

foreach ([$a, $b, $other] as $id) {
    $db->run('DELETE FROM candidates WHERE id = ?', [$id]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
