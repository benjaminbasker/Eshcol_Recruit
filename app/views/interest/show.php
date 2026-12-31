<?php
/** "Ask them first": the list, the email, his approval, the answers (30 Dec 2026). */
/** @var array $c @var array $people @var array $kinds @var int $waiting @var array $bounces */
$approved = (bool) $c['approved_at'];
$by = ['A' => [], 'B' => [], 'out' => [], 'stop' => [], 'sorting' => []];
foreach ($people as $p) {
    $k = $p['send_grp'] === null ? 'sorting' : ($p['stop'] !== null && !$p['ask_status'] && $p['send_grp'] !== 'out' ? 'stop' : $p['send_grp']);
    $by[$k][] = $p;
}
$ask = count($by['A']) + count($by['B']);
$n = fn (callable $f) => count(array_filter($people, $f));
$yrs = function (array $p): string { $m = exp_now($p); return $m === null ? '–' : round($m / 12, 1) . ' yrs'; };
$placeText = ['elsewhere' => 'lives elsewhere', 'willing' => 'willing to move', 'unknown' => 'place not shown', 'local' => ''];
$state = function (array $p): string {
    return match (true) {
        $p['answer'] === 'share' => 'Yes, interested (' . nice_date($p['answered_at']) . ')',
        $p['answer'] === 'keep' => 'Not now, keep the CV',
        $p['answer'] === 'remove' => 'Asked to be removed',
        $p['ask_status'] === 'answered' => 'Wrote back: see Messages',
        $p['ask_status'] === 'no_answer' => 'No answer',
        $p['ask_status'] === 'sent' => 'Asked ' . nice_date($p['sent_at']) . ($p['reminders'] ? ', reminded' : '') . ($p['opened_at'] ? ', opened the page' : ''),
        $p['ask_status'] === 'queued' => 'Waiting to be sent',
        $p['ask_status'] === 'skipped' => 'Not sent: ' . $p['skip_reason'],
        $p['ask_status'] === 'cancelled' => 'Not sent: ' . ($p['skip_reason'] ?: 'cancelled'),
        default => 'Not asked',
    };
};
$table = function (string $key, array $rows) use ($c, $approved, $kinds, $yrs, $placeText, $state): void { ?>
  <form method="post" action="/interest/<?= (int) $c['id'] ?>/move"><?= csrf() ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><?php if (!$approved): ?><th><span class="visually-hidden">Tick</span></th><?php endif; ?><th>Name</th><th>Lives in</th><th>Experience now</th><th>Has hired for</th><th>Why this group</th><?php if ($approved || $key === 'stop'): ?><th>Status</th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($rows as $p): ?>
      <tr id="p<?= (int) $p['candidate_id'] ?>">
        <?php if (!$approved): ?><td><input type="checkbox" name="person[]" value="<?= (int) $p['candidate_id'] ?>" aria-label="Tick <?= e($p['full_name'] ?: 'this person') ?>"></td><?php endif; ?>
        <td><a href="/candidates/<?= (int) $p['candidate_id'] ?>"><?= e($p['full_name'] ?: 'Name not found') ?></a><br><span class="small muted"><?= e(trim(($p['current_title'] ?? '') . ($p['current_company'] ? ', ' . $p['current_company'] : ''), ', ')) ?></span></td>
        <td><?= e($p['location'] ?: '–') ?><?= !empty($placeText[$p['place'] ?? '']) ? '<br><span class="small muted">' . e($placeText[$p['place']]) . '</span>' : '' ?></td>
        <td class="nowrap"><?= e($yrs($p)) ?></td>
        <td class="small"><?= e($p['told_hired_for'] ?: ($p['hired_for'] ?: '–')) ?></td>
        <td class="small"><?= $p['kind'] && $p['kind'] !== $key ? '<b>' . e($kinds[$p['kind']]) . '.</b> ' : '' ?><?= e((string) $p['reason']) ?><?= $p['moved_by'] ? ' <span class="chip">moved by you</span>' : '' ?></td>
        <?php if ($approved || $key === 'stop'): ?><td class="small"><?= e($p['stop'] !== null && !$p['ask_status'] && $key === 'stop' ? $p['stop'] : $state($p)) ?></td><?php endif; ?>
      </tr><?php endforeach; ?></tbody>
  </table></div>
  <?php if (!$approved && $key !== 'stop'): ?>
    <p class="actions"><span class="small muted">Move the ticked people to:</span>
      <?php foreach (['A' => 'Asked first', 'B' => 'Asked second', 'out' => 'Not asked'] as $k => $l): if ($k !== $key): ?><button class="btn ghost small" type="submit" name="to" value="<?= $k ?>"><?= $l ?></button><?php endif; endforeach; ?></p>
  <?php endif; ?>
  </form>
<?php }; ?>
<div class="page-head">
  <div><p class="eyebrow"><a href="/roles/<?= (int) $c['role_id'] ?>"><?= e($c['title']) ?></a></p><h1>Ask first: <?= e($c['title']) ?></h1>
    <p class="muted"><?= count($people) ?> old CVs<?= $c['label'] ? ' · ' . e($c['label']) : '' ?>. <?= $approved ? 'You approved this list on ' . nice_date($c['approved_at']) . '. Each person stays on hold until they answer.' : 'These people are on hold: no position takes them and nothing is sent to them until you approve this list.' ?></p></div>
