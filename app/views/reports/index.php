<?php
/** @var string $period @var string $from @var string $to @var array $funnel @var array $sources @var array $fill @var array $claude @var array $claudeRoles @var array $aiCalls @var array $evidence @var array $ckFeedback @var array $autoReview */
$inr = fn ($usd) => '₹' . number_format((float) $usd * INR_PER_USD, 0, '.', ',');
$top = max(1, (int) ($funnel[0]['n'] ?? 0));
?>
<div class="page-head">
  <div><p class="eyebrow">Only you see this page</p><h1>Reports</h1>
    <p class="muted"><?= $period === 'all' ? 'All time' : e(nice_date($from)) . ' to ' . e(nice_date($to)) ?>. Numbers come from what the app already records; positions here are your client positions (talent pools are left out).</p></div>
</div>
<p class="actions small" style="margin:-4px 0 16px">
  <?php foreach (\Eshcol\Ats\Services\Reports::PERIODS as $k => $label): ?>
    <a href="/reports?period=<?= $k ?>" class="<?= $period === $k ? 'btn small' : 'btn ghost small' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</p>

<p class="small" style="margin:-8px 0 16px">Fees, invoices and money received are on <a href="/placements">Placements</a>.</p>

<h2><?= icon('list') ?> How far applications got</h2>
<div class="card">
  <?php if (!$funnel || !$funnel[0]['n']): ?><p class="muted" style="margin:0">No applications in this period.</p><?php else: ?>
  <div class="funnel">
    <?php foreach ($funnel as $f): ?>
      <div class="f-row"><span class="f-label"><?= e($f['step']) ?></span>
        <span class="f-bar"><i style="width:<?= max(2, round(100 * $f['n'] / $top)) ?>%"></i></span>
        <span class="f-n"><b><?= (int) $f['n'] ?></b><?= $f['of_prev'] !== null ? ' <span class="small muted">(' . ((int) $f['of_prev'] === 0 && $f['n'] > 0 ? 'under 1%' : (int) $f['of_prev'] . '%') . ' of the step before)</span>' : '' ?></span></div>
    <?php endforeach; ?>
  </div>
  <p class="small muted" style="margin:10px 0 0">Applications started in the period, counted at the furthest step they reached (even if they left later).</p>
  <?php endif; ?>
</div>

<h2><?= icon('users') ?> Where hires come from</h2>
<div class="card">
  <?php if (!$sources): ?><p class="muted" style="margin:0">No applications in this period.</p><?php else: ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>Source</th><th>CVs</th><th>Sent to client</th><th>Interviewed</th><th>Joined</th></tr></thead>
    <tbody><?php foreach ($sources as $s): ?>
      <tr><td><b><?= e($s['source']) ?></b></td><td><?= (int) $s['cvs'] ?></td><td><?= (int) $s['sent'] ?></td><td><?= (int) $s['interviewed'] ?></td><td><b><?= (int) $s['joined'] ?></b></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <p class="small muted" style="margin:8px 0 0">"Source" is how they came to the position, or where their CV first came from.</p>
  <?php endif; ?>
</div>

<h2><?= icon('clock') ?> Time to fill</h2>
<div class="card">
  <?php if (!$fill): ?><p class="muted" style="margin:0">No positions opened in this period.</p><?php else: ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>Position</th><th>Opened</th><th>Days to first offer</th><th>Days to joining</th></tr></thead>
    <tbody><?php foreach ($fill as $f): ?>
      <tr><td><b><?= e($f['title']) ?></b><br><span class="small muted"><?= e($f['client']) ?> · <?= e(str_replace('_', ' ', $f['status'])) ?></span></td>
        <td class="nowrap small"><?= e(nice_date($f['opened'])) ?></td>
        <td><?= $f['to_offer'] !== null ? (int) $f['to_offer'] : '<span class="muted">–</span>' ?></td>
        <td><?= $f['to_join'] !== null ? '<b>' . (int) $f['to_join'] . '</b>' : '<span class="small muted">open ' . (int) $f['open_days'] . ' days</span>' ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>

