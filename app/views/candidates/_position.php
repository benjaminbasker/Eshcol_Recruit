<?php
/**
 * One position on the candidate page (14 Dec 2026, Benjamin's redesign): the band with the rings, then three columns:
 * Checklist and Their answers; Must-have skills and the Score; Where it stands, Interviews, Offer and joining, Move.
 * Each fact shows once: experience, salary, notice, qualification and location are on the checklist; the table holds
 * only the must-have skills. Needs $a, $c, $stages, $screening, $user, $waNumber, $wa, $placements, $clientViews,
 * $isMain (the main position: Move and Ask on the call), $ring (the ring helper from show.php).
 */
$bd = json_decode($a['score_breakdown'] ?? 'null', true) ?: [];
$parts = $bd['parts'] ?? [];
$must = $parts['must'] ?? ['matched' => [], 'missing' => [], 'confirmed' => []];
$saidMap = $must['confirmed'] ?? [];
$mustTotal = count($must['matched'] ?? []) + count($must['missing'] ?? []);
$mustMet = count($must['matched'] ?? []);
// "Any one is enough" and freshers (15 Dec 2026): the count reads as the rule, not "1 of 1".
$mustRule = !empty($must['any']) ? 'any one is enough' : (!empty($must['fresher']) ? 'a fresher: not expected' : null);
$appDb = \Eshcol\Ats\App::get()->db;
$sq = $screening[(int) $a['id']] ?? null;
$sqFlags = $sq ? (json_decode((string) $sq['flags'], true) ?: []) : [];
$toReview = $sq && $sq['status'] === 'answered' && empty($sq['reviewed_at']) && ($a['stage_kind'] ?? '') === 'active' && in_array($a['role_status'] ?? 'open', ['open', 'on_hold', 'draft'], true)
    && empty($c['unreliable_at']) && empty($c['red_listed_at']); // not put forward, so no "Approve" (29 Nov 2026)
$fromList = ($_GET['from'] ?? '') === 'dashboard';
$appShort = \Eshcol\Ats\Services\Shortlists::isShortlisted(\Eshcol\Ats\App::get(), (int) $a['stage_id']);
$ckSvc ??= new \Eshcol\Ats\Services\ScreeningChecklist(\Eshcol\Ats\App::get());
$ck = $ckSvc->forApplication((int) $a['id']);
$ckOk = $ck ? count(array_filter($ck['lines'], fn ($l) => $l['state'] === 'ok')) : 0;
$fitSvc ??= new \Eshcol\Ats\Services\FitAssessor(\Eshcol\Ats\App::get());
$f = $fitSvc->forApplication((int) $a['id']);
$role = $appDb->one('SELECT location, exp_min, exp_max FROM roles WHERE id = ?', [(int) $a['role_id']]) ?: [];
$eff = $a['eff_score'] !== null ? (int) $a['eff_score'] : null;
$own = json_decode((string) ($a['override_parts'] ?? ''), true) ?: [];
$isOwn = $a['override_score'] !== null;
$pid = (int) $a['id'];
?>
<section class="cp-band lav" id="app-<?= $pid ?>">
  <div class="cp-lead"><small><?= e(implode(" · ", array_filter([$a["code"], $a["role_location"], "added " . nice_date($a["applied_at"])]))) ?></small>
    <h2><a href="/roles/<?= (int) $a['role_id'] ?>"><?= e($a['title']) ?></a></h2><?= e($a['client']) ?>
    <?= $appShort ? ' <span class="chip shorted" style="text-decoration:none">✓ ' . e($a['stage'] ?? 'Shortlisted') . '</span>' : '' ?></div>
  <?php $tr = fn (?string $s): string => ['good' => '#006400', 'watch' => '#c2410c', 'bad' => '#dc143c'][$s ?? ''] ?? '#9b95ad'; // colour rules, 15 Dec 2026 ?>
  <?= $ring($eff === null ? '–' : (string) $eff, $eff ?? 0, $tr($eff === null ? null : ($eff >= 70 ? 'good' : ($eff >= 40 ? 'watch' : 'bad'))), 'Score', $isOwn ? 'includes your own points' : 'Recruit\'s ranking', 'score-ring-' . $pid) ?>
  <?php if ($ck): ?><?= $ring($ckOk . '/' . count($ck['lines']), count($ck['lines']) ? $ckOk / count($ck['lines']) * 100 : 0, $tr(count($ck['lines']) - $ckOk <= 0 ? 'good' : (count($ck['lines']) - $ckOk === 1 ? 'watch' : 'bad')), 'Checklist', 'points met') ?><?php endif; ?>
  <?php if ($mustRule): ?><?= $ring('✓', 100, $tr(!empty($must['fresher']) && (float) ($must['points'] ?? 0) < (float) ($must['max'] ?? 50) ? 'watch' : 'good'), 'Must-haves', e($mustRule)) ?><?php elseif ($mustTotal): ?><?= $ring($mustMet . '/' . $mustTotal, $mustMet / $mustTotal * 100, $tr($mustTotal - $mustMet <= 0 ? 'good' : ($mustTotal - $mustMet === 1 ? 'watch' : 'bad')), 'Must-haves', 'found or confirmed') ?><?php endif; ?>
  <?php if ($f && $f['status'] === 'done'): ?><?= $ring((string) (int) $f['score'], (int) $f['score'], '#8a5cc6', 'Claude', e($f['band']) . ($f['outdated'] ? ' · role changed' : '')) ?><?php endif; ?>
