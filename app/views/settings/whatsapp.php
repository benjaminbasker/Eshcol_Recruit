<?php /** Settings › WhatsApp (28 Nov 2026). @var array $wa */
$names = ['application_received' => 'Application received', 'questions_request' => 'A few questions (questionnaire)', 'call_request' => 'Ask for a call', 'missed_call' => 'We tried to call you',
    'interview_choose_time' => 'Interview: choose your time', 'interview_invite' => 'Interview fixed', 'interview_rescheduled' => 'Interview rescheduled', 'interview_reminder' => 'Interview-day reminder',
    'selected' => 'Selected (offer made)', 'not_selected' => 'Not selected (client rejected)', 'joining_reminder' => 'Joining reminder (evening before)', 'interest_profile_jd' => 'Interested: company profile and JD'];
$byName = [];
foreach ($wa['templates'] as $t) {
    $byName[$t['name']][] = $t;
}
?>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › WhatsApp</p><h1>WhatsApp to candidates</h1></div></div>

<section class="card" style="max-width:900px">
  <div class="card-head"><h2>WABridge</h2><span class="chip <?= $wa['live'] ? 'yes' : 'flag' ?>" style="text-decoration:none"><?= $wa['live'] ? 'Sending' : 'Off' ?></span></div>
  <p class="small">Candidates get a WhatsApp from +91 81228 12340 alongside the thank-you email, the interview email and the interview-day reminder. Only templates Meta has approved are sent. Anyone marked do not contact, or who asked to be removed, gets nothing. Replies come to the WhatsApp Business app on your phone. <?= (int) $wa['queued'] ?> waiting, <?= (int) $wa['held'] ?> held for a template.</p>
  <form method="post" action="/settings/whatsapp" autocomplete="off"><?= csrf() ?>
    <div class="row">
      <div class="field"><label for="wa-app">App Key</label><input type="password" id="wa-app" name="app_key" autocomplete="new-password" placeholder="<?= $wa['has_keys'] ? 'Saved (leave empty to keep it)' : 'From WABridge' ?>"><p class="hint">WABridge, Profile Settings, API &amp; Integrations. Type it here, never in a chat.</p></div>
      <div class="field"><label for="wa-auth">Auth Key</label><input type="password" id="wa-auth" name="auth_key" autocomplete="new-password" placeholder="<?= $wa['has_keys'] ? 'Saved (leave empty to keep it)' : 'From WABridge' ?>"></div>
      <div class="field"><label for="wa-dev">Device ID</label><input type="text" id="wa-dev" name="device_id" value="<?= e($wa['device']) ?>" placeholder="WABridge, My Devices, Device Id"></div>
    </div>
    <label><input type="checkbox" name="live" value="1"<?= $wa['live'] ? ' checked' : '' ?><?= $wa['configured'] ? '' : ' disabled' ?>> Send WhatsApp messages (off keeps them in the outbox)</label>
    <div class="actions" style="margin-top:10px"><button class="btn" type="submit">Save</button></div>
  </form>
</section>

<section class="card" style="max-width:900px" id="webhook">
  <h2>Replies (webhook)</h2>
  <p class="small">Give WABridge this address so replies and button taps come back to Recruit as well as to your phone. Keep it private: anyone with it could post here.</p>
  <p><input type="text" readonly value="<?= e($wa['webhook']) ?>" onclick="this.select()" style="width:100%;font-family:monospace" aria-label="Webhook address"></p>
  <p class="small"><b>Last reply received:</b> <?= $wa['last_reply'] ? e(nice_date($wa['last_reply'], true)) : 'none yet' ?>. The replies themselves are on the <a href="/whatsapp">WhatsApp</a> page, with what Recruit did under each one.</p>
  <p class="small muted">A reply of STOP turns WhatsApp off for that candidate.</p>
</section>

<section class="card" style="max-width:900px" id="wa-cvs">
  <h2>CVs sent on WhatsApp (last 30 days)</h2>
  <p class="small">A PDF or Word CV sent to the company number is taken in within 5 minutes, like a CV emailed to resume@: Claude reads it, it joins anyone we already have, goes to the positions that fit, and the person is thanked. A CV forwarded from someone else's number is added, but the sender is not messaged. Photos of a CV are not taken in yet: they are listed here to open on the phone.</p>
  <?php $waCvs = (new \Eshcol\Ats\Services\WaCvIntake(\Eshcol\Ats\App::get()))->recent(); ?>
  <?php if (!$waCvs): ?>
    <p class="small muted">None yet.</p>
  <?php else: ?>
    <table class="table"><thead><tr><th>When</th><th>File</th><th>What happened</th><th>Candidate</th></tr></thead><tbody>
    <?php foreach ($waCvs as $r): ?>
      <tr><td class="small"><?= e(nice_date($r['received_at'], true)) ?></td><td class="small"><?= e((string) $r['body']) ?></td>
        <td class="small"><?= e(\Eshcol\Ats\Services\WaCvIntake::outcome($r['handled'], $r['old'])) ?></td>
        <td class="small"><?php if ($r['candidate_id']): ?><a href="/candidates/<?= (int) $r['candidate_id'] ?>"><?= e($r['full_name'] ?: ref_candidate($r['candidate_id'])) ?></a><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>

