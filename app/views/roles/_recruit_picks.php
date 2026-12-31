<?php
/**
 * Recommended by Recruit (31 Dec 2026): Recruit's best people on this position, best first, for your answer. Shortlist
 * moves them on; Not this one sends them back to Under Eshcol review. Nothing goes to the client from here. Needs $role.
 */
$picks = (new \Eshcol\Ats\Services\RecruitShortlist(\Eshcol\Ats\App::get()))->picks((int) $role['id']);
$recBack = '/roles/' . (int) $role['id'] . '?who=rec#recruit-picks';
$recKf = $picks ? (new \Eshcol\Ats\Services\KeyFacts(\Eshcol\Ats\App::get()))->forCandidates(array_column($picks, 'candidate_id')) : [];
?>
<div class="card short-panel" id="recruit-picks">
  <div class="card-head"><h2><?= icon('check') ?> Recommended by Recruit (<?= count($picks) ?>)</h2></div>
  <?php if (!$picks): ?>
    <p class="muted" style="margin:0">Nobody to recommend right now. Recruit looks every 15 minutes: people need their details complete and nothing missing on the checklist.</p>
  <?php else: ?>
  <p class="small muted" style="margin:0 0 8px">The best people on this position: details complete, nothing missing on the checklist, fewest points to check first. Nobody is messaged and nothing goes to the client from here. When you answer, the next best steps up.</p>
  <form method="post" action="/roles/<?= (int) $role['id'] ?>/recruit-picks"><?= csrf() ?>
    <input type="hidden" name="back" value="<?= e($recBack) ?>">
    <div class="table-wrap"><table class="list compact">
      <thead><tr><th>Candidate</th><th>Why, and what to check</th><th>Your answer</th></tr></thead>
      <tbody><?php foreach ($picks as $p): $rk = $recKf[$p['candidate_id']] ?? []; $nm = $p['full_name'] ?: 'Name not found'; ?>
        <tr id="app-<?= (int) $p['application_id'] ?>">
          <td><a href="/candidates/<?= (int) $p['candidate_id'] ?>?back=<?= rawurlencode($recBack) ?>"><b><?= e($nm) ?></b></a> <span class="ref"><?= ref_candidate($p['candidate_id']) ?></span> <span class="chip" title="Recruit's score"><?= (int) $p['score'] ?></span>
            <?php if ($rk): ?><br><?= \Eshcol\Ats\Services\KeyFacts::line($rk) ?> <?= \Eshcol\Ats\Services\KeyFacts::cvButton($rk) ?><?php endif; ?></td>
          <td class="small"><?= e($p['why']) ?>
            <?php if ($p['to_check']): ?><br><b>To check:</b> <?= e(implode(' ', $p['to_check'])) ?><?php endif; ?></td>
          <td class="nowrap"><button class="btn small" type="submit" name="answer" value="yes:<?= (int) $p['application_id'] ?>" aria-label="Shortlist <?= e($nm) ?>"><?= icon('check', 'sm') ?>Shortlist</button>
            <button class="btn ghost small" type="submit" name="answer" value="no:<?= (int) $p['application_id'] ?>" aria-label="Not this one: <?= e($nm) ?>">Not this one</button></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </form>
  <?php endif; ?>
</div>
