<?php /** @var list<array> $entries @var list<array> $latin */ ?>
<div class="page-head">
  <div><p class="eyebrow">Settings › System</p><h1>Recent errors</h1>
    <p class="muted">The last errors the server recorded, newest first. When a page says "Something went wrong. Reference abc123", the same reference is here. Read-only.</p></div>
  <div class="actions"><a class="btn ghost" href="/settings/system">Back to Settings</a></div>
</div>
<div class="card" id="text-encoding" style="margin-bottom:12px"><p style="margin:0"><b>Text encoding:</b> <?php if (!$latin): ?>every text column stores any language and symbol (utf8mb4).<?php else: ?><?= count($latin) ?> column<?= count($latin) === 1 ? '' : 's' ?> still use an older encoding, which cannot hold symbols such as ₹ or Tamil letters:<?php endif; ?></p>
  <?php if ($latin): ?><p class="small" style="margin:6px 0 0"><?= e(implode(', ', array_map(fn ($x) => $x['t'] . '.' . $x['c'] . ' (' . $x['k'] . ')', $latin))) ?></p><?php endif; ?></div>
<?php if (!$entries): ?>
  <div class="card empty">No errors recorded.</div>
<?php else: ?>
  <div class="table-wrap"><table class="list compact">
    <thead><tr><th>When</th><th>Reference</th><th>What went wrong</th></tr></thead>
    <tbody><?php foreach ($entries as $x): ?>
      <tr>
        <td class="small" style="white-space:nowrap"><?= e(nice_date(date('Y-m-d H:i:s', strtotime($x['at'])), true)) ?></td>
        <td class="small"><code><?= e($x['ref']) ?></code></td>
        <td class="small"><b><?= e(mb_strimwidth($x['message'], 0, 300, '…')) ?></b><br><span class="muted"><?= e($x['type']) ?> · <?= e($x['where']) ?></span>
          <details><summary class="small muted">Where in the code</summary><pre class="small" style="white-space:pre-wrap;margin:6px 0 0"><?= e($x['trace']) ?></pre></details></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
<?php endif; ?>