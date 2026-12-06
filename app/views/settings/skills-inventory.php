<?php
/** Settings › Skills inventory (5 Dec 2026). @var array $fields @var array $due @var array $twoFields @var array $names @var string $open @var array $catalogue @var string $q @var array $found */
use Eshcol\Ats\Services\FieldInventory;

$status = ['done' => 'Built', 'failed' => 'Could not be built', 'no_cvs' => 'Waiting for CVs'];
?>
<div class="page-head">
  <div><p class="eyebrow"><a href="/settings">Settings</a></p><h1>Skills inventory</h1>
    <p class="muted" style="margin:0;max-width:760px">One list of skills for each field your positions are in, made by Recruit itself from the official qualification files (National Qualifications Register) and our own CVs. A wording is kept only if it is in the official file or in <?= FieldInventory::MIN_CVS ?> or more of our CVs in the field. New positions take their matching words from here first. A new field is built the night its first position is added, and rebuilt after every <?= FieldInventory::REFRESH_AFTER_CVS ?> new CVs.</p></div>
</div>

<section class="card" id="nqr-catalogue" style="margin-bottom:18px">
  <h2>Official qualifications catalogue <span class="small muted">National Qualifications Register, kept in Recruit</span></h2>
  <?php if (!$catalogue['sectors']): ?>
    <p class="small muted" style="margin-top:0">Not read yet. Recruit reads it by itself, a few sectors at a time, over the next scheduled runs.</p>
  <?php else: ?>
    <p class="small muted" style="margin-top:0"><?= number_format($catalogue['qualifications']) ?> qualifications in <?= $catalogue['read'] ?> of <?= $catalogue['sectors'] ?> sectors<?= $catalogue['read'] < $catalogue['sectors'] ? ' (the rest are being read now)' : '' ?><?= $catalogue['last'] ? ' · last read ' . e(nice_date($catalogue['last'], true)) : '' ?> · read again every month. <?= $catalogue['files'] ?> qualification file(s) downloaded and kept.</p>
  <?php endif; ?>
  <form method="get" action="/settings/skills-inventory#nqr-catalogue" style="display:flex;gap:8px;max-width:560px">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search qualifications, e.g. accounts, welding, CNC" aria-label="Search the qualifications catalogue" style="flex:1">
    <button class="btn" type="submit"><?= icon('search', 'sm') ?>Search</button>
  </form>
  <?php if ($q !== ''): ?>
    <?php if (!$found): ?><p class="small muted">No qualification has <?= e($q) ?> in its name.</p><?php else: ?>
      <div class="table-wrap" style="margin-top:10px"><table class="list">
        <thead><tr><th>Qualification</th><th>NSQF level</th><th>Sector</th><th></th></tr></thead>
        <tbody><?php foreach ($found as $r): ?>
          <tr><td><b><?= e($r['title']) ?></b></td><td><?= e((string) ($r['level'] ?? '?')) ?></td><td class="small"><?= e($r['sector']) ?></td>
            <td class="nowrap small"><?= $r['file_status'] === 'fetched' ? '<a href="/settings/skills-inventory/nqr/' . (int) $r['file_id'] . '" target="_blank" rel="noopener">Open the file</a> · ' : '' ?><a href="<?= e(FieldInventory::NQR . '/qualifications/' . (int) $r['nqr_id']) ?>" target="_blank" rel="noopener">on the register</a></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php if (count($found) >= 60): ?><p class="small muted">Showing the first 60. Add a word to narrow it.</p><?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($twoFields): ?>
  <section class="card" id="two-fields" style="margin-bottom:18px">
    <h2>Words in more than one field <span class="small muted"><?= count($twoFields) ?></span></h2>
    <p class="small muted" style="margin-top:0">These are fine when they mean the same thing in both. Take a word out of a field only where it means something else there (for example "TDS": tax in Accounts, water quality in a technician's CV).</p>
    <div class="table-wrap"><table class="list">
      <thead><tr><th>Word</th><th>In</th><th></th></tr></thead>
      <tbody><?php foreach (array_slice($twoFields, 0, 200, true) as $term => $codes): ?>
        <tr><td><b><?= e((string) $term) ?></b></td><td class="small"><?= e(implode(' · ', array_map(fn ($c) => $names[$c] ?? $c, $codes))) ?></td>
          <td class="nowrap"><?php foreach ($codes as $c): ?>
            <form method="post" action="/settings/skills-inventory/take-out" style="display:inline"><?= csrf() ?><input type="hidden" name="field" value="<?= e($c) ?>"><input type="hidden" name="term" value="<?= e((string) $term) ?>">
              <button class="btn link small" type="submit" data-confirm-click="Take &quot;<?= e((string) $term) ?>&quot; out of <?= e($names[$c] ?? $c) ?>?">Take out of <?= e($names[$c] ?? $c) ?></button></form>
          <?php endforeach; ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
<?php endif; ?>

<?php if (!$fields): ?><div class="card empty">No open position has a field yet.</div><?php endif; ?>
<?php foreach ($fields as $code => $f): $run = $f['run']; ?>
  <details class="card" id="field-<?= e($code) ?>" style="margin-bottom:14px"<?= $open === $code || count($fields) === 1 ? ' open' : '' ?>>
    <summary><b><?= e($f['name']) ?></b>
      <span class="small muted"> · <?= (int) $f['cvs'] ?> CVs in the field ·
      <?= $run ? e($status[$run['status']] ?? $run['status']) . ' ' . e(nice_date($run['last_run_at'], true)) . ($run['status'] === 'done' ? ': ' . (int) $run['skills'] . ' skills, ' . (int) $run['terms'] . ' wordings, ' . (int) $run['nqr_files'] . ' official file(s)' : '') : 'not built yet' ?>
      <?php $night = isset($due[$code]) ? intdiv((int) array_search($code, array_keys($due), true), 2) : null; ?>
      <?= $night === null ? '' : ' · will be built ' . ($night === 0 ? 'tonight' : ($night === 1 ? 'tomorrow night' : "in $night nights")) ?><?= !$f['in_use'] ? ' · no open position now' : '' ?></span></summary>
    <?php if ($run && $run['message']): ?><p class="small muted"><?= e($run['message']) ?></p><?php endif; ?>

    <h3 style="margin-top:14px">Official qualification files</h3>
    <?php if (!$f['files']): ?><p class="small muted">None yet.</p><?php else: ?>
      <ul class="small" style="margin:0 0 10px;padding-left:18px">
        <?php foreach ($f['files'] as $nf): ?>
          <li><?= $nf['status'] === 'fetched' ? '<a href="/settings/skills-inventory/nqr/' . (int) $nf['id'] . '" target="_blank" rel="noopener"><b>' . e($nf['title']) . '</b></a>' : '<b>' . e($nf['title']) . '</b>' ?>
            <span class="muted">· NSQF level <?= e((string) ($nf['level'] ?? '?')) ?> · <?= e((string) $nf['sector']) ?></span>
            <?= $nf['status'] === 'failed' ? '<span class="chip bad">not downloaded: ' . e((string) $nf['error']) . '</span>' : '' ?>
            · <a href="<?= e((string) $nf['page_url']) ?>" target="_blank" rel="noopener">on the register</a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>

    <h3>Skills</h3>
    <?php if (!$f['skills']): ?><p class="small muted">None yet.</p><?php else: ?>
      <div class="table-wrap"><table class="list">
        <thead><tr><th>Skill</th><th>Wordings kept <span class="hint">(CVs found in)</span></th><th>Dropped <span class="hint">(not in enough CVs)</span></th></tr></thead>
        <tbody><?php foreach ($f['skills'] as $s): $hits = (array) json_decode((string) $s['cv_hits'], true); $dropped = (array) json_decode((string) $s['dropped'], true); ?>
          <tr><td><b><?= e($s['skill']) ?></b><br><span class="small muted"><?= e(str_replace(['nqr', 'cv', 'ai', ','], ['official file', 'our CVs', 'Claude', ' + '], (string) $s['sources'])) ?></span>
              <?= $s['level_hint'] ? '<br><span class="small muted">Level: ' . e($s['level_hint']) . '</span>' : '' ?></td>
            <td class="small"><?php foreach ((array) json_decode((string) $s['terms'], true) as $t): ?><span class="chip"><?= e($t) ?> <span class="muted"><?= (int) ($hits[$t] ?? 0) ?></span></span> <?php endforeach; ?></td>
            <td class="small muted"><?= e(implode(', ', array_map(fn ($t, $n) => "$t ($n)", array_keys($dropped), $dropped))) ?: '–' ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </details>
<?php endforeach; ?>
