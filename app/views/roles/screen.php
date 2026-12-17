<?php /** @var array $role @var array $rows @var bool $bcom @var string $scope */
$byRule = ['not_qualified' => [], 'other_city' => []];
foreach ($rows as $r) { $byRule[$r['rule']][] = $r; } ?>
<?= \Eshcol\Ats\Back::bar('/roles/' . (int) $role['id'] . '#tab-pipeline', 'Back to ' . $role['title']) ?>
<div class="page-head">
  <div><p class="eyebrow"><?= e($role['code'] ?? '') ?></p><h1>Screening rules: <?= e($role['title']) ?></h1>
    <p class="muted">The rules on this position:
      <?php $brs = \Eshcol\Ats\Services\EngineeringBranches::fromRole($role); $tiersS = \Eshcol\Ats\Services\Regions::tiersOf($role); $winS = \Eshcol\Ats\Services\FunctionRouting::windowsText($role); ?>
      <?= $brs ? '<b>engineering branches</b>: ' . e(implode(', ', array_map([\Eshcol\Ats\Services\EngineeringBranches::class, 'name'], $brs))) . ' (a B.E., M.E. or diploma in another branch is out; a branch the CV doesn\'t show is asked, not rejected)'
          : ($bcom ? '<b>B.Com required</b> (M.Com, CA or CMA count as B.Com; MBA or PGDM with no graduation shown is flagged for you to confirm, not rejected)' : 'no qualification rule (set B.Com under Edit › Qualification, or engineering branches, to add one)') ?>;
      <?= $winS !== '' ? '<b>experience by qualification</b>: ' . e($winS) . ';' : '' ?>
      <?= $tiersS !== null ? '<b>by region, in tiers</b>: tier 1 ' . e(implode(', ', $tiersS['1'] ?? [])) . '; tier 2 ' . e(implode(', ', $tiersS['2'] ?? [])) . '; tier 3 ' . e(implode(', ', $tiersS['3'] ?? [])) . '; anyone from elsewhere is asked if they will move closer, and only a No takes them off (a district not known is asked, not rejected)'
          : ($scope === 'local' ? '<b>local candidates only</b> (' . e((string) $role['location']) . ')' : ($scope === 'radius' ? '<b>within ' . \Eshcol\Ats\Services\FunctionRouting::radiusOf($role) . ' km of the office</b> (' . e((string) $role['location']) . ', plus towns within that distance)' : 'candidates from other cities are taken')) ?>.
      New CVs are checked automatically. Below: people already on the position who don't meet them. Anyone Shortlisted or further is never touched, and nobody is emailed.</p></div>
</div>
<?php if (!$rows): ?>
  <div class="card empty">Everyone still being considered meets the rules. Nothing to move.</div>
<?php else: ?>
  <form method="post" action="/roles/<?= (int) $role['id'] ?>/screen" class="card" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><?= csrf() ?>
    <span><b><?= count($rows) ?></b> to move to <b>Not suitable</b>, each with the reason below:
      <?= count($byRule['not_qualified']) ?> <?= $brs ? 'not in an accepted branch' : 'not a B.Com' ?>, <?= count($byRule['other_city']) ?> <?= $tiersS !== null ? 'outside the area' : 'from another city' ?>.</span>
    <button class="btn" type="submit" data-confirm-click="Move these <?= count($rows) ?> to Not suitable? Nobody is emailed; you can move anyone back.">Move <?= count($rows) ?> to Not suitable</button>
  </form>
  <?php foreach (['not_qualified' => $brs ? 'Not in an accepted branch' : 'Not a B.Com', 'other_city' => $tiersS !== null ? 'Outside the area' : 'From another city'] as $k => $label): if (!$byRule[$k]) { continue; } ?>
    <div class="card"><h2><?= e($label) ?> (<?= count($byRule[$k]) ?>)</h2>
      <div class="table-wrap"><table class="list compact"><thead><tr><th>Candidate</th><th>Stage now</th><th>Reason</th></tr></thead><tbody>
        <?php foreach ($byRule[$k] as $r): ?>
          <tr><td><a href="/candidates/<?= $r['candidate'] ?>?role=<?= (int) $role['id'] ?>"><b><?= e($r['name'] ?: 'Name not found') ?></b></a> <span class="ref"><?= ref_candidate($r['candidate']) ?></span></td>
            <td><?= e($r['stage']) ?></td><td class="small"><?= e($r['reason']) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div></div>
  <?php endforeach; ?>
<?php endif; ?>

<?php $smodel = \Eshcol\Ats\Services\FunctionRouting::model(\Eshcol\Ats\App::get()); $snear = \Eshcol\Ats\Services\FunctionRouting::nearKm(\Eshcol\Ats\App::get()); ?>
<form method="post" action="/settings/screening" class="card" id="screening-model"><?= csrf() ?><input type="hidden" name="back" value="/roles/<?= (int) $role['id'] ?>/screen#screening-model">
  <h2>How strict the rules are (every position)</h2>
  <p class="small" style="margin-top:0">Each candidate's page shows a checklist for the position: the points they meet in green, the ones to check in amber, the ones they miss in red.</p>
  <fieldset style="border:0;padding:0;margin:0">
    <legend class="visually-hidden">Screening</legend>
    <label style="font-weight:normal;display:block;margin-bottom:6px"><input type="radio" name="model" value="checklist"<?= $smodel === 'checklist' ? ' checked' : '' ?>> <b>Checklist</b>: Not suitable only for two points missed, an engineering branch the position doesn't take, or living more than
      <input type="number" name="near_km" min="0" max="1000" step="10" value="<?= $snear ?>" style="width:80px" aria-label="Distance in km"> km from the office. One point missed (a B.A. Commerce where B.Com is asked; a town nearby on a local post) stays in, with the point in red, for you to judge.</label>
    <label style="font-weight:normal;display:block"><input type="radio" name="model" value="rules"<?= $smodel === 'rules' ? ' checked' : '' ?>> <b>The old rules</b>: any one rule missed is Not suitable.</label>
  </fieldset>
  <div class="actions" style="margin-top:10px"><button class="btn ghost" type="submit">Save</button></div>
</form>
