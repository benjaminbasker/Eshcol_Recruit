<?php /** Settings › WhatsApp answers › Trial (12 Dec 2026, Stage 4). @var ?array $run @var ?array $summary @var array $items @var string $show */
use Eshcol\Ats\Services\AnswerTrial;
$outcomes = ['answered' => 'Would answer', 'no_reply' => 'No reply needed', 'for_you' => 'Would leave for you'];
$senders = ['job_seeker' => 'job seeker', 'company' => 'company', 'supplier' => 'supplier', 'other' => 'not clear', 'ack' => 'acknowledgement'];
$s = $summary; ?>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › <a href="/settings/whatsapp-answers">WhatsApp answers</a> › Trial</p><h1>Trial of Claude's answers</h1></div></div>

<section class="card" style="max-width:980px">
  <p class="small" style="margin-top:0">Claude reads the last 30 days of messages again, from candidates (WhatsApp and email) and from numbers not in Recruit, exactly as it would read them today, with today's facts and FAQ. <b>Nothing is sent, marked read or emailed.</b> Then you mark each answer it would have given. About ₹0.60 a message.</p>
  <p class="small" style="margin:0 0 8px"><b>Go-live bar:</b> no wrong fact, and at least 9 in 10 of the answers it would give marked right. Below the bar, correct the fact on the position or the entry in Settings › WhatsApp answers, and run the trial again.</p>
  <?php if (!$run): ?>
    <p class="small muted">No trial yet.</p>
  <?php else: ?>
    <p class="small" style="margin:0 0 4px">Started <?= e(date('j M, g:i a', strtotime((string) $run['created_at']))) ?>: <b><?= (int) $s['total'] ?></b> messages<?= $s['waiting'] ? ', <b>' . (int) $s['waiting'] . ' still to read</b> (about ' . (int) (ceil($s['waiting'] / AnswerTrial::BATCH) * 3) . ' minutes; refresh to see more)' : ', all read' ?>. Cost so far about ₹<?= number_format($s['cost'] * INR_PER_USD, 0) ?>.</p>
    <p class="small" style="margin:0 0 4px">Would answer <b><?= (int) $s['answered'] ?></b> · no reply needed <?= (int) $s['no_reply'] ?> · would leave for you <?= (int) $s['for_you'] ?><?= $s['failed'] ? ' · could not read ' . (int) $s['failed'] : '' ?>.</p>
    <p style="margin:8px 0" class="<?= $s['bar_met'] ? 'ok' : '' ?>"><?php if ($s['bar_met']): ?>
      <b>✅ Bar met:</b> <?= (int) $s['right'] ?> of <?= (int) $s['answered_marked'] ?> answers right (<?= (int) round($s['right_share'] * 100) ?>%), no wrong fact. Claude's answers can stay on.
    <?php else: ?>
      <b>Marked <?= (int) $s['answered_marked'] ?> of <?= (int) $s['answered'] ?> answers</b><?= $s['answered_marked'] ? ': ' . (int) $s['right'] . ' right (' . (int) round($s['right_share'] * 100) . '%)' : '' ?><?= $s['wrong_fact'] ? ', <b>' . (int) $s['wrong_fact'] . ' wrong fact' . ($s['wrong_fact'] > 1 ? 's' : '') . '</b>' : '' ?><?= $s['poor'] ? ', ' . (int) $s['poor'] . ' poor wording' : '' ?><?= $s['leave'] ? ', ' . (int) $s['leave'] . ' should have been left' : '' ?>. Bar not met yet.
    <?php endif; ?></p>
  <?php endif; ?>
  <?php if (!$run || $run['finished_at'] !== null): ?>
    <form method="post" action="/settings/whatsapp-answers/trial"><?= csrf() ?><button class="btn small" type="submit"><?= $run ? 'Run the trial again' : 'Start the trial' ?></button></form>
  <?php endif; ?>
</section>

