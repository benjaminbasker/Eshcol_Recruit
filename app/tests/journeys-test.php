<?php
/**
 * Stage 6 (10 Dec 2026): the five journeys, end to end, over real HTTP on PHP's built-in server, the way a candidate,
 * Benjamin and a client go through them. 1 A CV arrives from the website form (its answers saved, the thank-you
 * queued with the details link, one WhatsApp). 2 The candidate opens the details form, which skips what the website
 * form asked, fills the rest and sends it. 3 The automatic review decides. 4 A shortlist goes to the client, who sees
 * the candidate in the portal. 5 The candidate picks an interview time from their link. Every page must open with no
 * PHP warning. Nothing is sent: emails and WhatsApps are only queued. LOCAL ONLY: throwaway "Zz Journey" records.
 * Run: php tests/journeys-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Http;
use Eshcol\Ats\Services\Acknowledger;
use Eshcol\Ats\Services\AutoReview;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\ClientPortal;
use Eshcol\Ats\Services\Interviews;
use Eshcol\Ats\Services\Migrator;
use Eshcol\Ats\Services\Questionnaires;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\Shortlists;
use Eshcol\Ats\Services\WebFormAnswers;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
if ((new Migrator($app))->pending()) {
    exit("Apply the pending updates first.\n");
}
$db = $app->db;
$ok = 0;
$bad = 0;
$check = function (string $what, bool $cond, string $why = '') use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . $what . ($cond || $why === '' ? '' : "  [$why]") . "\n";
};
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$owner = (int) $db->col("SELECT id FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
$settingsWas = [];
foreach (['routing_enabled' => '0', 'ack_with_questions' => '1', 'auto_review_on' => '1'] as $k => $v) {
    $settingsWas[$k] = $app->setting($k);
    $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
}
$client = $db->insert('clients', ['name' => "ZZ Journey $tag", 'legal_name' => "ZZ Journey Industries $tag", 'meeting_link' => 'https://meet.example.test/zz']);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Journey Accountant ZZ$tag", 'location' => 'Chennai', 'status' => 'open', 'accepts_routed' => 0,
    'score_threshold' => 0, 'exp_min' => 1, 'exp_max' => 6, 'ctc_max_lpa' => 6, 'notice_max_days' => 60, 'jd_text' => 'Accounts executive. Tally, GST, TDS.', 'opened_at' => date('Y-m-d')]);
foreach (['Tally', 'GST'] as $i => $v) {
    $db->insert('role_criteria', ['role_id' => $role, 'kind' => 'must', 'value' => $v, 'sort' => $i]);
}
$made = [];
$server = null;
$tmp = $app->storage("uploads-tmp/zz-journey-$tag.txt");
register_shutdown_function(function () use ($app, $db, &$made, &$server, $client, $role, $settingsWas, $tmp, &$ok, &$bad) {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    foreach (array_unique(array_filter($made)) as $id) {
        (new Retention($app))->delete((int) $id, 'manual', false);
    }
    $db->run('DELETE FROM shortlist_items WHERE shortlist_id IN (SELECT id FROM shortlists WHERE role_id = ?)', [$role]);
    $db->run('DELETE FROM shortlists WHERE role_id = ?', [$role]);
    $db->run('DELETE FROM interview_slots WHERE role_id = ?', [$role]);
    $db->run('DELETE FROM client_logins WHERE contact_id IN (SELECT id FROM client_contacts WHERE client_id = ?)', [$client]);
    $db->run('DELETE FROM client_sessions WHERE contact_id IN (SELECT id FROM client_contacts WHERE client_id = ?)', [$client]);
    $db->run('DELETE FROM client_contacts WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    foreach ($settingsWas as $k => $v) {
        $v === null ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $db->run('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    }
    @unlink($tmp);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});

// --- The app on its own port ---
$port = 0;
foreach (range(8161, 8190) as $p) {
    $s = @fsockopen('127.0.0.1', $p, $e1, $e2, 0.2);
    if (!$s) {
        $port = $p;
        break;
    }
    fclose($s);
}
$root = dirname(__DIR__);
$server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=' . E_ALL, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"],
    [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); $i++) {
    usleep(100000);
}
$jar = tempnam(sys_get_temp_dir(), 'zzj');
$http = function (string $method, string $path, array $fields = [], string $cookie = '') use ($port, $jar): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => false,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar] + ($cookie !== '' ? [CURLOPT_COOKIE => $cookie] : [])
        + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
    $body = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
};
$phpError = fn (string $b) => preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>:|\b(Warning|Notice|Deprecated|Fatal error): .+ on line \d+|Uncaught /', $b, $m) ? $m[0] : '';
/** Every field of the first POST form on a page, filled the way a sensible candidate would. */
$fill = function (string $html): array {
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $x = new DOMXPath($d);
    $out = [];
    foreach ($x->query('//form[@method="post"][1]//input | //form[@method="post"][1]//select | //form[@method="post"][1]//textarea') as $el) {
        $n = $el->getAttribute('name');
        if ($n === '' || isset($out[$n])) {
            continue;
        }
        $type = strtolower($el->getAttribute('type'));
        $v = $el->getAttribute('value');
        if ($el->nodeName === 'select') {
            foreach ($x->query('.//option', $el) as $o) {
                if (($o->getAttribute('value') ?: $o->textContent) !== '' && !$o->hasAttribute('disabled')) {
                    $v = $o->getAttribute('value') ?: trim($o->textContent);
                    break;
                }
            }
        } elseif ($type === 'radio') {
            $v = $x->query('//form[@method="post"][1]//input[@name="' . $n . '"][@value="Yes"]')->length ? 'Yes' : $v;
        } elseif ($type === 'checkbox') {
            $v = $v !== '' ? $v : '1';
        } elseif ($type !== 'hidden' && trim($v) === '' && ($el->hasAttribute('required') || $el->getAttribute('aria-required') === 'true')) {
            $v = match (true) {
                $n === 'experience' => '3',
                str_starts_with($n, 'ctc_') => '4',
                $n === 'qualifications' => 'B.Com (2020)',
                $n === 'location' => 'Chennai',
                $n === 'locality' => 'Tambaram',
                $n === 'pin' => '600045',
                default => 'Zz answer',
            };
        }
        $out[$n] = $v;
    }
    return $out;
};

