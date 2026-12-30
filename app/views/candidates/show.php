<?php
$srcLabel = function (string $k) use ($sources, $c): string {
    if (($c[$k] ?? null) === null || $c[$k] === '') {
        return ' <span class="src">not found</span>';
    }
    return match ($sources[$k] ?? '') {
        'you' => ' <span class="src">confirmed</span>',
        'estimated' => ' <span class="confirm" title="Worked out from job dates. Please check.">estimated</span>',
        'filename' => ' <span class="confirm" title="Taken from the file name. Please check.">from file name</span>',
        'ocr' => ' <span class="confirm" title="Read from a scan. Please check.">from scan</span>',
        'candidate' => ' <span class="src" title="Given by the candidate in the screening questions">from candidate</span>',
        'email' => ' <span class="confirm" title="Taken from the email the CV came with. Please check.">from email</span>',
        'ai' => ' <span class="src" title="Read from the CV by Claude">read by Claude</span>',
        default => ' <span class="src">from CV</span>',
    };
};
$facts = [
    'Current position' => [e($c['current_title'] ?: '–'), 'current_title'],
    'Level' => [e(level_name(exp_now($c)) ?? '–'), 'exp_months'],
    'Email' => [$c['email'] ? '<a href="#compose" title="Write to them from Recruit">' . e($c['email']) . '</a>' : '–', 'email'],
    'Phone' => [$c['phone'] ? e($c['phone']) . ($c['phone_norm'] ? ' <a class="small" href="/candidates/' . (int) $c['id'] . '/whatsapp" target="_blank" rel="noopener">WhatsApp</a>' : '') : '–', 'phone'],
    'LinkedIn' => [!empty($c['linkedin_url']) ? '<a href="' . e($c['linkedin_url']) . '" target="_blank" rel="noopener noreferrer">' . e(preg_replace('#^https://www\.linkedin\.com/#', 'linkedin.com/', $c['linkedin_url'])) . '</a>' : '–', 'linkedin_url'],
    'Experience' => [e(experience(exp_now($c))) . (($xc = \Eshcol\Ats\Services\ExperienceCheck::assess($c))['label'] !== 'Unknown' ? ' <span class="chip ' . e($xc['tone']) . '" title="' . e($xc['note']) . '">' . e($xc['label']) . ($xc['old'] ? ' · old CV' : '') . '</span>' : '') . ($xc['check'] || $xc['old'] ? '<br><span class="small muted">' . e($xc['note']) . '</span>' : '') . (exp_is_estimate($c)
        ? ' <span class="confirm" title="Grown from ' . e(experience($c['exp_months'])) . ' on ' . e(nice_date($c['exp_as_of'])) . ', assuming they stayed in work">estimated today</span><br><span class="small muted">' . e(experience($c['exp_months'])) . ' as of ' . e(nice_date($c['exp_as_of'])) . '</span>'
        : ''), 'exp_months'],
    'Location' => [e($c['location'] ?: '–'), 'location'],
    'Locality' => [e($c['locality'] ?? '' ?: '–') . (!empty($c['pin_code']) ? ' <span class="muted">· PIN ' . e($c['pin_code']) . '</span>' : ''), 'locality'],
    'Current CTC' => [e(lpa($c['ctc_current_lpa'])), 'ctc_current_lpa'],
    'Lowest they\'d accept' => [e(lpa($c['ctc_min_lpa'])), 'ctc_min_lpa'],
    'Notice' => [($c['notice_days'] === null ? '–' : ((int) $c['notice_days'] === 0 ? 'Immediate' : (int) $c['notice_days'] . ' days'))
        . (!empty($c['serving_notice']) ? ' <span class="chip yes" title="The CV says they are serving notice">serving notice' . (!empty($c['last_working_day']) ? ', last day ' . e(nice_date($c['last_working_day'])) : '') . '</span>' : ''), 'notice_days'],
    'Qualification' => [e($c['qualifications'] ?: '–'), 'qualifications'],
    'Current employer is' => [e($c['employer_type'] ?? '' ?: '–'), 'employer_type'],
    'Software' => [e($c['software'] ?? '' ?: '–'), 'software'],
    'Languages' => [e($c['languages'] ?? '' ?: '–'), 'languages'],
    'Came from' => [e(channel_name($c['channel'] ?? null)), 'channel'],
];
// Back goes to wherever you came from (24 Nov 2026, \Eshcol\Ats\Back): My day, Calendar, a search... A position
// keeps its own Back below (its title, your row in the list).
$origin = \Eshcol\Ats\Back::safe($_GET['back'] ?? null);
$backRole = (int) ($_GET['role'] ?? 0);
if ($origin !== null && preg_match('#^/roles/(\d+)(?:[?\#].*)?$#', $origin, $om) && !str_contains($origin, 'back=')) {
    $backRole = (int) $om[1];
    $backRoleFrag = str_contains($origin, '#') ? substr($origin, strpos($origin, '#')) : ''; // the section he came from, used when his row isn't found (24 Nov 2026)
    $origin = null;
} elseif ($origin !== null) {
    $backRole = 0;
}
$wa =new \Eshcol\Ats\Services\WhatsApp(\Eshcol\Ats\App::get());
$waNumber = \Eshcol\Ats\Services\WhatsApp::number($c);
?>
<?php $nm = $c['full_name'] ?: 'Name not found'; ?>
<?php // Stays in view under the search bar while you scroll (16 Nov 2026), and names the position.
$backTitle = $backRole ? (string) \Eshcol\Ats\App::get()->db->col('SELECT title FROM roles WHERE id = ?', [$backRole]) : '';
// Back lands on their row in the list (17 Nov 2026), not the top of the position page: #app-{id} on the role page.
$backApp = $backRole ? (int) (array_values(array_filter($apps, fn ($x) => (int) $x['role_id'] === $backRole))[0]['id'] ?? 0) : 0; ?>
<div class="back-bar"><?= $origin !== null ? '<a class="back-btn" href="' . e($origin) . '">‹ Back to ' . e(\Eshcol\Ats\Back::label($origin)) . '</a>' : ($backRole ?'<a class="back-btn" href="/roles/' . $backRole . ($backApp ? '#app-' . $backApp : e($backRoleFrag ?? '')) . '" data-back-role="' . $backRole . '"' . ($backApp ? ' data-back-app="' . $backApp . '"' : '') . '>‹ Back to ' . e($backTitle !== '' ? $backTitle : 'the role') . '</a>' : (\Eshcol\Ats\Access::restricted(\Eshcol\Ats\Auth::user()) ? '<a class="back-btn" href="/roles">‹ Your positions</a>' : '<a class="back-btn" href="/candidates">‹ Candidates</a>')) ?> <span class="ref"><?= ref_candidate($c['id']) ?></span> <span class="back-name"><?= e($nm) ?></span></div>
<?php
// The candidate page, redesigned (14 Dec 2026, Benjamin's mock-ups, rounds 1-4): a header, a band of rings per tab,
// and three columns of cards with grape heading bars. Each fact shows once. Tabs: Overview, Positions, Messages, CV
// (the old "History & details" is folded into Overview).
$ring = function (string $val, float $pct, string $colour, string $label, string $sub, string $id = ''): string {
    $pct = max(0, min(100, $pct));
    return '<div class="cp-metric"><div class="cp-ring" style="--v:' . round($pct) . '%;--c:' . $colour . '"' . ($id !== '' ? ' id="' . e($id) . '"' : '') . '><b>' . e($val) . '</b></div>'
        . '<div><b>' . e($label) . '</b><span>' . $sub . '</span></div></div>';
};
// Yearly pay with its monthly figure underneath (15 Dec 2026).
$perMonth = fn ($v): string => $v !== null && (float) $v > 0 ? '<em>' . e(\Eshcol\Ats\Services\ScreeningRules::rupees(round((float) $v * 100000 / 12 / 100) * 100)) . ' a month</em>' : '';
// Ring colours by rule (15 Dec 2026): green good, amber watch, red a problem, grey nothing yet. Claude's ring stays grape.
$traffic = fn (?string $state): string => ['good' => '#006400', 'watch' => '#c2410c', 'bad' => '#dc143c'][$state ?? ''] ?? '#9b95ad';
$scoreState = fn ($s): ?string => $s === null ? null : ((int) $s >= 75 ? 'good' : ((int) $s >= 55 ? 'watch' : 'bad'));
$countState = fn (int $missing): string => $missing <= 0 ? 'good' : ($missing === 1 ? 'watch' : 'bad');
$report ??= null;
$realAppsList = array_values(array_filter($apps ?? [], fn ($x) => empty($x['is_pool'])));
$pools = array_values(array_filter($apps ?? [], fn ($x) => !empty($x['is_pool'])));
$mainApp = $apps[0] ?? null;
$isOwner = ($user['role'] ?? '') === 'owner';
$restricted = \Eshcol\Ats\Access::restricted($user ?? null);
$sdb = \Eshcol\Ats\App::get()->db;
$readSt = (string) $sdb->col("SELECT status FROM cv_ai_reads WHERE candidate_id = ? ORDER BY id DESC LIMIT 1", [$c['id']]);
$catSt = (string) $sdb->col('SELECT status FROM categorise_queue WHERE candidate_id = ?', [$c['id']]);