</div>

<?php if ($waiting): ?>
  <div class="flash bell" role="status"><?= icon('bell', 'sm') ?><div><b><?= (int) $waiting ?> CVs are still being read and sorted.</b> This runs by itself. Refresh this page to see how far it is.</div></div>
<?php endif; ?>
<?php if ($c['status'] === 'paused'): ?><div class="flash error" role="alert"><b>Sending is paused.</b> <?= e((string) $c['pause_reason']) ?></div><?php endif; ?>
<?php if ($c['role_status'] !== 'open'): ?><div class="flash error" role="alert">This position is not open, so nobody is being asked.</div><?php endif; ?>

<?php if ($approved): ?>
  <h2><?= icon('mail') ?> Answers</h2>
  <ul style="list-style:none;padding:0;margin:0 0 12px;display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px">
    <?php foreach (['Yes, interested' => $n(fn ($p) => $p['answer'] === 'share'), 'Not now' => $n(fn ($p) => $p['answer'] === 'keep'),
        'Wrote back' => $n(fn ($p) => $p['ask_status'] === 'answered' && !$p['answer']), 'Asked to be removed' => $n(fn ($p) => $p['answer'] === 'remove'),
        'No answer' => $n(fn ($p) => $p['ask_status'] === 'no_answer'), 'Emails sent' => $n(fn ($p) => (bool) $p['sent_at']),
        'Waiting to be sent' => $n(fn ($p) => $p['ask_status'] === 'queued'), 'Address failed' => (int) $bounces[1]] as $l => $v): ?>
      <li class="card" style="margin:0;padding:10px 14px"><b style="font-size:20px"><?= $v ?></b><br><span class="small muted"><?= $l ?></span></li>
    <?php endforeach; ?></ul>
  <p class="small muted">Everyone who says yes is on the <a href="/roles/<?= (int) $c['role_id'] ?>"><?= e($c['title']) ?></a> position, with their updated CV. People who delete their details also leave this list.</p>
  <form method="post" action="/interest/<?= (int) $c['id'] ?>/pause" class="actions" style="margin-bottom:22px"><?= csrf() ?>
    <?php if ($c['status'] === 'paused'): ?><button class="btn" type="submit" name="action" value="resume">Carry on sending</button>
    <?php else: ?><button class="btn ghost" type="submit" name="action" value="pause">Pause sending</button><?php endif; ?></form>
  <?php if ($n(fn ($p) => $p['ask_status'] === 'queued')): ?>
  <form method="post" action="/interest/<?= (int) $c['id'] ?>/pause" class="actions" style="margin-bottom:22px;align-items:flex-end"><?= csrf() ?>
    <div class="field" style="margin:0;flex:0 1 190px"><label for="per_day">Most people asked a day</label><input type="number" id="per_day" name="per_day" min="1" max="200" required value="<?= (int) $c['daily_cap'] ?>"></div>
    <button class="btn ghost" type="submit" name="action" value="pace">Save, today included</button>
    <span class="small muted">On the first day the most is <?= (int) $c['first_day'] ?>. Sending still stops by itself if many addresses fail.</span></form>
  <?php endif; ?>
