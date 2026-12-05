<?php
/**
 * My day, simplified 28 Nov 2026 (Benjamin: "make it simple and easier to attend to the pending things").
 * Left: the to-do list, grouped, one line per item with one button; applications to review collapsed into one line;
 * anything that is not a task as a short "Also worth a look" list. Right: interviews coming up, responses (three
 * lines; "the responded number is critical", 14 Nov) and open positions. Stats tiles, the pipeline, the Today
 * timeline (a repeat of the to-do list) and Recently added are gone: Reports, Roles and Candidates still have them.
 * 29 Nov 2026 ("My day is cluttered"): each section is its own card in a light tint of its own, with an "x" that puts it
 * away for today (it comes back tomorrow, or sooner when something new arrives); long sections show four, then "Show N more".
 */
$hour = (int) date('G');
$first = e(explode(' ', trim($user['name'] ?? ''))[0] ?? '');
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$dayLabel = fn (string $d) => $d === $today ? 'Today' : ($d === $tomorrow ? 'Tomorrow' : date('D j M', strtotime($d)));

// The to-do list, grouped (most urgent kinds first). Applications to review become one line.
$kinds = ['star' => 'Client decisions', 'file' => 'Client decisions', 'clipboard' => 'Interviews', 'clock' => 'Interviews', 'alert' => 'Messages', 'chat' => 'Messages',
    'check' => 'Applications to review', 'list' => 'Applications to review', 'send' => 'Shortlists to send',
    'mail' => 'Contact details to check', 'x' => 'No longer interested'];
$groups = [];
foreach ($todo as $t) {
    $groups[$kinds[$t['icon']] ?? 'Other'][] = $t;
}
$reviewCount = 0;
if (!empty($groups['Applications to review'])) {
    $items = $groups['Applications to review'];
    $reviewCount = count(array_filter($items, fn ($t) => $t['icon'] === 'check'));
    foreach ($items as $t) {
        if ($t['icon'] === 'list' && preg_match('/^(\d+)/', $t['title'], $m)) {
            $reviewCount += (int) $m[1];
        }
    }
    $flagged = count(array_filter($items, fn ($t) => $t['icon'] === 'check' && str_contains($t['sub'], 'to check')));
    $groups['Applications to review'] = [['icon' => 'check', 'title' => ($reviewCount >= 200 ? '200+' : $reviewCount) . ' completed application' . ($reviewCount === 1 ? '' : 's') . ' waiting for your review',
        'sub' => 'One after another, oldest first' . ($flagged ? " · $flagged of the first 10 have points to check" : ''), 'url' => $items[0]['url'], 'cta' => 'Start reviewing', 'count' => $reviewCount]];
}
$order = array_flip(['Client decisions', 'Interviews', 'Messages', 'Applications to review', 'Shortlists to send', 'Contact details to check', 'Other']);
uksort($groups, fn ($a, $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));
$waiting = count($todo) - count(array_filter($todo, fn ($t) => $t['icon'] === 'check' || $t['icon'] === 'list'));
$reviewLabel = $reviewCount >= 200 ? '200+' : (string) $reviewCount; // the list is capped at 200

// Problems stay at the top in red; everything else is a short list under the to-do.
$errors = array_values(array_filter($alerts, fn ($a) => $a[0] === 'error'));
$notes = array_merge(array_values(array_filter($alerts, fn ($a) => $a[0] !== 'error')), $scanAlerts ?? []);
$upcoming = array_slice($schedule, 0, 6);

