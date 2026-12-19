<?php
/**
 * The Settings sidebar (Benjamin, 6 Dec 2026: the "Settings sidebar" design). Every settings page, grouped; the one
 * open is marked. Shown by the layout around every /settings page, /account and /connector, for owners.
 * "Find a setting" filters the list as you type (app.js). @var string $path
 */
$groups = [
    'Recruitment' => [
        ['/settings/stages', 'Pipeline stages', 'stages steps order success fail'],
        ['/settings/routing', 'CV routing and talent pools', 'route routing allowance experience pools sort'],
        ['/settings/road', 'Road distances', 'road distance km travel time google maps routes commute'],
        ['/settings/categories', 'Categories', 'field seniority category test filing'],
        ['/settings/dictionary', 'Skills dictionary', 'skills words dictionary job titles software qualifications places'],
        ['/settings/new-words', 'New words from CVs', 'new words suggestions dictionary'],
        ['/settings/skills-inventory', 'Skills inventory', 'inventory nqr qualification files fields'],
    ],
    'Communication' => [
        ['/settings/email', 'Email', 'email senders brevo resume benjamin thank-you acknowledgement summary key daily ceiling clients colleges'],
        ['/settings/email-delivery', 'Bounces and complaints', 'bounces delivered spam complaints unsubscribed webhook brevo'],
        ['/settings/inbox', 'CV inbox (resume@)', 'inbox resume microsoft outlook mailbox'],
        ['/settings/whatsapp', 'WhatsApp', 'whatsapp wabridge templates reminders automatic'],
        ['/settings/whatsapp/dashboard', 'WhatsApp dashboard', 'whatsapp dashboard sent delivered read failed reports numbers'],
        ['/settings/whatsapp-answers', 'WhatsApp answers', 'answers claude faq candidate questions facts daily'],
    ],
    'AI and CV reading' => [
        ['/settings/ai', 'Claude analysis', 'ai claude api key spend analyse'],
        ['/settings/ai-reading', 'AI reading', 'ai reading claude reads cv re-read'],
        ['/settings/reader-test', 'Reader test', 'reader test haiku sonnet compare'],
    ],
    'Team and access' => [
        ['/settings/users', 'People', 'people users accounts recruiter contractor owner positions'],
        ['/account', 'Your account', 'account password two-step authenticator sign-in theme'],
    ],
    'Candidate data' => [
        ['/settings/retention', 'Keeping data and consent', 'retention consent deletion due months privacy dpdp'],
    ],
    'System' => [
        ['/settings/system', 'Updates, jobs and backups', 'system updates scheduled jobs cron backup off-site r2 re-read'],
        ['/settings/errors', 'Error log', 'errors reference log'],
        ['/connector', 'Claude connector', 'connector mcp claude'],
    ],
    'Staffing' => [
        ['/settings/staffing', 'Rates, wages and licence', 'staffing statutory rates minimum wages da licence'],
    ],
];
// No number on New words since 12 Dec 2026: they are added (3+ CVs) or dropped (90 days) by themselves, nothing waits on you.
$newWordsN = 0;
// The open page: the longest address it starts with ("/settings" alone is Pipeline stages; a reader test is Reader test).
$here = $path === '/settings' ? '/settings/stages' : $path;
$best = '';
foreach ($groups as $items) {
    foreach ($items as [$href]) {
        if ((str_starts_with($here, $href . '/') || $here === $href || ($href === '/settings/categories' && str_starts_with($here, '/settings/category-test'))) && strlen($href) > strlen($best)) {
            $best = $href;
        }
    }
}
?>
<nav class="settings-rail" aria-label="Settings">
  <p class="settings-rail-title">Settings</p>
  <label class="visually-hidden" for="settings-find">Find a setting</label>
  <input type="search" id="settings-find" class="settings-find" placeholder="Find a setting" autocomplete="off" data-settings-find>
  <?php foreach ($groups as $g => $items): ?>
    <div class="settings-rail-group" data-settings-group>
      <p class="settings-rail-label"><?= e($g) ?></p>
      <?php foreach ($items as [$href, $label, $words]): ?>
        <a href="<?= e($href) ?>" data-k="<?= e(mb_strtolower("$label $words $g")) ?>"<?= $href === $best ? ' class="on" aria-current="page"' : '' ?>><?= e($label) ?><?= $href === '/settings/new-words' && $newWordsN ? ' <span class="count">' . $newWordsN . '</span>' : '' ?></a>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <p class="settings-rail-none small muted" hidden data-settings-none>No setting by that name.</p>
</nav>