<?php endif; ?>

<h2><?= icon('users') ?> Who is asked</h2>
<?php foreach (['A' => 'Asked first', 'B' => 'Asked second', 'out' => 'Not asked', 'stop' => 'Cannot be asked'] as $k => $label): if ($by[$k]): ?>
  <details class="card" id="group-<?= $k ?>"<?= $k === 'A' ? ' open' : '' ?> style="padding:12px 16px">
    <summary style="cursor:pointer"><b><?= $label ?>: <?= count($by[$k]) ?></b> <span class="small muted"><?= e(match ($k) {
        'A' => $kinds['A'], 'B' => $kinds['B'],
        'out' => $kinds['C'] . ', ' . lcfirst($kinds['X']) . ', or lives elsewhere', default => 'No working email, asked not to be contacted, or already in touch with us',
    }) ?></span></summary>
    <div style="margin-top:10px"><?php $table($k, $by[$k]); ?></div>
  </details>
<?php endif; endforeach; ?>
<?php if (!$people): ?><p class="muted">Nobody on this list yet.</p><?php endif; ?>

<h2 id="email"><?= icon('mail') ?> The email</h2>
<div>
  <iframe src="/interest/<?= (int) $c['id'] ?>/preview" sandbox="allow-same-origin" title="The email as it will read" style="width:100%;height:900px;border:1px solid var(--line);border-radius:8px;background:#F2EFE7"></iframe>
</div><div style="margin-top:16px">
  <form method="post" action="/interest/<?= (int) $c['id'] ?>/email" class="card"><?= csrf() ?>
    <h3 style="margin-top:0">What it says about the job</h3>
    <div class="field"><label for="place">Where</label><input type="text" id="place" name="place" maxlength="160" value="<?= e((string) $c['place']) ?>"></div>
    <div class="field"><label for="points">About the job <span class="hint">one point on each line</span></label><textarea id="points" name="points" rows="8"><?= e((string) $c['points']) ?></textarea>
      <p class="hint">Do not name the client or the salary here.</p></div>
    <div class="field"><label for="job_url">Link to the job</label><input type="url" id="job_url" name="job_url" maxlength="255" value="<?= e((string) $c['job_url']) ?>"></div>
    <button class="btn ghost" type="submit">Save</button>
  </form>
  <p class="small"><a href="/interest/<?= (int) $c['id'] ?>/preview?step=reminder" target="_blank" rel="noopener">See the reminder</a>, sent once after 3 days.</p>
</div>

<?php if (!$approved): ?>
  <div class="card accent" id="approve"><h2 style="margin-top:0">Approve and send</h2>
    <p><?= $ask ?> people will be asked: up to <?= (int) $c['first_day'] ?> on the first day, then up to <?= (int) $c['daily_cap'] ?> a day, between 9 am and 7 pm. If many addresses fail, sending stops by itself.</p>
    <form method="post" action="/interest/<?= (int) $c['id'] ?>/approve"><?= csrf() ?>
      <button class="btn" type="submit"<?= $waiting || !$ask ? ' disabled' : '' ?> data-confirm-click="Email <?= $ask ?> people about the <?= e($c['title']) ?> position?">Approve and send to <?= $ask ?> people</button>
      <?php if ($waiting): ?><span class="small muted">Ready once every CV is sorted.</span><?php endif; ?></form></div>
<?php endif; ?>
