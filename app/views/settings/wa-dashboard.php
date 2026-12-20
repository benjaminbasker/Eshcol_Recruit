<?php /** Settings › WhatsApp dashboard (19 Dec 2026; charts added the same night; "Weekly edition" design 20 Dec 2026). @var array $dash @var string $provider_name @var bool $live @var int $queued @var int $held */
$t = $dash['totals'];
$tot = (int) $t['total'];
$pct = static fn (int $n, int $of): string => $of > 0 ? round(100 * $n / $of) . '%' : '–';
$names = ['application_received' => 'Application received', 'questions_request' => 'A few questions', 'questions_request_v2' => 'A few questions', 'call_request' => 'Ask for a call', 'missed_call' => 'We tried to call you',
    'interview_choose_time' => 'Interview: choose your time', 'interview_invite' => 'Interview fixed', 'interview_rescheduled' => 'Interview rescheduled', 'interview_reminder' => 'Interview-day reminder',
    'selected' => 'Selected', 'selected_v2' => 'Selected', 'not_selected' => 'Not selected', 'joining_reminder' => 'Joining reminder', 'interest_profile_jd' => 'Interested: profile and JD'];
$periods = [1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
$titles = [1 => 'WhatsApp today', 7 => 'WhatsApp this week', 30 => 'WhatsApp this month', 90 => 'WhatsApp, last 90 days'];
$nDays = (int) $dash['days'];
// The four results, in reading order: read is a delivered one that was opened.
$parts = static fn (array $c): array => ['read' => (int) $c['read'], 'del' => (int) $c['delivered'] - (int) $c['read'], 'pend' => (int) $c['pending'], 'fail' => (int) $c['failed']];
$label = ['read' => 'Read', 'del' => 'Delivered, not read yet', 'pend' => 'No report yet', 'fail' => 'Failed'];
$row = static function (array $c) use ($pct): string {
    return '<td>' . (int) $c['total'] . '</td><td>' . (int) $c['delivered'] . ' <span class="muted">(' . $pct((int) $c['delivered'], (int) $c['total']) . ')</span></td>'
        . '<td>' . (int) $c['read'] . ' <span class="muted">(' . $pct((int) $c['read'], (int) $c['total']) . ')</span></td>'
        . '<td>' . (int) $c['failed'] . ' <span class="muted">(' . $pct((int) $c['failed'], (int) $c['total']) . ')</span></td><td>' . (int) $c['pending'] . '</td>';
};
$head = '<thead><tr><th>%s</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Failed</th><th>No report yet</th></tr></thead>';
/** A bar split by result, as long as the whole track. */
$split = static function (array $c, string $what, int $h = 14) use ($parts, $label): string {
    $n = max(1, (int) $c['total']);
    $s = '<div class="wk-line" style="height:' . $h . 'px" role="img" aria-label="' . e($what . ': ' . (int) $c['total'] . ' sent') . '">';
    foreach ($parts($c) as $k => $v) {
        if ($v > 0) {
            $s .= '<i class="wk-' . $k . '" style="width:' . round(100 * $v / $n, 2) . '%" title="' . e($what . ': ' . $label[$k] . ' ' . $v . ' of ' . $c['total']) . '"></i>';
        }
    }
    return $s . '</div>';
};
$days = $dash['by_day'];
$first = array_key_first($days);
$last = array_key_last($days);
$range = $first === $last ? date('j M Y', strtotime($last)) : date('j', strtotime($first)) . (date('M', strtotime($first)) !== date('M', strtotime($last)) ? ' ' . date('M', strtotime($first)) : '') . '–' . date('j M Y', strtotime($last));
$max = max([1, ...array_values(array_map(fn ($d) => (int) $d['total'], $days))]);
$busy = array_keys(array_filter($days, fn ($d) => $tot && (int) $d['total'] === $max));
$sources = $dash['by_source'];
$srcColour = ['wk-d', 'wk-r', 'wk-w', 'wk-f'];
$recruitTotal = array_sum(array_map(fn ($c) => (int) $c['total'], $dash['by_template']));
$tplMax = $dash['by_template'] ? max(array_map(fn ($c) => (int) $c['total'], $dash['by_template'])) : 1;
$catTotal = array_sum($dash['categories']);
$catMax = $dash['categories'] ? max($dash['categories']) : 1;
$failTotal = array_sum($dash['reasons']);
?>
<style>
.wk { --wk-ink: #182d45; --wk-cream: #fffcf4; --wk-orange: #ff5b27; --wk-sky: #c7e4ff; --wk-blue: #387bbd; --wk-navy: #152e51; --wk-amber: #f7ab19; --wk-red: #e13645; --wk-mut: #576171;
  background: var(--wk-cream); color: var(--wk-ink); border-radius: 14px; padding: 4px 28px 22px; max-width: 1390px; font-variant-numeric: tabular-nums; }
.wk .muted, .wk small, .wk .wk-sub { color: var(--wk-mut); }
.wk-sub { font-size: 13.5px; margin: 4px 0 0; }
.wk-title { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 22px 0; border-bottom: 1px solid #d6dbe1; margin-bottom: 18px; }
.wk .wk-title h1 { font-size: clamp(26px, 3vw, 40px); letter-spacing: -1.4px; line-height: 1.15; font-weight: 800; margin: 0; color: var(--wk-ink); }
.wk-title .eyebrow a { color: var(--wk-mut); }
.wk-when { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.wk-pill { display: inline-flex; align-items: center; gap: 7px; border-radius: 50px; background: var(--wk-sky); padding: 6px 12px; font-size: 13px; font-weight: 650; color: var(--wk-ink); text-decoration: none; }
a.wk-pill { background: transparent; border: 1px solid #c9d3de; }
a.wk-pill:hover, a.wk-pill:focus-visible { border-color: var(--wk-ink); }
.wk-pill.on { background: var(--wk-ink); color: #fff; }
.wk-dot { width: 8px; height: 8px; border-radius: 50%; background: #008650; }
.wk-dot.off { background: #a4a5b1; }
.wk-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 14px; }
.wk-grid > section { grid-column: span 12; min-width: 0; padding: 20px 0; border-top: 2px solid var(--wk-ink); }
.wk-grid > .s4 { grid-column: span 4; } .wk-grid > .s5 { grid-column: span 5; } .wk-grid > .s6 { grid-column: span 6; } .wk-grid > .s7 { grid-column: span 7; } .wk-grid > .s8 { grid-column: span 8; }
.main .page .wk .wk-grid :is(h2, h3) { color: var(--wk-ink); }
.wk .wk-grid h2 { font-size: 21px; letter-spacing: -.5px; line-height: 1.2; margin: 0 0 6px; color: var(--wk-ink); }
.wk h3 { font-size: 15.5px; margin: 0; }
.wk-caps { font-weight: 700; font-size: 11px; line-height: 1.5; text-transform: uppercase; letter-spacing: 1.3px; }
.wk-grid > .wk-bright { background: var(--wk-orange); color: #221e19; border: 0; border-radius: 6px; padding: 24px; display: flex; flex-direction: column; justify-content: space-between; min-height: 290px; }
.main .page .wk .wk-grid .wk-bright h2 { color: #221e19; }
.wk-big { font-size: clamp(90px, 10vw, 150px); font-weight: 750; letter-spacing: -.08em; line-height: 1; }
.wk-bright hr { border: 0; border-top: 1px solid currentColor; margin: 17px 0; }
.wk-grid > .wk-pale { background: var(--wk-sky); border: 0; border-radius: 6px; padding: 24px; }
.wk-between { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
.wk-cols { height: 187px; display: flex; align-items: flex-end; gap: 4%; margin: 32px 0 30px; background: repeating-linear-gradient(to top, #20375520 0 1px, transparent 1px 25%); }
.wk-cols.many { gap: 2px; }
.wk-col { height: 100%; flex: 1; position: relative; display: flex; align-items: center; justify-content: flex-end; flex-direction: column; min-width: 0; }
.wk-col i { width: 74%; max-width: 59px; background: var(--wk-ink); border-radius: 5px 5px 0 0; min-height: 2px; }
.wk-cols.many .wk-col i { width: 100%; border-radius: 2px 2px 0 0; }
.wk-col i.peak { background: var(--wk-orange); }
.wk-col b { margin-bottom: 4px; font-size: 14px; }
.wk-col span { position: absolute; top: 104%; font-size: 12px; white-space: nowrap; }
.wk-summary { display: grid; grid-template-columns: repeat(5, 1fr); gap: 10px; }
.wk-grid > .wk-summary { border-bottom: 2px solid var(--wk-ink); }
.wk-summary > div { padding: 0 16px; border-left: 1px solid #d6dbe1; }
.wk-summary > div:first-child { border: 0; padding-left: 0; }
.wk-summary span { font-weight: 600; font-size: 14px; display: block; }
.wk-summary b { font-size: 30px; display: block; letter-spacing: -1px; line-height: 1.2; }
.wk-summary small { font-size: 13px; }
.wk .bad, .wk .bad b { color: #c32a3e; }
.wk-line { display: flex; overflow: hidden; border-radius: 9px; background: #86869820; margin: 10px 0 14px; }
.wk-line i { display: block; height: 100%; }
.wk-read { background: var(--wk-navy); } .wk-del { background: var(--wk-blue); } .wk-pend { background: var(--wk-amber); } .wk-fail { background: var(--wk-red); }
.wk-d { background: var(--wk-blue); } .wk-r { background: var(--wk-navy); } .wk-w { background: var(--wk-amber); } .wk-f { background: var(--wk-red); }
.wk i.k { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 7px; }
.wk-detail { margin-top: 16px; }
.wk-rule { padding: 13px 0; border-bottom: 1px solid #d6dbe1; }
.wk-rule:last-child { border: 0; }
.wk-count { font-size: 20px; font-weight: 700; min-width: 42px; text-align: center; background: var(--wk-sky); padding: 6px; border-radius: 12px; }
.wk details { margin-top: 14px; }
.wk summary { cursor: pointer; font-size: 13px; color: #c8390e; font-weight: 650; }
.wk-scroll { overflow-x: auto; }
.wk table { width: 100%; border-collapse: collapse; white-space: nowrap; font-size: 14px; margin-top: 8px; }
.wk td, .wk th { text-align: right; padding: 10px 9px; border-bottom: 1px solid #d6dbe1; }
.wk th { font-weight: 700; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: var(--wk-mut); }
.wk td:first-child, .wk th:first-child { text-align: left; padding-left: 0; }
.wk-pale table td, .wk-pale table th { border-color: #9cc4e8; }
.wk-foot { font-size: 13px; color: var(--wk-mut); padding: 18px 0 0; margin: 0; }
@media (max-width: 930px) {
  .wk { padding: 4px 18px 18px; }
  .wk-grid > section { grid-column: span 12 !important; }
  .wk-grid > .wk-bright { min-height: auto; }
  .wk-big { font-size: 90px; }
  .wk-summary { grid-template-columns: repeat(3, 1fr); row-gap: 18px; }
  .wk-summary > div:nth-child(4) { border: 0; padding-left: 0; }
}
@media (max-width: 610px) {
  .wk-summary { grid-template-columns: 1fr 1fr; }
  .wk-summary > div { border: 0; padding-left: 0; }
  .wk-col span { font-size: 10px; }
  .wk-grid > .wk-bright, .wk-grid > .wk-pale { padding: 17px; }
}
</style>

<div class="wk">
  <div class="wk-title">
    <div>
      <p class="eyebrow"><a href="/settings">Settings</a> › <a href="/settings/whatsapp">WhatsApp</a> › Dashboard</p>
      <h1><?= e($titles[$nDays] ?? 'WhatsApp dashboard') ?></h1>
      <p class="wk-sub">+91 81228 12340 · <?= $queued ?> waiting to go · <?= $held ?> held for a template</p>
    </div>
    <div class="wk-when">
      <b style="margin-right:4px"><?= e($range) ?></b>
      <span class="wk-pill"><i class="wk-dot<?= $live ? '' : ' off' ?>"></i>Via <?= e($provider_name) ?><?= $live ? '' : ' (sending off)' ?></span>
    </div>
  </div>
  <p class="wk-when" style="margin:0 0 18px">
    <?php foreach ($periods as $d => $lb): ?><?= $nDays === $d ? '<span class="wk-pill on" aria-current="true">' . e($lb) . '</span>' : '<a class="wk-pill" href="/settings/whatsapp/dashboard?days=' . $d . '">' . e($lb) . '</a>' ?><?php endforeach; ?>
  </p>

  <div class="wk-grid">
    <section class="s4 wk-bright">
      <div class="wk-caps">WhatsApp · <?= e($periods[$nDays] ?? '') ?></div>
      <div><div class="wk-big"><?= $tot ?></div><h2>message<?= $tot === 1 ? '' : 's' ?> sent</h2></div>
      <div><hr><div class="wk-between"><b><?= (int) $t['delivered'] ?> delivered</b><b><?= $pct((int) $t['delivered'], $tot) ?></b></div></div>
    </section>

    <?php if (count($days) > 1): $many = count($days) > 15; ?>
    <section class="s8 wk-pale">
      <h2>Messages by day</h2>
      <p class="wk-sub"><?php if (!$tot): ?>Nothing sent in this period.<?php elseif (count($busy) === 1): ?>Busiest day: <?= e(date('D j M', strtotime($busy[0]))) ?>, with <?= $max ?> of <?= $tot ?>.<?php else: ?>Busiest days: <?= e(implode(', ', array_map(fn ($d) => date('D j', strtotime($d)), $busy))) ?>, with <?= $max ?> each.<?php endif; ?></p>
      <div class="wk-cols<?= $many ? ' many' : '' ?>" role="img" aria-label="Messages sent each day">
        <?php $i = 0; $n = count($days); foreach ($days as $day => $c): $v = (int) $c['total']; ?>
          <div class="wk-col" title="<?= e(date('D j M', strtotime($day)) . ': ' . $v . ' sent, ' . (int) $c['delivered'] . ' delivered, ' . (int) $c['read'] . ' read, ' . (int) $c['failed'] . ' failed, ' . (int) $c['pending'] . ' no report yet') ?>">
            <?php if ($v && (!$many || $v === $max)): ?><b><?= $v ?></b><?php endif; ?>
            <i class="<?= $v && $v === $max ? 'peak' : '' ?>" style="height:<?= round($v / $max * 88, 1) ?>%"></i>
            <?php if (!$many || $i % 7 === ($n - 1) % 7): ?><span><?= e($n <= 7 ? date('D j', strtotime($day)) : date('j M', strtotime($day))) ?></span><?php endif; ?>
          </div>
        <?php $i++; endforeach; ?>
      </div>
      <details><summary>Show the numbers</summary>
        <div class="wk-scroll"><table><?= sprintf($head, 'Day') ?><tbody>
          <?php foreach (array_reverse($days, true) as $day => $c): ?><tr><td><?= e(date('D j M', strtotime($day))) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
        </tbody></table></div>
      </details>
    </section>
    <?php else: ?>
    <section class="s8 wk-pale">
      <h2>Delivery status</h2>
      <?= $split($t, 'All messages', 20) ?>
      <?php foreach ($parts($t) as $k => $v): ?><div class="wk-between wk-rule"><span><i class="k wk-<?= $k ?>"></i><?= e($label[$k]) ?></span><b><?= $v ?></b></div><?php endforeach; ?>
    </section>
    <?php endif; ?>

    <section class="wk-summary">
      <div><span>Sent</span><b><?= $tot ?></b><small>All senders</small></div>
      <div><span>Delivered</span><b><?= (int) $t['delivered'] ?></b><small><?= $pct((int) $t['delivered'], $tot) ?> of sent</small></div>
      <div><span>Read</span><b><?= (int) $t['read'] ?></b><small><?= $pct((int) $t['read'], $tot) ?> of sent</small></div>
      <div class="<?= $t['failed'] ? 'bad' : '' ?>"><span>Failed</span><b><?= (int) $t['failed'] ?></b><small><?= $pct((int) $t['failed'], $tot) ?> of sent</small></div>
      <div><span>No report yet</span><b><?= (int) $t['pending'] ?></b><small><?= $pct((int) $t['pending'], $tot) ?> of sent</small></div>
    </section>

    <?php if ($sources): ?>
    <section class="s<?= $dash['by_template'] ? 6 : 12 ?>">
      <h2>Who sent them</h2>
      <div class="wk-line" style="height:23px;margin-top:22px" role="img" aria-label="Messages by sender">
        <?php $j = 0; foreach ($sources as $src => $c): ?><i class="<?= $srcColour[$j++ % 4] ?>" style="width:<?= round(100 * (int) $c['total'] / max(1, $tot), 2) ?>%" title="<?= e($src . ': ' . (int) $c['total']) ?>"></i><?php endforeach; ?>
      </div>
      <div class="wk-between" style="flex-wrap:wrap"><?php $j = 0; foreach ($sources as $src => $c): ?><b><i class="k <?= $srcColour[$j++ % 4] ?>"></i><?= e($src) ?> · <?= (int) $c['total'] ?></b><?php endforeach; ?></div>
      <p class="wk-sub" style="margin-top:10px">Meta's reports do not say which app sent a message: anything Recruit did not send is HRMS's, or a reply from the WhatsApp Business app on the phone.</p>
      <details><summary>Delivery by sender</summary>
        <div class="wk-scroll"><table><?= sprintf($head, 'From') ?><tbody>
          <?php foreach ($sources as $src => $c): ?><tr><td><?= e($src) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
        </tbody></table></div>
      </details>
    </section>
    <?php endif; ?>

    <?php if ($dash['by_template']): ?>
    <section class="s<?= $sources ? 6 : 12 ?>">
      <h2>Recruit's messages, by template</h2>
      <p class="wk-sub"><?= $recruitTotal ?> message<?= $recruitTotal === 1 ? '' : 's' ?> across <?= count($dash['by_template']) ?> template<?= count($dash['by_template']) === 1 ? '' : 's' ?></p>
      <?php foreach ($dash['by_template'] as $tpl => $c): ?>
        <div class="wk-between wk-detail"><span><?= e($names[$tpl] ?? $tpl) ?></span><b><?= (int) $c['total'] ?></b></div>
        <div class="wk-line" style="height:12px;margin:8px 0 0"><i class="wk-d" style="width:<?= round(100 * (int) $c['total'] / max(1, $tplMax), 2) ?>%"></i></div>
      <?php endforeach; ?>
      <details><summary>Delivery by template</summary>
        <div class="wk-scroll"><table><?= sprintf($head, 'Template') ?><tbody>
          <?php foreach ($dash['by_template'] as $tpl => $c): ?><tr><td><?= e($names[$tpl] ?? $tpl) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
        </tbody></table></div>
      </details>
    </section>
    <?php endif; ?>

    <?php if ($dash['reasons']): ?>
    <section class="s<?= $dash['categories'] ? 7 : 12 ?>">
      <h2>Why <?= $failTotal ?> message<?= $failTotal === 1 ? '' : 's' ?> failed</h2>
      <p class="wk-sub">Meta's reason for each failure.</p>
      <?php foreach ($dash['reasons'] as $why => $n):
        $why = (string) $why; $code = '';
        if (preg_match('/^(Error \d+):\s*(.+)$/s', $why, $mm)) { $code = $mm[1]; $why = $mm[2]; } ?>
        <div class="wk-rule wk-between"><div style="flex:1;min-width:0"><h3><?= e($why) ?></h3><?php if ($code): ?><small><?= e($code) ?></small><?php endif; ?></div><span class="wk-count"><?= (int) $n ?></span></div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($dash['categories']): ?>
    <section class="s<?= $dash['reasons'] ? 5 : 12 ?>">
      <h2>What Meta counts them as</h2>
      <?php $cc = ['wk-d', 'wk-r', 'wk-w', 'wk-f']; $j = 0; foreach ($dash['categories'] as $cat => $n): ?>
        <div class="wk-between wk-detail"><span><?= e(ucfirst(str_replace('_', ' ', (string) $cat))) ?></span><b><?= (int) $n ?></b></div>
        <div class="wk-line" style="height:12px;margin:8px 0 0"><i class="<?= $cc[$j++ % 4] ?>" style="width:<?= round(100 * $n / max(1, $catMax), 2) ?>%"></i></div>
      <?php endforeach; ?>
      <p class="wk-sub" style="margin-top:14px">Meta bills by category: utility and authentication messages cost less than marketing ones; service replies (within 24 hours of the person writing) are free.<?= $catTotal < $tot ? ' The reports show a category for ' . $catTotal . ' of ' . $tot . ' messages.' : '' ?></p>
    </section>
    <?php endif; ?>

    <?php if (count($days) > 1 && $tot): ?>
    <section class="s12">
      <h2>Delivery status</h2>
      <?= $split($t, 'All messages', 20) ?>
      <?php foreach ($parts($t) as $k => $v): ?><div class="wk-between wk-rule"><span><i class="k wk-<?= $k ?>"></i><?= e($label[$k]) ?></span><b><?= $v ?></b></div><?php endforeach; ?>
    </section>
    <?php endif; ?>
  </div>

  <p class="wk-foot">Every message from +91 81228 12340: Recruit's, HRMS's and the ones from the phone, from Meta's delivery reports. Delivered counts the read ones too. "No report yet" means Meta took it but has not said it reached the phone: the phone is off or out of coverage, the person is not on WhatsApp, or the report is still coming. Read receipts only come from people who have them switched on, and WABridge did not pass them on before 19 Dec.</p>
</div>