</section>

<div class="cp-g3">
<div>
  <?php if ($ck): $ckMark = ['ok' => ['✓', 'meets it'], 'check' => ['!', 'check it'], 'miss' => ['×', 'misses it'], 'unknown' => ['?', 'not known']];
    $ckPts = $ckSvc->pointsOf($pid, (int) ($user['id'] ?? 0)); ?>
  <section class="card cpc">
    <h2 class="cph"><?= icon('check') ?>Checklist <span class="n">meets <?= $ckOk ?> of <?= count($ck['lines']) ?><?= $ck['checks'] ? ' · ' . $ck['checks'] . ' to check' : '' ?><?= $ck['misses'] ? ' · ' . $ck['misses'] . ' missed' : '' ?></span></h2>
    <div class="cpb">
      <?php if (!empty($a['fit_note']) && $a['source'] === 'routed'): ?><p style="margin:0 0 8px"><span class="chip sand">↪ <?= e($a['fit_note']) ?></span></p><?php endif; ?>
      <p class="small muted" style="margin:0 0 4px">👍 or 👎 any point; 💬 to say why.</p>
      <ul class="checklist-lines cp-lines">
        <?php foreach ($ck['lines'] as $l): $mk = $ckMark[$l['state']]; $mine = $ckPts[$l['key']] ?? []; $v = (string) ($mine['verdict'] ?? ''); $n = (string) ($mine['note'] ?? ''); ?>
          <li class="ck-<?= e($l['state']) ?>"><span class="cp-sign s-<?= e($l['state']) ?>" aria-hidden="true"><?= $mk[0] ?></span><span class="visually-hidden"><?= e($mk[1]) ?>:</span>
            <span class="ck-text"><b><?= e($l['label']) ?></b><span><?= e($l['text']) ?></span></span>
            <form method="post" action="/applications/<?= $pid ?>/checklist/point" class="ck-rate" data-checklist-point id="ck-<?= $pid ?>-<?= e($l['key']) ?>"><?= csrf() ?>
              <input type="hidden" name="point" value="<?= e($l['key']) ?>">
              <button class="ck-btn" type="submit" name="verdict" value="up" aria-pressed="<?= $v === 'up' ? 'true' : 'false' ?>" title="<?= e($l['label']) ?> is right"><span aria-hidden="true">👍</span><span class="visually-hidden"><?= e($l['label']) ?> is right</span></button>
              <button class="ck-btn" type="submit" name="verdict" value="down" aria-pressed="<?= $v === 'down' ? 'true' : 'false' ?>" title="<?= e($l['label']) ?> is wrong"><span aria-hidden="true">👎</span><span class="visually-hidden"><?= e($l['label']) ?> is wrong</span></button>
              <button class="ck-btn" type="button" data-ck-comment aria-expanded="<?= $n !== '' ? 'true' : 'false' ?>" title="Comment on <?= e($l['label']) ?>"><span aria-hidden="true">💬</span><span class="visually-hidden">Comment on <?= e($l['label']) ?></span></button>
            </form>
            <input type="text" name="note" form="ck-<?= $pid ?>-<?= e($l['key']) ?>" maxlength="300" value="<?= e($n) ?>" placeholder="Why? (Enter to save)" aria-label="Your comment on <?= e($l['label']) ?>" class="ck-note"<?= $n !== '' ? '' : ' hidden' ?>></li>
        <?php endforeach; ?>
      </ul>
      <?php if ($f && $f['status'] === 'done'): ?>
        <details><summary>Claude's full assessment: <?= (int) $f['score'] ?>, <?= e($f['band']) ?></summary>
          <p class="small" style="margin:8px 0 0"><?= e($f['result']['summary'] ?? '') ?></p>
          <?php if (!empty($f['breakdown']['knockout'])): ?><p class="small" style="margin:6px 0 0"><span class="chip no" style="text-decoration:none"><?= e($f['breakdown']['knockout']) ?></span></p><?php endif; ?>
          <div style="padding-top:8px"><?php include __DIR__ . '/../partials/fit_detail.php'; ?></div></details>
      <?php elseif ($f && in_array($f['status'], ['pending', 'reading'], true)): ?>
        <p class="small muted" style="margin:10px 0 0">Claude will assess this candidate for the role<?= \Eshcol\Ats\App::get()->setting('fit_batch', '0') === '1' ? ', usually within the hour' : ' within a few minutes' ?>.</p>
      <?php elseif ($f && $f['status'] === 'batched'): ?>
        <p class="small muted" style="margin:10px 0 0">Claude is assessing this candidate for the role in a half-price batch; the result usually arrives within the hour.</p>
      <?php elseif ($f && $f['status'] === 'skipped'): $sk = $appDb->one('SELECT id, title FROM roles WHERE id = ?', [(int) $f['skipped_for']]); ?>
        <form method="post" action="/applications/<?= $pid ?>/fit" class="row" style="margin:10px 0 0;align-items:center;gap:8px"><?= csrf() ?><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
          <span class="small muted">One assessment per client: Claude assesses them for <?= $sk ? e($sk['title']) : 'another role' ?> instead.</span>
          <button class="btn ghost small" type="submit">Assess for this role too</button>
        </form>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="card cpc<?= $toReview ? ' to-review' : '' ?>" id="<?= $isMain && $sq && $sq['status'] === 'answered' ? 'screening' : 'answers-' . $pid ?>">
    <h2 class="cph"><?= icon('chat') ?>Their answers</h2>
    <div class="cpb">
    <?php if ($toReview):
      $needs = array_filter([
          $a['role_ctc_max'] !== null ? 'Budget up to ' . lpa($a['role_ctc_max']) : null,
          $a['role_notice_max'] !== null ? 'Joining within ' . (int) $a['role_notice_max'] . ' days' : null,
          $a['role_location'] ? 'Based in ' . $a['role_location'] . (isset(WORK_MODES[$a['role_work_mode'] ?? '']) ? ' (' . WORK_MODES[$a['role_work_mode']] . ')' : '') : null,
      ]); ?>
      <section class="review-panel" id="review-<?= $pid ?>" aria-label="Review their answers">
        <p class="eyebrow" style="margin:0 0 2px;color:#7E6114">Waiting on you</p>
        <h3 style="margin:0 0 6px">Review their answers</h3>
        <p class="small" style="margin:0 0 10px">They completed their application <?= e(nice_date($sq['answered_at'], true)) ?>. Check the points below against what the role needs, then decide.</p>
        <div class="review-grid">
          <div>
            <p class="small" style="margin:0 0 4px"><b>To check</b></p>
            <?php if ($sqFlags): ?><ul class="review-flags"><?php foreach ($sqFlags as $fl): ?><li>⚑ <?= e($fl) ?></li><?php endforeach; ?></ul>
            <?php else: ?><p class="small" style="margin:0;color:var(--cp-g)">✓ Nothing flagged: within the budget, notice and location the role allows.</p><?php endif; ?>
          </div>
          <?php if ($needs): ?><div><p class="small" style="margin:0 0 4px"><b>The role needs</b></p><ul class="small" style="margin:0;padding-left:18px"><?php foreach ($needs as $nd): ?><li><?= e($nd) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        </div>
        <table class="qa review-qa"><?php foreach ($sq['answers'] as $ans): ?><tr<?= $ans['flagged'] ? ' class="flagged"' : '' ?>><td><?= e($ans['prompt']) ?></td><td><?= e((string) $ans['answer']) ?></td></tr><?php endforeach; ?></table>
        <form method="post" action="/applications/<?= $pid ?>/review" class="review-decide"><?= csrf() ?>
          <?php if ($fromList): ?><input type="hidden" name="from" value="dashboard"><?php endif; ?>
          <label for="rv<?= $pid ?>" class="small"><b>Your remark</b> <span class="muted">(needed for Future requirement and Not suitable)</span></label>
          <input type="text" id="rv<?= $pid ?>" name="reason" maxlength="255" list="stage-reasons" placeholder="e.g. Good accountant, expects 6 LPA against a 4.2 budget">
          <div class="actions" style="margin-top:8px">
            <button class="btn small" type="submit" name="decision" value="approve"><?= icon('check', 'sm') ?>Approve</button>
            <button class="btn small keep-btn" type="submit" name="decision" value="future">Future requirement</button>
            <button class="btn ghost small" type="submit" name="decision" value="unsuitable"><?= icon('x', 'sm') ?>Not suitable</button>
          </div>
          <p class="small muted" style="margin:6px 0 0">Approve moves them on from <?= e($a['stage']) ?> and takes them off your list. <?= $fromList ? 'You then go straight to the next one waiting.' : '' ?></p>
        </form>
      </section>
    <?php elseif ($sq && $sq['status'] === 'answered'): ?>
      <p class="small" style="margin:0 0 6px"><b>Details from the candidate</b> · <?= e(nice_date($sq['answered_at'], true)) ?><?= !empty($sq['reviewed_at']) ? ' · <span class="chip yes" style="text-decoration:none">reviewed ' . e(nice_date($sq['reviewed_at'])) . '</span>' : '' ?></p>
      <?php foreach ($sqFlags as $fl): ?><span class="chip flag">⚑ <?= e($fl) ?></span><?php endforeach; ?>
      <details><summary>Their answers (<?= count($sq['answers']) ?>)</summary>
        <table class="qa"><?php foreach ($sq['answers'] as $ans): ?><tr<?= $ans['flagged'] ? ' class="flagged"' : '' ?>><td><?= e($ans['prompt']) ?></td><td><?= e((string) $ans['answer']) ?></td></tr><?php endforeach; ?></table></details>
    <?php else: ?>
      <form method="post" action="/applications/<?= $pid ?>/questionnaire" id="<?= 'screening-' . $pid ?>"><?= csrf() ?>
        <p class="small muted" style="margin:0 0 8px"><?= !$sq ? 'Not asked for their details yet.' : (in_array($sq['status'], ['sent', 'opened'], true) ? 'Asked for their details ' . e(nice_date($sq['created_at'])) . ($sq['status'] === 'opened' ? ' (opened)' : '') . ($sq['reminded_at'] ? ', reminded ' . e(nice_date($sq['reminded_at'])) : '') . ($sq['final_at'] ? ', final email ' . e(nice_date($sq['final_at'])) : '') . '. No answer yet. (What they have given so far is on the Overview tab, Key facts.)' : ($sq['status'] === 'declined' ? '<b>Said they are no longer interested</b> (' . e(nice_date($sq['declined_at'])) . ').' : 'The link expired unanswered.')) ?></p>
        <?php if (!$c['do_not_contact'] && !$c['removal_requested_at'] && empty($c['unreliable_at']) && $c['email']): ?><button class="btn ghost small" type="submit"><?= $sq ? 'Send a new link' : 'Ask for their details' ?></button><?php endif; ?>
      </form>
    <?php endif; ?>
    <?php if ($waNumber && !$c['do_not_contact'] && !$c['removal_requested_at']): ?>
      <details class="wa"><summary>💬 WhatsApp about this role</summary>
        <ul class="wa-list"><?php foreach ($wa->messages($c, $a, (string) $user['name']) as $k => $m): if ($k === 'hello') { continue; } ?>
          <li><a href="/candidates/<?= (int) $c['id'] ?>/whatsapp?app=<?= $pid ?>&amp;t=<?= e($k) ?>" target="_blank" rel="noopener"><?= e($m['label']) ?></a><br><span class="small muted"><?= e(mb_strimwidth($m['text'], 0, 140, '…')) ?></span></li>
        <?php endforeach; ?></ul>
        <p class="hint" style="margin:0">WhatsApp opens with the message typed; check it and press send. It's noted on this candidate. To ask for a call, use <b>Call back</b> at the top.</p>
      </details>
    <?php endif; ?>
    </div>
  </section>
