<?php /** WhatsApp conversations (1 Dec 2026, its own menu). Unread in bold, read in regular; a click opens the conversation. @var array $rows @var array $others @var int $days @var ?int $next @var int $older_rows @var int $older_others */
// 19 Dec 2026: the last 3 days first, then "See more": 7, 15, 30 days, then all. Unread conversations always show.
$span = fn (int $d): string => $d === 0 ? 'all' : ($d === 1 ? 'today' : 'the last ' . $d . ' days');
$more = function (string $anchor, int $hidden) use ($next, $span): string {
    if ($next === null || $hidden === 0) {
        return '';
    }
    return '<p class="wa-more"><a class="btn ghost small" href="/whatsapp?days=' . $next . '#' . $anchor . '">See more: ' . ($next === 0 ? 'all' : e($span($next))) . '</a> <span class="small muted">' . $hidden . ' older not shown</span></p>';
};
$when = function (string $dt): string {
    $t = strtotime($dt);
    if (date('Y-m-d', $t) === date('Y-m-d')) {
        return date('g:i a', $t);
    }
    return date('Y', $t) === date('Y') ? date('j M', $t) : date('j M Y', $t);
};
?>
<div class="page-head">
  <div><p class="eyebrow">Candidates</p><h1>WhatsApp</h1>
    <p class="muted">Candidates' WhatsApp messages and button taps, newest first. Unread ones are in bold. Email replies are under Email inbox.</p></div>
  <?php if ((\Eshcol\Ats\Auth::user()['role'] ?? '') === 'owner'): ?><div class="actions"><a class="btn ghost" href="/whatsapp/lists">Message an Excel list</a></div><?php endif; ?>
</div>
<p class="small muted" id="inbox" style="margin:0 0 8px">Showing <?= e($span($days)) ?><?= $days !== 0 ? ', and every unread one' : '' ?>.</p>
<?php if (!$rows): ?>
  <div class="card empty"><?= $older_rows ? 'No WhatsApp messages from candidates in ' . e($span($days)) . '.' : 'No WhatsApp messages from candidates yet. When a candidate writes to +91 81228 12340, it appears here.' ?></div>
  <?= $more('inbox', $older_rows) ?>
<?php else: ?>
  <?php $unread = count(array_filter($rows, fn ($r) => (int) $r['unread'] > 0)); ?>
  <form method="post" action="/whatsapp/read"><?= csrf() ?><input type="hidden" name="days" value="<?= (int) $days ?>">
  <div class="inbox-tools">
    <label class="inbox-tick-all"><input type="checkbox" data-check-all="c[]"> Tick all</label>
    <button class="btn ghost small" type="submit">Mark ticked as read</button>
    <button class="btn ghost small" type="submit" name="all" value="1"<?= $unread ? '' : ' disabled' ?>>Mark all as read</button>
    <span class="small muted"><?= $unread ? $unread . ' unread' : 'All read' ?></span>
  </div>
  <div class="card inbox">
    <?php foreach ($rows as $r): $u = (int) $r['unread'] > 0; ?>
      <div class="inbox-item">
      <input type="checkbox" class="inbox-tick" name="c[]" value="<?= (int) $r['candidate_id'] ?>" aria-label="Tick <?= e($r['full_name'] ?: 'Candidate') ?>">
      <a class="inbox-row<?= $u ? ' is-unread' : '' ?>" id="m-<?= (int) $r['candidate_id'] ?>" href="/whatsapp/<?= (int) $r['candidate_id'] ?>#bottom">
        <span class="inbox-dot" aria-hidden="true"></span>
        <span class="inbox-who"><span class="inbox-name"><?= e($r['full_name'] ?: 'Candidate') ?></span>
          <?php if ($r['role_title']): ?><span class="inbox-role"><?= e($r['role_title']) ?></span><?php endif; ?></span>
        <span class="inbox-text"><?php if ($r['removal'] === 'asked'): ?><span class="chip flag">may want removal</span> <?php endif; ?><?= $r['direction'] === 'out' ? 'You: ' : '' ?><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $r['body']), 0, 140, '…')) ?></span>
        <span class="inbox-when"><?= e($when((string) $r['received_at'])) ?><?php if ($u): ?><span class="visually-hidden">, unread</span><?php endif; ?></span>
      </a>
      </div>
    <?php endforeach; ?>
  </div>
  </form>
  <?= $more('inbox', $older_rows) ?>
<?php endif; ?>

<?php if (!empty($others) || !empty($older_others)): // 2 Dec 2026: numbers that are on no candidate, so their messages are not lost
  $fmt = fn (string $n): string => '+91 ' . substr($n, 0, 5) . ' ' . substr($n, 5); ?>
  <section class="wa-others" id="others" aria-labelledby="others-h">
    <h2 id="others-h">From numbers not in Recruit</h2>
    <p class="muted"><?= e(ucfirst($span($days))) ?>, from numbers that aren't on any candidate: someone new, someone writing from another number, or your own tests. Reply from your phone. Once the person is in Recruit with this number, their next messages come into a conversation above.</p>
    <div class="card inbox">
      <?php foreach ($others as $o): $last = array_values(array_filter($o['messages'], fn ($m) => empty($m['auto'])))[0] ?? ['body' => '', 'at' => $o['last_at']]; ?>
        <details class="wa-other">
          <summary class="inbox-row">
            <span class="inbox-dot" aria-hidden="true"></span>
            <span class="inbox-who"><span class="inbox-name"><?= e($o['name'] ?: 'Name not known') ?></span>
              <span class="inbox-role"><?= e($fmt($o['number'])) ?><?= $o['count'] > 1 ? ' · ' . (int) $o['count'] . ' messages' : '' ?></span></span>
            <span class="inbox-text"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $last['body']), 0, 140, '…')) ?></span>
            <span class="inbox-when"><?= e($when((string) $o['last_at'])) ?></span>
          </summary>
          <div class="wa-other-body">
            <?php if ($o['candidate_id']): ?>
              <p>This number is now on <a href="/candidates/<?= (int) $o['candidate_id'] ?>"><?= e($o['candidate_name'] ?: 'a candidate') ?></a>.</p>
            <?php endif; ?>
            <ul class="wa-other-list">
              <?php foreach (array_reverse($o['messages']) as $m): ?>
                <li><span class="muted"><?= e(date('j M, g:i a', strtotime((string) $m['at']))) ?></span> <?= !empty($m['auto']) ? '<i class="muted">' . e((string) $m['body']) . '</i>' : nl2br(e((string) $m['body'])) ?></li>
              <?php endforeach; ?>
            </ul>
            <?php if ($o['count'] > count(array_filter($o['messages'], fn ($m) => empty($m['auto'])))): ?><p class="muted">Only the last <?= count($o['messages']) ?> are shown here. Older ones are on your phone.</p><?php endif; ?>
          </div>
        </details>
      <?php endforeach; ?>
      <?php if (!$others): ?><p class="small muted" style="padding:13px 18px;margin:0">None in <?= e($span($days)) ?>.</p><?php endif; ?>
    </div>
    <?= $more('others', (int) $older_others) ?>
  </section>
<?php endif; ?>
