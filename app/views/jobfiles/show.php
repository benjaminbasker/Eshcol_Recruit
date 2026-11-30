<?php /** The JD and company profile for a position, opened from WhatsApp. @var ?array $role @var array $files @var string $token */ ?>
<section class="pub-card">
  <?php if (!$role): ?>
    <h1>This position is no longer open</h1>
    <p>Thank you for your interest. See our current openings at <a href="https://www.eshcolglobal.com/jobs/">eshcolglobal.com/jobs</a>.</p>
  <?php else: ?>
    <p class="eyebrow">Eshcol Global</p>
    <h1><?= e($role['title']) ?></h1>
    <p>Here are the job description and our company profile. Please go through them and reply on WhatsApp to let us know if you would like to go ahead.</p>
    <?php $any = false; foreach (\Eshcol\Ats\Services\JobFiles::KINDS as $k => [, , $label]): if (empty($files[$k])) { continue; } $any = true; ?>
      <p><a class="btn pub-submit" href="/j/<?= e($token) ?>/<?= $k ?>" target="_blank" rel="noopener"><?= e($label) ?> (PDF)</a></p>
    <?php endforeach; ?>
    <?php if (!$any): ?><p class="small muted">The files aren't ready yet. Please reply on WhatsApp and we will send them.</p><?php endif; ?>
    <p class="small muted" style="margin-top:18px">Eshcol Global Services (P) Ltd, Chennai · <a href="https://www.linkedin.com/company/eshcolglobal/">Follow us on LinkedIn</a></p>
  <?php endif; ?>
</section>