<section class="card" style="max-width:900px" id="details-reminder">
  <h2>Remind about the details form</h2>
  <p class="small">A WhatsApp ("A few questions", with the button to their own form) to everyone on the ticked positions who was mailed for their details and hasn't answered. Only people whose application is still open, with a mobile, and not marked do not contact, red-listed or with WhatsApp off. A link that had run out is opened again for 14 days.</p>
  <?php $d = $wa['details']; if ($d['queued']): ?>
    <div class="flash info"><div><b><?= (int) $d['queued'] ?></b> reminder<?= $d['queued'] > 1 ? 's' : '' ?> queued for <?= e(date('D j M, g:i a', strtotime((string) $d['at']))) ?>.
      <form method="post" action="/settings/whatsapp/details-reminders/cancel" style="display:inline"><?= csrf() ?><button class="btn ghost small" type="submit">Cancel them</button></form></div></div>
  <?php endif; ?>
  <form method="post" action="/settings/whatsapp/details-reminders"><?= csrf() ?>
    <?php foreach ($d['roles'] as $r): ?>
      <label style="display:block;margin:4px 0"><input type="checkbox" name="roles[]" value="<?= (int) $r['id'] ?>"<?= $r['waiting'] ? '' : ' disabled' ?>> <b><?= e($r['title']) ?></b> <span class="small muted"><?= e($r['client']) ?> · <?= (int) $r['waiting'] ?> waiting</span></label>
    <?php endforeach; ?>
    <div class="row" style="align-items:flex-end;margin-top:8px"><div class="field" style="flex:0 1 240px"><label for="dr-when">Send at</label><input type="datetime-local" id="dr-when" name="when" value="<?= e(date('Y-m-d', strtotime('+1 day')) . 'T10:00') ?>"></div>
      <div class="field"><button class="btn small" type="submit">Queue the reminders</button></div></div>
  </form>
</section>

<section class="card" style="max-width:900px" id="auto">
  <h2>Sent on their own</h2>
  <p class="small">Thank-you, questionnaire and interview messages go with their emails. These go when you change a stage, or the evening before someone joins. "Ask for a call" and "We tried to call you" are on each position on the candidate's page.</p>
  <form method="post" action="/settings/whatsapp/auto"><?= csrf() ?>
    <label><input type="checkbox" name="selected" value="1"<?= $wa['auto']['selected'] ? ' checked' : '' ?>> "Selected" when you move someone to <b>Offer made</b></label><br>
    <label><input type="checkbox" name="not_selected" value="1"<?= $wa['auto']['not_selected'] ? ' checked' : '' ?>> "Not selected" when you move someone to <b>Client rejected</b> (never to anyone red-listed)</label>
    <div class="row" style="align-items:flex-end;margin-top:8px"><div class="field" style="flex:0 1 200px"><label for="wa-jt">Reporting time in the joining reminder <span class="hint">for clients without their own working hours</span></label><input type="time" id="wa-jt" name="joining_time" value="<?= e($wa['auto']['joining_time']) ?>"></div>
      <div class="field"><button class="btn small" type="submit">Save</button></div></div>
  </form>
</section>

