<?php
/** "Email everyone on this position" (30 Nov 2026). @var array $role @var array $stages @var int $elsewhere @var array $docs @var array $in @var ?array $preview */
$labels = \Eshcol\Ats\Services\Documents::KINDS;
?>
<p><a href="/roles/<?= (int) $role['id'] ?>">‹ <?= e($role['title']) ?></a></p>
<h1>Email everyone on this position</h1>
<p class="muted">Each person gets their own email from resume@, with their first name where you write <b>{first}</b>, your signature and the LinkedIn button. Replies come back into their Messages. Anyone marked do not contact, who asked to be removed, or with no email is left out.</p>

<?php if ($preview && $preview['error']): ?><div class="flash error" role="status"><?= e($preview['error']) ?></div><?php endif; ?>

<form method="post" action="/roles/<?= (int) $role['id'] ?>/email-all/preview" class="card form"><?= csrf() ?>
  <div class="field"><label>Who gets it</label>
    <?php foreach ($stages as $sid => $s): ?>
      <label style="font-weight:normal;display:block"><input type="checkbox" name="stage[]" value="<?= (int) $sid ?>"<?= in_array($sid, $in['stages'], true) ? ' checked' : '' ?>> <?= e($s['name']) ?> <span class="muted">(<?= (int) $s['n'] ?>)</span></label>
    <?php endforeach; ?>
    <label style="font-weight:normal;display:block"><input type="checkbox" name="elsewhere" value="1"<?= $in['elsewhere'] ? ' checked' : '' ?>> Emailed a CV for this job but filed in a talent pool <span class="muted">(<?= (int) $elsewhere ?>)</span></label>
  </div>
  <div class="field"><label for="ea-s">Subject</label><input type="text" id="ea-s" name="subject" maxlength="200" value="<?= e($in['subject']) ?>" required></div>
  <div class="field"><label for="ea-b">Message</label><textarea id="ea-b" name="body" rows="18" maxlength="8000" required><?= e($in['body']) ?></textarea>
    <span class="hint">Plain text: a blank line starts a new paragraph; lines starting "- " read as a list. Your signature is added.</span></div>
  <div class="field"><label>Attach</label>
    <?php if (!$docs): ?><p class="small muted">No files on the position or the client yet.</p><?php endif; ?>
    <?php foreach ($docs as $d): ?>
      <label style="font-weight:normal;display:block"><input type="checkbox" name="doc[]" value="<?= (int) $d['id'] ?>"<?= in_array((int) $d['id'], $in['docs'], true) ? ' checked' : '' ?>> <?= e($labels[$d['kind']] ?? 'File') ?> · <?= e($d['original_name']) ?> <span class="muted">(<?= $d['owner_type'] === 'role' ? 'position' : 'client' ?>)</span></label>
    <?php endforeach; ?>
  </div>
  <button class="btn" type="submit">Preview</button>

<?php if ($preview && !$preview['error']): $n = count($preview['people']); ?>
  <section class="card" style="margin-top:16px">
    <h2>Goes to <?= $n ?> <?= $n === 1 ? 'person' : 'people' ?></h2>
    <p class="small"><?= e(implode(', ', array_map(fn ($c) => (string) $c['full_name'], array_slice($preview['people'], 0, 80)))) ?><?= $n > 80 ? ' and ' . ($n - 80) . ' more' : '' ?></p>
    <h3>How it reads (for <?= e((string) $preview['people'][0]['full_name']) ?>)</h3>
    <p><b><?= e($in['subject']) ?></b></p>
    <div style="white-space:pre-wrap;border:1px solid var(--line);border-radius:8px;padding:12px;background:var(--white)"><?= e($preview['sample']) ?></div>
    <p class="small muted">Then your signature and the Follow us on LinkedIn button<?= $in['docs'] ? ', with ' . count($in['docs']) . ' file' . (count($in['docs']) === 1 ? '' : 's') . ' attached' : '' ?>.</p>
    <input type="hidden" name="confirm" value="<?= $n ?>">
    <button class="btn primary" type="submit" formaction="/roles/<?= (int) $role['id'] ?>/email-all/send" data-confirm-click="Send this email to <?= $n ?> people?">Send to <?= $n ?> <?= $n === 1 ? 'person' : 'people' ?></button>
  </section>
<?php endif; ?>
</form>