// Each section is its own light-tinted card with an "x" (29 Nov 2026: "My day is cluttered"). Put away, a section
// stays away for today, or until it holds more than it did; \Eshcol\Ats\Services\DayHidden keeps that per person.
$counts = [];
foreach ($groups as $gName => $items) {
    $counts[\Eshcol\Ats\Services\DayHidden::key($gName)] = $gName === 'Applications to review' ? $reviewCount : count($items);
}
$counts['notes'] = count($notes);
$counts['upcoming'] = count($schedule);
if (!empty($resp)) {
    $counts['responses'] = (int) $resp['today']['answered'] + (int) $resp['today']['declined'] + (int) $resp['today']['applications'];
}
$counts['open-roles'] = count($roles) + (int) array_sum(array_map(fn ($r) => (int) $r['fresh'], $roles));
$hidden = isset($dayHidden) ? $dayHidden->hidden((int) ($user['id'] ?? 0), $counts) : [];
$shown = fn (string $k) => !in_array($k, $hidden, true);
$hideBtn = fn (string $k, string $label) => '<form method="post" action="/day/hide" class="md-x-form">' . csrf()
    . '<input type="hidden" name="section" value="' . e($k) . '"><input type="hidden" name="count" value="' . (int) ($counts[$k] ?? 0) . '">'
    . '<button class="md-x" type="submit" title="Hide for today (it comes back if something new arrives)" aria-label="Hide ' . e($label) . ' for today">' . icon('x', 'sm') . '</button></form>';
$moreAfter = 4; // a long section shows its first few, the rest behind "Show N more"
?>
<div class="md-head">
  <div>
    <h1>Good <?= $hour < 12 ? 'morning' : ($hour < 17 ? 'afternoon' : 'evening') ?>, <?= $first ?></h1>
    <p class="muted"><?= e(date('l j F')) ?> · <?= $waiting ? "<b>$waiting</b> thing" . ($waiting > 1 ? 's' : '') . ' waiting on you' : 'nothing else waiting on you' ?><?= $reviewCount ? ", and <b>$reviewLabel</b> application" . ($reviewCount > 1 ? 's' : '') . ' to review' : '' ?></p>
    <?php if ($hidden): $names = array_map(fn ($k) => \Eshcol\Ats\Services\DayHidden::SECTIONS[$k] ?? $k, $hidden); ?>
      <form method="post" action="/day/show" class="md-unhide"><?= csrf() ?><button type="submit" class="md-unhide-btn">Show <?= count($hidden) ?> hidden section<?= count($hidden) > 1 ? 's' : '' ?></button> <span class="muted">(<?= e(implode(', ', $names)) ?>)</span></form>
    <?php endif; ?>
  </div>
  <div class="md-head-actions">
    <span class="seg" role="group" aria-label="Whose positions">
      <a class="btn small<?= ($view ?? 'all') === 'mine' ? '' : ' ghost' ?>" href="/?view=mine">Mine</a>
      <a class="btn small<?= ($view ?? 'all') === 'all' ? '' : ' ghost' ?>" href="/?view=all">Everyone</a>
    </span>
    <a class="btn gold small" href="/upload"><?= icon('upload', 'sm') ?>Upload CVs</a>
  </div>
</div>

<?php foreach ($errors as [$type, $html]): ?>
  <div class="flash error"><?= icon('alert', 'sm') ?><div><?= $html /* fixed text built in DashboardController */ ?></div></div>
<?php endforeach; ?>

