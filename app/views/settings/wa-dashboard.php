<?php /** Settings › WhatsApp dashboard (19 Dec 2026; charts added the same night). @var array $dash @var string $provider_name @var bool $live @var int $queued @var int $held */
$t = $dash['totals'];
$pct = static fn (int $n, int $of): string => $of > 0 ? round(100 * $n / $of) . '%' : '–';
$names = ['application_received' => 'Application received', 'questions_request' => 'A few questions', 'questions_request_v2' => 'A few questions', 'call_request' => 'Ask for a call', 'missed_call' => 'We tried to call you',
    'interview_choose_time' => 'Interview: choose your time', 'interview_invite' => 'Interview fixed', 'interview_rescheduled' => 'Interview rescheduled', 'interview_reminder' => 'Interview-day reminder',
    'selected' => 'Selected', 'selected_v2' => 'Selected', 'not_selected' => 'Not selected', 'joining_reminder' => 'Joining reminder', 'interest_profile_jd' => 'Interested: profile and JD'];
$periods = [1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
// The four results, in reading order: read is a delivered one that was opened.
$parts = static fn (array $c): array => ['read' => (int) $c['read'], 'del' => (int) $c['delivered'] - (int) $c['read'], 'pend' => (int) $c['pending'], 'fail' => (int) $c['failed']];
$label = ['read' => 'Read', 'del' => 'Delivered, not read yet', 'pend' => 'No report yet', 'fail' => 'Failed'];
/** A stacked bar: $width is its share of the widest bar (%). */
$bar = static function (array $c, float $width, string $what) use ($parts, $label): string {
    $tot = max(1, (int) $c['total']);
    $h = '<div class="wad-stack" style="width:' . max(0.5, $width) . '%" role="img" aria-label="' . e($what) . ': ' . (int) $c['total'] . ' sent">';
    foreach ($parts($c) as $k => $n) {
        if ($n > 0) {
            $h .= '<i class="wad-' . $k . '" style="flex:' . $n . '" title="' . e($what . ': ' . $label[$k] . ' ' . $n . ' of ' . $c['total'] . ' (' . round(100 * $n / $tot) . '%)') . '"></i>';
        }
    }
    return $h . '</div>';
};
$row = static function (array $c) use ($pct): string {
    return '<td class="small">' . (int) $c['total'] . '</td><td class="small">' . (int) $c['delivered'] . ' <span class="muted">(' . $pct((int) $c['delivered'], (int) $c['total']) . ')</span></td>'
        . '<td class="small">' . (int) $c['read'] . ' <span class="muted">(' . $pct((int) $c['read'], (int) $c['total']) . ')</span></td>'
        . '<td class="small">' . (int) $c['failed'] . ' <span class="muted">(' . $pct((int) $c['failed'], (int) $c['total']) . ')</span></td><td class="small">' . (int) $c['pending'] . '</td>';
};
$head = '<thead><tr><th>%s</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Failed</th><th>No report yet</th></tr></thead>';
$legend = '<p class="wad-legend small"><span><i class="wad-read"></i>Read</span><span><i class="wad-del"></i>Delivered, not read yet</span><span><i class="wad-pend"></i>No report yet</span><span><i class="wad-fail"></i>Failed</span></p>';
$days = $dash['by_day'];
$max = max([1, ...array_values(array_map(fn ($d) => (int) $d['total'], $days))]);
?>
<style>
.wad-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 6px 0 12px; }
.wad-legend span { display: inline-flex; align-items: center; gap: 6px; }
.wad-legend i { display: inline-block; width: 12px; height: 12px; border-radius: 3px; }
.wad-read { background: #1F7A45; } .wad-del { background: #7CC796; } .wad-pend { background: #C4BED0; } .wad-fail { background: #C8384B; }
.wad-stack { display: flex; gap: 2px; height: 18px; }
.wad-stack i { display: block; height: 100%; min-width: 3px; }
.wad-stack i:first-child { border-radius: 4px 0 0 4px; } .wad-stack i:last-child { border-radius: 0 4px 4px 0; } .wad-stack i:only-child { border-radius: 4px; }
.wad-pie { display: flex; align-items: center; gap: 32px; flex-wrap: wrap; margin-top: 6px; }
.wad-pie svg { width: 210px; height: 210px; flex: none; }
.wad-pie circle.wad-read { stroke: #1F7A45; } .wad-pie circle.wad-del { stroke: #7CC796; } .wad-pie circle.wad-pend { stroke: #C4BED0; } .wad-pie circle.wad-fail { stroke: #C8384B; }
.wad-pie circle[class]:hover { stroke-width: 8; }
.wad-pie text.big { font-size: 8px; font-weight: 650; fill: var(--ink); font-family: var(--display, inherit); }
.wad-pie text.sub { font-size: 3.2px; fill: var(--muted); }
.wad-pie-key { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: 14px auto 48px 44px; gap: 10px 12px; align-items: center; font-size: 14px; }
.wad-pie-key li { display: contents; }
.wad-pie-key i { width: 14px; height: 14px; border-radius: 3px; display: inline-block; }
.wad-pie-key b { text-align: right; font-variant-numeric: tabular-nums; }
.wad-rows { display: grid; grid-template-columns: minmax(140px, 220px) 1fr 48px; gap: 10px 14px; align-items: center; }
.wad-rows .n { font-size: 13px; text-align: right; color: var(--ink); font-variant-numeric: tabular-nums; }
.wad-rows .l { font-size: 13.5px; }
.wad-rows .track { min-width: 0; }
.wad-one { height: 14px; border-radius: 0 4px 4px 0; min-width: 3px; }
.wad-cols { width: 100%; height: auto; display: block; }
.wad-cols text { font-size: 11px; fill: var(--muted); font-family: inherit; }
.wad-cols .tot { fill: var(--ink); font-weight: 600; }
.wad-cols rect.wad-read { fill: #1F7A45; } .wad-cols rect.wad-del { fill: #7CC796; } .wad-cols rect.wad-pend { fill: #C4BED0; } .wad-cols rect.wad-fail { fill: #C8384B; }
.wad-cols rect.hit { fill: transparent; }
.wad-cols g:hover rect.hit { fill: rgba(121, 70, 178, .07); }
.wad-two { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
@media (max-width: 900px) { .wad-two { grid-template-columns: 1fr; } .tiles.wad-tiles { grid-template-columns: repeat(2, 1fr) !important; } }
details.wad-numbers { margin-top: 12px; } details.wad-numbers summary { cursor: pointer; font-size: 13px; color: var(--grape); }
</style>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › <a href="/settings/whatsapp">WhatsApp</a> › Dashboard</p><h1>WhatsApp dashboard</h1></div></div>

<section class="card" style="max-width:1100px">
  <p class="small" style="margin:0 0 10px">Every message from +91 81228 12340: Recruit's, HRMS's and the ones from the phone, from Meta's delivery reports. Now going through <b><?= e($provider_name) ?></b><?= $live ? '' : ' (sending off)' ?>. <?= $queued ?> waiting to go, <?= $held ?> held for a template.</p>
  <p class="small" style="margin:0 0 14px"><?php foreach ($periods as $d => $lb): ?><?= $dash['days'] === $d ? '<b>' . e($lb) . '</b>' : '<a href="/settings/whatsapp/dashboard?days=' . $d . '">' . e($lb) . '</a>' ?><?= $d !== 90 ? ' · ' : '' ?><?php endforeach; ?></p>
  <div class="tiles wad-tiles" style="grid-template-columns:repeat(5,1fr)">
    <div class="stat"><b><?= (int) $t['total'] ?></b><span>Sent</span></div>
    <div class="stat"><b><?= (int) $t['delivered'] ?></b><span>Delivered, <?= $pct((int) $t['delivered'], (int) $t['total']) ?></span></div>
    <div class="stat"><b><?= (int) $t['read'] ?></b><span>Read, <?= $pct((int) $t['read'], (int) $t['total']) ?></span></div>
    <div class="stat"><b style="<?= $t['failed'] ? 'color:var(--red)' : '' ?>"><?= (int) $t['failed'] ?></b><span>Failed, <?= $pct((int) $t['failed'], (int) $t['total']) ?></span></div>
    <div class="stat"><b><?= (int) $t['pending'] ?></b><span>No report yet</span></div>
  </div>
  <?php if ($t['total']): ?>
  <?php // The whole period as a pie (a ring with the total in the middle), 19 Dec 2026: his choice over a bar.
  $pp = array_filter($parts($t)); $gap = count($pp) > 1 ? 0.8 : 0; $at = 0; ?>
  <div class="wad-pie">
    <svg viewBox="0 0 42 42" role="img" aria-label="All <?= (int) $t['total'] ?> messages by result">
      <circle cx="21" cy="21" r="15.915" fill="none" stroke="#F1EEF5" stroke-width="7"/>
      <?php foreach ($pp as $k => $v): $len = 100 * $v / (int) $t['total']; ?>
        <circle class="wad-<?= $k ?>" cx="21" cy="21" r="15.915" fill="none" stroke-width="7" stroke-dasharray="<?= round(max(0.4, $len - $gap), 3) ?> <?= round(100 - max(0.4, $len - $gap), 3) ?>" stroke-dashoffset="<?= round(25 - $at, 3) ?>"><title><?= e($label[$k] . ': ' . $v . ' of ' . $t['total'] . ' (' . $pct($v, (int) $t['total']) . ')') ?></title></circle>
      <?php $at += $len; endforeach; ?>
      <text x="21" y="21" text-anchor="middle" class="big"><?= (int) $t['total'] ?></text>
      <text x="21" y="26.5" text-anchor="middle" class="sub">sent</text>
    </svg>
    <ul class="wad-pie-key">
      <?php foreach ($parts($t) as $k => $n): ?><li><i class="wad-<?= $k ?>"></i><span><?= e($label[$k]) ?></span><b><?= $n ?></b><span class="muted"><?= $pct($n, (int) $t['total']) ?></span></li><?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>
  <p class="small muted" style="margin:12px 0 0">Delivered counts the read ones too. "No report yet" means Meta took it but has not said it reached the phone: the phone is off or out of coverage, the person is not on WhatsApp, or the report is still coming. Read receipts only come from people who have them switched on, and WABridge did not pass them on before 19 Dec.</p>
</section>

<?php if (count($days) > 1): $n = count($days); $w = 1000; $hgt = 220; $top = 22; $base = 190; $slot = $w / $n; $bw = max(3, min(44, $slot * 0.62)); ?>
<section class="card" style="max-width:1100px">
  <h2>Day by day</h2>
  <?= $legend ?>
  <svg class="wad-cols" viewBox="0 0 <?= $w ?> <?= $hgt ?>" role="img" aria-label="Messages sent each day, split by result">
    <line x1="0" x2="<?= $w ?>" y1="<?= $base ?>" y2="<?= $base ?>" stroke="#D9D3E3" stroke-width="1"/>
    <?php $i = 0; foreach ($days as $day => $c): $x = $i * $slot + ($slot - $bw) / 2; $y = $base; $tot = (int) $c['total'];
      $tip = date('D j M', strtotime($day)) . ': ' . $tot . ' sent, ' . (int) $c['delivered'] . ' delivered, ' . (int) $c['read'] . ' read, ' . (int) $c['failed'] . ' failed, ' . (int) $c['pending'] . ' no report yet'; ?>
      <g><title><?= e($tip) ?></title>
        <rect class="hit" x="<?= round($i * $slot, 1) ?>" y="0" width="<?= round($slot, 1) ?>" height="<?= $hgt ?>"/>
        <?php foreach ($parts($c) as $k => $v): if ($v <= 0) { continue; } $hh = ($base - $top) * $v / $max; $y -= $hh; ?>
          <rect class="wad-<?= $k ?>" x="<?= round($x, 1) ?>" y="<?= round($y + 1, 1) ?>" width="<?= round($bw, 1) ?>" height="<?= round(max(1, $hh - 2), 1) ?>" rx="2"/>
        <?php endforeach; ?>
        <?php if ($tot && ($n <= 31 || $tot === $max)): ?><text class="tot" x="<?= round($x + $bw / 2, 1) ?>" y="<?= round($y - 5, 1) ?>" text-anchor="middle"><?= $tot ?></text><?php endif; ?>
        <?php if ($n <= 15 || $i % 7 === $n % 7 - 1 || $i === $n - 1): ?><text x="<?= round($x + $bw / 2, 1) ?>" y="<?= $base + 16 ?>" text-anchor="middle"><?= e($n <= 7 ? date('D j', strtotime($day)) : date('j M', strtotime($day))) ?></text><?php endif; ?>
      </g>
    <?php $i++; endforeach; ?>
  </svg>
  <details class="wad-numbers"><summary>Show the numbers</summary>
    <table class="list compact"><?= sprintf($head, 'Day') ?><tbody>
      <?php foreach (array_reverse($days, true) as $day => $c): ?><tr><td class="small" style="white-space:nowrap"><?= e(date('D j M', strtotime($day))) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
    </tbody></table>
  </details>
</section>
<?php endif; ?>

<?php if ($dash['by_source'] || $dash['by_template']): ?>
<section class="card" style="max-width:1100px">
  <?php if ($dash['by_source']): $m = max(array_map(fn ($c) => (int) $c['total'], $dash['by_source'])); ?>
  <h2>Who sent them</h2>
  <?= $legend ?>
  <div class="wad-rows">
    <?php foreach ($dash['by_source'] as $src => $c): ?>
      <span class="l"><?= e($src) ?></span><span class="track"><?= $bar($c, 100 * (int) $c['total'] / max(1, $m), $src) ?></span><span class="n"><?= (int) $c['total'] ?></span>
    <?php endforeach; ?>
  </div>
  <p class="small muted" style="margin:10px 0 0">Meta's reports do not say which app sent a message: anything Recruit did not send is HRMS's, or a reply from the WhatsApp Business app on the phone.</p>
  <?php endif; ?>
  <?php if ($dash['by_template']): $m = max(array_map(fn ($c) => (int) $c['total'], $dash['by_template'])); ?>
  <h2 style="margin-top:22px">Recruit's messages, by template</h2>
  <div class="wad-rows">
    <?php foreach ($dash['by_template'] as $tpl => $c): ?>
      <span class="l"><?= e($names[$tpl] ?? $tpl) ?></span><span class="track"><?= $bar($c, 100 * (int) $c['total'] / max(1, $m), $names[$tpl] ?? $tpl) ?></span><span class="n"><?= (int) $c['total'] ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <details class="wad-numbers"><summary>Show the numbers</summary>
    <?php if ($dash['by_source']): ?><table class="list compact"><?= sprintf($head, 'From') ?><tbody>
      <?php foreach ($dash['by_source'] as $src => $c): ?><tr><td class="small"><?= e($src) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
    <?php if ($dash['by_template']): ?><table class="list compact" style="margin-top:10px"><?= sprintf($head, 'Template') ?><tbody>
      <?php foreach ($dash['by_template'] as $tpl => $c): ?><tr><td class="small"><?= e($names[$tpl] ?? $tpl) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </details>
</section>
<?php endif; ?>

<?php if ($dash['reasons'] || $dash['categories']): ?>
<div class="wad-two" style="max-width:1100px">
  <?php if ($dash['reasons']): $m = max($dash['reasons']); ?>
  <section class="card" style="margin:0">
    <h2>Why messages failed</h2>
    <div class="wad-rows" style="grid-template-columns:minmax(0, 1fr) 90px 30px">
      <?php foreach ($dash['reasons'] as $why => $n): ?>
        <span class="l small"><?= e((string) $why) ?></span><span class="track"><div class="wad-one wad-fail" style="width:<?= max(4, round(100 * $n / $m)) ?>%" title="<?= (int) $n ?> messages"></div></span><span class="n"><?= (int) $n ?></span>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
  <?php if ($dash['categories']): $m = max($dash['categories']); ?>
  <section class="card" style="margin:0">
    <h2>What Meta counts them as</h2>
    <p class="small muted">Meta bills by category: utility and authentication messages cost less than marketing ones; service replies (within 24 hours of the person writing) are free.</p>
    <div class="wad-rows" style="grid-template-columns:110px 1fr 40px">
      <?php foreach ($dash['categories'] as $cat => $n): ?>
        <span class="l"><?= e(ucfirst(str_replace('_', ' ', (string) $cat))) ?></span><span class="track"><div class="wad-one" style="background:#7946B2;width:<?= max(4, round(100 * $n / $m)) ?>%" title="<?= (int) $n ?> messages"></div></span><span class="n"><?= (int) $n ?></span>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>