// Distance to the client offices (as before): open or on-hold positions first, else the latest position's office.
$hdrApp = \Eshcol\Ats\App::get();
$hdrCm = new \Eshcol\Ats\Services\Commute(new \Eshcol\Ats\Services\Skills($hdrApp->db));
$kmLines = [];
$kmFirst = null;
$hdrClients = $hdrApp->db->all("SELECT cl.id, cl.name, cl.interview_address, cl.maps_url, MAX(r.status IN ('open','on_hold')) AS live, MAX(a.id) AS last_app
        FROM applications a JOIN roles r ON r.id = a.role_id JOIN clients cl ON cl.id = r.client_id
        WHERE a.candidate_id = ? AND r.is_pool = 0 AND cl.interview_address IS NOT NULL AND cl.interview_address <> ''
        GROUP BY cl.id, cl.name, cl.interview_address, cl.maps_url ORDER BY live DESC, last_app DESC", [(int) $c['id']]);
$hdrClients = array_filter($hdrClients, fn ($x) => (int) $x['live'] === 1) ?: array_slice($hdrClients, 0, 1);
foreach ($hdrClients as $hdrCl) {
    $hdrOff = $hdrCm->localityIn((string) $hdrCl['interview_address'], $hdrCl['maps_url']);
    $hdrCom = $hdrOff ? $hdrCm->between($c['locality'] ?? null, $c['location'] ?? null, $hdrOff, $c['pin_code'] ?? null) : null;
    if (!$hdrCom) { continue; }
    $kmFirst ??= $hdrCom + ['office' => $hdrOff['locality']];
    $hdrWord = ['near' => 'near', 'moderate' => 'moderate', 'far' => 'far'][$hdrCom['level'] ?? ''] ?? '';
    $kmLines[] = '<span title="From ' . e(\Eshcol\Ats\Services\Commute::place($c['locality'] ?? null, $c['location'])) . ' to ' . e($hdrCl['name']) . '\'s office at ' . e($hdrOff['locality']) . (!empty($hdrCom['road']) ? '. By road (Google).">' : '. A straight-line guide, not road distance or travel time.">')
        . e(isset($hdrCom['km']) ? \Eshcol\Ats\Services\Commute::text($hdrCom) . ' from ' . $hdrOff['locality'] . ($hdrWord !== '' ? " ($hdrWord)" : '') : $hdrCom['label'] . ' (office at ' . $hdrOff['locality'] . ')') . '</span>';
}
$nd = $c['notice_days'];
$canWrite = $c['email'] && !$c['do_not_contact'] && !$c['removal_requested_at'];
$hasMsgs = !empty($messages) || $canWrite || !empty($waChat['items']);
$unreadMsgs = count(array_filter($messages ?? [], fn ($mm) => $mm['direction'] === 'in' && empty($mm['read_at'])));
// The questions for the call: shown once, on the Positions tab.
$bf = $report['brief'] ?? null;
$askOnCall = array_values(array_unique(array_merge($report['questions'] ?? [], $bf['check'] ?? [])));
$offerSortV = 0;
foreach ($stages as $st) { if (\Eshcol\Ats\Services\Stages::is($hdrApp, (int) $st['id'], \Eshcol\Ats\Services\Stages::OFFER)) { $offerSortV = (int) $st['sort']; } }
$canMove = $mainApp && empty($mainApp['is_pool']) && ($mainApp['stage_kind'] ?? '') === 'active' && (!$offerSortV || (int) $mainApp['stage_sort'] < $offerSortV);
?>
<div class="cp">
<div class="cp-head">
  <span class="avatar xl" style="--h:<?= avatar_hue($nm) ?>"><?= e(initials($nm)) ?></span>
  <div class="cp-who">
    <h1><?= e($nm) ?> <small class="cp-ref"><?= ref_candidate($c['id']) ?></small><?= $srcLabel('full_name') ?></h1>
    <p class="sub job-line"><?= e($c['current_title'] ?: 'Position not found') ?><?= $c['current_company'] ? ' at ' . e($c['current_company']) : '' ?></p>
    <p class="cp-chips">
      <?= stage_tags($c['id']) ?>
      <span class="chip">Source: <?= e(!empty($c['channel']) ? channel_name($c['channel']) : $c['source']) ?></span><span class="chip">On file since <?= e(nice_date($c['created_at'])) ?></span><span class="chip">Last contact <?= e(nice_date($c['last_activity_at'] ?? $c['created_at'])) ?></span>
      <?php if ($c['do_not_contact']): ?><span class="chip bad">do not contact</span><?php endif; ?>
      <?php if (!empty($c['unreliable_at'])): ?><span class="chip bad">unreliable</span><?php endif; ?>
      <?php if (!empty($c['red_listed_at'])): ?><span class="chip bad">red-listed</span><?php elseif (!empty($c['red_listed_before'])): ?><span class="chip" title="<?= e($c['red_listed_before']) ?>">red-listed before</span><?php endif; ?>
      <?php if (!empty($hrmsExit)): ?><span class="chip<?= $hrmsExit['rehire_ok'] !== null && !(int) $hrmsExit['rehire_ok'] ? ' bad' : '' ?>" title="<?= e(($hrmsExit['designation'] ?? '') . ($hrmsExit['client'] ? ' at ' . $hrmsExit['client'] : '') . ', ' . ($hrmsExit['reason'] ?? '') . ($hrmsExit['rehire_ok'] === null ? '' : ((int) $hrmsExit['rehire_ok'] ? '; would rehire' : '; do not rehire'))) ?>"><?= $hrmsExit['has_left'] ? 'worked at Eshcol to ' . e(date('M Y', strtotime($hrmsExit['last_day']))) : 'leaving Eshcol ' . e(date('j M', strtotime($hrmsExit['last_day']))) ?><?= $hrmsExit['rehire_ok'] !== null && !(int) $hrmsExit['rehire_ok'] ? ', do not rehire' : '' ?></span><?php endif; ?>
      <?php if (in_array($readSt, ['pending', 'reading'], true)): ?><span class="chip state-busy">Claude is reading the CV</span><?php elseif ($readSt === 'failed'): ?><span class="chip bad">Claude could not read the CV</span><?php endif; ?>
      <?php if (in_array($catSt, ['pending', 'working'], true)): ?><span class="chip state-busy">Being given a field of work</span><?php endif; ?>
    </p>
  </div>
  <div class="actions cp-acts">
    <?php if ($c['phone']): ?><a class="btn ghost" href="<?= e(tel_link($c['phone'])) ?>" title="Call <?= e($c['phone']) ?> from this computer"><?= icon('phone') ?><span class="hide-sm">Call</span></a><?php endif; ?>
    <?php if ($waNumber && !$c['do_not_contact']): ?><a class="btn ghost" href="/candidates/<?= (int) $c['id'] ?>/whatsapp" target="_blank" rel="noopener"><?= icon('chat') ?><span class="hide-sm">WhatsApp</span></a><?php endif; ?>
    <?php if ($waNumber && !\Eshcol\Ats\Services\Contact::silenced($c) && empty($c['whatsapp_off'])):
        $cbApps = array_values(array_filter($sdb->all("SELECT a.id, r.title, cl.name AS client FROM applications a JOIN roles r ON r.id = a.role_id
            JOIN clients cl ON cl.id = r.client_id WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.status IN ('open','on_hold') ORDER BY a.id DESC", [(int) $c['id']]),
            fn ($x) => \Eshcol\Ats\Access::allows($user ?? null, 'application', (int) $x['id']))); ?>
    <details class="menu cb-menu">
      <summary class="btn ghost" title="WhatsApp them about a call"><?= icon('phone') ?><span class="hide-sm">Call back</span></summary>
      <div class="menu-list cb-list">
        <?php if (!$cbApps): ?>
          <p class="small" style="margin:4px 6px">Add them to a position first: the call-back WhatsApp names the role.</p>
        <?php else: ?>
        <form method="post" action="/candidates/<?= (int) $c['id'] ?>/wa-call"><?= csrf() ?><input type="hidden" name="back" value="top">
          <?php if (count($cbApps) > 1): ?>
            <label class="small" for="cb-app">About</label>
            <select id="cb-app" name="application_id"><?php foreach ($cbApps as $x): ?><option value="<?= (int) $x['id'] ?>"><?= e($x['title'] . ' · ' . $x['client']) ?></option><?php endforeach; ?></select>
          <?php else: ?><input type="hidden" name="application_id" value="<?= (int) $cbApps[0]['id'] ?>"><p class="small muted" style="margin:0 6px 6px">About <?= e($cbApps[0]['title']) ?></p><?php endif; ?>
          <button type="submit" formaction="/candidates/<?= (int) $c['id'] ?>/wa-missed" formnovalidate><?= icon('phone') ?><div>We tried to call you<small>Sends now: we couldn't reach you, please call back</small></div></button>
          <div class="cb-ask">
            <div class="cb-when">
              <label>Day <input type="date" name="day" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+1 weekday')) ?>" required></label>
              <label>From <input type="time" name="from" value="11:00" required></label>
              <label>To <input type="time" name="to" value="13:00" required></label>
            </div>
            <button type="submit"><?= icon('calendar') ?><div>Ask for a call<small>Asks them to be free at this time</small></div></button>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
    <?php if ($c['email']): ?><a class="btn ghost" href="#compose" title="Write to them from Recruit"><?= icon('mail') ?><span class="hide-sm">Email</span></a><?php endif; ?>
    <?php if (!$restricted): ?><a class="btn" href="/candidates/<?= $c['id'] ?>/edit"><?= icon('edit') ?>Edit</a><?php endif; ?>
    <?php if (empty($c['unreliable_at']) || $isOwner): ?>
    <details class="menu cp-more">
      <summary class="btn ghost"><?= icon('more') ?><span class="hide-sm">More</span></summary>
      <div class="menu-list cp-more-list">
        <?php if (empty($c['unreliable_at'])): ?>
        <details><summary>Mark as unreliable <span class="muted small">(did not turn up, stopped responding, backed out)</span></summary>
          <form method="post" action="/candidates/<?= (int) $c['id'] ?>/unreliable" style="margin-top:8px"><?= csrf() ?>
            <div class="pub-opts"><?php foreach (\Eshcol\Ats\Services\Reliability::REASONS as $k => $v): ?><label class="pub-opt"><input type="radio" name="reason" value="<?= $k ?>" required> <span><?= e($v) ?></span></label><?php endforeach; ?></div>
            <input type="text" name="note" maxlength="300" aria-label="What happened (optional)" placeholder="What happened (optional)" style="width:100%;margin-top:6px">
            <button class="btn small" type="submit" style="margin-top:6px">Mark unreliable</button>
            <span class="hint">Keeps them out of searches, shortlists, screening and interview invitations. You can clear it later.</span>
          </form></details>
        <?php endif; ?>
        <?php if ($isOwner): ?>
        <details id="delete"><summary class="cp-danger">Delete this candidate…</summary>
          <form method="post" action="/candidates/<?= $c['id'] ?>/delete" style="margin-top:10px"><?= csrf() ?>
            <p class="small" style="margin:0 0 8px">Removes them, every CV file and their off-site backup copies, for good. This cannot be undone.</p>
            <div class="field"><label for="del-reason">Why</label>
              <select id="del-reason" name="reason"><option value="requested">They asked to be removed</option><option value="manual">Other reason</option></select>
              <p class="hint">"They asked" keeps a one-way code of their email and phone (not the details themselves), so if they apply again you'll be told.</p></div>
            <div class="field"><label for="del-confirm">Type DELETE to confirm</label><input type="text" id="del-confirm" name="confirm" autocomplete="off"></div>
            <button class="btn" type="submit" style="background:var(--cp-r);border-color:var(--cp-r)">Delete permanently</button>
          </form></details>
        <?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
  </div>
</div>

<?php // Shown only when they apply (red list, client rejection, unreliable, removal asked, new contact details, a scan). ?>
<?php if (!empty($c['red_listed_at'])): ?>
  <div class="cp-ban r"><div><b>Red-listed.</b> <?= e(\Eshcol\Ats\Services\RedList::describe($c)) ?><br><span class="small">A hard rejection on one position: left out of database searches, shortlists, screening and interview invitations for every position, with any client. Set automatically when an application is moved to "Rejected: insufficient information"; this clears it without reversing that stage.</span>
      <?php $rlReview = \Eshcol\Ats\Services\RedList::reviewOn($c); ?>
      <form method="post" action="/candidates/<?= (int) $c['id'] ?>/red-list/permanent" class="small" style="margin-top:6px"><?= csrf() ?>
        <label style="display:inline-flex;gap:6px;align-items:center"><input type="checkbox" name="permanent" value="1" <?= !empty($c['red_list_permanent']) ? 'checked' : '' ?> data-autosubmit> Permanent: keep them off for good</label>
        <span class="muted"> · <?= $rlReview ? 'Otherwise lifted on ' . e(nice_date($rlReview)) . ', then shown as "red-listed before"' : 'Never reviewed' ?></span>
        <noscript><button class="btn small ghost" type="submit">Save</button></noscript>
      </form></div>
    <form method="post" action="/candidates/<?= (int) $c['id'] ?>/red-list"><?= csrf() ?><button class="btn small ghost" type="submit" data-confirm-click="Clear the red list mark and allow them to be put forward again?">Clear the mark</button></form>
  </div>
<?php endif; ?>
<?php foreach ($clientRejections ?? [] as $cr): ?>
  <div class="cp-ban r"><div><b>Rejected by <?= e($cr['client']) ?></b><?= $cr['title'] ? ' for ' . e($cr['title']) : '' ?> on <?= e(nice_date($cr['created_at'])) ?><?= $cr['source'] === 'portal' ? ' (the client\'s answer on the shortlist)' : '' ?>.<?= $cr['note'] ? ' &ldquo;' . e($cr['note']) . '&rdquo;' : '' ?>
      <br><span class="small">Their CV won't be sent to <?= e($cr['client']) ?> again: left out of that client's positions, shortlists and database searches. Other clients are not affected.</span></div>
    <form method="post" action="/candidates/<?= (int) $c['id'] ?>/client-rejection/lift"><?= csrf() ?><input type="hidden" name="client_id" value="<?= (int) $cr['client_id'] ?>"><button class="btn small ghost" type="submit" data-confirm-click="Lift <?= e($cr['client']) ?>'s rejection and allow their CV to be sent to them again?">Lift</button></form>
  </div>
<?php endforeach; ?>
<?php if (!empty($c['unreliable_at'])): ?>
  <div class="cp-ban r"><div><b>Unreliable.</b> <?= e(\Eshcol\Ats\Services\Reliability::describe($c)) ?><br><span class="small">Left out of database searches, shortlists, screening and interview invitations. If they apply again, their CV is still saved with this mark.</span></div>
    <form method="post" action="/candidates/<?= (int) $c['id'] ?>/unreliable"><?= csrf() ?><input type="hidden" name="clear" value="1"><button class="btn small ghost" type="submit" data-confirm-click="Clear the mark and allow them to be approached again?">Clear the mark</button></form>
  </div>
<?php endif; ?>
<?php if ($c['removal_requested_at']): ?>
  <div class="cp-ban r"><div><b>They asked us not to keep their details</b> (<?= e(nice_date($c['removal_requested_at'], true)) ?>). They are not emailed again. Once no role in progress needs them, delete them from <b>More</b>, choosing "they asked to be removed".</div></div>
<?php endif; ?>
<?php $pc = json_decode((string) ($c['pending_contact'] ?? ''), true) ?: []; if ($pc): ?>
  <div class="cp-ban o"><div><b>They gave a new <?= e(implode(' and ', array_filter([!empty($pc['email']) ? 'email' : null, !empty($pc['phone']) ? 'mobile' : null]))) ?></b> when completing their application (<?= e(nice_date($pc['at'] ?? null, true)) ?>). It waits for you, because one typo would cut us off from them.
      <table class="qa small" style="margin:8px 0 0">
        <?php if (!empty($pc['email'])): ?><tr><td>Email</td><td><?= e((string) $c['email']) ?> &rarr; <b><?= e($pc['email']) ?></b></td></tr><?php endif; ?>
        <?php if (!empty($pc['phone'])): ?><tr><td>Mobile</td><td><?= e((string) $c['phone']) ?> &rarr; <b><?= e($pc['phone']) ?></b></td></tr><?php endif; ?>
      </table></div>
    <form method="post" action="/candidates/<?= (int) $c['id'] ?>/contact" class="actions"><?= csrf() ?>
      <button class="btn small" type="submit" name="decision" value="accept">Use the new details</button>
      <button class="btn ghost small" type="submit" name="decision" value="dismiss">Keep the old ones</button>
    </form>
  </div>
<?php endif; ?>
<?php foreach ($files as $f): if ($f['text_status'] === 'ok') { continue; } ?>
  <div class="cp-ban o" id="ocr-card-<?= $f['id'] ?>"><div><b><?= $f['text_status'] === 'needs_ocr' ? 'This CV is a scan or photo.' : 'This CV could not be read.' ?></b>
    <?php if (in_array($readSt, ['pending', 'reading'], true)): ?>Claude is reading it now and will write out its text; it can then be searched and scored like any other CV.
    <?php elseif ($readSt === 'failed'): ?>Claude could not read it. Try again from <a href="/settings/ai-reading">Settings › AI reading</a> (Retry), or ask the candidate for a Word or PDF copy with text.
    <?php else: ?>It has no text the server can read. Claude writes out the text of a scan when it reads the CV (Settings › AI reading); until then it can't be searched or scored.<?php endif; ?></div></div>
<?php endforeach; ?>

<?php $tabs = array_filter(['overview' => ['Overview', 'sparkles'], 'positions' => ['Positions', 'briefcase'], 'messages' => [$hasMsgs ? 'Messages' : null, 'chat'], 'cv' => ['CV', 'file']], fn ($t) => $t[0] !== null); ?>
<nav class="tabs cp-tabs" data-tabs data-default="overview" aria-label="Candidate sections">
  <?php foreach ($tabs as $k => [$label, $ic]): ?><a href="#tab-<?= $k ?>" data-tab="<?= $k ?>"><?= icon($ic, 'sm') ?><?= e($label) ?><?= $k === 'positions' && $realAppsList ? ' <span class="n">' . count($realAppsList) . '</span>' : ($k === 'messages' && $unreadMsgs ? ' <span class="n">' . $unreadMsgs . ' new</span>' : '') ?></a><?php endforeach; ?>
</nav>
<?php if ($hasMsgs) { include __DIR__ . '/messages.php'; } // Email and WhatsApp apart (4 Dec 2026) ?>

<div class="tab-panel" data-panel="overview" id="tab-overview">
  <?php $best = null; foreach ($realAppsList as $x) { if ($x['eff_score'] !== null && ($best === null || (int) $x['eff_score'] > (int) $best['eff_score'])) { $best = $x; } }
    $flags = $report['flags'] ?? [];
    $catLine = $category ? \Eshcol\Ats\Services\Categoriser::functionName(\Eshcol\Ats\App::get(), $category['function_code'] ?? null) : null; ?>
  <section class="cp-band mint">
    <div class="cp-lead"><small><?= e(implode(' · ', array_filter([$catLine, level_name(exp_now($c))]))) ?></small><h2><?= e($c['current_title'] ?: 'Position not found') ?></h2><?= e(implode(' · ', array_filter([$c['current_company'], \Eshcol\Ats\Services\Commute::place($c['locality'] ?? null, $c['location'])]))) ?></div>
    <?php $regionWide = (bool) $sdb->col("SELECT 1 FROM applications a JOIN roles r ON r.id = a.role_id WHERE a.candidate_id = ? AND r.is_pool = 0 AND r.location_scope = 'tiers' LIMIT 1", [(int) $c['id']]);
      $kmState = $kmFirst && isset($kmFirst['km']) ? ($regionWide ? ((float) $kmFirst['km'] <= \Eshcol\Ats\Services\Scorer::RELOCATE_KM ? 'good' : 'watch')
          : ((float) $kmFirst['km'] <= 10 ? 'good' : ((float) $kmFirst['km'] <= 25 ? 'watch' : 'bad'))) : null; ?>
    <?= $best ? $ring((string) (int) $best['eff_score'], (int) $best['eff_score'], $traffic($scoreState($best['eff_score'])), 'Best score', e($best['title'])) : $ring('–', 0, $traffic(null), 'Best score', 'not on a position') ?>
    <?= $ring((string) count($realAppsList), $realAppsList ? 100 : 0, $traffic($realAppsList ? 'good' : null), count($realAppsList) === 1 ? 'Position' : 'Positions', $pools ? '+ ' . count($pools) . ' talent ' . (count($pools) === 1 ? 'pool' : 'pools') : 'no talent pool') ?>
    <?php if ($kmFirst && isset($kmFirst['km'])): ?><?= $ring((string) round((float) $kmFirst['km']), max(5, 100 - (float) $kmFirst['km'] * 1.5), $traffic($kmState), !empty($kmFirst['road']) ? 'km by road' : 'km, straight line', 'to ' . e($kmFirst['office'])) ?><?php endif; ?>
    <?= $ring((string) count($flags), 100, $traffic($countState(count($flags))), 'Red flags', $flags ? 'see Candidate brief' : 'none found') ?>
  </section>
  <p class="cp-key small muted">Rings: <i class="dot" style="background:#006400" aria-hidden="true"></i> good · <i class="dot" style="background:#c2410c" aria-hidden="true"></i> check · <i class="dot" style="background:#dc143c" aria-hidden="true"></i> a problem · <i class="dot" style="background:#9b95ad" aria-hidden="true"></i> nothing yet. Score: 75 and over good, 55 to 74 check. Distance: within 10 km good, to 25 km check<?= $regionWide ? ' (plant positions: within 60 km good, further: will they move closer?)' : '' ?>. Red flags: none good, one check, two or more a problem.</p>

  <div class="cp-g3">
  <div>
    <section class="card cpc">
      <h2 class="cph"><?= icon('briefcase') ?>Key facts</h2>
      <div class="cpb">
        <div class="cp-facts">
          <div class="wide"><small>Lives in</small><b><?= e(\Eshcol\Ats\Services\Commute::place($c['locality'] ?? null, $c['location']) ?: 'Not known') ?><?= ($c['locality'] ?? '') !== '' ? $srcLabel('locality') : '' ?></b><em><?= $kmLines ? implode('<br>', $kmLines) : 'No client office to measure from' ?><?= !empty($c['pin_code']) ? ' · PIN ' . e($c['pin_code']) : '' ?></em></div>
          <div><small>Experience</small><b><?= e(experience(exp_now($c))) ?></b><em><?= exp_is_estimate($c) ? 'Estimated today, ' . e(experience($c['exp_months'])) . ' on ' . e(nice_date($c['exp_as_of'])) : e(level_name(exp_now($c)) ?? 'Level not known') ?>
            <?php $xc = \Eshcol\Ats\Services\ExperienceCheck::assess($c); if ($xc['check'] || $xc['old']): ?><br><?= e($xc['note']) ?><?php endif; ?></em></div>
          <div><small>Notice</small><b><?= $nd === null ? 'Not known' : ((int) $nd === 0 ? 'Immediate' : (int) $nd . ' days') ?><?= $nd !== null ? $srcLabel('notice_days') : '' ?></b><em><?= !empty($c['serving_notice']) ? 'Serving notice' . (!empty($c['last_working_day']) ? ', last day ' . e(nice_date($c['last_working_day'])) : '') : ($nd === null ? 'Ask on the call' : ((int) $nd === 0 ? 'Can join right away' : 'From the day they resign')) ?></em></div>
          <div<?= $c['ctc_current_lpa'] === null ? ' class="unk"' : '' ?>><small>Current CTC</small><b><?= e(lpa($c['ctc_current_lpa'])) ?><?= $c['ctc_current_lpa'] !== null ? $srcLabel('ctc_current_lpa') : '' ?></b><?= $perMonth($c['ctc_current_lpa']) ?></div>
          <?php $lowFig = $c['ctc_min_lpa'] ?? $c['ctc_expected_lpa']; // the lowest they would accept; an expected figure only from before 9 Dec 2026 ?>
          <div<?= $lowFig === null ? ' class="unk"' : '' ?>><small>Lowest they'd accept</small><b><?= $lowFig === null ? 'Not given yet' : e(lpa($lowFig)) . $srcLabel($c['ctc_min_lpa'] !== null ? 'ctc_min_lpa' : 'ctc_expected_lpa') ?></b><?= $lowFig === null ? '<em>Ask on the call</em>' : ($c['ctc_min_lpa'] === null ? '<em>said as expected pay</em>' : '') . $perMonth($lowFig) ?></div>
        </div>
        <?php if (!$restricted): ?><p style="margin:12px 0 0"><a class="btn small" href="/candidates/<?= $c['id'] ?>/edit">Edit and confirm</a> <span class="small muted">every detail, these and the contact ones</span></p><?php endif; ?>
      </div>
    </section>

    <?php if ($catMode !== 'off' || $category) { include __DIR__ . '/_category.php'; } ?>

    <section class="card cpc">
      <h2 class="cph"><?= icon('user') ?>Contact</h2>
      <div class="cpb">
        <table class="cp-kv small"><tbody>
          <?php foreach (['Email' => ['Email', 'email'], 'Phone' => ['Phone', 'phone'], 'LinkedIn' => ['LinkedIn', 'linkedin_url'], 'Languages' => ['Languages', 'languages'], 'Employer is' => ['Current employer is', 'employer_type']] as $lbl => [$fk, $key]): [$val] = $facts[$fk]; ?>
            <tr><td><?= e($lbl) ?></td><td><?= $val ?><?= ($c[$key] ?? null) !== null && $c[$key] !== '' ? $srcLabel($key) : '' ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
        <?php $gq = $screening[0] ?? null; if ($gq && in_array($gq['status'], ['answered', 'sent', 'opened', 'declined'], true)): $gFlags = json_decode((string) $gq['flags'], true) ?: []; $gPending = $gq['status'] === 'answered' && empty($gq['reviewed_at']); ?>
          <details id="their-details"<?= $gPending ? ' open' : '' ?>><summary>Their application form<?= $gPending ? ' <span class="pill o">to review</span>' : '' ?></summary>
            <?php if ($gq['status'] === 'answered'): ?>
              <p class="small" style="margin:8px 0 6px"><b>Completed</b> · <?= e(nice_date($gq['answered_at'], true)) ?> <span class="muted">(no role named)</span><?= !empty($gq['reviewed_at']) ? ' · <span class="chip yes">reviewed ' . e(nice_date($gq['reviewed_at'])) . '</span>' : '' ?></p>
              <?php foreach ($gFlags as $fl): ?><span class="chip flag">⚑ <?= e($fl) ?></span><?php endforeach; ?>
              <table class="qa"><?php foreach ($gq['answers'] as $ans): ?><tr<?= $ans['flagged'] ? ' class="flagged"' : '' ?>><td><?= e($ans['prompt']) ?></td><td><?= e((string) $ans['answer']) ?></td></tr><?php endforeach; ?></table>
              <?php if ($gPending): ?>
                <form method="post" action="/candidates/<?= (int) $c['id'] ?>/details-reviewed" class="actions" style="margin-top:10px"><?= csrf() ?>
                  <?php if (($_GET['from'] ?? '') === 'dashboard'): ?><input type="hidden" name="from" value="dashboard"><?php endif; ?>
                  <button class="btn small" type="submit"><?= icon('check', 'sm') ?>Mark as reviewed</button>
                  <span class="small muted">No role is named, so there is nothing to approve.</span>
                </form>
              <?php endif; ?>
            <?php elseif ($gq['status'] === 'declined'): ?>
              <p class="small" style="margin:8px 0 0"><b>Said they are no longer interested</b> · <?= e(nice_date($gq['declined_at'], true)) ?></p>
            <?php else: ?>
              <p class="small muted" style="margin:8px 0 0">Asked for their details <?= e(nice_date($gq['created_at'])) ?><?= $gq['status'] === 'opened' ? ' (opened)' : '' ?><?= $gq['reminded_at'] ? ', reminded ' . e(nice_date($gq['reminded_at'])) : '' ?><?= $gq['final_at'] ? ', final email ' . e(nice_date($gq['final_at'])) : '' ?>. No answer yet.</p>
            <?php endif; ?>
          </details>
        <?php endif; ?>
      </div>
    </section>

    <?php if (array_key_exists('email_status', $c)): $es = (string) $c['email_status']; $cn = $consents[0] ?? null; $esStop = in_array($es, \Eshcol\Ats\Services\EmailHealth::STOP, true); ?>
    <section class="card cpc" id="contact-consent">
      <h2 class="cph"><?= icon('mail') ?>Email and consent</h2>
      <div class="cpb">
        <div class="cp-line"><span class="cp-sign <?= $es === 'ok' ? 's-ok' : ($esStop ? 's-miss' : 's-check') ?>"><?= $es === 'ok' ? '✓' : '!' ?></span><div>
          <?php if ($es === 'ok'): ?><b>Email working</b><span>Nothing bounced.</span>
          <?php else: ?><b><?= e(\Eshcol\Ats\Services\EmailHealth::LABELS[$es] ?? $es) ?></b><span><?= e(nice_date($c['email_status_at'], true)) ?><?= $c['email_status_note'] ? ': ' . e($c['email_status_note']) : '' ?><?= $esStop ? '. No email goes to this address.' : '' ?></span>
            <form method="post" action="/candidates/<?= (int) $c['id'] ?>/email-ok" style="margin:6px 0 0"><?= csrf() ?><button class="btn ghost small" type="submit" data-confirm-click="Email this address again? Only do this if they gave you a working address or asked to hear from you.">The address works again</button></form><?php endif; ?></div></div>
        <div class="cp-line"><span class="cp-sign <?= $cn ? 's-ok' : 's-check' ?>"><?= $cn ? '✓' : '!' ?></span><div><b>Keeping their details</b><span><?= $cn ? e(\Eshcol\Ats\Services\Consents::LABELS[$cn['status']]) . ' (' . e(\Eshcol\Ats\Services\Consents::VIA[$cn['via']] ?? $cn['via']) . ', ' . e(nice_date($cn['created_at'])) . ')' : 'Nothing recorded (added before 14 Nov 2026, or from your own files)' ?>. Kept until <?= e(nice_date($c['purge_after'])) ?><?= $c['retention_note'] ? ' (' . e($c['retention_note']) . ')' : '' ?>.</span></div></div>
        <?php if (!empty($c['hold_campaign_id'])): $own = (\Eshcol\Ats\Auth::user()['role'] ?? '') === 'owner'; ?>
        <div class="cp-line"><span class="cp-sign s-check">!</span><div><b>On hold: old CV</b><span>No position takes them and nothing is sent by itself, until they say they are interested.<?php if ($own): ?> <a href="/interest/<?= (int) $c['hold_campaign_id'] ?>">See the list</a>.<?php endif; ?></span>
          <?php if ($own): ?><form method="post" action="/candidates/<?= (int) $c['id'] ?>/end-hold" style="margin:6px 0 0"><?= csrf() ?><button class="btn ghost small" type="submit">End the hold</button></form><?php endif; ?></div></div>
        <?php endif; ?>
        <?php if (!empty($cvRequest)): $cr = $cvRequest; ?>
          <p class="small" style="margin:6px 0 0"><b>"Share your updated CV":</b> <?= e(match (true) {
            $cr['answer'] === 'share' => 'shared' . ($cr['cv_at'] ? ' an updated CV' : '') . ' on ' . nice_date($cr['answered_at']),
            $cr['answer'] === 'keep' => 'asked to be kept for the future on ' . nice_date($cr['answered_at']) . ($cr['cv_at'] ? ', with an updated CV' : ''),
            $cr['answer'] === 'remove' => 'asked to be removed on ' . nice_date($cr['answered_at']),
            $cr['status'] === 'no_answer' => 'no answer: don\'t contact them until they apply again',
            $cr['status'] === 'sent' => 'sent ' . nice_date($cr['sent_at']) . ($cr['reminders'] ? ', ' . $cr['reminders'] . ' reminder(s)' : '') . ($cr['opened_at'] ? ', page opened' : ''),
            $cr['status'] === 'queued' => 'waiting to be sent (group ' . $cr['grp'] . ')',
            $cr['status'] === 'skipped' => 'not sent: ' . $cr['skip_reason'],
            default => 'cancelled' . ($cr['skip_reason'] ? ': ' . $cr['skip_reason'] : ''),
          }) ?></p>
        <?php endif; ?>
        <?php if (count($consents) > 1): ?><details><summary>History (<?= count($consents) ?>)</summary><ul class="small" style="margin:6px 0 0;padding-left:18px"><?php foreach ($consents as $h): ?><li><?= e(nice_date($h['created_at'])) ?>: <?= e(\Eshcol\Ats\Services\Consents::LABELS[$h['status']]) ?> (<?= e(\Eshcol\Ats\Services\Consents::VIA[$h['via']] ?? $h['via']) ?>)</li><?php endforeach; ?></ul></details><?php endif; ?>
        <?php if ($isOwner): ?><p class="small" style="margin:10px 0 0"><a href="/candidates/<?= (int) $c['id'] ?>/data">Download their data</a> <span class="muted">for anyone who asks what you hold</span></p><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <div>
    <?php // Candidate brief (15 Dec 2026, replaces "Who they are"): the facts in a box, one line each, at normal size.
      $briefJobs = $bf['jobs'] ?? [];
      $briefNow = $c['current_title'] ? $c['current_title'] . ($c['current_company'] ? ', ' . $c['current_company'] : '') : ($briefJobs[0] ?? null);
      $briefBefore = array_slice($briefJobs, 1, 2);
      $briefPay = $c['ctc_current_lpa'] !== null ? lpa_month($c['ctc_current_lpa']) : null;
      $briefWant = array_filter([
          ($c['ctc_min_lpa'] ?? $c['ctc_expected_lpa']) !== null ? 'at least ' . lpa_month($c['ctc_min_lpa'] ?? $c['ctc_expected_lpa']) : null, // the lowest they would accept (15 Dec 2026)
          $c['notice_days'] === null ? null : ((int) $c['notice_days'] === 0 ? 'can join right away' : (int) $c['notice_days'] . ' days\' notice'),
      ]);
      $briefRows = array_filter([
          'Now' => $briefNow,
          'Before' => $briefBefore ? implode('; ', $briefBefore) . (($bf['more_jobs'] ?? 0) > 0 ? ' and ' . (int) $bf['more_jobs'] . ' more' : '') : null,
          'Experience' => exp_now($c) !== null ? experience(exp_now($c)) : null,
          'Education' => $c['qualifications'] ?: null,
          'Lives' => \Eshcol\Ats\Services\Commute::place($c['locality'] ?? null, $c['location']) ?: null,
          'Pay now' => $briefPay,
          'Looking for' => $briefWant ? implode(', ', $briefWant) : null,
      ]); ?>
    <?php if ($briefRows || $flags || ($ai && !empty($ai['report']['summary']))): ?>
    <section class="card cpc">
      <h2 class="cph"><?= icon('user') ?>Candidate brief</h2>
      <div class="cpb">
        <?php if (!($report['readable'] ?? true)): ?><p class="small muted" style="margin:0 0 8px">The CV text could not be read well, so this is thin.</p><?php endif; ?>
        <?php if ($briefRows): ?><dl class="cp-brief"><?php foreach ($briefRows as $bk => $bv): ?><dt><?= e($bk) ?></dt><dd><?= e($bv) ?></dd><?php endforeach; ?></dl><?php endif; ?>
        <?php if ($ai && !empty($ai['report']['summary'])): ?><p style="margin:12px 0 0"><?= e($ai['report']['summary']) ?></p><?php endif; ?>
        <?php if ($flags): ?><div class="cp-flags"><h3>Red flags</h3><ul class="small rep-list"><?php foreach ($flags as $fl): ?><li><?= e($fl['text']) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($workHistory) || !empty($education) || !empty($report['history'])):
      $span = function (array $h): string {
          $m = max(1, (int) $h['end'] - (int) $h['start'] + 1);
          return ($m >= 12 ? intdiv($m, 12) . ' yr' . (intdiv($m, 12) > 1 ? 's' : '') : '') . ($m % 12 ? ($m >= 12 ? ' ' : '') . ($m % 12) . ' mo' . ($m % 12 > 1 ? 's' : '') : '');
      }; ?>
    <section class="card cpc" id="history">
      <h2 class="cph"><?= icon('clock') ?>Career history</h2>
      <div class="cpb">
        <?php foreach ($workHistory ?? [] as $h): ?>
          <div class="cp-job<?= $h['education'] ? ' edu' : '' ?>"><small><?= e($h['from']) ?> – <?= e($h['to']) ?> · <?= e($span($h)) ?></small><b><?= e($h['label']) ?><?= $h['current'] ? ' <span class="pill">now</span>' : '' ?></b></div>
        <?php endforeach; ?>
        <?php if (!empty($workHistory)): ?><p class="small muted" style="margin:6px 0 0">Read from the CV by Claude. Internships and articleship are shown but not counted as work experience. An engineer’s trainee and apprentice jobs are counted.</p><?php endif; ?>
        <?php if (!empty($education)): ?>
          <h3>Education</h3>
          <?php foreach ($education as $ed): $done = in_array(strtolower((string) $ed['status']), ['completed', 'complete', ''], true); ?>
            <div class="cp-line"><span class="cp-sign <?= $done ? 's-ok' : 's-check' ?>"><?= $done ? '✓' : '…' ?></span><div><b><?= e($ed['degree']) ?></b><span><?= e(implode(', ', array_filter([$ed['institute'], $ed['year']]))) ?><?= $ed['status'] ? ' · ' . e(ucfirst($ed['status'])) : '' ?></span></div></div>
          <?php endforeach; ?>
        <?php elseif (!empty($workHistory)): ?>
          <p class="small muted" style="margin:8px 0 0">Education, software, languages and employer type appear after the CV is next read by Claude (new CVs are read automatically).</p>
        <?php endif; ?>
        <?php if (!empty($report['history'])): ?>
          <details><summary>Dates found in the CV (<?= count($report['history']) ?>)</summary>
            <ul class="small rep-list"><?php foreach ($report['history'] as $h): ?><li><?= e($h['from']) ?> – <?= e($h['to']) ?>: <?= e($h['label']) ?><?= $h['education'] ? ' <span class="muted">(course)</span>' : (!empty($h['break']) ? ' <span class="muted">(break)</span>' : '') ?></li><?php endforeach; ?></ul>
          </details>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($report['roles']) || !empty($report['field_note']) || !$restricted): ?>
    <section class="card cpc">
      <h2 class="cph"><?= icon('star') ?>Best roles</h2>
      <div class="cpb">
        <?php if (empty($report['roles']) && !empty($report['field_note'])): ?><p class="small muted" style="margin:0 0 8px"><?= e($report['field_note']) ?></p><?php endif; ?>
        <?php foreach (array_slice($report['roles'] ?? [], 0, 5) as $i => $r): ?>
          <div class="cp-tint cp-role">
            <div class="cp-role-top"><div><b>#<?= $i + 1 ?> <a href="/roles/<?= $r['id'] ?>"><?= e($r['title']) ?></a></b><br><span class="small muted"><?= e($r['code']) ?> · <?= e($r['client']) ?></span></div>
              <span><?php if ($r['on_role']): ?><span class="pill p">On this role</span> <?php endif; ?>
                <?php if ($r['claude']): ?><span class="pill <?= ['Strong' => '', 'Possible' => 'o', 'Weak' => 'r'][$r['claude']['band'] ?? ''] ?? 'p' ?>">Claude <?= (int) $r['claude']['score'] ?>, <?= e($r['claude']['band']) ?></span> <?php endif; ?>
                <span class="pill p" title="The free check: must-have keywords, experience, qualification, location, notice and salary">score <?= (int) $r['score'] ?></span></span></div>
            <?php if ($r['on_role']): ?>
              <p class="small" style="margin:6px 0 0"><a href="#tab-positions">See the checklist and score on the Positions tab ›</a></p>
            <?php else: ?>
              <div class="small" style="margin-top:8px">
                <?php foreach ($r['matched'] as $m): ?><span class="pill"><?= e($m) ?></span> <?php endforeach; ?>
                <?php foreach ($r['missing'] as $m): ?><span class="pill o" title="Not found in the CV in these words: check the CV."><?= e($m) ?>?</span> <?php endforeach; ?>
              </div>
              <p class="small muted" style="margin:6px 0 0">Experience: <?= e($r['experience']) ?><?php if (!str_contains($r['ctc'], 'not set')): ?> · <span class="<?= $r['ctc_over'] ? 'flagged' : '' ?>">CTC: <?= e($r['ctc']) ?></span><?php endif; ?><?php if (!str_contains($r['notice'], 'not set')): ?> · <span class="<?= $r['notice_over'] ? 'flagged' : '' ?>">Notice: <?= e($r['notice']) ?></span><?php endif; ?><?= !empty($r['commute']) ? ' · ' . e($r['commute']['label']) : '' ?></p>
              <form method="post" action="/candidates/<?= (int) $c['id'] ?>/roles" style="margin-top:8px"><?= csrf() ?><input type="hidden" name="role_id" value="<?= $r['id'] ?>"><button class="btn small ghost"><?= icon('plus', 'sm') ?>Add</button></form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php if (!$restricted): ?>
          <form method="post" action="/candidates/<?= $c['id'] ?>/route" style="margin-top:10px"><?= csrf() ?><button class="btn ghost small" type="submit">Check other open roles</button> <span class="small muted">for one their experience and skills fit</span></form>
        <?php endif; ?>
        <p class="hint" style="margin:10px 0 0">Built from what the app read in the CV. Nothing leaves your server.</p>
      </div>
    </section>
    <?php endif; ?>

    <?php if (!$restricted): $fitTone = ['strong' => 'yes', 'possible' => 'sand', 'weak' => '']; ?>
    <section class="card cpc">
      <h2 class="cph"><?= icon('sparkles') ?>AI analysis</h2>
      <div class="cpb">
      <?php if ($ai): $r = $ai['report']; ?>
        <?php if (!empty($r['recommendation'])): ?><p style="margin:0"><b>Overall:</b> <?= e($r['recommendation']) ?></p><?php endif; ?>
        <details open><summary>Strengths, concerns and questions</summary>
          <h3>Strengths</h3><ul class="small rep-list"><?php foreach ($r['strengths'] ?? [] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul>
          <h3>Concerns</h3><ul class="small rep-list"><?php foreach ($r['concerns'] ?? [] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul>
          <h3>Ask on the call</h3><ul class="small rep-list"><?php foreach ($r['questions'] ?? [] as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul>
        </details>
        <?php if (!empty($r['roles'])): ?>
          <details><summary>Fit for open roles (<?= count($r['roles']) ?>)</summary>
          <ul class="small rep-list"><?php foreach ($r['roles'] as $x): ?><li><span class="chip <?= $fitTone[$x['fit']] ?? '' ?>"><?= e(ucfirst($x['fit'])) ?></span> <b><?= e($x['code']) ?></b> <?= e($x['reason']) ?></li><?php endforeach; ?></ul></details>
        <?php endif; ?>
        <?php if (!empty($r['filled'])): ?><p class="small" style="margin:10px 0 0"><?= icon('check', 'sm') ?> Filled in from the CV: <b><?= e(implode(', ', $r['filled'])) ?></b>. They're marked "read by Claude" on this page.</p><?php endif; ?>
        <p class="hint" style="margin-top:10px">Written by Claude (<?= e($ai['model']) ?>) on <?= e(nice_date($ai['created_at'], true)) ?> from <?= ($r['read_from'] ?? 'text') === 'text' ? "the CV's text" : 'the CV file itself' ?>. A first draft: check anything important against the CV.<?= !empty($r['cv_truncated']) ? ' The CV was very long, so only its first part was read.' : '' ?></p>
        <?php if ($aiStale && $aiOn): ?><form method="post" action="/candidates/<?= (int) $c['id'] ?>/ai" data-ai-form><?= csrf() ?><button class="btn small ghost"><?= icon('sparkles', 'sm') ?>Analyse the new CV</button></form><?php endif; ?>
      <?php elseif (!$aiOn): ?>
        <p class="small muted" style="margin:0">AI analysis is not set up. Add a Claude API key in <a href="/settings/ai">Settings › AI analysis</a>. The free summary works without it.</p>
      <?php elseif ($c['do_not_contact'] || $c['removal_requested_at']): ?>
        <p class="small muted" style="margin:0">Not available: this person is marked do not contact, or asked us not to keep their details.</p>
      <?php else: ?>
        <p class="small muted" style="margin:0 0 10px">A second opinion from Claude on the whole CV: overall view, strengths, concerns, questions and fit for every open role.</p>
        <form method="post" action="/candidates/<?= (int) $c['id'] ?>/ai" data-ai-form><?= csrf() ?>
          <button class="btn small"><?= icon('sparkles', 'sm') ?>Analyse with AI</button>
          <span class="small muted">About ₹2–6 · 20–40 seconds · sends the CV to Anthropic (Claude) · fills in any details the app couldn't read</span>
        </form>
      <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <div>
    <?php if ($skills || $titles): $chipLink = !$restricted; ?>
    <section class="card cpc">
      <h2 class="cph"><?= icon('list') ?>CV skills</h2>
      <div class="cpb">
        <?php if ($skills): ?><div class="cp-tint cp-skills"><?php foreach ($skills as $s): ?><?= $chipLink ? '<a class="chip" href="/candidates?skill=' . urlencode($s) . '">' . e($s) . '</a>' : '<span class="chip">' . e($s) . '</span>' ?><?php endforeach; ?></div><?php endif; ?>
        <?php if ($titles): ?><h3>Positions in the CV</h3><?php foreach ($titles as $t): ?><?= $chipLink ? '<a class="chip" href="/candidates?position=' . urlencode($t) . '">' . e($t) . '</a>' : '<span class="chip">' . e($t) . '</span>' ?><?php endforeach; ?><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($c['keep_note']): ?>
    <section class="card cpc">
      <h2 class="cph"><?= icon('flag') ?>Keep in mind</h2>
      <div class="cpb"><p style="margin:0"><?= e($c['keep_note']) ?></p></div>
    </section>
    <?php endif; ?>

    <section class="card cpc" id="notes">
      <h2 class="cph"><?= icon('edit') ?>Notes &amp; activity</h2>
      <div class="cpb">
        <form method="post" action="/candidates/<?= $c['id'] ?>/note"><?= csrf() ?>
          <textarea name="body" rows="2" placeholder="Call notes, client feedback, anything worth remembering" aria-label="New note"></textarea>
          <p style="margin:8px 0 12px"><button class="btn small" type="submit"><?= icon('plus', 'sm') ?>Add note</button></p>
        </form>
        <?php if (!$timeline): ?><p class="small muted" style="margin:0">Nothing yet.</p><?php endif; ?>
        <ul class="timeline">
          <?php foreach ($timeline as $ev): ?>
            <li><span class="tdot"><?= icon($ev['icon']) ?></span>
              <?= !empty($ev['url']) ? '<a href="' . e($ev['url']) . '">' . e($ev['text']) . '</a>' : '<b style="font-weight:600">' . e($ev['text']) . '</b>' ?>
              <?php if ($ev['sub'] !== ''): ?><br><span class="small muted"><?= e($ev['sub']) ?></span><?php endif; ?>
              <?php if (!empty($ev['body'])): ?><div class="tl-body"><?= e($ev['body']) ?></div><?php endif; ?>
              <br><span class="when"><?= e(nice_date($ev['at'], true)) ?></span></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </section>
  </div>
  </div>
</div>

<div class="tab-panel" data-panel="positions" id="tab-positions">
  <datalist id="stage-reasons"><?php foreach (STAGE_REASONS as $sr): ?><option value="<?= e($sr) ?>"><?php endforeach; ?></datalist>
  <?php if (!$apps): ?>
    <div class="card"><p class="muted" style="margin:0">Not on any position yet.</p></div>
    <?php if ($openRoles): ?>
      <form class="card" method="post" action="/candidates/<?= $c['id'] ?>/roles"><?= csrf() ?>
        <div class="row" style="align-items:flex-end"><div class="field" style="margin:0"><label for="role">Add to an open position</label>
          <select id="role" name="role_id" required><option value="">Choose…</option><?php foreach ($openRoles as $r): ?><option value="<?= $r['id'] ?>"><?= e($r['title']) ?> · <?= e($r['client']) ?></option><?php endforeach; ?></select></div>
          <div><button class="btn ghost" type="submit">Add and score</button></div></div>
      </form>
    <?php endif; ?>
  <?php else:
    // One position on the page (9 Dec 2026): the main one, the rest folded away below it. Talent pools are listed in Move.
    $a = $mainApp; $isMain = true;
    if (!empty($a['is_pool'])) { $pools = array_values(array_filter($pools, fn ($x) => (int) $x['id'] !== (int) $a['id'])); }
    include __DIR__ . '/_position.php';
    $others = array_values(array_filter(array_slice($apps, 1), fn ($x) => empty($x['is_pool'])));
    foreach ($others as $a): $isMain = false; ?>
      <details class="card cp-other" id="other-<?= (int) $a['id'] ?>"><summary><b>Also on <?= e($a['title']) ?></b> <span class="muted">· <?= e($a['client']) ?> · <?= e($a['stage']) ?> · score <?= $a['eff_score'] ?? '–' ?></span></summary>
        <?php include __DIR__ . '/_position.php'; ?>
      </details>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<div class="tab-panel" data-panel="cv" id="tab-cv">
    <?php foreach ($files as $i => $f): $canFrame = in_array($f['ext'], ['pdf', 'jpg', 'jpeg', 'png'], true); ?>
      <div class="card"<?= $i === 0 ? ' id="cv"' : '' ?>>
        <div class="card-head">
          <span style="min-width:0"><span class="doc-ico" style="width:30px;height:30px;vertical-align:middle;margin-right:8px"><?= e(strtoupper($f['ext'])) ?></span><b title="Received as <?= e($f['original_name']) ?>"><?= e(cv_display_name((int) $c['id'], (string) $c['full_name'], (string) $f['ext'])) ?></b> <span class="small muted"><?= e(number_format($f['size_bytes'] / 1024)) ?> KB · <?= e(nice_date($f['created_at'])) ?><?= $i === 0 && count($files) > 1 ? ' · latest' : '' ?></span></span>
          <span class="actions"><?php // Which CV goes to clients when there are several (B13, 15 Nov 2026): the chosen one, else the newest.
            $toClients = (int) ($c['preferred_cv_id'] ?? 0) ?: (int) ($files[0]['id'] ?? 0);
            if (count($files) > 1): if ((int) $f['id'] === $toClients): ?><span class="chip yes" style="text-decoration:none" title="Shortlists and the client portal use this CV">Goes to clients</span><?php if (!empty($c['preferred_cv_id']) && !\Eshcol\Ats\Access::restricted($user ?? null)): ?><form method="post" action="/candidates/<?= (int) $c['id'] ?>/preferred-cv" style="display:inline"><?= csrf() ?><input type="hidden" name="cv_id" value="0"><button class="btn ghost small" type="submit">Use the newest instead</button></form><?php endif; ?>
            <?php elseif (!\Eshcol\Ats\Access::restricted($user ?? null)): ?><form method="post" action="/candidates/<?= (int) $c['id'] ?>/preferred-cv" style="display:inline"><?= csrf() ?><input type="hidden" name="cv_id" value="<?= (int) $f['id'] ?>"><button class="btn ghost small" type="submit">Send this one to clients</button></form><?php endif; endif; ?>
            <?php // Shown by the app itself, with Enlarge (16 Nov 2026): PDF, Word (.docx) and photos or scans.
            $cvSrc = $f['ext'] === 'docx' ? '/cv/' . (int) $f['id'] : '/cv/' . (int) $f['id'] . '?view=1';
            if ($canFrame || $f['ext'] === 'docx'): ?><button type="button" class="btn small" data-cv-enlarge data-src="<?= e($cvSrc) ?>" data-ext="<?= e($f['ext']) ?>" data-name="<?= e($nm) ?>" data-download="/cv/<?= (int) $f['id'] ?>"><?= icon('external', 'sm') ?>Enlarge</button><?php endif; ?>
            <a class="btn ghost small" href="/cv/<?= $f['id'] ?>"><?= icon('download', 'sm') ?>Download</a></span>
        </div>
        <?php if ($i === 0 && ($canFrame || $f['ext'] === 'docx')): ?>
          <div class="cv-view" data-src="<?= e($cvSrc) ?>" data-ext="<?= e($f['ext']) ?>" data-name="<?= e($nm) ?>"><p class="small muted cv-msg">Loading the CV…</p></div>
          <?php if ($f['text']): ?><details style="margin-top:10px"><summary class="small">Text the app read<?= $f['text_source'] === 'browser_ocr' ? ' (from the scan)' : '' ?></summary><pre class="cvtext" style="margin-top:8px"><?= e($f['text']) ?></pre></details><?php endif; ?>
        <?php elseif ($f['text']): ?>
          <?php if ($i === 0): ?><pre class="cvtext" style="max-height:760px"><?= e($f['text']) ?></pre>
          <?php else: ?><details><summary class="small">Text the app read</summary><pre class="cvtext" style="margin-top:8px"><?= e($f['text']) ?></pre></details><?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($files): ?><script type="module" src="<?= asset('cv-viewer.js') ?>"></script><?php endif; ?>
</div>
</div>
