<?php /** One Excel list (1 Jan 2027). @var array $list @var int $n @var array $next @var array $people @var ?array $template @var int $waiting @var string $goesAt @var bool $live */
use Eshcol\Ats\Services\WaLists;
$id = (int) $list['id'];
$fmt = fn (string $x): string => preg_match('/^\d{10}$/', $x) ? '+91 ' . substr($x, 0, 5) . ' ' . substr($x, 5) : $x;
$answers = ['interested' => 'Interested', 'not_interested' => 'Not interested', 'stop' => 'Said STOP', 'replied' => 'Replied'];
$count = fn (callable $f): int => count(array_filter($people, $f));
$approved = $template && $template['status'] === 'APPROVED';
$later = strtotime($goesAt) > time() + 60;
$state = function (array $p): string {
    if ($p['queue_id'] === null) {
        return $p['skip_reason'] !== null ? 'Left out: ' . $p['skip_reason'] : 'Ready';
    }
    return match (true) {
        in_array($p['q_status'], ['failed', 'cancelled'], true) || $p['dlr_status'] === 'failed' => 'Not delivered' . ($p['last_error'] ? ': ' . $p['last_error'] : ''),
        $p['q_status'] === 'sent' => ['delivered' => 'Delivered', 'read' => 'Read'][$p['dlr_status'] ?? ''] ?? 'Sent',
        $p['q_status'] === 'outbox' => 'Written to the outbox (test copy)',
        default => 'Waiting to go',
    };
};
?>
<p><a href="/whatsapp/lists">‹ Excel lists</a></p>
<div class="page-head"><div><p class="eyebrow">WhatsApp list</p><h1><?= e($list['name']) ?></h1>
  <p class="muted"><?= $list['role_title'] ? '<a href="/roles/' . (int) $list['role_id'] . '">' . e($list['role_title']) . '</a> · ' : '' ?>From: <?= e($list['source']) ?> · Template: <?= e($list['template']) ?></p></div></div>

<p><b><?= count($people) ?></b> in the sheet · <b><?= $count(fn ($p) => $p['q_status'] === 'sent') ?></b> sent · <b><?= $count(fn ($p) => $p['answer'] === 'interested') ?></b> interested · <b><?= $count(fn ($p) => $p['queue_id'] === null && $p['skip_reason'] === null && $p['answer'] === null) ?></b> ready · <b><?= $count(fn ($p) => $p['queue_id'] === null && $p['skip_reason'] !== null) ?></b> left out</p>

<?php if (!$approved): ?>
  <div class="card sand"><b>Meta has not approved this template yet<?= $template ? ' (' . e(strtolower($template['status'])) . ')' : '' ?>.</b> Nothing can be sent until it does.
    <form method="post" action="/whatsapp/lists" style="margin-top:8px"><?= csrf() ?><input type="hidden" name="list" value="<?= $id ?>"><button class="btn small" type="submit" name="sync" value="1">Check with Meta</button></form></div>
<?php elseif ($waiting): ?>
  <div class="card sand"><b><?= $waiting ?> waiting to go.</b> The next batch can be sent once these have gone.
    <form method="post" action="/whatsapp/lists/<?= $id ?>/cancel" style="margin-top:8px"><?= csrf() ?><button class="btn ghost small" type="submit">Stop the ones not sent yet</button></form></div>
<?php elseif ($next): $c = count($next); ?>
  <section class="card" aria-labelledby="wl-next"><h2 id="wl-next">Next batch: <?= $c ?> <?= $c === 1 ? 'person' : 'people' ?></h2>
    <form method="get" action="/whatsapp/lists/<?= $id ?>" class="actions" style="margin:0 0 10px"><label for="wl-size">How many</label> <input type="number" id="wl-size" name="n" min="1" max="<?= WaLists::BATCH_MAX ?>" value="<?= (int) $n ?>" style="width:84px"> <button class="btn ghost small" type="submit">Show</button></form>
    <p class="small"><?= e(implode(', ', array_map(fn ($p) => ($p['name'] !== '' ? $p['name'] : $fmt((string) $p['number'])) . ($p['area'] ? ' (' . $p['area'] . ')' : ''), $next))) ?></p>
    <h3>How it reads</h3>
    <div style="white-space:pre-wrap;border:1px solid var(--line);border-radius:8px;padding:12px;background:var(--white)"><?= e(preg_replace('/\{\{\s*1\s*\}\}/', WaLists::niceName((string) $next[0]['name']), (string) $template['body'])) ?></div>
    <p class="small muted">Meta charges your card for each message delivered.<?= $later ? ' These would go on ' . e(date('j M', strtotime($goesAt))) . ' from ' . e(date('g:i a', strtotime($goesAt))) . ', not at night.' : '' ?></p>
    <?php if (!$live): ?><p class="small"><b>WhatsApp sending is switched off.</b></p><?php endif; ?>
    <form method="post" action="/whatsapp/lists/<?= $id ?>/send"><?= csrf() ?><?php foreach ($next as $p): ?><input type="hidden" name="p[]" value="<?= (int) $p['id'] ?>"><?php endforeach; ?>
      <button class="btn primary" type="submit" data-confirm-click="Send this WhatsApp to <?= $c ?> <?= $c === 1 ? 'person' : 'people' ?>?">Send to <?= $c ?> <?= $c === 1 ? 'person' : 'people' ?></button></form>
  </section>
<?php else: ?>
  <div class="card">Nobody left to message on this list.</div>
<?php endif; ?>

<h2 style="margin-top:20px">Everyone on the list</h2>
<div class="table-wrap"><table class="list compact"><thead><tr><th>Name</th><th>Number</th><th>Area</th><th>Message</th><th>Their answer</th></tr></thead><tbody>
  <?php foreach ($people as $p): ?>
    <tr id="p-<?= (int) $p['id'] ?>"><td><?= $p['candidate_id'] ? '<a href="/candidates/' . (int) $p['candidate_id'] . '">' . e($p['name'] !== '' ? $p['name'] : 'In Recruit') . '</a>' : e($p['name'] !== '' ? $p['name'] : '–') ?></td>
      <td><?= e($fmt((string) $p['number'])) ?></td><td><?= e($p['area'] ?? '–') ?></td><td><?= e($state($p)) ?></td>
      <td><?= $p['answer'] ? '<b>' . e($answers[$p['answer']]) . '</b>' : '–' ?><?php foreach ($p['wrote'] as $w): ?><br><span class="small"><?= e($w['body'] !== null && $w['body'] !== '' ? $w['body'] : ($w['kind'] === 'image' ? 'Sent a photo: see it on your phone' : 'Sent a ' . $w['kind'] . ': see it on your phone')) ?></span> <span class="small muted"><?= e(nice_date($w['received_at'], true)) ?></span><?php endforeach; ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div>

<form method="post" action="/whatsapp/lists/<?= $id ?>/delete" style="margin-top:20px"><?= csrf() ?><button class="btn ghost small" type="submit" data-confirm-click="Delete this list with its names, numbers and answers? It cannot be undone.">Delete this list</button></form>