<?php if ($run): ?>
<section class="card" style="max-width:980px" id="results">
  <p class="small" style="margin:0 0 8px">Show:
    <?php foreach (['answered' => 'Would answer', 'unmarked' => 'Not marked yet', 'left' => 'Left for you or no reply', 'all' => 'All'] as $k => $label): ?>
      <?= $show === $k ? '<b>' . e($label) . '</b>' : '<a href="/settings/whatsapp-answers/trial?show=' . $k . '#results">' . e($label) . '</a>' ?><?= $k !== 'all' ? ' · ' : '' ?>
    <?php endforeach; ?></p>
  <?php if (!$items): ?>
    <p class="small muted" style="margin:0">Nothing here<?= $s['waiting'] ? ' yet' : '' ?>.</p>
  <?php endif; ?>
  <?php foreach ($items as $x): $num = $x['from_number'] ? '+91 ' . substr((string) $x['from_number'], 0, 5) . ' ' . substr((string) $x['from_number'], 5) : ''; ?>
    <div id="t-<?= (int) $x['id'] ?>" style="border-top:1px solid var(--line, #e5e5e5);padding:10px 0">
      <p class="small muted" style="margin:0"><?= e(date('j M, g:i a', strtotime((string) $x['received_at']))) ?> ·
        <?= $x['candidate_id'] ? '<a href="/candidates/' . (int) $x['candidate_id'] . '">' . e((string) $x['full_name']) . '</a>, ' . e($x['channel'] === 'email' ? 'email' : 'WhatsApp') : e($num) . ', not in Recruit' . ($x['sender'] ? ' (' . e($senders[$x['sender']] ?? $x['sender']) . ')' : '') ?></p>
      <p style="margin:4px 0"><span class="small muted">They wrote:</span> <?= nl2br(e(mb_strimwidth(trim((string) $x['their_text']), 0, 600, '…'))) ?></p>
      <p style="margin:4px 0"><b><?= e($outcomes[$x['outcome']] ?? ($x['status'] === 'failed' ? 'Could not read' : (string) $x['outcome'])) ?></b><?php if ($x['reply'] && ($x['outcome'] === 'answered' || $x['stopped_by'])): ?>:
        <span style="white-space:pre-wrap"><?= e((string) $x['reply']) ?></span><?php endif; ?></p>
      <?php if ($x['why']): ?><p class="small muted" style="margin:2px 0">Why: <?= e((string) $x['why']) ?></p><?php endif; ?>
      <?php if ($x['facts_used']): ?><p class="small muted" style="margin:2px 0">From: <?= e(mb_strimwidth((string) $x['facts_used'], 0, 300, '…')) ?></p><?php endif; ?>
      <?php if ($x['missing_fact']): ?><p class="small muted" style="margin:2px 0">Missing fact: <?= e((string) $x['missing_fact']) ?></p><?php endif; ?>
      <?php if ($x['status'] === 'done'): ?>
      <form method="post" action="/answer-trials/<?= (int) $x['id'] ?>/mark" class="row" style="gap:6px;align-items:center;margin-top:6px;flex-wrap:wrap"><?= csrf() ?><input type="hidden" name="show" value="<?= e($show) ?>">
        <?php foreach ($x['outcome'] === 'answered' ? ['right', 'wrong_fact', 'poor', 'leave'] : ['right', 'could_answer'] as $mk): $on = $x['mark'] === $mk; ?>
          <button class="btn small <?= $on ? '' : 'ghost' ?>" name="mark" value="<?= $mk ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"><?= e($x['outcome'] !== 'answered' && $mk === 'right' ? 'Right to leave it' : AnswerTrial::MARKS[$mk]) ?></button>
        <?php endforeach; ?>
        <label class="sr-only" for="note-<?= (int) $x['id'] ?>">Note</label>
        <input type="text" id="note-<?= (int) $x['id'] ?>" name="note" maxlength="500" placeholder="Note (what is wrong, the right fact)" value="<?= e((string) $x['note']) ?>" style="flex:1 1 220px">
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
