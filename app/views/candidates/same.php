<?php /** Two profiles that look like one person. @var array $pairs */
$who = function (array $p, bool $stays): string {
    return '<a href="/candidates/' . (int) $p['id'] . '"><b>' . e($p['full_name'] ?: 'No name') . '</b></a> <span class="muted">' . e(ref_candidate((int) $p['id'])) . '</span>' . ($stays ? ' <span class="chip yes">Stays</span>' : '')
        . '<br><span class="small">' . e(implode(' at ', array_filter([$p['current_title'], $p['current_company']]))) . '</span><br><span class="small muted">On file since ' . e(nice_date($p['created_at'])) . ($p['stages'] ? '. ' . e($p['stages']) : '') . '</span>';
};
?>
<div class="page-head"><div><p class="eyebrow">Candidates</p><h1>On file twice?</h1>
  <p class="muted">These profiles share an email or a mobile number. Join puts the CVs, messages and notes on one profile and removes the other. It can't be undone.</p></div></div>
<?php if (!$pairs): ?><div class="card"><p class="muted" style="margin:0">Nobody to check.</p></div><?php else: ?>
<form method="post" action="/candidates/same" class="card"><?= csrf() ?>
  <div class="table-wrap"><table class="list">
    <thead><tr><th><span class="visually-hidden">Join</span></th><th>Profile</th><th>Profile</th><th>Why</th><th></th></tr></thead>
    <tbody><?php foreach ($pairs as $p): $k = $p['a']['id'] . '-' . $p['b']['id']; ?>
      <tr>
        <td><?php if ($p['stays']): ?><input type="checkbox" name="pairs[]" value="<?= e($k) ?>"<?= $p['sure'] ? ' checked' : '' ?> aria-label="Join <?= e($p['a']['full_name'] . ' and ' . $p['b']['full_name']) ?>"><?php endif; ?></td>
        <td><?= $who($p['a'], $p['stays'] === (int) $p['a']['id']) ?></td><td><?= $who($p['b'], $p['stays'] === (int) $p['b']['id']) ?></td>
        <td class="small"><?= e($p['why']) ?><?= $p['stays'] ? '' : '<br><span class="muted">Both have their own history, so they can\'t be joined here.</span>' ?></td>
        <td><button class="btn ghost small" type="submit" name="different" value="<?= e($k) ?>">Different people</button></td>
      </tr>
    <?php endforeach; ?></tbody></table></div>
  <div class="actions" style="margin-top:12px"><button class="btn" type="submit" name="join" value="1" data-confirm-click="Join the ticked profiles? This can't be undone.">Join the ticked</button></div>
</form>
<?php endif; ?>