echo "1. A CV arrives from the website form\n";
$email = "zz.journey.$tag@candidates.test";
file_put_contents($tmp, "Zz Journey Kavya\n$email | +91 98765 3" . random_int(1000, 9999) . "\nChennai\nAccounts Executive, 3 years. Tally ERP 9, GST returns, TDS, bank reconciliation. B.Com 2020.");
$r = (new CandidateImporter($app))->import($tmp, 'Zz_Journey_Kavya.txt', $role, $owner, 'email', 'website');
$cand = (int) ($r['candidate_id'] ?? 0);
$made[] = $cand;
$check('the CV is read and the person is on the position', $cand > 0 && (bool) $db->col('SELECT 1 FROM applications WHERE candidate_id = ? AND role_id = ?', [$cand, $role]), $r['message'] ?? '');
$saved = (new WebFormAnswers($app))->apply($cand, $role, WebFormAnswers::parse("Current CTC: ₹3,60,000 a year\nLowest they would accept: ₹4,20,000 a year\nTime required to join: 30 days\nCan work at the job location: Yes\nLives in: Tambaram, Chennai\n"));
$check('the website form\'s answers are on their record', in_array('ctc_min_lpa', $saved, true) && in_array('can_work', $saved, true));
(new Acknowledger($app))->acknowledge($cand, $role, $owner);
$ack = $db->one("SELECT * FROM email_queue WHERE candidate_id = ? ORDER BY id DESC LIMIT 1", [$cand]);
$check('the thank-you is queued, with their details link', $ack && preg_match('#/q/([A-Za-z0-9_-]+)#', (string) $ack['html'], $tm) === 1);
$token = $tm[1] ?? '';
$check('one WhatsApp at most', (int) $db->col("SELECT COUNT(*) FROM whatsapp_queue WHERE candidate_id = ? AND template LIKE 'questions_request%'", [$cand]) <= 1);

echo "\n2. The candidate fills in the details form\n";
[$code, $page] = $http('GET', "/q/$token");
$check('the form opens', $code === 200 && $phpError($page) === '' && str_contains($page, '<form'), "status $code " . $phpError($page));
$check('…without the questions the website form asked (salary, notice, can you work there)', !preg_match('/name="(ctc_min|ctc_current|notice|relocate)"/', $page));
$answers = $fill($page);
[$code, $done] = $http('POST', "/q/$token", $answers);
$check('sent: "Thank you"', $code === 200 && str_contains($done, 'Thank you') && $phpError($done) === '', $code !== 200 ? "status $code" : (strip_tags(substr($done, (int) strpos($done, 'class="pub-err'), 300)) ?: $phpError($done)));
$check('…and kept as answered', $db->col('SELECT status FROM questionnaires WHERE candidate_id = ? AND parent_id IS NULL ORDER BY id DESC LIMIT 1', [$cand]) === 'answered');

