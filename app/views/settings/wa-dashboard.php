<?php /** Settings › WhatsApp dashboard (19 Dec 2026). @var array $dash @var string $provider_name @var bool $live @var int $queued @var int $held */
$t = $dash['totals'];
$pct = static fn (int $n, int $of): string => $of > 0 ? round(100 * $n / $of) . '%' : '–';
$names = ['application_received' => 'Application received', 'questions_request' => 'A few questions', 'questions_request_v2' => 'A few questions', 'call_request' => 'Ask for a call', 'missed_call' => 'We tried to call you',
    'interview_choose_time' => 'Interview: choose your time', 'interview_invite' => 'Interview fixed', 'interview_rescheduled' => 'Interview rescheduled', 'interview_reminder' => 'Interview-day reminder',
    'selected' => 'Selected', 'selected_v2' => 'Selected', 'not_selected' => 'Not selected', 'joining_reminder' => 'Joining reminder', 'interest_profile_jd' => 'Interested: profile and JD'];
$periods = [1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
$row = static function (array $c) use ($pct): string {
    return '<td class="small">' . (int) $c['total'] . '</td><td class="small">' . (int) $c['delivered'] . ' <span class="muted">(' . $pct((int) $c['delivered'], (int) $c['total']) . ')</span></td>'
        . '<td class="small">' . (int) $c['read'] . ' <span class="muted">(' . $pct((int) $c['read'], (int) $c['total']) . ')</span></td>'
        . '<td class="small">' . (int) $c['failed'] . ' <span class="muted">(' . $pct((int) $c['failed'], (int) $c['total']) . ')</span></td><td class="small">' . (int) $c['pending'] . '</td>';
};
$head = '<thead><tr><th>%s</th><th>Sent</th><th>Delivered</th><th>Read</th><th>Failed</th><th>No report yet</th></tr></thead>';
$max = max([1, ...array_values(array_map(fn ($d) => (int) $d['total'], $dash['by_day']))]);
?>
<style>
.wad-bar { display: flex; height: 12px; min-width: 2px; border-radius: 3px; overflow: hidden; background: var(--surface-2, #F3F1F6); }
.wad-bar i { display: block; height: 100%; }
.wad-read { background: #1F7A45; } .wad-del { background: #6CC08B; } .wad-fail { background: #C8384B; } .wad-pend { background: #B9B2C4; }
.wad-key { display: inline-flex; align-items: center; gap: 5px; margin-right: 14px; }
.wad-key i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; }
</style>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › <a href="/settings/whatsapp">WhatsApp</a> › Dashboard</p><h1>WhatsApp dashboard</h1></div></div>

<section class="card" style="max-width:1000px">
  <p class="small" style="margin:0 0 10px">Every message from +91 81228 12340: Recruit's, HRMS's and the ones from the phone, from Meta's delivery reports. Now going through <b><?= e($provider_name) ?></b><?= $live ? '' : ' (sending off)' ?>. <?= $queued ?> waiting to go, <?= $held ?> held for a template.</p>
  <p class="small" style="margin:0 0 14px"><?php foreach ($periods as $d => $label): ?><?= $dash['days'] === $d ? '<b>' . e($label) . '</b>' : '<a href="/settings/whatsapp/dashboard?days=' . $d . '">' . e($label) . '</a>' ?><?= $d !== 90 ? ' · ' : '' ?><?php endforeach; ?></p>
  <div class="tiles" style="grid-template-columns:repeat(5,1fr)">
    <div class="stat"><b><?= (int) $t['total'] ?></b><span>Sent</span></div>
    <div class="stat"><b><?= (int) $t['delivered'] ?></b><span>Delivered, <?= $pct((int) $t['delivered'], (int) $t['total']) ?></span></div>
    <div class="stat"><b><?= (int) $t['read'] ?></b><span>Read, <?= $pct((int) $t['read'], (int) $t['total']) ?></span></div>
    <div class="stat"><b style="<?= $t['failed'] ? 'color:var(--red)' : '' ?>"><?= (int) $t['failed'] ?></b><span>Failed, <?= $pct((int) $t['failed'], (int) $t['total']) ?></span></div>
    <div class="stat"><b><?= (int) $t['pending'] ?></b><span>No report yet</span></div>
  </div>
  <p class="small muted" style="margin:0">Delivered counts the read ones too. "No report yet" means Meta took it but has not said it reached the phone: the phone is off, or the person is not on WhatsApp, or the report is still coming.</p>
</section>

<?php if ($dash['days'] > 1): ?>
<section class="card" style="max-width:1000px">
  <h2>Day by day</h2>
  <p class="small"><span class="wad-key"><i class="wad-read"></i>Read</span><span class="wad-key"><i class="wad-del"></i>Delivered</span><span class="wad-key"><i class="wad-fail"></i>Failed</span><span class="wad-key"><i class="wad-pend"></i>No report yet</span></p>
  <table class="list compact"><?= sprintf($head, 'Day') ?><tbody>
    <?php foreach (array_reverse($dash['by_day'], true) as $day => $c): $tot = max(1, (int) $c['total']); ?>
    <tr><td class="small" style="white-space:nowrap"><?= e(date('D j M', strtotime($day))) ?>
      <div class="wad-bar" style="width:<?= max(1, round(160 * (int) $c['total'] / $max)) ?>px;margin-top:4px" aria-hidden="true">
        <i class="wad-read" style="width:<?= 100 * (int) $c['read'] / $tot ?>%"></i><i class="wad-del" style="width:<?= 100 * ((int) $c['delivered'] - (int) $c['read']) / $tot ?>%"></i><i class="wad-fail" style="width:<?= 100 * (int) $c['failed'] / $tot ?>%"></i><i class="wad-pend" style="width:<?= 100 * (int) $c['pending'] / $tot ?>%"></i>
      </div></td><?= $row($c) ?></tr>
    <?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>

<?php if ($dash['by_source']): ?>
<section class="card" style="max-width:1000px">
  <h2>Who sent them</h2>
  <table class="list compact"><?= sprintf($head, 'From') ?><tbody>
    <?php foreach ($dash['by_source'] as $src => $c): ?><tr><td class="small"><?= e($src) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
  </tbody></table>
  <p class="small muted">Meta's reports do not say which app sent a message: anything Recruit did not send is HRMS's, or a reply from the WhatsApp Business app on the phone.</p>
</section>
<?php endif; ?>

<?php if ($dash['by_template']): ?>
<section class="card" style="max-width:1000px">
  <h2>Recruit's messages, by template</h2>
  <table class="list compact"><?= sprintf($head, 'Template') ?><tbody>
    <?php foreach ($dash['by_template'] as $tpl => $c): ?><tr><td class="small"><?= e($names[$tpl] ?? $tpl) ?></td><?= $row($c) ?></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>

<?php if ($dash['reasons'] || $dash['categories']): ?>
<section class="card" style="max-width:1000px">
  <?php if ($dash['reasons']): ?>
  <h2>Why messages failed</h2>
  <table class="list compact"><thead><tr><th>Meta's reason</th><th>Messages</th></tr></thead><tbody>
    <?php foreach ($dash['reasons'] as $why => $n): ?><tr><td class="small"><?= e((string) $why) ?></td><td class="small"><?= (int) $n ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php if ($dash['categories']): ?>
  <h2 style="margin-top:18px">What Meta counts them as</h2>
  <p class="small muted">Meta bills by category: utility and authentication messages cost less than marketing ones; service replies (within 24 hours of the person writing) are free.</p>
  <table class="list compact"><thead><tr><th>Category</th><th>Messages</th></tr></thead><tbody>
    <?php foreach ($dash['categories'] as $cat => $n): ?><tr><td class="small"><?= e(ucfirst(str_replace('_', ' ', (string) $cat))) ?></td><td class="small"><?= (int) $n ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>
<?php endif; ?>