<section class="card" style="max-width:900px">
  <h2>Templates</h2>
  <table class="list compact"><tbody><?php
    // Each template with its newer wording (name + "_v2", 5 Dec 2026): once approved, Recruit sends the newer one.
    $chips = function (array $ts): string {
        $o = '';
        foreach ($ts as $t) {
            $o .= '<span class="chip ' . ($t['status'] === 'APPROVED' ? 'yes' : 'flag') . '" style="text-decoration:none">' . e($t['language']) . ': ' . e(ucfirst(strtolower($t['status']))) . '</span> ';
        }
        return $o;
    };
    $shown = [];
    foreach ($names as $n => $label): $ts = $byName[$n] ?? []; $v2 = $byName[$n . '_v2'] ?? []; $shown[$n] = $shown[$n . '_v2'] = true;
      $v2on = (bool) array_filter($v2, fn ($t) => $t['status'] === 'APPROVED'); ?>
    <tr><td><b><?= e($label) ?></b><br><span class="small muted"><?= e($n) ?></span>
        <?php if ($v2): ?><br><span class="small muted"><?= e($n . '_v2') ?> · newer wording</span><?php endif; ?></td>
      <td><?php if (!$ts && !$v2): ?><span class="chip flag" style="text-decoration:none">Not in WABridge yet</span><?php else: ?>
        <?= $ts ? $chips($ts) . ($v2on ? '<span class="small muted">not used now</span>' : '') : '' ?>
        <?php if ($v2): ?><br><?= $chips($v2) ?><span class="small<?= $v2on ? '' : ' muted' ?>"><?= $v2on ? '<b>in use</b>' : 'used once approved' ?></span><?php endif; ?>
      <?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php foreach ($byName as $n => $ts): if (isset($shown[$n])) { continue; } ?>
    <tr><td><b>Other template in WABridge</b><br><span class="small muted"><?= e($n) ?></span></td><td><?= $chips($ts) ?><span class="small muted">not used by Recruit</span></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php if ($wa['configured']): ?><form method="post" action="/settings/whatsapp/sync" class="actions" style="margin-top:8px"><?= csrf() ?><button class="btn ghost small" type="submit">Sync templates from WABridge</button>
    <span class="small muted"><?= $wa['synced'] ? 'Last synced ' . e(nice_date($wa['synced'])) . '.' : 'Not synced yet.' ?></span></form><?php endif; ?>
  <?php if ($wa['live']): ?>
  <details style="margin-top:10px"><summary class="btn ghost small">Send a test</summary>
    <form method="post" action="/settings/whatsapp/test" style="margin-top:8px"><?= csrf() ?>
      <div class="row">
        <div class="field"><label for="wt-t">Template</label><select id="wt-t" name="template"><?php foreach ($names as $n => $label): ?><option value="<?= $n ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="wt-to">To (your own mobile)</label><input type="text" id="wt-to" name="to" inputmode="tel" required></div>
        <div class="field"><label for="wt-v">Values for {{1}}, {{2}}… separated by |</label><input type="text" id="wt-v" name="values" placeholder="Benjamin | Trainee Technician"></div>
        <div class="field"><label for="wt-b">Button value <span class="muted">(choose-your-time only)</span></label><input type="text" id="wt-b" name="button"></div>
      </div>
      <button class="btn small" type="submit">Send the test</button></form></details>
  <?php endif; ?>
</section>

<?php $sum = $wa['summary'] ?? null; if ($sum && $sum['total']): ?>
<section class="card" style="max-width:900px" id="delivery">
  <h2>How the last 30 days' messages fared</h2>
  <p class="muted small">From WABridge's delivery reports (the WABridge panel's own DLR reports leave out what Recruit sends). "sent" means it never reached the phone: off, not on WhatsApp, or held back by Meta.</p>
  <table class="list compact"><thead><tr><th>Result</th><th>Messages</th><th>Share</th></tr></thead><tbody>
    <?php foreach ($sum['results'] as $r): ?><tr><td class="small"><?= e((string) $r['result']) ?></td><td class="small"><?= (int) $r['n'] ?></td><td class="small"><?= round(100 * (int) $r['n'] / $sum['total']) ?>%</td></tr><?php endforeach; ?>
  </tbody></table>
  <?php if ($sum['reasons']): ?>
  <h3>The reasons given</h3>
  <table class="list compact"><thead><tr><th>Reason</th><th>Messages</th></tr></thead><tbody>
    <?php foreach ($sum['reasons'] as $r): ?><tr><td class="small"><?= e((string) $r['reason']) ?></td><td class="small"><?= (int) $r['n'] ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="small">No reasons recorded for the failures.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($wa['failed']): ?>
<section class="card" style="max-width:900px" id="failed">
  <h2>Not delivered, last 30 days (<?= count($wa['failed']) ?>)</h2>
  <p class="small muted">Only the ones that did not go. Every message sent is in the candidate's WhatsApp chat.</p>
  <table class="list compact"><thead><tr><th>When</th><th>To</th><th>Template</th><th>Why</th></tr></thead><tbody>
    <?php foreach ($wa['failed'] as $r): ?><tr><td class="small"><?= e(nice_date($r['created_at'])) ?></td>
      <td class="small"><?= $r['candidate_id'] ? '<a href="/whatsapp/' . (int) $r['candidate_id'] . '#bottom">' . e((string) ($r['full_name'] ?: $r['to_masked'])) . '</a>' : e($r['to_masked']) ?></td>
      <td class="small"><?= e($r['template']) ?></td><td class="small"><?= e((string) ($r['last_error'] ?: 'No reason given')) ?></td></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
