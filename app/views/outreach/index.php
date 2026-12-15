<?php
/** "Emails to colleges and others" (6 Dec 2026). @var array $rows @var string $from @var string $fromName @var bool $own @var array $problems @var array $in */
$status = ['pending' => 'Waiting to go', 'held' => 'Held', 'sent' => 'Sent', 'failed' => 'Failed', 'cancelled' => 'Cancelled', 'unsure' => 'Unsure: check'];
?>
<h1>Emails to colleges and others</h1>
<p class="muted">For people who are not candidates or client contacts: college placement cells, polytechnics and others. Each person gets their own email, with their own greeting, from <b><?= e($fromName) ?> &lt;<?= e($from) ?>&gt;</b>, with your signature and a copy to you. Replies come to you in Outlook, not into Recruit.</p>
<?php if (!$own): ?><div class="flash error" role="status">These would go from <?= e($from) ?>. To send them from your own address, set "Clients and colleges: from and reply-to" in <a href="/settings/email">Settings › Email</a> first.</div><?php endif; ?>
<?php if ($problems): ?><div class="flash error" role="status"><?= implode('<br>', array_map('e', $problems)) ?><?= $problems ? '<br>Please choose any files again.' : '' ?></div><?php endif; ?>

<form method="post" action="/outreach" enctype="multipart/form-data" class="card form"><?= csrf() ?>
  <div class="field"><label for="or-r">Send to <span class="hint">one per line: email | greeting | cc</span></label>
    <textarea id="or-r" name="recipients" rows="8" maxlength="20000" placeholder="placement@college.ac.in | Dear Placement Officer, | dean@college.ac.in" required><?= e($in['recipients']) ?></textarea>
    <span class="hint">The greeting and Cc are optional; with no greeting it says "Dear Sir or Madam,". Several Cc addresses: separate them with commas.</span></div>
  <div class="field"><label for="or-s">Subject</label><input type="text" id="or-s" name="subject" maxlength="200" value="<?= e($in['subject']) ?>" required></div>
  <div class="field"><label for="or-b">Message <span class="hint">without the greeting; your signature is added</span></label>
    <textarea id="or-b" name="body" rows="20" maxlength="12000" required><?= e($in['body']) ?></textarea>
    <span class="hint">Plain text: a blank line starts a new paragraph; **two stars** around words make them bold; lines starting "- " read as a list.</span></div>
  <div class="field"><label for="or-f">Attach <span class="hint">up to 3 files, PDF, Word, JPG or PNG, 5 MB each</span></label>
    <input type="file" id="or-f" name="files[]" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"></div>
  <div class="row">
    <div class="field" style="flex:0 1 200px"><label for="or-d">Send on <span class="hint">blank = now</span></label><input type="date" id="or-d" name="date" value="<?= e($in['date']) ?>"></div>
    <div class="field" style="flex:0 1 160px"><label for="or-t">at (India time)</label><input type="time" id="or-t" name="time" value="<?= e($in['time']) ?>"></div>
  </div>
  <button class="btn primary" type="submit" data-confirm-click="Queue these emails?">Queue the emails</button>
</form>

<section class="card" style="margin-top:16px">
  <h2>Sent and waiting</h2>
  <?php if (!$rows): ?><p class="muted">None yet.</p><?php else: ?>
  <form method="post" action="/outreach/cancel"><?= csrf() ?>
    <table class="table">
      <thead><tr><th><span class="visually-hidden">Choose</span></th><th>To</th><th>Subject</th><th>Goes / went</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $open = in_array($r['status'], ['pending', 'held'], true); ?>
        <tr>
          <td><?php if ($open): ?><input type="checkbox" name="id[]" value="<?= (int) $r['id'] ?>" aria-label="Choose the email to <?= e($r['to_email']) ?>"><?php endif; ?></td>
          <td><?= e($r['to_email']) ?></td>
          <td><?= e($r['subject']) ?></td>
          <td><?= e(date('j M, g:i a', strtotime((string) ($r['sent_at'] ?: $r['not_before'])))) ?></td>
          <td><?= e($status[$r['status']] ?? $r['status']) ?><?= $r['status'] === 'failed' && $r['last_error'] ? '<br><span class="small muted">' . e($r['last_error']) . '</span>' : '' ?></td>
          <td><a href="/outreach/<?= (int) $r['id'] ?>">View</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <button class="btn ghost small" type="submit" data-confirm-click="Cancel the ticked emails?">Cancel the ticked</button>
  </form>
  <?php endif; ?>
</section>
