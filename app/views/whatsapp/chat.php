<?php
/** One candidate's WhatsApp, like a chat (1 Dec 2026). @var array $c @var array $items @var bool $open @var ?string $lastIn */
$draft = $_SESSION['wa_draft'][(int) $c['id']] ?? '';
unset($_SESSION['wa_draft'][(int) $c['id']]);
$status = ['sent' => 'sent', 'delivered' => 'delivered', 'read' => 'read', 'queued' => 'waiting to send', 'held' => 'waiting for an approved template', 'failed' => 'not delivered', 'cancelled' => 'cancelled', 'outbox' => 'not sent (sending is off)'];
$canWrite = !\Eshcol\Ats\Services\Contact::silenced($c) && empty($c['whatsapp_off']) && \Eshcol\Ats\Services\WhatsApp::number($c);
?>
<p><a href="/whatsapp">‹ WhatsApp</a></p>
<div class="page-head">
  <div><p class="eyebrow">WhatsApp</p><h1><a href="/candidates/<?= (int) $c['id'] ?>"><?= e($c['full_name'] ?: 'Candidate') ?></a></h1>
    <p class="muted" style="margin:0"><?= $c['phone'] ? e($c['phone']) : 'No mobile number' ?> · from +91 81228 12340</p></div>
  <div class="actions"><a class="btn ghost" href="/candidates/<?= (int) $c['id'] ?>">Their page</a></div>
</div>
<section class="card wa-chat">
  <?php if (!$items): ?><p class="muted">No WhatsApp messages with them yet.</p><?php endif; ?>
  <?php foreach ($items as $it): $out = $it['dir'] === 'out'; ?>
    <div class="wa-msg <?= $out ? 'wa-out' : 'wa-in' ?><?= $it['kind'] === 'template' ? ' wa-tpl' : '' ?>">
      <div class="wa-text"><?= nl2br(e($it['text'])) ?></div>
      <div class="wa-meta"><?= e(nice_date((string) $it['when'], true)) ?><?php if ($out): ?> · <?= $it['kind'] === 'template' ? 'template' . ($it['status'] ? ', ' . e($status[$it['status']] ?? $it['status']) : '') : ($it['kind'] === 'auto' ? 'automatic reply: ' . e((string) $it['by']) : ($it['kind'] === 'phone' ? 'from your phone' : 'you' . ($it['by'] ? ' (' . e($it['by']) . ')' : ''))) ?><?php endif; ?><?= !empty($it['did']) ? ' · <b>Recruit ' . e($it['did']) . '</b>' : '' ?></div>
    </div>
  <?php endforeach; ?>
  <div id="bottom"></div>
</section>
<?php if ($canWrite): ?>
  <?php if ($open): ?>
    <form method="post" action="/whatsapp/<?= (int) $c['id'] ?>" class="wa-send"><?= csrf() ?>
      <textarea name="text" rows="2" maxlength="1000" required placeholder="Write a WhatsApp…" aria-label="Your message"><?= e($draft) ?></textarea>
      <button class="btn" type="submit"><?= icon('send', 'sm') ?>Send</button>
    </form>
    <p class="small muted">You can write freely until <?= e(nice_date(date('Y-m-d H:i:s', strtotime((string) $lastIn) + 24 * 3600), true)) ?> (24 hours after their last message).</p>
  <?php else: ?>
    <p class="small card" style="padding:10px 14px">More than 24 hours since they last wrote<?= $lastIn ? ' (' . e(nice_date($lastIn, true)) . ')' : '' ?>, so WhatsApp only allows an approved template now. Use <a href="/candidates/<?= (int) $c['id'] ?>">Call back on their page</a>; once they reply, you can write freely here again.</p>
  <?php endif; ?>
<?php else: ?>
  <p class="small muted">No WhatsApp can be sent: no usable mobile number, or they are marked do not contact or turned WhatsApp off.</p>
<?php endif; ?>