<h2><?= icon('sparkles') ?> What Claude cost</h2>
<div class="card">
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>Month</th><th>Reading CVs</th><th>Field of work</th><th>Same kind of work</th><th>Assessments</th><th>Other</th><th>Total</th></tr></thead>
    <tbody><?php foreach (array_reverse($claude) as $m): ?>
      <tr><td class="nowrap"><?= e(date('M Y', strtotime($m['month'] . '-01'))) ?></td>
        <td><?= $inr($m['reading']) ?> <span class="small muted">(<?= (int) $m['n_read'] ?>)</span></td><td><?= $inr($m['categories']) ?></td>
        <td><?= $inr($m['kind']) ?> <span class="small muted">(<?= (int) $m['n_kind'] ?>)</span></td>
        <td><?= $inr($m['assessments']) ?> <span class="small muted">(<?= (int) $m['n_assessed'] ?>)</span></td><td><?= $inr($m['other']) ?></td><td><b><?= $inr($m['total']) ?></b></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php if ($claudeRoles): ?>
    <p class="small" style="margin:12px 0 4px"><b>Assessments per position, in this period:</b></p>
    <ul class="small" style="margin:0;padding-left:18px"><?php foreach ($claudeRoles as $c): ?><li><?= e($c['title']) ?> (<?= e($c['client']) ?>): <?= (int) $c['n'] ?> assessments, <?= $inr($c['cost']) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <p class="small muted" style="margin:8px 0 0">"Other" is drafting requirements from a JD, fair checks, CV analyses, rule suggestions and new terms, counted from 4 Dec 2026. At ₹<?= (int) INR_PER_USD ?> to the US dollar. Claude's own bill (console.anthropic.com) is the final word.</p>
</div>

<h2 id="ai-calls"><?= icon('sparkles') ?> Every Claude call, in this period</h2>
<div class="card">
  <?php if (!$aiCalls): ?>
    <p class="muted" style="margin:0">No calls recorded in this period yet. Recording started on 4 Dec 2026.</p>
  <?php else: $tot = ['calls' => 0, 'failed' => 0, 'cost' => 0.0]; ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>What for</th><th>Calls</th><th>Failed</th><th>Half-price batch</th><th>Tokens in / out</th><th>Time, average / slowest</th><th>Cost</th></tr></thead>
    <tbody><?php foreach ($aiCalls as $t): $tot['calls'] += $t['calls']; $tot['failed'] += $t['failed']; $tot['cost'] += $t['cost']; ?>
      <tr><td><?= e($t['label']) ?></td><td><?= number_format($t['calls']) ?></td>
        <td><?= $t['failed'] ? '<b>' . number_format($t['failed']) . '</b> (' . round($t['failed'] / $t['calls'] * 100) . '%)' : '0' ?></td>
        <td><?= number_format($t['batch']) ?></td>
        <td class="nowrap"><?= number_format($t['tin']) ?> / <?= number_format($t['tout']) ?></td>
        <td class="nowrap"><?= $t['avg_s'] !== null ? e($t['avg_s'] . ' s / ' . $t['max_s'] . ' s') : '<span class="muted">batch</span>' ?></td>
        <td><?= $inr($t['cost']) ?></td></tr>
    <?php endforeach; ?></tbody>
    <tfoot><tr><td><b>All</b></td><td><b><?= number_format($tot['calls']) ?></b></td><td><?= number_format($tot['failed']) ?></td><td></td><td></td><td></td><td><b><?= $inr($tot['cost']) ?></b></td></tr></tfoot>
  </table></div>
  <?php endif; ?>
  <?php if ($evidence['checked']): $pct = round(($evidence['checked'] - $evidence['missing']) / $evidence['checked'] * 100, 1); ?>
    <p style="margin:12px 0 0"><b>Evidence check:</b> <?= $pct ?>% of the CV quotes Claude gave in assessments were found in the CV (<?= number_format($evidence['checked'] - $evidence['missing']) ?> of <?= number_format($evidence['checked']) ?>).
      <?php if ($evidence['missing']): ?><span class="small"><?= (int) $evidence['missing'] ?> not found, in <?= (int) $evidence['assessments'] ?> assessment<?= $evidence['assessments'] === 1 ? '' : 's' ?>. Each is marked on the assessment, and a "proven" one counts only as "related".</span><?php endif; ?>
      <span class="small muted">The pilot's bar is 98%.</span></p>
  <?php endif; ?>
  <p class="small muted" style="margin:8px 0 0">Time is how long Claude took to answer. A half-price batch has no time of its own: it usually comes back within the hour.</p>
