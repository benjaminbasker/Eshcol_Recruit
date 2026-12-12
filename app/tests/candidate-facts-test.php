<?php
/**
 * Facts for candidates (12 Dec 2026, Stage 1 of the WhatsApp answers plan): position and client facts, filled from the
 * job description with an Undo; the client named only from Shortlisted on; the checks before an answer is sent.
 * Claude is a stand-in here. LOCAL ONLY: throwaway "Zz Facts" records. Run: php tests/candidate-facts-test.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Eshcol\Ats\App;
use Eshcol\Ats\Services\AutoAnswers as A;
use Eshcol\Ats\Services\AutoChanges;
use Eshcol\Ats\Services\CandidateFacts as F;
use Eshcol\Ats\Services\Retention;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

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
$mock = function (array $replies, ?array &$history = null) {
    $responses = array_map(fn (array $r) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1500, 'output_tokens' => 300],
        'content' => [['type' => 'text', 'text' => json_encode($r)]],
    ])), $replies);
    $stack = HandlerStack::create(new MockHandler($responses));
    $history = [];
    $stack->push(Middleware::history($history));
    return new Anthropic\Client(apiKey: 'sk-ant-test-not-a-real-key-000000000000', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack]), 'maxRetries' => 0]);
};

echo "Pure parts\n";
$names = F::clientNames(['name' => 'AdvantEdge', 'legal_name' => 'AdvantEdge Consulting Private Limited', 'website' => 'https://www.advantedge-hr.com/about']);
$check('client names: name, legal name, legal name without "Pvt Ltd", website', in_array('AdvantEdge', $names, true) && in_array('AdvantEdge Consulting Private Limited', $names, true)
    && in_array('advantedge-hr.com', $names, true), implode(' / ', $names));
$check('…longest first', mb_strlen($names[0]) >= mb_strlen(end($names)));
$s = F::scrub('Join AdvantEdge Consulting Private Limited (advantedge-hr.com). ADVANTEDGE is hybrid.', $names);
$check('scrub takes every form of the name out, any case', !F::names($s, $names) && str_contains($s, F::HIDDEN_NAME), $s);
$check('…but not part of another word', F::scrub('the advantedgeous plan', ['AdvantEdge']) === 'the advantedgeous plan');
$r = F::recruitLines(['work_mode' => 'hybrid', 'location' => 'Guindy, Chennai', 'work_start' => '09:30:00', 'work_end' => '18:30:00']);
$check('Recruit\'s own details as lines: hybrid, place, hours', str_contains($r['work_pattern'], 'Hybrid') && str_contains($r['location'], 'Guindy') && $r['hours'] === 'Working hours: 9:30 am to 6:30 pm.');
$p = F::parse(json_encode(['facts' => [
    ['key' => 'work_pattern', 'text' => "Hybrid \u{2014} 3 days office, 2 days home."], ['key' => 'other', 'text' => 'Our fee is 8.33% of CTC.'],
    ['key' => 'nonsense', 'text' => 'x'], ['key' => 'salary_advertised', 'text' => 'Rs 18,000 to Rs 22,000 a month.'], ['key' => 'shift', 'text' => '  '],
]]));
$check('parse: keeps good facts, drops a fee line, an unknown kind and an empty one', count($p) === 2 && $p[0]['key'] === 'work_pattern' && $p[1]['key'] === 'salary_advertised', json_encode($p));
$check('…no em dash', !str_contains($p[0]['text'], "\u{2014}"));
$check('numbers: "21,500" is 21500', A::numbers('Rs 21,500 and 3 days, 9:30') === ['21500', '3', '9', '30']);
$facts = "Hybrid: 3 days from the office and 2 from home.\nSalary: Rs 21,500 a month.";
$check('check: an answer from the facts goes', A::check('It is hybrid: 3 days in the office, 2 from home.', ['Hybrid: 3 days'], $facts, ['AdvantEdge']) === null);
$check('check: no fact named, stopped', A::check('It is hybrid.', [], $facts, []) === 'named no fact');
$check('check: a number not in the facts, stopped', A::check('The salary is Rs 25,000.', ['Salary'], $facts, []) === 'number not in the facts');
$check('check: the client named before shortlist, stopped', A::check('It is AdvantEdge, hybrid.', ['Hybrid'], $facts, ['AdvantEdge']) === 'client name');
$check('check: too long for WhatsApp, stopped', A::check(str_repeat('hybrid ', 120), ['Hybrid'], $facts, []) === 'too long');

$tag = strtr(bin2hex(random_bytes(3)), '0123456789', 'ghijklmnop');
$clientName = "Zzfacts$tag";
$client = $db->insert('clients', ['name' => $clientName, 'legal_name' => "$clientName Consulting Private Limited", 'website' => "https://www.$clientName.com", 'work_start' => '09:30:00', 'work_end' => '18:30:00']);
$role = $db->insert('roles', ['client_id' => $client, 'title' => "Zz Facts Analyst at $clientName", 'location' => 'Guindy, Chennai', 'work_mode' => 'hybrid', 'status' => 'open',
    'jd_text' => "$clientName is hiring an Analyst. Hybrid model: 3 days from office, 2 days from home. CTC Rs 3 to 4 LPA. Our fee to the client is 8.33%."]);
$first = (int) $db->col("SELECT id FROM stages WHERE kind = 'active' ORDER BY sort LIMIT 1");
$short = (int) $db->col("SELECT id FROM stages WHERE code = 'shortlisted'");
$ids = [];
$maxChange = (int) $db->col('SELECT COALESCE(MAX(id), 0) FROM auto_changes');
try {
    echo "\nFilled from the job description\n";
    $check('a new position with a description is due', in_array($role, array_map('intval', array_column((new F($app))->due(500), 'id')), true));
    $n = (new F($app, $mock([['facts' => [
        ['key' => 'work_pattern', 'text' => "Hybrid model at $clientName: 3 days from office, 2 days from home."],
        ['key' => 'salary_advertised', 'text' => 'CTC Rs 3 to 4 LPA.'],
        ['key' => 'other', 'text' => 'Fee to the client is 8.33%.'],
    ]]], $hist)))->fill($role);
    $rows = (new F($app))->list('role', $role);
    $check('2 facts saved (the fee line never)', $n === 2 && count($rows) === 2, (string) $n);
    $check('…stored without the client\'s name', !str_contains($rows[0]['body'] . $rows[1]['body'], $clientName) && str_contains($rows[0]['body'], '3 days from office'), $rows[0]['body']);
    $check('…marked as from the job description', $rows[0]['source'] === 'jd');
    $req = (string) ($hist[0]['request'] ?? null)?->getBody();
    $check('Claude was told: never the employer\'s name, never a fee or budget', str_contains($req, 'Do not name the employer') && str_contains($req, 'Never a client budget, fee'));
    $check('not due again while the description is unchanged', !in_array($role, array_map('intval', array_column((new F($app))->due(500), 'id')), true));
    $ch = $db->one("SELECT * FROM auto_changes WHERE kind = 'facts' AND role_id = ? AND id > ? ORDER BY id DESC LIMIT 1", [$role, $maxChange]);
    $check('listed on Changed by Recruit, with an Undo', $ch && str_contains($ch['summary'], '2 fact(s)'));
    $msg = (new AutoChanges($app))->undo((int) $ch['id'], 1);
    $check('Undo takes them out', str_contains($msg, '2 fact(s) taken out') && count((new F($app))->list('role', $role)) === 0, $msg);

    echo "\nYour facts win\n";
    $typed = (new F($app))->add('role', $role, 'work_pattern', 'Hybrid: Monday, Tuesday and Wednesday in the office; Thursday and Friday from home.', 1);
    (new F($app, $mock([['facts' => [['key' => 'work_pattern', 'text' => 'Hybrid, 3 days office.'], ['key' => 'transport', 'text' => 'No cab facility.']]]])))->fill($role, true);
    $keys = array_column((new F($app))->list('role', $role), 'body', 'fact_key');
    $check('a fact you typed is kept; the description\'s other facts are added', str_contains($keys['work_pattern'] ?? '', 'Monday') && isset($keys['transport'])
        && count((new F($app))->list('role', $role)) === 2);
    (new F($app))->add('client', $client, 'transport', 'Cab for night shifts only.', 1);
    (new F($app))->add('client', $client, 'dress', 'Business casual; formals on Mondays.', 1);
    $all = (new F($app))->forRole($role);
    $by = [];
    foreach ($all as $f) {
        $by[$f['key']][] = $f['from'];
    }
    $check('the position\'s own transport fact beats the client\'s', ($by['transport'] ?? []) === ['position']);
    $check('the client\'s dress fact is inherited', ($by['dress'] ?? []) === ['client']);
    $check('Recruit fills place and hours; work pattern already given', ($by['location'] ?? []) === ['recruit'] && ($by['hours'] ?? []) === ['recruit'] && ($by['work_pattern'] ?? []) === ['position']);

    echo "\nClient named only from Shortlisted on\n";
    $cid = $db->insert('candidates', ['full_name' => 'Zz Facts Ravi', 'first_name' => 'Ravi', 'email' => "zz.facts.$tag@example.test", 'phone' => ($ph = '9' . random_int(100000000, 999999999)), 'phone_norm' => $ph]);
    $ids[] = $cid;
    $appId = $db->insert('applications', ['candidate_id' => $cid, 'role_id' => $role, 'stage_id' => $first]);
    $cand = $db->one('SELECT * FROM candidates WHERE id = ?', [$cid]);
    $f1 = (new A($app))->facts($cand);
    $check('before shortlist: the name is nowhere (title, description, facts)', !str_contains(strtolower($f1), strtolower($clientName)), $f1);
    $check('…the facts are there', str_contains($f1, 'Monday, Tuesday and Wednesday') && str_contains($f1, 'Business casual') && str_contains($f1, '9:30 am to 6:30 pm'));
    $check('…and Claude knows to say the name comes at shortlist', str_contains($f1, 'once their profile is shortlisted'));
    $db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$short, $appId]);
    $f2 = (new A($app))->facts($cand);
    $check('Shortlisted: the employer may be named', str_contains($f2, "Employer (may be named to them): $clientName"));

    echo "\nChecks before sending\n";
    $db->run('UPDATE applications SET stage_id = ? WHERE id = ?', [$first, $appId]);
    $m = function (string $body) use ($db, $cid): array {
        $id = $db->insert('candidate_messages', ['candidate_id' => $cid, 'direction' => 'in', 'source' => 'email', 'subject' => 'Q', 'body' => $body, 'received_at' => date('Y-m-d H:i:s', time() - 900)]);
        return $db->one('SELECT * FROM candidate_messages WHERE id = ?', [$id]);
    };
    $q1 = $m('Which company is this?');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'company', 'reply' => "Dear Ravi, it is $clientName.", 'facts_used' => ['Employer'], 'missing_fact' => '', 'why' => 'x']])))->handle($q1);
    $row = $db->one('SELECT * FROM auto_answers WHERE message_id = ?', [$q1['id']]);
    $check('an answer naming the client before shortlist is not sent', $out === 'for_you' && $row['stopped_by'] === 'client name'
        && !$db->col("SELECT 1 FROM candidate_messages WHERE candidate_id = ? AND direction = 'out'", [$cid]));
    $q2 = $m('What is the salary?');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'salary', 'reply' => 'Dear Ravi, the salary is Rs 30,000 a month.', 'facts_used' => ['CTC'], 'missing_fact' => '', 'why' => 'x']])))->handle($q2);
    $check('an invented figure is not sent', $out === 'for_you' && $db->col('SELECT stopped_by FROM auto_answers WHERE message_id = ?', [$q2['id']]) === 'number not in the facts');
    $q3 = $m('Is there a night shift?');
    (new A($app, $mock([['action' => 'for_you', 'topic' => 'timings', 'reply' => '', 'facts_used' => [], 'missing_fact' => 'night shift or not', 'why' => 'not in facts']])))->handle($q3);
    $gap = $db->one('SELECT * FROM answer_gaps WHERE role_id = ? AND resolved_at IS NULL', [$role]);
    $check('a question the facts could not answer is kept on the position', $gap && $gap['missing'] === 'night shift or not' && (int) $gap['times'] === 1);
    $q4 = $m('Office or WFH?');
    $out = (new A($app, $mock([['action' => 'answer', 'topic' => 'work_pattern', 'reply' => 'Dear Ravi, it is hybrid: Monday, Tuesday and Wednesday in the office, Thursday and Friday from home.',
        'facts_used' => ['Hybrid: Monday, Tuesday and Wednesday in the office'], 'missing_fact' => '', 'why' => 'position fact']])))->handle($q4);
    $check('the AdvantEdge example: "office or WFH?" answered from the position fact', $out === 'answered'
        && str_contains((string) $db->col('SELECT facts_used FROM auto_answers WHERE message_id = ?', [$q4['id']]), 'Monday'));

    echo "\nDaily ceiling\n";
    $check('150 a day unless changed', A::DAILY_MAX === 150 && $app->setting('auto_answers_daily_max') === '150');
} finally {
    foreach ($ids as $id) {
        (new Retention($app))->delete($id, 'manual', false);
        $db->run('DELETE FROM audit_log WHERE entity_type = ? AND entity_id = ?', ['candidate', $id]);
    }
    $db->run('DELETE FROM answer_gaps WHERE role_id = ?', [$role]);
    $db->run("DELETE FROM fact_items WHERE (scope = 'role' AND scope_id = ?) OR (scope = 'client' AND scope_id = ?)", [$role, $client]);
    $db->run('DELETE FROM auto_changes WHERE id > ? AND role_id = ?', [$maxChange, $role]);
    $db->run('DELETE FROM email_queue WHERE to_email LIKE ?', ["zz.facts.$tag%"]);
    $db->run('DELETE FROM roles WHERE client_id = ?', [$client]);
    $db->run('DELETE FROM clients WHERE id = ?', [$client]);
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
