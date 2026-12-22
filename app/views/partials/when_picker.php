<?php
/**
 * One day and one time, as buttons (22 Dec 2026, Benjamin: the browser's date-and-time wheel "not moving at all.
 * Very inconvenient"). Same look as the "Add times" picker, but one pick each. Posts when_date / when_time, or
 * when_date_other / when_time_other for a day or time not on a button (read by Interviews::postedWhen).
 * @var string $wpId a unique prefix for the ids  @var int|null $wpValue the time already set (Change the time)
 */
(function (string $wpId, ?int $wpValue): void { // its own scope: never overwrites the page's $i, $d, $v...
$selDay = $wpValue ? date('Y-m-d', $wpValue) : null;
$selTime = $wpValue ? date('H:i', $wpValue) : null;
$days = [];
for ($i = 0, $d = strtotime('today'); count($days) < 12 && $i < 20; $i++, $d = strtotime('+1 day', $d)) {
    if (date('N', $d) !== '7') { $days[] = $d; } // Monday to Saturday, the next two weeks
}
$dayVals = array_map(fn ($d) => date('Y-m-d', $d), $days);
$groups = ['Morning' => [8, 12], 'Afternoon' => [12, 17], 'Evening' => [17, 20]];
$timeVals = [];
foreach ($groups as [$from, $to]) {
    for ($m = $from * 60; $m < $to * 60; $m += 30) { $timeVals[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }
}
$otherDay = $selDay !== null && !in_array($selDay, $dayVals, true) ? $selDay : '';
$otherTime = $selTime !== null && !in_array($selTime, $timeVals, true) ? $selTime : '';
?>
<div class="tp wp" data-when-picker>
  <fieldset class="tp-set">
    <legend>Day <span class="hint">pick one</span></legend>
    <div class="tp-chips">
      <?php foreach ($days as $d): $v = date('Y-m-d', $d); ?>
        <label class="tp-chip tp-day"><input type="radio" name="when_date" value="<?= e($v) ?>"<?= $v === $selDay ? ' checked' : '' ?>><span><b><?= e(date('D', $d)) ?></b> <?= e(date('j M', $d)) ?><?= $v === date('Y-m-d') ? ' <i>today</i>' : '' ?></span></label>
      <?php endforeach; ?>
      <label class="tp-other"><span class="small muted">Another day</span> <input type="date" name="when_date_other" value="<?= e($otherDay) ?>" min="<?= e(date('Y-m-d')) ?>" aria-label="Another day" id="<?= e($wpId) ?>-od"></label>
    </div>
  </fieldset>
  <fieldset class="tp-set">
    <legend>Time <span class="hint">pick one</span></legend>
    <?php foreach ($groups as $label => [$from, $to]): ?>
      <div class="tp-group"><span class="tp-glabel"><?= e($label) ?></span><div class="tp-chips">
        <?php for ($m = $from * 60; $m < $to * 60; $m += 30): $hm = sprintf('%02d:%02d', intdiv($m, 60), $m % 60); ?>
          <label class="tp-chip"><input type="radio" name="when_time" value="<?= $hm ?>"<?= $hm === $selTime ? ' checked' : '' ?>><span><?= e(date('g:i A', strtotime("2000-01-01 $hm"))) ?></span></label>
        <?php endfor; ?>
      </div></div>
    <?php endforeach; ?>
    <label class="tp-other"><span class="small muted">Another time</span> <input type="time" name="when_time_other" value="<?= e($otherTime) ?>" step="300" aria-label="Another time" id="<?= e($wpId) ?>-ot"></label>
  </fieldset>
</div>
<?php })($wpId ?? 'wp', isset($wpValue) && $wpValue ? (int) $wpValue : null);
