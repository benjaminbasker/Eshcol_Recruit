<?php
/**
 * "Ask them first" (30 Dec 2026): old CVs uploaded for one position are held (no position, search or automatic email
 * takes them), sorted by Claude (mocked here), asked only after approval (20 the first day, then 100), and only a yes
 * joins the position. Throwaway data, nothing leaves this computer. LOCAL ONLY. Run: php tests/interest-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoHousekeeping;
use Eshcol\Ats\Services\CandidateImporter;
use Eshcol\Ats\Services\CvRequests;
use Eshcol\Ats\Services\DatabaseSweep;
use Eshcol\Ats\Services\FunctionRouting;
use Eshcol\Ats\Services\Interest;
use Eshcol\Ats\Services\Retention;
use Eshcol\Ats\Services\RoleRouter;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$app = App::boot(cli: true);
if (!$app->isLocal()) {
    exit("Local only.\n");
}
$db = $app->db;
$ok = $bad = 0;
$check = function (string $what, bool $cond) use (&$ok, &$bad): void {
    $cond ? $ok++ : $bad++;
    echo ($cond ? '  ok   ' : '  FAIL ') . "$what\n";
};
$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$uid = (int) $db->col("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1");
$was = [];
foreach (['routing_enabled' => '1', 'category_mode' => 'on', 'talent_pools_enabled' => '1', 'auto_sort_unassigned' => '1', 'ai_read_enabled' => '0', 'suitability_mode' => 'off',
    'cvreq_daily_cap' => '175', 'cvreq_paused' => '0', 'cvreq_topup_from' => '0', 'fit_enabled' => '0'] as $k => $v) {
    $was[$k] = $app->setting($k);
    $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
}
$others = array_map('intval', array_column($db->all("SELECT id FROM cv_requests WHERE status IN ('queued','sent')"), 'id'));
if ($others) {
    $db->run("UPDATE cv_requests SET status = 'cancelled' WHERE id IN (" . implode(',', $others) . ')');
}
$maxEmail = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM email_queue');
$maxRole = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM roles');
$client = $db->insert('clients', ['name' => "ZZ Secret Client $tag"]);
$role = $db->insert('roles', ['client_id' => $client, 'title' => 'Recruiter', 'location' => 'Chennai', 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 1,
    'function_codes' => 'HRR', 'location_scope' => 'open', 'exp_min' => 1, 'exp_max' => 15, 'ctc_max_lpa' => 5]);
$made = [];
$tmp = $app->storage("uploads-tmp/zz-interest-$tag.txt");
register_shutdown_function(function () use ($app, $db, &$made, $client, $was, $tmp, $maxEmail, $maxRole, &$ok, &$bad) {
    foreach (array_unique($made) as $id) {
        (new Retention($app))->delete($id, 'manual', false);
    }
    $db->run('DELETE FROM email_queue WHERE id > ?', [$maxEmail]);
    $db->run('DELETE FROM interest_campaigns WHERE role_id IN (SELECT id FROM roles WHERE client_id = ?)', [$client]);
    $db->run('DELETE FROM roles WHERE client_id = ? OR (is_pool = 1 AND id > ?)', [$client, $maxRole]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
    foreach ($was as $k => $v) {
        $v === null ? $db->run('DELETE FROM settings WHERE k = ?', [$k]) : $db->run('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    }
    @unlink($tmp);
    echo "\n$ok passed, $bad failed\n";
    exit($bad ? 1 : 0);
});

$I = new Interest($app);
$list = $I->open($role, 'ZZ old recruiters', $uid);
$check('a second upload joins the same list', $I->open($role, null, $uid) === $list);
$cvText = fn (string $name, string $work) => "$name\n" . strtolower(explode(' ', $name)[0]) . ".$tag@candidates.test | +91 9" . random_int(100000000, 999999999) . "\nChennai\nRecruiter, 2021 to 2025\n4 years of experience. $work\n"
    . "Sourcing on Naukri and LinkedIn, screening, interviews, salary discussion, offers and joining follow up for clients across India.\nMBA HR, Anna University";
$bring = function (string $name, string $work, ?int $askList) use ($app, $tmp, $uid, $cvText, $db, &$made): int {
    file_put_contents($tmp, $cvText($name, $work));
    $imp = new CandidateImporter($app);
    $imp->older = (bool) $askList;
    $imp->askList = $askList;
    $cid = (int) $imp->import($tmp, str_replace(' ', '_', $name) . '.txt', null, $uid, 'upload', 'indeed')['candidate_id'];
    $made[] = $cid;
    $db->run("UPDATE cv_ai_reads SET status = 'done' WHERE candidate_id = ?", [$cid]);
    $db->run('UPDATE candidate_categories SET is_current = 0 WHERE candidate_id = ?', [$cid]);
    $db->insert('candidate_categories', ['candidate_id' => $cid, 'function_code' => 'HRR', 'current_city' => 'Chennai', 'source' => 'recruiter']);
    return $cid;
};
$plant = $bring('Arun Plantrecruiter', 'Hired engineers and welders for EPC and manufacturing plants.', $list);
$bank = $bring('Bina Bankrecruiter', 'Hired for banks and insurance companies.', $list);
$it = $bring('Chetan Itrecruiter', 'Hired Java developers and SAP consultants for US IT staffing.', $list);
$far = $bring('Divya Delhirecruiter', 'Hired for manufacturing in Delhi.', $list);
$keep = $bring('Elango Keeprecruiter', 'Hired engineers for construction sites.', $list);
$quiet = $bring('Farah Quietrecruiter', 'Hired plant operators.', $list);
$writes = $bring('Gopal Writesrecruiter', 'Hired sales engineers.', $list);
$free = $bring('Hari Notheldrecruiter', 'Hired engineers for a pump maker.', null);

echo "\nOn hold\n";
$held = fn (int $cid) => (int) $db->col('SELECT hold_campaign_id FROM candidates WHERE id = ?', [$cid]) === $list;
$apps = fn (int $cid) => (int) $db->col('SELECT COUNT(*) FROM applications WHERE candidate_id = ?', [$cid]);
$onRole = fn (int $cid) => (bool) $db->col('SELECT 1 FROM applications WHERE candidate_id = ? AND role_id = ?', [$cid, $role]);
$all = [$plant, $bank, $it, $far, $keep, $quiet, $writes];
$check('everyone uploaded this way is held, a usual upload is not', count(array_filter($all, $held)) === 7 && !$held($free));
foreach ($all as $c) {
    (new RoleRouter($app))->route($c, null, $uid);
    (new FunctionRouting($app))->route($c, null, $uid);
}
$found = array_map(fn ($c) => (int) $c['id'], (new FunctionRouting($app))->suggestions($db->one('SELECT * FROM roles WHERE id = ?', [$role]))['fits']);
$check('"Found in your database" shows the usual upload, and nobody held', in_array($free, $found, true) && !array_intersect($all, $found));
(new DatabaseSweep($app))->runDaily($uid, [$role]);
$check('sorting and the hourly search put nobody held on a position or in a pool', array_sum(array_map($apps, $all)) === 0);
$check('the hourly search still adds everyone else', $onRole($free));
(new AutoHousekeeping($app))->askDatabaseAdds(11);
$mails = fn (int $cid) => (int) $db->col('SELECT COUNT(*) FROM email_queue WHERE candidate_id = ? AND id > ?', [$cid, $maxEmail]);
$check('the automatic details email goes to nobody held', array_sum(array_map($mails, $all)) === 0 && $mails($free) === 1);
$check('not even a direct automatic add', !(new CandidateImporter($app))->attach($plant, $role, $uid, 'database') && !(new CandidateImporter($app))->attach($plant, $role, $uid, 'routed'));
$check('someone being considered on an open position is not held', (function () use ($I, $list, $free, $held) { $I->add($list, $free); return !$held($free); })());

echo "\nSorting\n";
$history = [];
$reply = fn (string $g, string $p, string $h) => new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
    'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 2000, 'output_tokens' => 80],
    'content' => [['type' => 'text', 'text' => json_encode(['group' => $g, 'place' => $p, 'hired_for' => $h, 'reason' => 'Because of the CV.'])]]]));
$stack = HandlerStack::create(new MockHandler([$reply('A', 'local', 'EPC, plants'), $reply('B', 'local', 'Banks'), $reply('C', 'local', 'IT'), $reply('A', 'elsewhere', 'Manufacturing'),
    $reply('A', 'unknown', 'Construction'), $reply('A', 'willing', 'Plants'), $reply('B', 'local', 'Sales'), $reply('A', 'local', 'Pumps')]));
$stack->push(Middleware::history($history));
$ai = new Interest($app, new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]));
$check('it cannot be approved while CVs are still being sorted', is_string($I->approve($list, $uid)));
$I->move($list, $bank, 'A', $uid);
$line = $ai->sortBatch(20, 30, $list);
$check("all sorted ($line)", $I->waiting($list) === 0 && count($history) === 8);
$grp = array_column($I->people($list), null, 'candidate_id');
$check('engineering first; only IT and another city left out; unknown place and willing to move stay', $grp[$plant]['send_grp'] === 'A' && $grp[$it]['send_grp'] === 'out' && $grp[$far]['send_grp'] === 'out'
    && $grp[$keep]['send_grp'] === 'A' && $grp[$quiet]['send_grp'] === 'A' && $grp[$writes]['send_grp'] === 'B');
$check('his own move stays after sorting', $grp[$bank]['send_grp'] === 'A' && $grp[$bank]['kind'] === 'B');
$sentToAi = json_encode(array_map(fn ($h) => (string) $h['request']->getBody(), $history));
$check('Claude is not given their name, email or phone, nor the client', !str_contains($sentToAi, 'Plantrecruiter') && !str_contains($sentToAi, "$tag@candidates") && !str_contains($sentToAi, 'Secret Client'));
$check('already on an open position: not asked', $grp[$free]['stop'] !== null);

echo "\nThe email\n";
$db->run("UPDATE interest_campaigns SET place = 'Vepery, Chennai', job_url = 'https://www.eshcolglobal.com/jobs/recruiter/', points = 'Our client makes industrial engineering products\nCompetitive salary, as per industry standards' WHERE id = ?", [$list]);
$db->run("UPDATE interest_campaigns SET first_day = 3, daily_cap = 5 WHERE id = ?", [$list]);
$now = strtotime(date('Y-m-d') . ' 10:00:00');
$svc = new CvRequests($app);
$svc->clock = function () use (&$now) { return $now; };
$svc->tick();
$check('nothing goes before approval', array_sum(array_map($mails, $all)) === 0);
$check('approved: 5 people, not the IT recruiter or the one in Delhi', $I->approve($list, $uid) === 5 && is_string($I->approve($list, $uid)));
$check('no moving after approval', !$I->move($list, $it, 'A', $uid));
$now = strtotime(date('Y-m-d') . ' 08:00:00');
$svc->tick();
$check('nothing before 9 am', array_sum(array_map($mails, $all)) === 0);
$now = strtotime(date('Y-m-d') . ' 10:00:00');
$svc->tick();
$svc->tick();
$check('the first day stops at its number (3 here, 20 live), first group first', array_sum(array_map($mails, $all)) === 3 && $mails($writes) === 0);
$m = $db->one('SELECT * FROM email_queue WHERE candidate_id = ? AND id > ?', [$plant, $maxEmail]);
$check('subject: ' . $m['subject'], $m['subject'] === 'Recruiter position in Vepery, Chennai: are you interested?');
$both = $m['html'] . $m['text'];
$check('names them and where they applied; three choices; the job link; LinkedIn', str_contains($m['html'], 'Dear Arun,') && str_contains($both, 'on Indeed') && str_contains($both, 'Yes, I am interested') && str_contains($both, 'Keep my CV for future jobs')
    && str_contains($both, 'Remove my details') && str_contains($both, 'jobs/recruiter/') && str_contains($both, 'linkedin.com/company'));
$check('never the client\'s name, a salary figure or a long dash', !str_contains($both, 'Secret Client') && !preg_match('/₹|\bLPA\b|lakh/i', $both) && !str_contains($m['text'], '—'));
$now += 86400;
$svc->tick();
$check('the next day the rest go', array_sum(array_map($mails, $all)) === 5 && $mails($writes) === 1 && $mails($it) === 0 && $mails($far) === 0);

echo "\nTheir answers\n";
$req = fn (int $cid) => $db->one('SELECT * FROM cv_requests WHERE candidate_id = ? AND campaign_id = ?', [$cid, $list]);
$svc->answer($req($plant), 'share');
$check('yes: off the hold, and on the position', !$held($plant) && $onRole($plant) && (int) $req($plant)['application_id'] > 0);
$svc->detailsLink($req($plant));
$check('their details form is for this position', (bool) $db->col('SELECT 1 FROM questionnaires WHERE candidate_id = ? AND role_id = ?', [$plant, $role]));
$svc->answer($req($keep), 'keep');
(new FunctionRouting($app))->route($keep, null, $uid);
(new DatabaseSweep($app))->runDaily($uid, [$role]);
$check('not now: off the hold, but never added to this position by itself', !$held($keep) && !$onRole($keep));
$svc->answer($req($bank), 'remove');
$check('remove: flagged, nothing more is sent', (bool) $db->col('SELECT removal_requested_at FROM candidates WHERE id = ?', [$bank]) && !$onRole($bank));
$db->insert('candidate_messages', ['candidate_id' => $writes, 'body' => 'Yes, please call me.', 'received_at' => date('Y-m-d H:i:s', $now + 3600)]);
$now += 3 * 86400 + 7200;
$svc->tick();
$check('one reminder after 3 days, only to those who said nothing', $mails($quiet) === 2 && $mails($writes) === 1 && $mails($plant) === 1 && $mails($keep) <= 1);
$check('someone who wrote back is left for him to answer', $req($writes)['status'] === 'answered' && $req($writes)['answer'] === null);
$now += 8 * 86400;
$svc->tick();
$check('then it stops: no answer, still held, no third email', $req($quiet)['status'] === 'no_answer' && $held($quiet) && $mails($quiet) === 2);
file_put_contents($tmp, $cvText('Farah Quietrecruiter', 'Hired plant operators and fitters. New job since 2026.') . "\nfarah again");
$db->run('UPDATE candidates SET email = ?, email_norm = ? WHERE id = ?', ["farah.$tag@candidates.test", "farah.$tag@candidates.test", $quiet]);
(new CandidateImporter($app))->import($tmp, 'Farah_new.txt', null, $uid, 'email');
$check('sending us a CV later counts as a yes', !$held($quiet) && $onRole($quiet) && $req($quiet)['answer'] === 'share');
$byHand = new CandidateImporter($app);
$byHand->byHand = true;
$check('he can add someone held by hand; that ends the hold', $byHand->attach($it, $role, $uid, 'database') && !$held($it));

$camp = fn () => $db->one('SELECT * FROM interest_campaigns WHERE id = ?', [$list]);
$check('his own pace counts on the first day and after, within 1 to 200', $I->setPace($list, 9) === 9 && (int) $camp()['first_day'] === 9 && (int) $camp()['daily_cap'] === 9
    && $I->setPace($list, 5000) === 200 && $I->setPace($list, 0) === 1);

echo "\nAn upload made without the tick\n";
$role2 = $db->insert('roles', ['client_id' => $client, 'title' => 'Recruiter', 'location' => 'Chennai', 'status' => 'open', 'score_threshold' => 0, 'accepts_routed' => 0,
    'function_codes' => 'HRR', 'location_scope' => 'open', 'exp_min' => 1, 'exp_max' => 15, 'ctc_max_lpa' => 5]);
$on2 = fn (int $cid) => (bool) $db->col('SELECT 1 FROM applications WHERE candidate_id = ? AND role_id = ?', [$cid, $role2]);
$names = ['Indu Newrecruiter', 'Jaya Beforerecruiter', 'Kavya Handrecruiter', 'Latha Mailedrecruiter', 'Mala Busyrecruiter', 'Nila Routedrecruiter'];
$who = [];
foreach ($names as $n) {
    $who[] = $bring($n, 'Hired engineers for plants.', null);
}
[$new, $before, $hand, $mailed, $busy, $routed] = $who;
$db->run('DELETE FROM applications WHERE candidate_id IN (' . implode(',', $who) . ')');
$t0 = date('Y-m-d H:i:s', time() - 60);
$batch = $db->insert('upload_batches', ['user_id' => $uid, 'role_id' => $role2, 'send_ack' => 0, 'older' => 1, 'created_at' => $t0]);
$other = $db->insert('roles', ['client_id' => $client, 'title' => 'Other job', 'status' => 'open']);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' AND is_active = 1 ORDER BY sort LIMIT 1");
$put = fn (int $cid, int $r, string $src, string $at) => $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $r, 'stage_id' => $first, 'source' => $src, 'applied_at' => $at]);
foreach ($who as $cid) {
    $a = $put($cid, $role2, 'upload', $cid === $before ? date('Y-m-d H:i:s', time() - 86400) : date('Y-m-d H:i:s'));
    if ($cid === $hand) {
        $db->insert('stage_history', ['application_id' => $a, 'to_stage_id' => $first, 'user_id' => $uid, 'by_hand' => 1]);
    }
    $db->insert('upload_items', ['batch_id' => $batch, 'filename' => 'x.txt', 'outcome' => 'new', 'candidate_id' => $cid]);
}
$put($busy, $other, 'database', $t0);
$put($routed, $other, 'routed', date('Y-m-d H:i:s'));
$db->insert('email_queue', ['kind' => 'message', 'candidate_id' => $mailed, 'to_email' => 'latha@candidates.test', 'subject' => 'x', 'status' => 'pending']);
$done = $I->fromUpload($batch, $uid);
$list2 = (int) ($done['list'] ?? 0);
$held2 = fn (int $cid) => (int) $db->col('SELECT hold_campaign_id FROM candidates WHERE id = ?', [$cid]) === $list2;
$check('the people it added come off the position and are held', $done['moved'] === 2 && !$on2($new) && $held2($new) && !$on2($routed) && $held2($routed) && $apps($routed) === 0);
$check('their CVs stay', (int) $db->col("SELECT COUNT(*) FROM cv_files WHERE candidate_id IN ($new, $routed)") === 2);
$check('already on it before, moved by hand, written to or considered elsewhere: left alone', $done['left'] === 4 && !array_filter([$before, $hand, $mailed, $busy], fn ($c) => !$on2($c) || $held2($c)));
$check('only those taken off are on the list, waiting to be sorted', count($I->people($list2)) === 2 && $I->waiting($list2) === 2);
$row = $db->one('SELECT * FROM upload_batches WHERE id = ?', [$batch]);
$check('files still coming in join the list, not the position', (int) $row['campaign_id'] === $list2 && $row['role_id'] === null);
$check('it works once', $I->fromUpload($batch, $uid) === null);
$db->run('DELETE FROM upload_batches WHERE id = ?', [$batch]);

echo "\nAddresses that fail\n";
$db->run("UPDATE email_queue SET delivery = 'hard_bounce' WHERE id IN (SELECT email_id FROM cv_requests WHERE campaign_id = ? AND candidate_id IN ($plant, $bank))", [$list]);
$check('two failures do not stop it', !$I->checkBounces($camp()));
$db->run("UPDATE email_queue SET delivery = 'hard_bounce' WHERE id IN (SELECT email_id FROM cv_requests WHERE campaign_id = ?)", [$list]);
$check('many do, and nothing more goes', $I->checkBounces($camp()) && $I->room($camp(), $now) === 0);
$I->setPaused($list, false);
$check('he can carry on after looking', $camp()['status'] === 'sending' && !$I->checkBounces($camp()));
