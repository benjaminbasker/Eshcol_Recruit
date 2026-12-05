<?php
/**
 * Recruit's shortlist for you (audit C2, 5 Dec 2026): the best approved candidates, for you to review. The ticked ones
 * move to Shortlisted; nothing goes to the client from here. Needs $role; sets $picksN.
 */
$picks = (new \Eshcol\Ats\Services\RecruitShortlist(\Eshcol\Ats\App::get()))->picks((int) $role['id']);
$picksN = count($picks);
if (!$picks) {
    return;
}
?>
<div class="card short-panel" id="recruit-picks">
  <div class="card-head"><h2><?= icon('check') ?> Recruit's shortlist for you (<?= $picksN ?>)</h2></div>
  <p class="small muted" style="margin:0 0 8px">The best of the approved candidates: nothing missing on the screening checklist, fewest points to check, highest score. Untick anyone you don't agree with; the ticked ones move to Shortlisted. Nothing goes to the client from here.</p>
  <form method="post" action="/roles/<?= (int) $role['id'] ?>/recruit-picks"><?= csrf() ?>
    <input type="hidden" name="back" value="/roles/<?= (int) $role['id'] ?>?who=short#recruit-picks">
    <ul class="iv-ready" style="list-style:none;padding:0;margin:0">
      <?php foreach ($picks as $p): ?>
        <li style="margin:0 0 10px">
          <label style="display:flex;gap:8px;align-items:flex-start">
            <input type="checkbox" name="apps[]" value="<?= (int) $p['application_id'] ?>" checked style="margin-top:4px">
            <span><a href="/candidates/<?= (int) $p['candidate_id'] ?>?back=<?= rawurlencode('/roles/' . (int) $role['id'] . '?who=short#recruit-picks') ?>"><b><?= e($p['full_name']) ?></b></a>
              <span class="ref small"><?= ref_candidate($p['candidate_id']) ?></span> <span class="chip"><?= (int) $p['score'] ?></span>
              <br><span class="small"><?= e($p['why']) ?></span>
              <?php if ($p['to_check']): ?><br><span class="small muted">To check: <?= e(implode('; ', $p['to_check'])) ?></span><?php endif; ?></span>
          </label>
        </li>
      <?php endforeach; ?>
    </ul>
    <button class="btn" type="submit"><?= icon('check', 'sm') ?>Move the ticked to Shortlisted</button>
  </form>
</div>
