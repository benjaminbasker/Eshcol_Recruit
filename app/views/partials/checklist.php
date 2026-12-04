<?php
/**
 * The screening checklist for one application (4 Dec 2026, after Apna's "AI Matching"): each point the position asks for
 * in green, amber, red or grey, and your thumbs up / down. Needs $a (the application row: id, role_id). Free: no Claude call.
 */
$ckSvc ??= new \Eshcol\Ats\Services\ScreeningChecklist(\Eshcol\Ats\App::get());
$ck = $ckSvc->forApplication((int) $a['id']);
if ($ck):
    $ckMark = ['ok' => ['✓', 'meets it'], 'check' => ['!', 'check it'], 'miss' => ['✗', 'misses it'], 'unknown' => ['?', 'not known']];
    $ckOk = count(array_filter($ck['lines'], fn ($l) => $l['state'] === 'ok'));
    $ckMine = $ckSvc->feedbackOf((int) $a['id'], (int) (\Eshcol\Ats\Auth::user()['id'] ?? 0));
    $ckV = $ckMine['verdict'] ?? ''; ?>
  <section class="checklist" aria-label="Checklist for <?= e($a['title'] ?? 'this position') ?>">
    <p class="checklist-head"><b>Checklist</b>
      <span class="small muted">meets <?= $ckOk ?> of <?= count($ck['lines']) ?><?= $ck['checks'] ? ' · ' . $ck['checks'] . ' to check' : '' ?><?= $ck['misses'] ? ' · ' . $ck['misses'] . ' missed' : '' ?></span></p>
    <ul class="checklist-lines">
      <?php foreach ($ck['lines'] as $l): $mk = $ckMark[$l['state']]; ?>
        <li class="ck-<?= e($l['state']) ?>"><span class="ck-mark" aria-hidden="true"><?= $mk[0] ?></span><span class="visually-hidden"><?= e($mk[1]) ?>:</span>
          <span><b><?= e($l['label']) ?></b> <?= e($l['text']) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <form method="post" action="/applications/<?= (int) $a['id'] ?>/checklist" class="checklist-rate" data-checklist-rate><?= csrf() ?>
      <span class="small muted">Is this checklist right?</span>
      <button class="btn ghost small" type="submit" name="verdict" value="up" aria-pressed="<?= $ckV === 'up' ? 'true' : 'false' ?>" title="Right">👍<span class="visually-hidden"> Right</span></button>
      <button class="btn ghost small" type="submit" name="verdict" value="down" aria-pressed="<?= $ckV === 'down' ? 'true' : 'false' ?>" title="Wrong">👎<span class="visually-hidden"> Wrong</span></button>
      <input type="text" name="note" maxlength="300" value="<?= e($ckMine['note'] ?? '') ?>" placeholder="What's wrong? (optional)" aria-label="What is wrong with the checklist (optional)" class="checklist-note">
    </form>
  </section>
<?php endif; ?>