</div>

<h2 id="checklist-feedback"><?= icon('check') ?> Your verdict on the screening checklists, in this period</h2>
<div class="card">
  <?php if (!$ckFeedback['up'] && !$ckFeedback['down']): ?>
    <p class="muted" style="margin:0">None yet. On a candidate's page, press 👍 or 👎 on any point of the checklist for a position, with a comment if you like. The 👎 ones show here, so you can see where the screening goes wrong.</p>
  <?php else: ?>
    <p style="margin:0"><b><?= (int) $ckFeedback['up'] ?></b> right · <b><?= (int) $ckFeedback['down'] ?></b> wrong<?= ($ckFeedback['up'] + $ckFeedback['down']) ? ' (' . round($ckFeedback['up'] / ($ckFeedback['up'] + $ckFeedback['down']) * 100) . '% right)' : '' ?></p>
    <?php if ($ckFeedback['downs']): ?><ul class="small" style="margin:8px 0 0;padding-left:18px"><?php foreach ($ckFeedback['downs'] as $d): ?>
      <li><a href="/candidates/<?= (int) $d['candidate_id'] ?>#app-<?= (int) $d['application_id'] ?>"><?= e($d['full_name'] ?: 'Name not found') ?></a> on <?= e($d['title']) ?><?= $d['note'] ? ': ' . e($d['note']) : '' ?></li>
    <?php endforeach; ?></ul><?php endif; ?>
  <?php endif; ?>
</div>
<?php // Turned down for salary (test report S1, 9 Dec 2026): all time, still Not suitable; monthly-looking figures first.
$salRej = $salaryRejections ?? []; $salMonthly = count(array_filter($salRej, fn ($x) => $x['looks_monthly']));
if ($salRej): ?>
<div class="card" id="salary-rejections">
  <h2>Turned down by Recruit for salary</h2>
  <p class="small muted" style="margin:0 0 8px">Everyone Recruit took off a position for salary who is still Not suitable or Future requirement, any date. <?= $salMonthly ? '<b>' . $salMonthly . '</b> gave a figure that looks like a monthly salary typed as lakhs (for example 18 for ₹18,000 a month); they are listed first. ' : '' ?>Since 9 Dec such figures are asked about, not turned down. To bring someone back, open their page and change the stage.</p>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>Candidate</th><th>Position</th><th>They gave</th><th>Budget</th></tr></thead>
    <tbody><?php foreach ($salRej as $x): ?>
      <tr><td class="small" style="white-space:nowrap"><?= e(nice_date($x['created_at'], true)) ?></td>
        <td><a href="/candidates/<?= (int) $x['candidate_id'] ?>#app-<?= (int) $x['application_id'] ?>"><?= e($x['full_name'] ?: 'Name not found') ?></a><?= $x['looks_monthly'] ? ' <span class="chip flag" style="text-decoration:none">looks monthly</span>' : '' ?></td>
        <td class="small"><?= e($x['title']) ?></td>
        <td class="small">Expects <?= $x['ctc_expected_lpa'] !== null ? e(lpa((float) $x['ctc_expected_lpa'])) : '?' ?> · lowest <?= $x['ctc_min_lpa'] !== null ? e(lpa((float) $x['ctc_min_lpa'])) : '?' ?> · now <?= $x['ctc_current_lpa'] !== null ? e(lpa((float) $x['ctc_current_lpa'])) : '?' ?></td>
        <td class="small"><?= $x['ctc_max_lpa'] !== null ? e(lpa((float) $x['ctc_max_lpa'])) : '?' ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
