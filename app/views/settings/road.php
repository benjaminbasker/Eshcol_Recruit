<?php /** Settings › Road distances (10 Dec 2026). @var array $road */ ?>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › Road distances</p><h1>Road distances</h1></div></div>

<section class="card" style="max-width:900px">
  <div class="card-head"><h2>Google Routes</h2><span class="chip <?= $road['hasKey'] && $road['on'] ? 'yes' : 'flag' ?>" style="text-decoration:none"><?= $road['hasKey'] ? ($road['on'] ? 'On' : 'Off') : 'No key yet' ?></span></div>
  <p class="small">Distances by road, from Google. Each person's area to each client's office is looked up once and kept, so everyone living in the same area shares one lookup. Only the two map points go to Google, never a name, phone number or CV. Until a pair has been looked up, the straight-line distance shows as before. The screening rules go by the road distance once it is known. No travel time is shown: it depends on whether someone rides, takes the bus or the metro.</p>
  <form method="post" action="/settings/road" autocomplete="off"><?= csrf() ?>
    <div class="row">
      <div class="field"><label for="road-key">Google API key <span class="hint"><?= $road['hasKey'] ? 'saved, encrypted; leave blank to keep it' : 'Google Cloud › APIs & Services › Credentials; starts with AIza' ?></span></label>
        <input type="password" id="road-key" name="api_key" value="" autocomplete="new-password"></div>
      <div class="field" style="max-width:220px"><label for="road-cap">Most lookups a day</label><input type="number" id="road-cap" name="cap" min="0" max="1000" value="<?= (int) $road['cap'] ?>"></div>
    </div>
    <label style="font-weight:normal"><input type="checkbox" name="enabled" value="1"<?= $road['on'] ? ' checked' : '' ?>> Look up road distances</label>
    <div class="actions" style="margin-top:10px"><button class="btn" type="submit">Save</button>
      <?php if ($road['hasKey']): ?><button class="btn ghost small" type="submit" name="forget" value="1" data-confirm-click="Remove the Google key? Distances already found stay.">Remove key</button><?php endif; ?></div>
  </form>
  <?php if ($road['hasKey']): ?>
    <form method="post" action="/settings/road/test" style="margin-top:8px"><?= csrf() ?><button class="btn ghost small" type="submit">Test the key</button>
      <span class="hint">One lookup: Chennai Central to T. Nagar.</span></form>
  <?php endif; ?>
</section>

<section class="card" style="max-width:900px">
  <h2>Use</h2>
  <p class="small"><b>Today:</b> <?= (int) $road['today'] ?> of <?= (int) $road['cap'] ?> lookups. <b>This month:</b> <?= (int) $road['month'] ?>. Google's free allowance was 10,000 lookups a month in December 2026.</p>
  <p class="small"><b>Found:</b> <?= (int) $road['counts']['done'] ?> · <b>waiting:</b> <?= (int) $road['counts']['waiting'] ?> · <b>not found:</b> <?= (int) $road['counts']['failed'] ?>. The scheduled job asks for the waiting ones every few minutes, up to the daily limit, so people already on file fill in over a few days.</p>
  <?php if ($road['lastError']): ?><p class="small" style="color:var(--red)"><b>Last problem:</b> <?= e((string) $road['lastError']) ?></p><?php endif; ?>
</section>
