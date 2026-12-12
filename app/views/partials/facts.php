<?php
/**
 * Facts for candidates (12 Dec 2026): what Recruit may tell a candidate who asks on WhatsApp or by email.
 * @var array $facts ['scope' => 'role'|'client', 'id' => int, 'own' => rows, 'all' => forRole() rows (positions only),
 *                    'gaps' => open questions (positions only), 'filled_at' => ?string, 'has_jd' => bool]
 */
$keys = \Eshcol\Ats\Services\CandidateFacts::KEYS;
$isRole = $facts['scope'] === 'role';
$fromLabel = ['jd' => 'from the job description', 'you' => 'typed by you', 'answer' => 'your answer to a question'];
$inherited = $isRole ? array_values(array_filter($facts['all'] ?? [], fn ($f) => $f['from'] !== 'position')) : [];
?>
<div class="card" id="facts">
  <h2><?= $isRole ? 'Facts for candidates' : 'Facts for candidates on all positions' ?></h2>
  <p class="small muted" style="margin:0 0 8px"><?= $isRole
      ? 'What Recruit may tell a candidate who asks about this position (office or home, hours, benefits…). Your lines win over the job description\'s, and over the client\'s. The client\'s name is never told before the candidate is Shortlisted.'
      : 'These hold for every position of this client unless a position has its own line of the same kind. Never write fees or terms here: candidates may be told these.' ?></p>
  <?php if ($facts['own']): ?>
    <ul class="req-list">
      <?php foreach ($facts['own'] as $f): ?>
        <li><span class="chip<?= $f['source'] === 'jd' ? ' sand' : '' ?>"><?= e($keys[$f['fact_key']] ?? 'Other') ?></span> <?= e($f['body']) ?>
          <span class="small muted"> · <?= e($fromLabel[$f['source']] ?? '') ?></span>
          <form method="post" action="/facts/<?= (int) $f['id'] ?>/remove" style="display:inline"><?= csrf() ?><button class="btn link small" type="submit">Take out</button></form></li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p class="small muted" style="margin:0 0 6px"><?= $isRole ? ($facts['has_jd'] ? ($facts['filled_at'] ? 'The job description gave nothing more for candidates.' : 'Recruit reads the job description within 15 minutes and fills these.') : 'No job description yet.') : 'None yet.' ?></p>
  <?php endif; ?>
  <?php if ($inherited): ?>
    <p class="small" style="margin:8px 0 4px"><b>Also told, from <?= count(array_filter($inherited, fn ($f) => $f['from'] === 'client')) ? 'the client and ' : '' ?>Recruit's details:</b></p>
    <ul class="req-list small muted"><?php foreach ($inherited as $f): ?><li><?= e($keys[$f['key']] ?? 'Other') ?>: <?= e($f['body']) ?> <span>(<?= $f['from'] === 'client' ? 'client' : 'Recruit\'s details' ?>)</span></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php if (!empty($facts['gaps'])): ?>
    <p class="small" style="margin:10px 0 4px"><b>Questions candidates asked that Recruit could not answer:</b></p>
    <ul class="req-list small"><?php foreach ($facts['gaps'] as $g): ?><li><?= e($g['missing']) ?><?= (int) $g['times'] > 1 ? ' <span class="muted">(' . (int) $g['times'] . ' times)</span>' : '' ?>
      <form method="post" action="/facts/gaps/<?= (int) $g['id'] ?>/done" style="display:inline"><?= csrf() ?><button class="btn link small" type="submit" title="Answered with a fact below, or not one to answer">Done</button></form></li><?php endforeach; ?></ul>
    <p class="small muted" style="margin:0 0 6px">Add the answer below once; the next candidate who asks gets it.</p>
  <?php endif; ?>
  <form method="post" action="/<?= $isRole ? 'roles' : 'clients' ?>/<?= (int) $facts['id'] ?>/facts" class="fact-add" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:8px"><?= csrf() ?>
    <select name="fact_key" aria-label="Kind of fact"><?php foreach ($keys as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
    <input type="text" name="body" maxlength="600" required style="flex:1;min-width:240px" aria-label="The fact, as a candidate should be told it" placeholder="<?= $isRole ? 'e.g. Hybrid: 3 days from the office, 2 days from home.' : 'e.g. No accommodation is provided.' ?>">
    <button class="btn small" type="submit">Add</button>
  </form>
  <?php if ($isRole && $facts['has_jd']): ?>
    <form method="post" action="/roles/<?= (int) $facts['id'] ?>/facts/fill" style="margin-top:6px"><?= csrf() ?>
      <button class="btn small ghost" type="submit">Read the job description again</button>
      <span class="small muted"><?= $facts['filled_at'] ? 'Last read ' . e(nice_date($facts['filled_at'], true)) . '. ' : '' ?>Facts from it can be undone on Reports › Changed by Recruit.</span>
    </form>
  <?php endif; ?>
</div>
