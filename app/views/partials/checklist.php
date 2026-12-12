<?php
/**
 * The screening checklist for one application (4 Dec 2026, after Apna's "AI Matching"): each point the position asks for
 * in green, amber, red or grey. 12 Dec 2026 (Benjamin): 👍 / 👎 and a comment on each point, not one for the whole list,
 * so the lesson says which point was wrong and why. Needs $a (the application row: id, role_id). Free: no Claude call.
 */
$ckSvc ??= new \Eshcol\Ats\Services\ScreeningChecklist(\Eshcol\Ats\App::get());
$ck = $ckSvc->forApplication((int) $a['id']);
if ($ck):
    $ckMark = ['ok' => ['✓', 'meets it'], 'check' => ['!', 'check it'], 'miss' => ['✗', 'misses it'], 'unknown' => ['?', 'not known']];
    $ckOk = count(array_filter($ck['lines'], fn ($l) => $l['state'] === 'ok'));
    $ckPts = $ckSvc->pointsOf((int) $a['id'], (int) (\Eshcol\Ats\Auth::user()['id'] ?? 0)); ?>
  <section class="checklist" aria-label="Checklist for <?= e($a['title'] ?? 'this position') ?>">
    <p class="checklist-head"><b>Checklist</b>
      <span class="small muted">meets <?= $ckOk ?> of <?= count($ck['lines']) ?><?= $ck['checks'] ? ' · ' . $ck['checks'] . ' to check' : '' ?><?= $ck['misses'] ? ' · ' . $ck['misses'] . ' missed' : '' ?></span>
      <span class="small muted ck-hint">👍 or 👎 any point; 💬 to say why</span></p>
    <ul class="checklist-lines">
      <?php foreach ($ck['lines'] as $l): $mk = $ckMark[$l['state']]; $mine = $ckPts[$l['key']] ?? []; $v = (string) ($mine['verdict'] ?? ''); $n = (string) ($mine['note'] ?? ''); ?>
        <li class="ck-<?= e($l['state']) ?>"><span class="ck-mark" aria-hidden="true"><?= $mk[0] ?></span><span class="visually-hidden"><?= e($mk[1]) ?>:</span>
          <span class="ck-text"><b><?= e($l['label']) ?></b> <?= e($l['text']) ?></span>
          <form method="post" action="/applications/<?= (int) $a['id'] ?>/checklist/point" class="ck-rate" data-checklist-point id="ck-<?= (int) $a['id'] ?>-<?= e($l['key']) ?>"><?= csrf() ?>
            <input type="hidden" name="point" value="<?= e($l['key']) ?>">
            <button class="ck-btn" type="submit" name="verdict" value="up" aria-pressed="<?= $v === 'up' ? 'true' : 'false' ?>" title="<?= e($l['label']) ?> is right"><span aria-hidden="true">👍</span><span class="visually-hidden"><?= e($l['label']) ?> is right</span></button>
            <button class="ck-btn" type="submit" name="verdict" value="down" aria-pressed="<?= $v === 'down' ? 'true' : 'false' ?>" title="<?= e($l['label']) ?> is wrong"><span aria-hidden="true">👎</span><span class="visually-hidden"><?= e($l['label']) ?> is wrong</span></button>
            <button class="ck-btn" type="button" data-ck-comment aria-expanded="<?= $n !== '' ? 'true' : 'false' ?>" title="Comment on <?= e($l['label']) ?>"><span aria-hidden="true">💬</span><span class="visually-hidden">Comment on <?= e($l['label']) ?></span></button>
          </form>
          <input type="text" name="note" form="ck-<?= (int) $a['id'] ?>-<?= e($l['key']) ?>" maxlength="300" value="<?= e($n) ?>" placeholder="Why? (Enter to save)" aria-label="Your comment on <?= e($l['label']) ?>" class="ck-note"<?= $n !== '' ? '' : ' hidden' ?>></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