</div>
<?php endif; ?>
<?php // A1-A4 + A9 (11 Dec 2026): what Recruit did by itself instead of asking, each with an Undo. ?>
<div class="card" id="changed-by-recruit">
  <h2>Changed by Recruit</h2>
  <p class="small muted" style="margin:0 0 8px">What Recruit did by itself instead of asking you: new words used in 3 or more CVs, Claude's other wordings for a position, corrections from Claude's re-reading of a CV (never over what a candidate or you entered), and small screening-rule changes your own decisions pointed to. Undo puts back what was there.</p>
  <?php if (empty($autoChanges)): ?>
    <p class="small muted" style="margin:0">Nothing yet.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>What</th><th>Change</th><th><span class="visually-hidden">Undo</span></th></tr></thead>
    <tbody><?php foreach ($autoChanges as $a): ?>
      <tr>
        <td class="small nowrap"><?= e(date('j M, g:i a', strtotime((string) $a['created_at']))) ?></td>
        <td class="small"><?= e(\Eshcol\Ats\Services\AutoChanges::KINDS[$a['kind']] ?? $a['kind']) ?><?php if ($a['candidate_id']): ?><br><a href="/candidates/<?= (int) $a['candidate_id'] ?>"><?= e($a['full_name'] ?: ref_candidate((int) $a['candidate_id'])) ?></a><?php elseif ($a['role_id']): ?><br><a href="/roles/<?= (int) $a['role_id'] ?>"><?= e($a['role_title'] ?: '#' . (int) $a['role_id']) ?></a><?php endif; ?></td>
        <td class="small"><?= e(preg_replace('/\s*\[\w+\]$/', '', (string) $a['summary'])) ?></td>
        <td><?php if ($a['undone_at']): ?><span class="small muted">Undone <?= e(date('j M', strtotime((string) $a['undone_at']))) ?></span><?php elseif ($a['kind'] !== 'same_person'): ?>
          <form method="post" action="/reports/changes/<?= (int) $a['id'] ?>/undo" style="margin:0"><?= csrf() ?><button class="btn ghost small" type="submit">Undo</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="card" id="answered-by-claude">
  <h2>Answered by Claude</h2>
  <p class="small muted" style="margin:0 0 8px">Simple candidate questions Claude answered for you (where the job is, the stage, the interview time, the form link), messages that needed no reply, and those it left unread for you. Only from the facts on file; never the client's name or budget.</p>
  <?php if (empty($autoAnswers)): ?>
    <p class="small muted" style="margin:0">Nothing yet.</p>
  <?php else: $outcomes = ['answered' => 'Answered', 'no_reply' => 'No reply needed', 'for_you' => 'Left for you', 'failed' => 'Could not send: left for you']; ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>Who</th><th>Their message</th><th>What Claude did</th><th><span class="sr-only">Your verdict</span></th></tr></thead>
    <tbody><?php foreach ($autoAnswers as $x): ?>
      <tr id="aa-<?= (int) $x['id'] ?>">
        <td class="small nowrap"><?= e(date('j M, g:i a', strtotime((string) $x['created_at']))) ?></td>
        <td class="small"><a href="/candidates/<?= (int) $x['candidate_id'] ?>"><?= e($x['full_name']) ?></a><br><span class="muted"><?= e($x['channel'] === 'whatsapp' ? 'WhatsApp' : 'Email') ?></span></td>
        <td class="small"><?= e(mb_strimwidth(trim(strip_tags((string) $x['question'])), 0, 160, '…')) ?></td>
        <td class="small"><b><?= e($outcomes[$x['outcome']] ?? $x['outcome']) ?></b><?php if ($x['reply'] && $x['outcome'] === 'answered'): ?>: <?= e(mb_strimwidth((string) $x['reply'], 0, 200, '…')) ?><?php elseif ($x['why']): ?>: <span class="muted"><?= e(mb_strimwidth((string) $x['why'], 0, 160, '…')) ?></span><?php endif; ?><?php if (!empty($x['facts_used'])): ?><br><span class="small muted">From: <?= e(mb_strimwidth((string) $x['facts_used'], 0, 200, '…')) ?></span><?php endif; ?><?php if (!empty($x['missing_fact'])): ?><br><span class="small muted">Missing fact: <?= e((string) $x['missing_fact']) ?></span><?php endif; ?></td>
        <td class="nowrap"><?php if ($x['outcome'] === 'answered' || !empty($x['stopped_by'])): $rt = isset($x['rating']) ? (int) $x['rating'] : 0; ?>
          <form method="post" action="/auto-answers/<?= (int) $x['id'] ?>/rate" style="display:inline"><?= csrf() ?>
            <button class="btn link small" name="v" value="up" aria-pressed="<?= $rt === 1 ? 'true' : 'false' ?>" title="Right"<?= $rt === 1 ? ' style="font-weight:700"' : '' ?>>👍</button>
            <button class="btn link small" name="v" value="down" aria-pressed="<?= $rt === -1 ? 'true' : 'false' ?>" title="Wrong: correct the fact on the position, or the entry in Settings › WhatsApp answers"<?= $rt === -1 ? ' style="font-weight:700"' : '' ?>>👎</button></form>
          <?php if ($rt === -1): ?><br><a class="small" href="/settings/whatsapp-answers#faq">Fix the FAQ</a><?php endif; ?>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php // 12 Dec 2026, Stage 3: numbers not in Recruit, read by Claude. ?>