</div>

<div>
  <?php if ($mustTotal): ?>
  <section class="card cpc">
    <h2 class="cph"><?= icon('clipboard') ?>Must-have skills <span class="n"><?= $mustRule ? e($mustRule) : $mustMet . ' of ' . $mustTotal ?></span></h2>
    <div class="cpb">
      <table class="cp-must"><thead><tr><th style="width:40%">Must-have</th><th style="width:26%">In the CV</th><th>Result</th></tr></thead><tbody>
      <?php foreach ($must['matched'] ?? [] as $m): $conf = !empty($m['confirmed']); ?>
        <tr><td><?= e($m['value']) ?></td><td><?= $conf ? 'Confirmed by you' : 'Found' ?></td>
          <td><span class="pill">Met</span><?php if ($conf): ?><form method="post" action="/applications/<?= $pid ?>/must-confirm" class="cp-undo"><?= csrf() ?><input type="hidden" name="value" value="<?= e($m['value']) ?>"><button class="linkish" name="has" value="clear" type="submit">undo</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($must['missing'] ?? [] as $v): $no = array_key_exists($v, $saidMap) && !$saidMap[$v]; ?>
        <tr><td><?= e($v) ?></td><td><?= $no ? 'Not done' : 'Not shown' ?></td>
          <td><?php if ($no): ?><span class="pill r">Doesn't have</span><form method="post" action="/applications/<?= $pid ?>/must-confirm" class="cp-undo"><?= csrf() ?><input type="hidden" name="value" value="<?= e($v) ?>"><button class="linkish" name="has" value="clear" type="submit">undo</button></form>
            <?php else: ?><span class="pill o">Ask on call</span>
              <form method="post" action="/applications/<?= $pid ?>/must-confirm" class="cp-confirm"><?= csrf() ?><input type="hidden" name="value" value="<?= e($v) ?>">
                <button class="btn small cp-yes" name="has" value="1" type="submit">✓ Has it</button><button class="btn small ghost cp-no" name="has" value="0" type="submit">✗ Doesn't</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php $evid = array_filter($must['matched'] ?? [], fn ($m) => empty($m['confirmed'])); if ($evid || !empty($bd['nice'])): ?>
        <details><summary>Where the CV shows it</summary>
          <?php if ($bd['nice'] ?? []): ?><p style="margin:8px 0 4px"><?php foreach ($bd['nice'] as $n): ?><span class="chip sand" title="Nice-to-have">+ <?= e($n) ?></span><?php endforeach; ?></p><?php endif; ?>
          <ul class="evidence"><?php foreach ($evid as $m): ?><li><b><?= e($m['value']) ?></b>: <?= $m['snippet'] ?></li><?php endforeach; ?></ul></details>
      <?php endif; ?>
      <?php if ($isMain && !empty($askOnCall)): ?>
        <h3>Ask on the call</h3>
        <ol class="small cp-ask"><?php foreach ($askOnCall as $q): ?><li><?= e($q) ?></li><?php endforeach; ?></ol>
      <?php endif; ?>
      <p class="small muted" style="margin:8px 0 0">After the call, press <b>Has it</b> or <b>Doesn't</b>. Each one you confirm counts in the score; it is noted on the candidate.</p>
    </div>
  </section>
  <?php endif; ?>

  <section class="card cpc">
    <h2 class="cph"><?= icon('sliders') ?>Score <span class="n">move a slider to set your own</span></h2>
    <div class="cpb">
    <?php if (!$parts): ?><p class="muted small" style="margin:0">Not scored yet.</p><?php else:
      $sumMax = array_sum(array_map(fn ($p) => (float) $p['max'], $parts)); ?>
      <form method="post" action="/applications/<?= $pid ?>/override" data-score-form data-max="<?= e((string) $sumMax) ?>" data-ring="score-ring-<?= $pid ?>"><?= csrf() ?>
        <?php $band = fn (float $pct) => $pct >= 70 ? 'sl-g' : ($pct >= 40 ? 'sl-o' : 'sl-r'); // 15 Dec 2026: green 70% and up, orange 40 to 69, red below 40
        foreach ($parts as $k => $p): $calc = round((float) $p['points'], 1);
          $val = array_key_exists($k, $own) ? (float) $own[$k] : $calc; $nf = fn ($x) => rtrim(rtrim(number_format((float) $x, 1), '0'), '.');
          // Full marks fill the bar (15 Dec 2026). The qualification reward (higher level, professional) stretches it only when earned.
          $top = max((float) $p['max'], $calc, $val); $full = max((float) $p['max'], 0.5); ?>
          <div class="cp-sl <?= $band($val * 100 / $full) ?>">
            <div class="cp-sl-top"><label for="sl-<?= $pid ?>-<?= e($k) ?>"><?= e($p['label']) ?></label><b><output><?= $nf($val) ?></output> / <?= (int) $p['max'] ?></b></div>
            <input type="range" id="sl-<?= $pid ?>-<?= e($k) ?>" name="parts[<?= e($k) ?>]" min="0" max="<?= e((string) $top) ?>" step="0.5" value="<?= e((string) $val) ?>" data-calc="<?= e((string) $calc) ?>" data-full="<?= e((string) $full) ?>">
            <div class="cp-why"><?= e($p['note']) ?><span class="cp-yours"><?= array_key_exists($k, $own) ? '· yours (Recruit: ' . $nf($calc) . ')' : '' ?></span></div>
          </div>
        <?php endforeach; ?>
        <div class="cp-total"><div><span class="label">Score</span><span class="small muted" data-total-note><?= $isOwn ? 'Includes your own points' : 'Worked out by Recruit' ?></span></div><b data-total class="<?= $eff !== null ? $band((float) $eff) : '' ?>"><?= $eff ?? '–' ?></b></div>
        <input type="text" name="override_reason" maxlength="255" value="<?= e((string) $a['override_reason']) ?>" placeholder="Why your own points? e.g. Spoke to her: has payroll experience not on the CV" aria-label="Why your own points" style="width:100%;margin-top:10px">
        <div class="actions" style="margin-top:8px"><button class="btn small" type="submit">Save my score</button><button class="btn ghost small" type="submit" name="reset" value="1" formnovalidate>Back to Recruit's score</button></div>
      </form>
      <?php if (!empty($bd['unknown'])): ?><p class="small" style="margin:8px 0 0"><span class="confirm">confirm</span> Not found in the CV: <?= e(implode(', ', $bd['unknown'])) ?>. Scored at half until confirmed.</p><?php endif; ?>
      <details><summary>Why this score</summary><p class="small muted" style="margin:8px 0 0">Must-haves 50, experience 15, qualification 10, location 10, notice 10, CTC 5. A higher qualification earns a reward on top (a level higher +5, professional +10), so a very strong candidate can pass 100. Below the minimum experience the points rise steadily with the years (70% at the minimum); inside the band 70% to 100%; more experience never costs points. The checklist is what decides; the score ranks people within a position.</p></details>
    <?php endif; ?>
    </div>
  </section>