<div class="md-split">
  <div class="md-todo" id="waiting">
    <?php if (!$groups): ?>
      <section class="card md-sec" data-tint="client-decisions"><p class="md-empty"><?= icon('check') ?> You're all caught up. Client replies, interview outcomes, messages and completed applications will show up here.</p></section>
    <?php endif; ?>
    <?php foreach ($groups as $gName => $items): $key = \Eshcol\Ats\Services\DayHidden::key($gName); if (!$shown($key)) { continue; }
      $gCount = $gName === 'Applications to review' ? ($reviewCount >= 200 ? '200+' : $reviewCount) : count($items); ?>
      <section class="card md-sec" data-tint="<?= e($key) ?>" id="waiting-<?= e($key) ?>">
        <div class="md-sec-head"><h2><?= e($gName) ?> <span class="md-count"><?= $gCount ?></span></h2><?= $hideBtn($key, $gName) ?></div>
        <?php foreach ($items as $i => $t): ?>
          <?php if ($i === $moreAfter): ?><details class="md-more"><summary>Show <?= count($items) - $moreAfter ?> more</summary><?php endif; ?>
          <div class="md-item">
            <div class="md-item-text"><b><?= e($t['title']) ?></b><span><?= e($t['sub']) ?></span></div>
            <a class="btn small<?= $gName === 'Applications to review' ? '' : ' ghost' ?>" href="<?= e($t['url']) ?>"><?= e($t['cta']) ?></a>
          </div>
        <?php endforeach; ?>
        <?php if (count($items) > $moreAfter): ?></details><?php endif; ?>
      </section>
    <?php endforeach; ?>

    <?php if ($notes && $shown('notes')): ?>
      <section class="card md-sec md-notes" data-tint="notes" id="worth-a-look">
        <div class="md-sec-head"><h2>Also worth a look <span class="md-count"><?= count($notes) ?></span></h2><?= $hideBtn('notes', 'Also worth a look') ?></div>
        <ul><?php foreach ($notes as [$type, $html]): ?><li class="<?= $type === 'warn' ? 'is-warn' : '' ?>"><?= $html /* fixed text built in DashboardController / AiReading */ ?></li><?php endforeach; ?></ul>
      </section>
    <?php endif; ?>
  </div>

  <aside class="md-side">
    <?php if ($shown('upcoming')): ?>
    <section class="card md-sec" data-tint="upcoming" id="interviews">
      <div class="md-sec-head"><h2>Interviews coming up</h2><a class="small" href="/calendar">Calendar</a><?= $hideBtn('upcoming', 'Interviews coming up') ?></div>
      <?php if (!$upcoming): ?>
        <p class="small muted" style="margin:0">None booked.</p>
      <?php else: ?>
        <?php foreach ($upcoming as $s): $d = substr($s['starts_at'], 0, 10); ?>
          <a class="md-iv" href="/candidates/<?= (int) $s['candidate_id'] ?>#interviews">
            <span class="md-iv-when"><b><?= e($dayLabel($d)) ?></b><?= e(date('g:i a', strtotime($s['starts_at']))) ?></span>
            <span class="md-iv-who"><b><?= e($s['full_name']) ?></b><span><?= e($s['title']) ?> · round <?= (int) $s['round'] ?></span></span>
          </a>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($resp) && $shown('responses')): ?>
    <section class="card md-sec" data-tint="responses" id="responses">
      <div class="md-sec-head"><h2>Responses</h2><a class="small" href="/details-requests">See them</a><?= $hideBtn('responses', 'Responses') ?></div>
      <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month'] as $k => $label): $r = $resp[$k]; ?>
        <div class="md-resp">
          <div class="md-resp-line"><span><?= e($label) ?></span><span><b><?= number_format($r['answered']) ?></b> of <?= number_format($r['asked']) ?> mailed<?= $r['rate'] !== null ? ' · ' . (int) $r['rate'] . '%' : '' ?></span></div>
          <div class="md-bar" aria-hidden="true"><span style="width:<?= max(0, min(100, (int) ($r['rate'] ?? 0))) ?>%"></span></div>
        </div>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($shown('open-roles')): ?>
    <section class="card md-sec" data-tint="open-roles" id="open-roles">
      <div class="md-sec-head"><h2>Open positions</h2><a class="small" href="/roles">All</a><?= $hideBtn('open-roles', 'Open positions') ?></div>
      <?php if (!$roles): ?>
        <p class="small muted" style="margin:0">No open positions. <a href="/roles/new">Create one</a>.</p>
      <?php endif; ?>
      <?php foreach ($roles as $r): ?>
        <a class="md-role" href="/roles/<?= (int) $r['id'] ?>">
          <span class="md-role-name"><b><?= e($r['title']) ?></b><span><?= e($r['client']) ?></span></span>
          <span class="md-role-new<?= (int) $r['fresh'] ? ' has-new' : '' ?>"><?= (int) $r['fresh'] ? '<b>' . (int) $r['fresh'] . '</b> new' : '0 new' ?></span>
        </a>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>
  </aside>
</div>