<div class="card" id="numbers-not-in-recruit">
  <h2>Numbers not in Recruit, read by Claude</h2>
  <p class="small muted" style="margin:0 0 8px">WhatsApp messages from numbers that are not candidates, when a keyword reply did not settle them (a message of 5 words or more always comes here, not to a keyword inside it). Claude places who wrote: job seekers get an answer from the Candidate FAQ, companies and property owners a short reply from our services (never a price) and the enquiry comes to you on My day and by email; suppliers and anything unclear are left for you.</p>
  <?php if (empty($strangerAnswers)): ?>
    <p class="small muted" style="margin:0">Nothing yet.</p>
  <?php else: $senders = ['job_seeker' => 'Job seeker', 'company' => 'Company', 'supplier' => 'Supplier', 'other' => 'Other', 'ack' => 'Acknowledgement'];
    $outcomes = ['answered' => 'Answered', 'no_reply' => 'No reply needed', 'for_you' => 'Left for you', 'failed' => 'Could not read: left for you']; ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>Who</th><th>Their message</th><th>What Claude did</th><th><span class="sr-only">Your verdict</span></th></tr></thead>
    <tbody><?php foreach ($strangerAnswers as $x): $num = '+91 ' . substr((string) $x['from_number'], 0, 5) . ' ' . substr((string) $x['from_number'], 5); ?>
      <tr id="sa-<?= (int) $x['id'] ?>">
        <td class="small nowrap"><?= e(date('j M, g:i a', strtotime((string) $x['created_at']))) ?></td>
        <td class="small"><a href="/whatsapp#others"><?= e($num) ?></a><br><span class="muted"><?= e($senders[$x['sender']] ?? $x['sender']) ?></span></td>
        <td class="small"><?= e(mb_strimwidth(trim((string) $x['their_text']), 0, 160, '…')) ?></td>
        <td class="small"><b><?= e($outcomes[$x['outcome']] ?? $x['outcome']) ?></b><?php if ($x['reply'] && $x['outcome'] === 'answered'): ?>: <?= e(mb_strimwidth((string) $x['reply'], 0, 200, '…')) ?><?php elseif ($x['why']): ?>: <span class="muted"><?= e(mb_strimwidth((string) $x['why'], 0, 160, '…')) ?></span><?php endif; ?><?php if (!empty($x['enquiry'])): ?><br><span class="small">Enquiry: <?= e(mb_strimwidth((string) $x['enquiry'], 0, 160, '…')) ?><?= $x['emailed_at'] ? ' (emailed to you)' : '' ?><?= $x['followed_up_at'] ? ', followed up' : '' ?></span><?php endif; ?><?php if (!empty($x['facts_used'])): ?><br><span class="small muted">From: <?= e(mb_strimwidth((string) $x['facts_used'], 0, 200, '…')) ?></span><?php endif; ?></td>
        <td class="nowrap"><?php if ($x['outcome'] === 'answered' || !empty($x['stopped_by'])): $rt = isset($x['rating']) ? (int) $x['rating'] : 0; ?>
          <form method="post" action="/stranger-answers/<?= (int) $x['id'] ?>/rate" style="display:inline"><?= csrf() ?>
            <button class="btn link small" name="v" value="up" aria-pressed="<?= $rt === 1 ? 'true' : 'false' ?>" title="Right"<?= $rt === 1 ? ' style="font-weight:700"' : '' ?>>👍</button>
            <button class="btn link small" name="v" value="down" aria-pressed="<?= $rt === -1 ? 'true' : 'false' ?>" title="Wrong: correct the entry in Settings › WhatsApp answers"<?= $rt === -1 ? ' style="font-weight:700"' : '' ?>>👎</button></form>
          <?php if ($rt === -1): ?><br><a class="small" href="/settings/whatsapp-answers#<?= $x['sender'] === 'company' ? 'services' : 'faq' ?>">Fix the answers</a><?php endif; ?>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php // 12 Dec 2026: the approved WhatsApp welcome message and keyword replies, sent by Recruit itself. ?>