</div>

<div>
  <section class="card cpc">
    <h2 class="cph"><?= icon('calendar') ?>Where it stands</h2>
    <div class="cpb">
      <?php $cur = null; foreach ($stages as $st) { if ((int) $st['id'] === (int) $a['stage_id']) { $cur = $st; } }
        $closed = $cur && !in_array($cur['kind'], ['active', 'success'], true); ?>
      <?php if ($closed): ?><p style="margin:0 0 10px"><span class="pill <?= $cur['kind'] === 'hold' ? 'o' : 'r' ?>"><?= e($cur['name']) ?></span></p><?php endif; ?>
      <div class="cp-steps">
        <?php foreach ($stages as $st): if (!in_array($st['kind'], ['active', 'success'], true)) { continue; }
          $state = $closed || !$cur ? '' : ((int) $st['sort'] < (int) $cur['sort'] ? 'done' : ((int) $st['id'] === (int) $cur['id'] ? 'now' : '')); ?>
          <div class="cp-step <?= $state ?>"><b><?= e($st['name']) ?><?= $state === 'now' && isset($a['iv_round']) && \Eshcol\Ats\Services\Stages::is(\Eshcol\Ats\App::get(), (int) $st['id'], \Eshcol\Ats\Services\Stages::INTERVIEW) ? ' · Round ' . (int) $a['iv_round'] : '' ?></b></div>
        <?php endforeach; ?>
      </div>
      <?php $cv = $clientViews[$pid] ?? null; if ($cv): ?>
        <p class="small" style="margin:10px 0 0"><a href="/shortlists/<?= (int) $cv['shortlist_id'] ?>">Sent to the client</a>: <?= $cv['decision'] ? '<span class="chip ' . ['shortlist' => 'yes', 'hold' => 'sand', 'reject' => 'flag'][$cv['decision']] . '">' . e(\Eshcol\Ats\Services\Shortlists::DECISIONS[$cv['decision']]) . '</span>' . ($cv['comment'] ? ' &ldquo;' . e($cv['comment']) . '&rdquo;' : '') : '<span class="muted">no decision yet</span>' ?></p>
      <?php endif; ?>
      <?php if (array_key_exists('permission', $a) && !($a['is_pool'] ?? false)): $perm = $a['permission']; ?>
        <form method="post" action="/applications/<?= $pid ?>/permission" class="cp-tint small"><?= csrf() ?>
          <b>Put forward to the client:</b>
          <?= $perm === 'yes' ? '<span class="chip yes">they agreed</span>' : ($perm === 'not_yet' ? '<span class="chip flag">check with them first</span>' : '<span class="muted">not asked yet</span>') ?>
          <?= $a['permission_at'] ? '<span class="muted">(' . e($a['permission_via'] === 'details_form' ? 'details form' : 'on a call') . ', ' . e(nice_date($a['permission_at'])) . ')</span>' : '' ?>
          <div class="actions" style="margin-top:6px"><?php if ($perm !== 'yes'): ?><button class="btn ghost small" type="submit" name="permission" value="yes">They agreed</button><?php endif; ?>
          <?php if ($perm !== 'not_yet'): ?><button class="btn ghost small" type="submit" name="permission" value="not_yet">Not yet</button><?php endif; ?></div>
        </form>
      <?php endif; ?>
      <form method="post" action="/applications/<?= $pid ?>/stage" class="row" style="margin:12px 0 0;align-items:center"><?= csrf() ?><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
        <label for="st<?= $pid ?>" style="margin:0">Change the stage</label>
        <select id="st<?= $pid ?>" name="stage_id" data-autosubmit style="max-width:240px"><?= stage_options($stages, (int) $a['stage_id'], isset($a['iv_round']) ? (int) $a['iv_round'] : null) ?></select><noscript><button class="btn small">Move</button></noscript>
      </form>
      <?php $weakFwd = \Eshcol\Ats\Services\Agreement::extrasOn(\Eshcol\Ats\App::get()) && !in_array($a['stage_kind'] ?? '', ['fail', 'hold'], true) && $f && $f['status'] === 'done' && $f['band'] === 'Weak'
          && \Eshcol\Ats\Services\Agreement::isForward(\Eshcol\Ats\App::get(), (int) $a['stage_id']);
      if (in_array($a['stage_kind'] ?? '', ['fail', 'hold'], true) || $weakFwd): $rsn = (string) ($a['stage_reason'] ?? ''); $isHold = $a['stage_kind'] === 'hold'; ?>
        <form method="post" action="/applications/<?= $pid ?>/reason" class="reason-box<?= $rsn === '' ? ' missing' : '' ?>"><?= csrf() ?><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
          <label for="rs<?= $pid ?>"><?= $weakFwd ? ($rsn === '' ? '<b>Claude called them Weak. Why take them forward?</b> Add a remark: Claude learns from it ("Suggest rule changes")' : '<b>Why taken forward</b>')
            : ($rsn === '' ? ($isHold ? '<b>Kept for a future requirement.</b> Add a note for later: why they are worth keeping' : '<b>Why ' . e(mb_strtolower($a['stage'])) . '?</b> Add a remark for future reference') : ($isHold ? '<b>Note for later</b>' : '<b>Reason</b>')) ?></label>
          <div class="row" style="align-items:center;gap:8px;margin:4px 0 0">
            <input type="text" id="rs<?= $pid ?>" name="reason" value="<?= e($rsn) ?>" maxlength="255" list="stage-reasons" placeholder="<?= $weakFwd ? 'e.g. Strong GST work in practice; the CV undersells it' : 'e.g. Qualification below the requirement: BBM and MBA; minimum is B.Com' ?>" style="flex:1;min-width:0">
            <button class="btn small" type="submit">Save</button>
          </div>
          <?php if ($rsn !== '' && !empty($a['stage_reason_at'])): ?><p class="small muted" style="margin:4px 0 0">Saved <?= e(nice_date($a['stage_reason_at'], true)) ?></p><?php endif; ?>
        </form>
      <?php endif; ?>
    </div>
  </section>

  <?php if (empty($a['is_pool'])): ?>
  <section class="card cpc" id="<?= $isMain ? 'interviews' : 'interviews-' . $pid ?>">
    <h2 class="cph"><?= icon('video') ?>Interviews</h2>
    <div class="cpb"><?php $ivNoHead = true; include __DIR__ . '/_interviews.php'; ?></div>
  </section>

  <section class="card cpc">
    <h2 class="cph"><?= icon('award') ?>Offer and joining</h2>
    <div class="cpb">
      <?php include __DIR__ . '/_decide.php'; ?>
      <?php if (!empty($placements[$pid])) { $p = $placements[$pid]; include __DIR__ . '/_placement.php'; } ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($isMain && ($openRoles || $canMove || $pools)): ?>
  <section class="card cpc">
    <h2 class="cph"><?= icon('arrow-right') ?>Move</h2>
    <div class="cpb">
      <?php if ($openRoles || $canMove): ?>
      <form method="post" action="/candidates/<?= (int) $c['id'] ?>/roles"><?= csrf() ?>
        <?php if ($canMove): ?><input type="hidden" name="from_app" value="<?= $pid ?>"><?php endif; ?>
        <label for="role" class="small muted"><?= $canMove ? 'Move from ' . e($a['title']) . ' to' : 'Add to another open position' ?></label>
        <select id="role" name="role_id" required style="margin:6px 0 10px"><option value="">Choose…</option>
          <?php foreach ($openRoles as $r): ?><option value="<?= $r['id'] ?>"><?= e($r['title']) ?> · <?= e($r['client']) ?></option><?php endforeach; ?>
          <?php if ($canMove): ?><option value="future">Future requirement (keep for later)</option><?php endif; ?>
        </select>
        <button class="btn small" type="submit"><?= $canMove ? 'Move' : 'Add and score' ?></button>
        <?php if ($canMove): ?><p class="hint" style="margin:6px 0 0"><?= e($a['title']) ?> becomes Future requirement. No message goes to the candidate.</p><?php endif; ?>
      </form>
      <?php endif; ?>
      <?php if ($pools): ?>
        <details><summary>Also kept for future openings (<?= count($pools) ?> talent <?= count($pools) === 1 ? 'pool' : 'pools' ?>)</summary>
          <ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach ($pools as $pl): ?><li><a href="/roles/<?= (int) $pl['role_id'] ?>"><?= e($pl['title']) ?></a><?= $pl['fit_note'] ? ' <span class="muted">· ' . e($pl['fit_note']) . '</span>' : '' ?></li><?php endforeach; ?></ul></details>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
</div>
