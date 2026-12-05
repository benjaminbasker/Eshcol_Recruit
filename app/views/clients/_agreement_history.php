<?php
/** Every agreement for a client, newest first. @var array $history @var array $client */
use Eshcol\Ats\Services\ClientAgreements;

?>
<ul class="plain small" style="margin:0;padding:0;list-style:none">
  <?php foreach ($history as $h): ?>
    <li style="margin:0 0 10px">
      <?php if ($h['status'] === 'accepted'): ?>
        <span class="chip yes">Accepted</span> by <b><?= e($h['accepted_name']) ?></b><?= $h['accepted_designation'] ? ', ' . e($h['accepted_designation']) : '' ?>, <?= e(nice_date($h['accepted_at'], true)) ?>
      <?php elseif ($h['status'] === 'signed'): ?>
        <span class="chip yes">Signed copy</span> signed <?= e(nice_date($h['accepted_at'])) ?>
      <?php elseif ($h['status'] === 'sent'): ?>
        <span class="chip sand">Waiting</span> sent to <?= e($h['signatory_name']) ?> <?= e(nice_date($h['sent_at'], true)) ?><?= $h['opened_at'] ? ', opened ' . e(nice_date($h['opened_at'], true)) : ', not opened yet' ?>
      <?php else: ?>
        <span class="muted"><?= e(ClientAgreements::STATUS['replaced']) ?>: sent to <?= e($h['signatory_name']) ?> <?= e(nice_date($h['sent_at'])) ?></span>
      <?php endif; ?>
      <br><a href="/clients/<?= (int) $client['id'] ?>/agreement/pdf?a=<?= (int) $h['id'] ?>" target="_blank" rel="noopener"><?= $h['status'] === 'signed' ? 'Open the signed copy' : ($h['status'] === 'accepted' ? 'Open the accepted copy' : 'Open the copy sent') ?></a>
    </li>
  <?php endforeach; ?>
</ul>
