<?php
/** The client reads and accepts the agreement (5 Dec 2026). @var array $a @var string $token @var array $errors @var array $old */
use Eshcol\Ats\Services\ClientAgreements;

$accepted = $a['status'] === 'accepted';
$signed = $a['status'] === 'signed';
$company = (string) ($a['legal_name'] ?: $a['client']);
?>
<section class="pub-card">
  <p class="eyebrow">Eshcol Global · <?= e(ClientAgreements::TITLE) ?></p>
  <?php if ($accepted): ?>
    <h1>Thank you. The agreement is accepted.</h1>
    <p>Accepted by <b><?= e($a['accepted_name']) ?></b><?= $a['accepted_designation'] ? ', ' . e($a['accepted_designation']) : '' ?>, for <?= e($company) ?>, on <?= e(date('j F Y, g:i a', strtotime((string) $a['accepted_at']))) ?>. We have emailed you the accepted copy.</p>
    <p><a class="btn ghost" href="/agreement/<?= e($token) ?>/pdf">Download the accepted copy (PDF)</a></p>
  <?php elseif ($signed): ?>
    <h1>This agreement is already signed.</h1>
  <?php else: ?>
    <h1>Our agreement with <?= e($company) ?></h1>
    <p>Please read the agreement below. To accept it, type your name and designation at the end, confirm that you are authorised to sign for <?= e($company) ?>, and press <b>Accept the agreement</b>. We will email both of us the accepted copy.</p>
    <p class="small"><a href="/agreement/<?= e($token) ?>/pdf">Download it as a PDF</a> · Prefer to sign on paper? Print the PDF, sign it and email us a scan.</p>
  <?php endif; ?>
</section>

<section class="pub-card agr-box" aria-label="The agreement">
  <?= ClientAgreements::withDate((string) $a['body_html'], $accepted ? (string) $a['accepted_at'] : null) ?>
</section>

<?php if (!$accepted && !$signed): ?>
<section class="pub-card" id="accept">
  <h2>Accept the agreement</h2>
  <?php if ($errors): ?><div class="flash error" role="alert"><?= e($errors['status'] ?? 'A few answers need another look. They are marked below.') ?></div><?php endif; ?>
  <form method="post" action="/agreement/<?= e($token) ?>" novalidate><?= csrf() ?>
    <fieldset class="pub-q<?= isset($errors['name']) ? ' has-error' : '' ?>">
      <legend><label for="ag-name">Your full name</label> <span class="pub-req" aria-hidden="true">*</span></legend>
      <input type="text" id="ag-name" name="name" value="<?= e($old['name'] ?? '') ?>" maxlength="160" autocomplete="name" aria-required="true">
      <?php if (isset($errors['name'])): ?><p class="pub-err"><?= e($errors['name']) ?></p><?php endif; ?>
    </fieldset>
    <fieldset class="pub-q<?= isset($errors['designation']) ? ' has-error' : '' ?>">
      <legend><label for="ag-desig">Your designation</label> <span class="pub-req" aria-hidden="true">*</span></legend>
      <input type="text" id="ag-desig" name="designation" value="<?= e($old['designation'] ?? '') ?>" maxlength="160" autocomplete="organization-title" aria-required="true">
      <?php if (isset($errors['designation'])): ?><p class="pub-err"><?= e($errors['designation']) ?></p><?php endif; ?>
    </fieldset>
    <fieldset class="pub-q<?= isset($errors['authorised']) ? ' has-error' : '' ?>">
      <legend>Confirmation <span class="pub-req" aria-hidden="true">*</span></legend>
      <label class="pub-opt wide"><input type="checkbox" name="authorised" value="1"> <span>I have read this agreement and I am authorised to accept it on behalf of <?= e($company) ?>.</span></label>
      <?php if (isset($errors['authorised'])): ?><p class="pub-err"><?= e($errors['authorised']) ?></p><?php endif; ?>
    </fieldset>
    <button class="btn pub-submit" type="submit">Accept the agreement</button>
    <p class="hint" style="margin-top:12px">We keep a record of who accepted, when, and from which internet address, with the exact text accepted.</p>
  </form>
</section>
<?php endif; ?>