echo "\n3. The automatic review decides\n";
$app_ = (int) $db->col('SELECT id FROM applications WHERE candidate_id = ? AND role_id = ?', [$cand, $role]);
$before = (string) $db->col('SELECT s.name FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.id = ?', [$app_]);
// Claude's reading of the CV against the position, as the scheduled job would have recorded it (no AI call here).
$db->run("INSERT INTO suitability_checks (application_id, candidate_id, role_id, status, verdict, reason) VALUES (?, ?, ?, 'done', 'yes', 'Accounts work, as the position.')
    ON DUPLICATE KEY UPDATE status = 'done', verdict = 'yes'", [$app_, $cand, $role]);
(new AutoReview($app))->run();
$after = $db->one('SELECT s.name, s.kind FROM applications a JOIN stages s ON s.id = a.stage_id WHERE a.id = ?', [$app_]);
$check('a fitting, affordable candidate is approved by itself (on to Under review)', ($after['name'] ?? '') === 'Under Eshcol review', "was $before, now " . ($after['name'] ?? '?'));

echo "\n4. A shortlist goes to the client, who sees the candidate\n";
$P = new ClientPortal($app);
$contact = $P->addContact($client, 'Zz Journey Client', "zz.client.$tag@client.test", 'HR', null);
$S = new Shortlists($app);
$sid = $S->create($role, [[$app_, '']], 'Zz Journey Client', "zz.client.$tag@client.test", '', '', false, $owner, 'profiles');
$err = $S->send((int) $sid, $owner);
$check('the shortlist is sent', $err === null, (string) $err);
$sess = $P->previewSession((int) $contact, $owner);
$cookie = Http::cookieName($app, 'eshcol_cp_') . '=' . $sess;
[$code, $portal] = $http('GET', "/portal/roles/$role", [], $cookie);
$check('the portal page opens and shows the candidate', $code === 200 && $phpError($portal) === '' && str_contains($portal, 'Kavya'), "status $code " . $phpError($portal));
[$code, $home] = $http('GET', '/portal', [], $cookie);
$check('their positions list says, in one line, that one candidate is waiting for them', $code === 200 && str_contains($home, '1 candidate is waiting for your decision.') && $phpError($home) === '', "status $code " . $phpError($home));

echo "\n5. The candidate picks an interview time\n";
$I = new Interviews($app);
$when = date('Y-m-d 11:00:00', strtotime('+3 weekdays'));
$I->addSlots($role, 1, 'virtual', [$when], 30, 'manual');
[$sent, $msg] = $I->invite($app_, 1, $owner);
$check('the invitation goes', $sent, $msg);
$iv = $db->one("SELECT * FROM interviews WHERE application_id = ? AND status = 'choosing' ORDER BY id DESC LIMIT 1", [$app_]);
$path = $iv ? parse_url($I->link((int) $iv['id']), PHP_URL_PATH) : '';
[$code, $choose] = $http('GET', $path);
$check('their link shows the time', $code === 200 && $phpError($choose) === '' && str_contains($choose, date('j F', strtotime($when))), "status $code " . $phpError($choose));
preg_match('/name="_csrf" value="([^"]+)"/', $choose, $cm);
$pick = ['_csrf' => $cm[1] ?? ''];
$pick['slot'] = (string) $db->col('SELECT id FROM interview_slots WHERE role_id = ? AND starts_at = ?', [$role, $when]);
[$code, $booked] = $http('POST', $path, $pick);
$check('picked: the interview is booked', $code === 200 && $phpError($booked) === '' && $db->col('SELECT status FROM interviews WHERE id = ?', [$iv['id'] ?? 0]) !== 'choosing',
    "status $code, interview " . $db->col('SELECT status FROM interviews WHERE id = ?', [$iv['id'] ?? 0]));

echo "\n6. After the interview, the client scores it in the portal (plan 9.3)\n";
$db->run('UPDATE interviews SET starts_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$iv['id'] ?? 0]);
// A real sign-in with a code, as the client does (a preview session never saves anything).
[, $signin] = $http('GET', '/portal');
preg_match('/name="_csrf" value="([^"]+)"/', $signin, $cm);
$db->run("UPDATE client_contacts SET portal_access = 1 WHERE id = ?", [$contact]);
$db->run("UPDATE client_logins SET used_at = NOW() WHERE contact_id = ? AND used_at IS NULL", [$contact]);
$db->insert('client_logins', ['contact_id' => $contact, 'token_hash' => hash('sha256', "portal-code:$contact:246810"), 'purpose' => 'code', 'ip' => '127.0.0.1', 'expires_at' => date('Y-m-d H:i:s', time() + 600)]);
[$code] = $http('POST', '/portal/code', ['_csrf' => $cm[1] ?? '', 'email' => "zz.client.$tag@client.test", 'code' => '246810']);
$check('the client signs in with the emailed code', in_array($code, [200, 302, 303], true) && (bool) $db->col('SELECT 1 FROM client_sessions WHERE contact_id = ? AND preview_by IS NULL', [$contact]), "status $code");
[$code, $portal] = $http('GET', "/portal/roles/$role");
$crit = (new \Eshcol\Ats\Services\Scorecards($app))->criteria($role);
$check('the portal asks for their interview scores', $code === 200 && str_contains($portal, 'Your interview scores') && $phpError($portal) === '', "status $code " . $phpError($portal));
preg_match('/name="_csrf" value="([^"]+)"/', $portal, $cm);
$fields = ['_csrf' => $cm[1] ?? ''];
foreach ($crit as $k => $cr) {
    $fields['iscore[' . (int) $iv['id'] . '][' . (int) $cr['id'] . ']'] = (string) (5 - $k % 3);
}
[$code, $after] = $http('POST', "/portal/roles/$role", $fields);
$sum = (new \Eshcol\Ats\Services\Scorecards($app))->summary((int) $iv['id']);
$check('their scores are saved and show beside yours', in_array($code, [200, 302, 303], true) && $sum['client'] !== null && $sum['rows'][0]['client'] === 5.0, "status $code " . json_encode($sum));
@unlink($jar);
