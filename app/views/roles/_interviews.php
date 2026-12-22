<?php
/** @var array $role @var array $slots @var array $ivs @var int $clientShortlisted */
$kinds = \Eshcol\Ats\Services\Interviews::KINDS;
$byRound = [];
foreach ($slots as $s) { $byRound[(int) $s['round']][] = $s; }
$upcoming = array_filter($ivs, fn ($i) => in_array($i['status'], ['choosing', 'booked'], true));
// Ready to invite, per round (20 Nov 2026): round 1 = the client's shortlist; later rounds = through the previous one.
// Recruit invites them by itself once the round has open times (C3, 5 Dec 2026); a repeat invitation is your click.
$ivSvcR = new \Eshcol\Ats\Services\Interviews(\Eshcol\Ats\App::get());
$readyBy = [];
for ($r = 1; $r <= 3; $r++) {
    $ready = $ivSvcR->readyFor((int) $role['id'], $r);
    if ($ready) {
        $readyBy[$r] = ['people' => $ready, 'open' => count($ivSvcR->openSlots((int) $role['id'], $r))];
    }
}
?>
<section class="card" id="interviews">
  <div class="actions" style="justify-content:space-between;align-items:center">
    <h2 style="margin:0">Interviews <a class="small" style="font-weight:600;margin-left:8px" href="/calendar?client=<?= (int) $role['client_id'] ?>">Open the calendar ›</a></h2>
  </div>
  <?php foreach ($readyBy as $r => $rb): ?>
    <div class="card sand" style="margin:10px 0">
      <p style="margin:0 0 4px"><b>Ready for round <?= $r ?>: <?= count($rb['people']) ?> candidate<?= count($rb['people']) === 1 ? '' : 's' ?></b>
        <span class="small muted"><?= $r === 1 ? '· the client marked them Shortlist' : '· through round ' . ($r - 1) ?></span></p>
      <?php
        // C3 (5 Dec 2026): those never invited to this round are invited by Recruit; only a repeat invitation is your click.
        $auto = \Eshcol\Ats\Services\AutoHousekeeping::neverInvited(\Eshcol\Ats\App::get(), $rb['people'], $r);
        $again = array_values(array_filter($rb['people'], fn ($p) => !in_array($p, $auto, true)));
      ?>
      <?php if ($auto): ?>
        <p class="small" style="margin:4px 0 0"><?= e(implode(', ', array_column($auto, 'full_name'))) ?></p>
        <p class="small" style="margin:6px 0 0"><?= $rb['open']
            ? 'Recruit invites them to choose one of the ' . (int) $rb['open'] . ' open round ' . $r . ' times within 15 minutes (8 am to 8 pm).'
            : '<b>No round ' . $r . ' times yet.</b> Add the times the client gave you below (set Round to ' . $r . '); Recruit then invites them by itself.' ?></p>
      <?php endif; ?>
      <?php if ($again && $rb['open']): ?>
        <form method="post" action="/roles/<?= (int) $role['id'] ?>/interviews/invite" style="margin-top:8px"><?= csrf() ?><input type="hidden" name="round" value="<?= $r ?>"><input type="hidden" name="back" value="/roles/<?= (int) $role['id'] ?>#interviews">
          <p class="small" style="margin:0 0 4px">Invited before, and the invitation was cancelled or none of the times worked. Invite again?</p>
          <ul class="iv-ready"><?php foreach ($again as $p): ?><li><label><input type="checkbox" name="apps[]" value="<?= (int) $p['application_id'] ?>"> <?= e($p['full_name']) ?></label></li><?php endforeach; ?></ul>
          <button class="btn secondary" type="submit" style="white-space:normal;max-width:100%;text-align:left" data-confirm-click="Email the ticked candidates a new link to choose one of the <?= (int) $rb['open'] ?> open round <?= $r ?> times?">Invite the ticked again (<?= (int) $rb['open'] ?> open)</button>
        </form>
      <?php elseif ($again): ?>
        <p class="small" style="margin:6px 0 0"><?= e(implode(', ', array_column($again, 'full_name'))) ?>: invited before; no round <?= $r ?> times open now.</p>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if (\Eshcol\Ats\Services\Interviews::batchClient(\Eshcol\Ats\App::get(), (int) $role['client_id'])):
      // One reporting time for a group (22 Dec 2026, HINE): tick the candidates, one date and time, Book.
      $batch = $ivSvcR->batchReady((int) $role['id'], 1); ?>
    <details class="card sand" style="margin:10px 0" id="iv-batch"<?= $batch ? ' open' : '' ?>>
      <summary><b>Book a batch: one time for everyone ticked</b> <span class="small muted">(<?= count($batch) ?> ready, in person at the client's address)</span></summary>
      <?php if (!$batch): ?>
        <p class="small muted" style="margin:8px 0 0">Nobody is ready yet: candidates appear here once they are Submitted to client, Shortlisted, On hold by client or at Client interview, and not yet booked for this round.</p>
      <?php else: ?>
        <form method="post" action="/roles/<?= (int) $role['id'] ?>/interviews/batch" style="margin-top:8px"><?= csrf() ?><input type="hidden" name="back" value="/roles/<?= (int) $role['id'] ?>#interviews">
          <p class="small" style="margin:0 0 4px"><label><input type="checkbox" data-check-all="batch[]" checked> All</label></p>
          <ul class="iv-ready" id="iv-batch-apps"><?php foreach ($batch as $p): ?><li><label><input type="checkbox" name="batch[]" value="<?= (int) $p['application_id'] ?>" checked> <?= e($p['full_name']) ?> <span class="small muted">· <?= e($p['stage']) ?></span></label></li><?php endforeach; ?></ul>
          <div class="row" style="align-items:flex-end;margin-top:8px">
            <div class="field" style="flex:0 1 230px"><label for="ivb-when">Date and reporting time</label><input type="datetime-local" id="ivb-when" name="when" required min="<?= date('Y-m-d\TH:i') ?>"></div>
            <div class="field" style="flex:0 1 90px"><label for="ivb-round">Round</label><input type="number" id="ivb-round" name="round" min="1" max="9" value="1"></div>
            <div class="field" style="flex:0 1 130px"><label for="ivb-dur">Length</label><select id="ivb-dur" name="duration"><?php foreach ([60, 90, 120, 180] as $d): ?><option value="<?= $d ?>"<?= $d === 120 ? ' selected' : '' ?>><?= $d >= 120 ? ($d / 60) . ' hours' : $d . ' min' ?></option><?php endforeach; ?></select></div>
          </div>
          <button class="btn" type="submit" data-confirm-click="Book every ticked candidate for this time? Each gets their own call letter by email straight away.">Book the ticked</button>
          <p class="hint" style="margin:6px 0 0">Each candidate gets the call letter with the client's address, map and interview note, and the reminder on the day. Change or cancel one on their page.</p>
        </form>
      <?php endif; ?>
    </details>
  <?php endif; ?>
  <?php if ($upcoming): ?>
    <div class="iv-list">
      <?php prime_stages(array_column($upcoming, 'candidate_id')); foreach ($upcoming as $i): ?>
        <div class="iv-row">
          <span class="iv-when"><?= $i['starts_at'] ? '<b>' . date('D j M', strtotime($i['starts_at'])) . '</b><br>' . date('g:i A', strtotime($i['starts_at'])) : '<span class="muted">choosing</span>' ?></span>
          <div><a href="/candidates/<?= (int) $i['candidate_id'] ?>#interviews"><b><?= e($i['full_name']) ?></b></a> <?= stage_tags($i['candidate_id'], (int) $role['id']) ?> <span class="ref small"><?= ref_interview($i['id']) ?></span>
            <br><span class="small muted">Round <?= (int) $i['round'] ?> · <?= e($kinds[$i['kind']]) ?> · <?= $i['status'] === 'booked' ? 'confirmed' . ($i['reminded_at'] ? ', reminded' : '') . (!empty($i['reschedules']) ? ', moved ' . (int) $i['reschedules'] . '×' : '') : 'invited to choose a time' ?></span>
            <?php if ($i['status'] === 'booked'): ?><br><a class="small" href="/candidates/<?= (int) $i['candidate_id'] ?>#interviews">Change the time or cancel ›</a><?php endif; ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <h3 style="margin-top:14px">Times offered</h3>
  <?php if (!$slots): ?><p class="small muted">No times yet. When the client gives you times (or suggests them on their shortlist page), they appear here and candidates can choose one.</p><?php endif; ?>
  <?php foreach ($byRound as $round => $list): ?>
    <p class="small" style="margin:8px 0 4px"><b>Round <?= $round ?></b></p>
    <div class="slot-chips">
      <?php foreach ($list as $s): $t = strtotime($s['starts_at']); ?>
        <span class="slot-chip<?= $s['interview_id'] ? ' taken' : '' ?><?= $t < time() ? ' past' : '' ?>" title="<?= $s['source'] === 'client' ? 'Suggested by the client' : 'Added by you' ?>">
          <?= date('D j M, g:i A', $t) ?> · <?= e($kinds[$s['kind']]) ?><?= $s['interview_id'] ? ' · <b>' . e($s['taken_by'] ?? 'booked') . '</b>' : (!empty($s['clash_by']) ? ' · <span class="chip no" style="text-decoration:none" title="Booked on another of this client\'s positions: not offered to anyone">taken: ' . e($s['clash_by']) . '</span>' : '') ?><?= $s['source'] === 'client' ? ' ★' : '' ?>
          <?php if (!$s['interview_id']): ?><form method="post" action="/slots/<?= (int) $s['id'] ?>/delete" style="display:inline"><?= csrf() ?><button class="x" type="submit" aria-label="Remove this time" title="Remove">×</button></form><?php endif; ?>
        </span>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <details style="margin-top:12px">
    <summary class="small"><b>Add times the client gave you</b></summary>
    <form method="post" action="/roles/<?= (int) $role['id'] ?>/slots" class="slot-form"><?= csrf() ?>
      <div class="row" style="align-items:flex-end">
        <div class="field" style="flex:0 1 100px"><label for="sl-round">Round</label><input type="number" id="sl-round" name="round" min="1" max="9" value="1"></div>
        <div class="field" style="flex:0 1 150px"><label for="sl-kind">Type</label><select id="sl-kind" name="kind"><?php foreach ($kinds as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></div>
        <div class="field" style="flex:0 1 130px"><label for="sl-dur">Length</label><select id="sl-dur" name="duration"><?php foreach ([30, 45, 60, 90] as $d): ?><option value="<?= $d ?>"<?= $d === 30 ? ' selected' : '' ?>><?= $d ?> min</option><?php endforeach; ?></select></div>
      </div>
      <?php $tpId = 'sl'; include __DIR__ . '/../partials/time_picker.php'; ?>
      <button class="btn small" type="submit">Add these times</button>
      <p class="hint" style="margin:6px 0 0">Round 1 is usually virtual (the client's meeting link is used) and round 2 in person (the client's address and map link).</p>
    </form>
  </details>
</section>