<div class="card" id="whatsapp-auto-replies">
  <h2>WhatsApp automatic replies</h2>
  <p class="small muted" style="margin:0 0 8px">The welcome message and the keyword replies you approved (JOBS, FEE, HIRE and the rest), sent by Recruit when someone writes. At most one of each a day per person; nothing to anyone who turned WhatsApp off, is red-listed or marked do not contact; after TEAM, nothing automatic for 24 hours.</p>
  <?php if (empty($waAuto)): ?>
    <p class="small muted" style="margin:0">Nothing yet.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>Who</th><th>Their message</th><th>Reply</th></tr></thead>
    <tbody><?php foreach ($waAuto as $x): $num = '+91 ' . substr((string) $x['from_number'], 0, 5) . ' ' . substr((string) $x['from_number'], 5); ?>
      <tr>
        <td class="small nowrap"><?= e(date('j M, g:i a', strtotime((string) $x['created_at']))) ?></td>
        <td class="small"><?php if ($x['candidate_id']): ?><a href="/candidates/<?= (int) $x['candidate_id'] ?>"><?= e((string) $x['full_name']) ?></a><?php else: ?><a href="/whatsapp#others"><?= e($num) ?></a><br><span class="muted">not in Recruit</span><?php endif; ?></td>
        <td class="small"><?= e(mb_strimwidth(trim((string) $x['their_text']), 0, 160, '…')) ?></td>
        <td class="small"><b><?= e(\Eshcol\Ats\Services\WaAutoReply::label((string) $x['keyword'])) ?></b><?= $x['status'] === 'failed' ? ': <span class="muted">not sent (' . e((string) $x['error']) . ')</span>' : '' ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php // Learning from your thumbs (10 Dec 2026, plan 9.1): last month's most overruled rule, with a suggested change. ?>
<div class="card" id="rule-lessons">
  <h2>Last month's lesson</h2>
  <p class="small muted" style="margin:0 0 8px"><?= e(date('F Y', strtotime($lessonMonth[0]))) ?>: the screening rules you overruled, from decisions of Recruit's you reversed and your thumbs down on checklists. Small number changes (3 or more people on one position in 30 days, 20% or less) are now made by themselves every Monday, listed above with an Undo; the rest stay suggestions: tell me which to make.</p>
  <?php if (empty($lessons)): ?>
    <p class="small muted" style="margin:0">You overruled no rule last month.</p>
  <?php else: $top = $lessons[0]; ?>
    <div class="card sand" style="margin:0 0 10px">
      <p style="margin:0"><b><?= e($top['label']) ?></b> caused the most changes: <b><?= (int) $top['count'] ?></b> <?= $top['count'] === 1 ? 'person' : 'people' ?>.</p>
      <p style="margin:6px 0 0"><b>Suggested change:</b> <?= e($top['suggestion']) ?></p>
    </div>
    <?php foreach ($lessons as $i => $l): ?>
      <details<?= $i === 0 ? ' open' : '' ?> style="margin:0 0 8px"><summary><b><?= e($l['label']) ?></b> · <?= (int) $l['count'] ?></summary>
        <?php if ($i > 0): ?><p class="small" style="margin:6px 0"><b>Suggested change:</b> <?= e($l['suggestion']) ?></p><?php endif; ?>
        <ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach (array_slice($l['people'], 0, 20) as $p): ?>
          <li><a href="/candidates/<?= (int) $p['candidate_id'] ?>#app-<?= (int) $p['application_id'] ?>"><?= e($p['full_name']) ?></a> · <?= e($p['title']) ?>: <?= e($p['how']) ?><?= $p['note'] !== '' ? ' (' . e(mb_strimwidth((string) $p['note'], 0, 140, '…')) . ')' : '' ?></li>
        <?php endforeach; ?></ul>
      </details>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php // Decided by Recruit (5 Dec 2026, audit B1): completed applications approved or turned down by the rules, for a weekly glance. ?>
