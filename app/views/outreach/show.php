<?php
/** One email to a college or other (6 Dec 2026). @var array $row @var array $meta @var string $from @var string $fromName @var array $cc @var ?string $bcc */
?>
<p><a href="/outreach">‹ Emails to colleges and others</a></p>
<h1><?= e($row['subject']) ?></h1>
<table class="table" style="max-width:720px">
  <tr><th>From</th><td><?= e($fromName) ?> &lt;<?= e($from) ?>&gt;</td></tr>
  <tr><th>To</th><td><?= e($row['to_email']) ?></td></tr>
  <?php if ($cc): ?><tr><th>Cc</th><td><?= e(implode(', ', $cc)) ?></td></tr><?php endif; ?>
  <?php if ($bcc): ?><tr><th>Copy to you</th><td><?= e($bcc) ?></td></tr><?php endif; ?>
  <tr><th><?= $row['sent_at'] ? 'Went' : 'Goes' ?></th><td><?= e(date('j M Y, g:i a', strtotime((string) ($row['sent_at'] ?: $row['not_before'])))) ?> · <?= e($row['status']) ?></td></tr>
  <?php if (!empty($meta['attachments'])): ?><tr><th>Attached</th><td><?= e(implode(', ', array_map(fn ($a) => (string) ($a['name'] ?? ''), $meta['attachments']))) ?></td></tr><?php endif; ?>
</table>
<?php if ($row['html'] !== null): ?>
<iframe title="How the email reads" sandbox srcdoc="<?= e((string) $row['html']) ?>" style="width:100%;max-width:820px;height:900px;border:1px solid var(--line);border-radius:8px;background:#fff;margin-top:12px"></iframe>
<?php endif; ?>
