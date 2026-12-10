<?php
/**
 * CVs sent on WhatsApp (7 Dec 2026): WABridge's webhook shape (Meta's document + WABridge's media_link), who sent
 * it (the candidate, or someone forwarding), photos skipped, only WABridge links fetched, older files left alone.
 * LOCAL ONLY: throwaway "Zz" candidates, deleted at the end. Run: php tests/wa-cv-intake-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Retention;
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
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop'); // letters only: a tag of mostly digits could be read as part of a number, not the name
$was = ['wa_cv_since' => $db->col("SELECT v FROM settings WHERE k = 'wa_cv_since'")];
$start = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM whatsapp_inbox');
$made = [];
register_shutdown_function(function () use ($app, $db, &$made, $was, $start, &$ok, &$bad) {
    foreach (array_unique(array_filter($made)) as $id) {
        (new Retention($app))->delete((int) $id, 'manual', false);
    }
    $db->run('DELETE FROM whatsapp_inbox WHERE id > ?', [$start]);
    foreach ($was as $k => $v) {
        $v === null ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $db->run('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    }
    echo "\n$ok passed, $bad failed\n";
});

$phone = fn () => '9' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
// What WABridge posted for Benjamin's test PDF on 7 Dec 2026, with made-up numbers.
$hook = function (string $from, string $file, string $mime = 'application/pdf', bool $fwd = false, string $link = 'https://web.wabridge.com/api/uploads/responses/123.pdf') use ($tag) {
    static $n = 0;
    $n++;
    $m = ['from' => '91' . $from, 'id' => "wamid.zz$tag$n", 'timestamp' => (string) time(), 'type' => 'document',
        'document' => ['filename' => $file, 'mime_type' => $mime, 'sha256' => 'x', 'id' => '1126958383507481', 'url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']];
    if ($fwd) {
        $m['context'] = ['forwarded' => true];
    }
    return json_encode(['id' => '919791783338556', 'changes' => [['value' => ['messaging_product' => 'whatsapp',
        'metadata' => ['display_phone_number' => '918122812340', 'phone_number_id' => '1'], 'contacts' => [['profile' => ['name' => 'Zz'], 'wa_id' => '91' . $from]],
        'messages' => [$m]], 'field' => 'messages']], 'media_link' => $link]);
};
$cv = fn (string $name, ?string $ph, ?string $email = null) => "$name\n" . ($email ? "$email | " : '') . ($ph ? "+91 $ph" : '') . "\nTiruvallur, Tamil Nadu\n\nB.E. Mechanical Engineering, 2025\n"
    . "Internship: assembly and testing of hydraulic pumps, quality inspection, 5S.\nSkills: assembly, quality checks, AutoCAD.\n";
$files = [];
WaCvIntake::$fetch = function (string $url) use (&$files) {
    return [array_shift($files), null];
};
$I = new WaInbox($app);
$W = new WaCvIntake($app);

echo "Reading WABridge's message\n";
$d = WaCvIntake::document($hook('9000000001', 'Padhu_Resume_1.pdf', 'application/pdf', true));
$check('the file name, type and WABridge\'s own link are read', $d && $d['filename'] === 'Padhu_Resume_1.pdf' && $d['mime'] === 'application/pdf' && str_contains($d['link'], 'web.wabridge.com'));
$check('a forwarded file is known as forwarded', $d && $d['forwarded'] === true);
$check('no WABridge link: nothing to fetch', WaCvIntake::document(json_encode(['changes' => [['value' => ['messages' => [['type' => 'document', 'document' => ['filename' => 'a.pdf']]]]]]])) === null);
$check('only https links on web.wabridge.com are fetched', WaCvIntake::linkOk('https://web.wabridge.com/api/uploads/responses/1.pdf')
    && !WaCvIntake::linkOk('http://web.wabridge.com/a.pdf') && !WaCvIntake::linkOk('https://lookaside.fbsbx.com/x') && !WaCvIntake::linkOk('https://web.wabridge.com.evil.test/a.pdf')
    && !WaCvIntake::linkOk('https://web.wabridge.com:8443/a.pdf'));
$check('a file name loses any folders', WaCvIntake::safeName('../../etc/My CV.pdf') === 'My CV.pdf');

echo "Only files that arrive once this is live\n";
$db->run("DELETE FROM settings WHERE k = 'wa_cv_since'");
$I->record($hook('9000000002', 'Old_CV.txt', 'text/plain'));
$oldId = (int) $db->col('SELECT MAX(id) FROM whatsapp_inbox');
$check('the inbox shows the file name', $db->col('SELECT body FROM whatsapp_inbox WHERE id = ?', [$oldId]) === 'Old_CV.txt');
$check('a file from before this was switched on is left alone', !$W->waiting());

echo "The candidate sends their own CV (no email in it)\n";
$p1 = $phone();
$files[] = $cv("Zzwa Selvan $tag", $p1);
$I->record($hook($p1, "Selvan_$tag.txt", 'text/plain'));
$check('it is waiting to be taken in', $W->waiting());
$out = $W->run(10);
$row = $db->one('SELECT * FROM whatsapp_inbox WHERE id > ? ORDER BY id DESC LIMIT 1', [$oldId]);
$cid = (int) ($row['candidate_id'] ?? 0);
$made[] = $cid;
$c = $cid ? $db->one('SELECT * FROM candidates WHERE id = ?', [$cid]) : null;
$check('taken in as a new candidate', $row && $row['handled'] === 'cv_new' && $c && str_contains((string) $c['full_name'], 'Selvan') && str_contains($out, '1 taken in'));
$check('the source is WhatsApp', $c && $c['channel'] === 'whatsapp' && $c['source'] === 'whatsapp');
$check('their chat shows the CV came', (bool) $db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND source = 'whatsapp' AND body LIKE 'Sent their CV on WhatsApp:%'", [$cid]));
$check('no email: thanked on WhatsApp instead (here sending is off, so it says why)', (bool) $db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE 'Sent their CV on WhatsApp;%'", [$cid]));
$check('the older file is still untouched', $db->col('SELECT handled FROM whatsapp_inbox WHERE id = ?', [$oldId]) === null);

echo "A CV with no phone number takes the sender's\n";
$p2 = $phone();
$files[] = $cv("Zzwa Nophone $tag", null, "zz.nophone.$tag@candidates.test");
$I->record($hook($p2, "Nophone_$tag.pdf.txt", 'text/plain'));
$W->run(10);
$cid2 = (int) $db->col('SELECT candidate_id FROM whatsapp_inbox WHERE id > ? ORDER BY id DESC LIMIT 1', [$oldId]);
$made[] = $cid2;
$check('the sender\'s number becomes theirs', $cid2 && $db->col('SELECT phone_norm FROM candidates WHERE id = ?', [$cid2]) === $p2);
$check('with an email, the usual thank-you is queued', (bool) $db->col('SELECT 1 FROM acknowledgements WHERE candidate_id = ?', [$cid2]));

echo "Someone forwards another person's CV\n";
$p3 = $phone();
$fwdFrom = $phone();
$files[] = $cv("Zzwa Friend $tag", $p3, "zz.friend.$tag@candidates.test");
$I->record($hook($fwdFrom, "Friend_$tag.txt", 'text/plain', true));
$W->run(10);
$r3 = $db->one('SELECT * FROM whatsapp_inbox WHERE id > ? ORDER BY id DESC LIMIT 1', [$oldId]);
$cid3 = (int) $r3['candidate_id'];
$made[] = $cid3;
$check('added, marked as forwarded', $r3['handled'] === 'cv_new_fwd' && $cid3 > 0);
$check('the forwarder\'s number is not given to the candidate', $db->col('SELECT phone_norm FROM candidates WHERE id = ?', [$cid3]) === $p3);
$check('the forwarder is not thanked', !$db->col('SELECT 1 FROM acknowledgements WHERE candidate_id = ?', [$cid3]));

echo "A forwarded CV with no phone stays without one\n";
$p4 = $phone();
$files[] = $cv("Zzwa Fwdnophone $tag", null, "zz.fwdnophone.$tag@candidates.test");
$I->record($hook($p4, "Fwdnophone_$tag.txt", 'text/plain', true));
$W->run(10);
$cid4 = (int) $db->col('SELECT candidate_id FROM whatsapp_inbox WHERE id > ? ORDER BY id DESC LIMIT 1', [$oldId]);
$made[] = $cid4;
$check('the sender\'s number is not taken', $cid4 && !$db->col('SELECT phone_norm FROM candidates WHERE id = ?', [$cid4]));

echo "Photos and wrong links\n";
$I->record($hook($phone(), 'photo.jpg', 'image/jpeg'));
$I->record($hook($phone(), "Other_$tag.pdf", 'application/pdf', false, 'https://example.test/cv.pdf'));
$before = count($files);
$W->run(10);
$last = $db->all('SELECT handled FROM whatsapp_inbox WHERE id > ? ORDER BY id DESC LIMIT 2', [$oldId]);
$check('a photo is skipped and listed', ($last[1]['handled'] ?? '') === 'cv_skipped_type');
$check('a link that is not WABridge\'s is never fetched', ($last[0]['handled'] ?? '') === 'cv_failed_link' && count($files) === $before);
$check('each outcome has plain words for Settings', str_contains(WaCvIntake::outcome('cv_skipped_type'), 'photo') && str_contains(WaCvIntake::outcome('cv_new_fwd'), 'Forwarded')
    && str_contains(WaCvIntake::outcome(null), 'Waiting'));
$check('the list for Settings shows them', count($W->recent()) >= 6);
$check('nothing is left waiting', !$W->waiting());

echo "The files from before, taken in once without messages\n";
$was['wa_cv_backfill'] = $db->col("SELECT v FROM settings WHERE k = 'wa_cv_backfill'");
$db->run("DELETE FROM settings WHERE k = 'wa_cv_backfill'");
$oldRow = array_values(array_filter($W->recent(), fn ($r) => (int) $r['id'] === $oldId))[0] ?? null;
$check('before: the card says it came before and will be taken in once', $oldRow && $oldRow['old'] && str_contains(WaCvIntake::outcome($oldRow['handled'], $oldRow['old']), 'Came before 7 Dec'));
$db->run('UPDATE whatsapp_inbox SET body = NULL WHERE id = ?', [$oldId]); // as the files from before 7 Dec were kept
$oldRow = array_values(array_filter($W->recent(), fn ($r) => (int) $r['id'] === $oldId))[0] ?? null;
$check('its file name is read from what WABridge sent', $oldRow && $oldRow['body'] === 'Old_CV.txt');
$p5 = $phone();
$db->run('UPDATE whatsapp_inbox SET from_number = ? WHERE id = ?', [$p5, $oldId]);
$files[] = $cv("Zzwa Oldfile $tag", $p5);
$out = $W->backfill(50);
$r5 = $db->one('SELECT * FROM whatsapp_inbox WHERE id = ?', [$oldId]);
$cid5 = (int) $r5['candidate_id'];
$made[] = $cid5;
$check('taken in, marked as from before', $r5['handled'] === 'cv_new_old' && $cid5 > 0 && str_contains($out, '1 taken in'));
$check('nobody is messaged: no thank-you of any kind', !$db->col('SELECT 1 FROM acknowledgements WHERE candidate_id = ?', [$cid5])
    && !$db->col("SELECT 1 FROM notes WHERE entity_type = 'candidate' AND entity_id = ? AND body LIKE '%thank%'", [$cid5]));
$check('the card says so', str_contains(WaCvIntake::outcome('cv_new_old'), 'nobody messaged') && str_contains(WaCvIntake::outcome('cv_updated_fwd_old'), 'Forwarded'));
$check('it runs once', $db->col("SELECT v FROM settings WHERE k = 'wa_cv_backfill'") === 'done');
$check('later files are not touched by it', $db->col("SELECT COUNT(*) FROM whatsapp_inbox WHERE id > ? AND handled LIKE '%_old'", [$oldId]) == 0);