<div class="card" id="decided-by-recruit">
  <h2>Decided by Recruit</h2>
  <p class="small muted" style="margin:0 0 8px">Completed applications Recruit approved (nothing flagged, checklist all green) or took off the position (a hard rule failed: Not suitable until 9 Dec, since then Future requirement or another open position that suits), in this period. Change the stage on their page if one is wrong.</p>
  <?php if (empty($autoReview)): ?>
    <p class="small muted" style="margin:0">None in this period.</p>
  <?php else: $ap = count(array_filter($autoReview, fn ($x) => str_contains((string) $x['note'], 'nothing flagged'))); ?>
    <p style="margin:0 0 8px"><b><?= $ap ?></b> approved · <b><?= count($autoReview) - $ap ?></b> taken off</p>
    <?php // Screening vs you (5 Dec 2026): how often a decision of Recruit's was changed by hand afterwards.
      [$revOf, $revRows] = $reversals ?? [0, []]; ?>
    <div class="card sand" style="margin:0 0 10px" id="screening-vs-you">
      <p style="margin:0"><b>Screening vs you:</b> <?= $revOf ? 'you kept <b>' . ($revOf - count($revRows)) . ' of ' . $revOf . '</b> of Recruit\'s decisions' . ($revRows ? ' and changed <b>' . count($revRows) . '</b>' : '') . '.' : 'nothing to compare yet.' ?></p>
      <?php if ($revRows): ?>
        <ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach (array_slice($revRows, 0, 30) as $x): ?>
          <li><a href="/candidates/<?= (int) $x['candidate_id'] ?>#app-<?= (int) $x['application_id'] ?>"><?= e($x['full_name']) ?></a> · <?= e($x['title']) ?>: Recruit <b><?= e($x['recruit']) ?></b>, now <b><?= e($x['now']) ?></b><?= $x['by'] !== '' ? ' (' . e($x['by']) . ')' : '' ?><?= $x['changed_note'] !== '' ? ' <span class="muted">· ' . e(mb_strimwidth($x['changed_note'], 0, 90, '…')) . '</span>' : '' ?></li>
        <?php endforeach; ?></ul>
        <p class="small muted" style="margin:6px 0 0">If the same reason keeps coming up here, tell me and the rule can be changed.</p>
      <?php endif; ?>
    </div>
    <div class="table-wrap"><table class="list compact">
      <thead><tr><th>When</th><th>Candidate</th><th>Position</th><th>Decision</th></tr></thead>
      <tbody><?php foreach (array_slice($autoReview, 0, 100) as $x): ?>
        <tr><td class="small" style="white-space:nowrap"><?= e(nice_date($x['created_at'], true)) ?></td>
          <td><a href="/candidates/<?= (int) $x['candidate_id'] ?>#app-<?= (int) $x['application_id'] ?>"><?= e($x['full_name'] ?: 'Name not found') ?></a></td>
          <td class="small"><?= e($x['title']) ?></td>
          <td class="small"><b><?= e($x['stage']) ?></b><br><span class="muted"><?= e(preg_replace('/^' . preg_quote(\Eshcol\Ats\Services\AutoReview::TAG, '/') . ':\s*/', '', (string) $x['note'])) ?></span></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  <?php endif; ?>
</div>

<?php // The audit trail as a spreadsheet, for a date range (10 Dec 2026, plan 8.3). ?>
<div class="card" id="audit-trail">
  <h2>Audit trail</h2>
  <p class="small muted" style="margin:0 0 8px">Every action in Recruit, by you or done automatically, with the time. Download a period as a spreadsheet when a client or an auditor asks.</p>
  <form method="get" action="/reports/audit.csv" class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
    <div class="field" style="margin:0"><label for="au-from">From</label><input class="fi" type="date" id="au-from" name="from" value="<?= e(date('Y-m-01')) ?>" required></div>
    <div class="field" style="margin:0"><label for="au-to">To</label><input class="fi" type="date" id="au-to" name="to" value="<?= e(date('Y-m-d')) ?>" required></div>
    <button class="btn" type="submit"><?= icon('download') ?>Download</button>
  </form>
</div>
