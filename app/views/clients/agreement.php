<?php
/** The agreement: preview as the chosen contact would get it, send it, or upload a signed copy (5 Dec 2026). */
/** @var array $client @var array $contacts @var int $contactId @var array $p @var array $history */
use Eshcol\Ats\Services\ClientAgreements;

$ready = !$p['missing'];
?>
<div class="page-head">
  <div><p class="eyebrow"><a href="/clients">Clients</a> · <a href="/clients/<?= (int) $client['id'] ?>"><?= e($client['name']) ?></a></p>
    <h1>Agreement</h1>
    <p class="muted" style="margin:0"><?= e(ClientAgreements::TITLE . ' ' . ClientAgreements::VERSION) ?>, filled in from this client's details.</p></div>
  <div class="actions"><a class="btn ghost" href="/clients/<?= (int) $client['id'] ?>/agreement/pdf<?= $contactId ? '?contact=' . $contactId : '' ?>" target="_blank" rel="noopener">Open the PDF</a></div>
</div>
<div class="split">
  <section>
    <?php if (!$ready): ?>
      <div class="flash error" role="alert">Before it can go, add <?= e(implode(', ', $p['missing'])) ?>. <a href="/clients/<?= (int) $client['id'] ?>/edit">Edit the client</a></div>
    <?php endif; ?>
    <div class="card agr-box"><?= $p['body'] ? ClientAgreements::withDate($p['body'], null) : '' ?></div>
  </section>
  <aside>
    <div class="card accent">
      <h3>Send it</h3>
      <?php if (!$contacts): ?>
        <p class="small muted">Add a contact on the client's page first.</p>
      <?php else: ?>
        <form method="get" action="/clients/<?= (int) $client['id'] ?>/agreement" class="field">
          <label for="ag-contact">Who signs for <?= e($client['name']) ?></label>
          <select id="ag-contact" name="contact" data-autosubmit>
            <?php foreach ($contacts as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) $c['id'] === $contactId ? ' selected' : '' ?>><?= e($c['name']) ?><?= $c['designation'] ? ', ' . e($c['designation']) : '' ?><?= $c['email'] ? '' : ' (no email)' ?></option><?php endforeach; ?>
          </select>
          <noscript><button class="btn ghost small" type="submit">Show</button></noscript>
        </form>
        <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement/send"><?= csrf() ?>
          <input type="hidden" name="contact_id" value="<?= (int) $contactId ?>">
          <div class="field"><label for="ag-note">A line of your own <span class="hint">optional, goes first in the email</span></label>
            <textarea id="ag-note" name="note" rows="3" maxlength="1000"></textarea></div>
          <button class="btn" type="submit"<?= $ready ? '' : ' disabled' ?> data-confirm-click="Email the agreement to <?= e((string) ($p['contact']['email'] ?? '')) ?>?">Send the agreement</button>
          <p class="hint" style="margin:8px 0 0">They get the PDF and a personal link to read and accept it online. You are copied, and you get an email when they accept.<?= array_filter($history, fn ($h) => $h['status'] === 'sent') ? ' The one already waiting is replaced: its link stops working.' : '' ?></p>
        </form>
      <?php endif; ?>
    </div>
    <div class="card">
      <h3>Signed on paper?</h3>
      <form method="post" action="/clients/<?= (int) $client['id'] ?>/agreement/upload" enctype="multipart/form-data"><?= csrf() ?>
        <div class="field"><label for="ag-file">The signed copy <span class="hint">PDF, JPG or PNG</span></label><input type="file" id="ag-file" name="signed" accept=".pdf,.jpg,.jpeg,.png" required></div>
        <div class="field"><label for="ag-date">Signed on</label><input type="date" id="ag-date" name="signed_on" value="<?= date('Y-m-d') ?>"></div>
        <button class="btn ghost" type="submit">Upload the signed copy</button>
      </form>
    </div>
    <?php if ($history): ?>
      <div class="card">
        <h3>Sent so far</h3>
        <?php include __DIR__ . '/_agreement_history.php'; ?>
      </div>
    <?php endif; ?>
  </aside>
</div>
