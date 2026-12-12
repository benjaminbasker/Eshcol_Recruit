<?php
/**
 * The candidate's Messages tab (4 Dec 2026, Benjamin: "email and WhatsApp together; make them different; email like
 * an inbox with the subject lines, easy to reply, and a way to start a new mail").
 *  - Email: one row per conversation (by subject), newest first; open it to read, Reply under it. "New email" starts
 *    a fresh one. Application-form notes sit in the list as their own row.
 *  - WhatsApp: the chat, as on the WhatsApp page, with a box to write within the 24 hours.
 * Included from show.php: @var array $c @var array $messages @var array $waChat @var bool $canWrite
 */
use Eshcol\Ats\Services\CandidateMessages;
use Eshcol\Ats\Services\Questionnaires;

$cm = new CandidateMessages(\Eshcol\Ats\App::get());
$convs = CandidateMessages::conversations($messages);
$emailMsgs = array_values(array_filter($messages, fn ($mm) => $mm['source'] !== 'whatsapp'));
$waMsgs = array_values(array_filter($messages, fn ($mm) => $mm['source'] === 'whatsapp'));
$waItems = $waChat['items'] ?? [];
$emailNew = count(array_filter($emailMsgs, fn ($mm) => $mm['direction'] === 'in' && empty($mm['read_at'])));
$waNew = count(array_filter($waMsgs, fn ($mm) => $mm['direction'] === 'in' && empty($mm['read_at'])));
$first = Questionnaires::firstName($c) ?: 'them';

$replyId = (int) ($_GET['reply'] ?? 0);
$replyTo = $replyId ? (array_values(array_filter($emailMsgs, fn ($mm) => (int) $mm['id'] === $replyId && $mm['direction'] === 'in'))[0] ?? null) : null;
$draft = $_SESSION['message_draft'][(int) $c['id']] ?? null;
unset($_SESSION['message_draft'][(int) $c['id']]);
$newMail = !empty($_GET['new']);
$followSubject = trim((string) ($_GET['subject'] ?? ''));
// A question asked on the application form has no subject of its own (5 Dec 2026: the Reply button came back for these).
$subj = $draft['subject'] ?? ($replyTo && ($replyTo['source'] ?? '') === 'form' && !$replyTo['subject'] ? 'Your question to Eshcol Global' : null) ?? ($replyTo && $replyTo['subject'] ? (preg_match('/^\s*re\s*:/i', $replyTo['subject']) ? $replyTo['subject'] : 'Re: ' . $replyTo['subject']) : ($followSubject !== '' ? mb_substr($followSubject, 0, 200) : ''));
$composeOpen = $replyTo || $draft || $newMail || $followSubject !== '';
$stateLabel = ['sent' => 'sent', 'pending' => 'queued', 'held' => 'waiting under Emails', 'failed' => 'not delivered', 'cancelled' => 'cancelled'];
$waStatus = ['sent' => 'sent', 'accepted' => 'sent', 'delivered' => 'delivered', 'read' => 'read', 'queued' => 'waiting to send', 'held' => 'waiting for an approved template', 'failed' => 'not delivered', 'cancelled' => 'cancelled', 'outbox' => 'not sent (sending is off)'];
// Which part opens first: the one with something new, WhatsApp if only it has messages, else Email.
$defaultPart = $composeOpen ? 'email' : ($waNew > $emailNew ? 'whatsapp' : (!$emailMsgs && $waItems ? 'whatsapp' : 'email'));
// The conversation that opens by itself: the one being replied to, else the newest with something unread.
$openKey = null;
foreach ($convs as $cv) {
    if ($replyTo ? in_array((int) $replyTo['id'], array_map(fn ($m) => (int) $m['id'], $cv['items']), true) : $cv['unread'] > 0) {
        $openKey = $cv['key'];
        break;
    }
}
// Nothing new: the newest conversation still waiting for your answer opens by itself, so its Reply button is in view
// (5 Dec 2026: Hashar Basha's question, once read, folded away with the button inside it).
if ($openKey === null && !$replyTo) {
    foreach ($convs as $cv) {
        if ($cv['to_answer']) {
            $openKey = $cv['key'];
            break;
        }
    }
}
$base = '/candidates/' . (int) $c['id'];
?>
  <div class="tab-panel" data-panel="messages" id="tab-messages">
  <section class="card" id="messages">
    <nav class="tabs msg-parts" data-tabs data-default="<?= $defaultPart ?>" aria-label="Messages: email or WhatsApp">
      <a href="#tab-email" data-tab="email"><?= icon('mail', 'sm') ?>Email<?= $emailNew ? ' <span class="n">' . $emailNew . ' new</span>' : ($convs ? ' <span class="n">' . count($convs) . '</span>' : '') ?></a>
      <a href="#tab-whatsapp" data-tab="whatsapp"><?= icon('chat', 'sm') ?>WhatsApp<?= $waNew ? ' <span class="n">' . $waNew . ' new</span>' : ($waItems ? ' <span class="n">' . count($waItems) . '</span>' : '') ?></a>
    </nav>

    <div class="tab-panel" data-panel="email" id="tab-email">
      <div class="mail-head">
        <p class="small muted" style="margin:0"><?= $c['email'] ? 'With ' . e((string) $c['email']) : 'No email address' ?></p>
        <?php if ($canWrite): ?><a class="btn small" href="<?= $base ?>?new=1#compose"><?= icon('plus', 'sm') ?>New email</a><?php endif; ?>
      </div>
      <?php if (!$canWrite && $c['email']): ?><p class="small muted">They are marked do not contact (or asked us not to keep their details), so no messages can be sent.</p><?php endif; ?>

      <?php if ($canWrite && $composeOpen): ?>
      <div class="mail-compose" id="compose">
        <div class="mail-compose-head">
          <b><?= $replyTo ? 'Reply' : 'New email to ' . e($first) ?></b>
          <a class="small" href="<?= $base ?>#tab-email">Cancel</a>
        </div>
        <form method="post" action="<?= $base ?>/messages" enctype="multipart/form-data"><?= csrf() ?>
          <?php if ($replyTo): ?><input type="hidden" name="reply_to" value="<?= (int) $replyTo['id'] ?>">
            <p class="small muted" style="margin:0 0 6px">Replying to <?= ($replyTo['source'] ?? '') === 'form' ? 'the question on their application form of ' : 'their email of ' ?><?= e(nice_date($replyTo['received_at'], true)) ?>; it is quoted under your words. <a href="<?= $base ?>?new=1#compose">Write a new email instead</a></p><?php endif; ?>
          <?php $msgTemplates = $cm->templates($c); if ($msgTemplates): ?>
          <div class="field"><label for="msg_template">Start from a template <span class="hint">optional</span></label>
            <select id="msg_template" data-msg-template><option value="">Blank message</option>
              <?php foreach ($msgTemplates as $i => $t): ?><option value="<?= $i ?>" data-subject="<?= e($t['subject']) ?>" data-body="<?= e($t['body']) ?>" data-docs="<?= e(implode(',', $t['docs'])) ?>" data-app="<?= (int) $t['app'] ?>"><?= e($t['label']) ?></option><?php endforeach; ?>
            </select><span class="hint">Fills in the subject and message and ticks the files; change anything before you send.</span></div>
          <?php if ($waNumber && !\Eshcol\Ats\Services\Contact::silenced($c) && empty($c['whatsapp_off'])): ?>
          <div class="field" data-wa-also hidden><label style="font-weight:normal"><input type="checkbox" name="wa_also" value="1" checked> Also send it on WhatsApp, with the files as a link</label><input type="hidden" name="wa_app" value=""></div>
          <?php endif; ?>
          <?php endif; ?>
          <div class="field"><label for="msg_subject">Subject</label><input type="text" id="msg_subject" name="subject" maxlength="200" value="<?= e($subj) ?>" placeholder="A message from Eshcol Global"></div>
          <div class="field"><label for="msg_body">Message</label><textarea id="msg_body" name="body" rows="7" maxlength="5000" required placeholder="Dear <?= e(Questionnaires::firstName($c) ?: 'Candidate') ?>,"><?= e($draft['body'] ?? '') ?></textarea>
            <span class="hint">Goes from <?= e((string) \Eshcol\Ats\App::get()->setting('mail_from_email', 'resume@eshcolglobal.com')) ?> to <?= e($cm->replyAddress($replyTo ?: null, $c)) ?>, with your signature. Their answer comes back here.</span></div>
          <div class="field">
            <label>Attach <span class="hint">optional</span></label>
            <?php foreach (($attachDocs ?? []) as $d): ?>
              <label class="pub-opt" style="display:flex;gap:8px;align-items:center;margin:0 0 6px;font-weight:normal"><input type="checkbox" name="doc[]" value="<?= (int) $d['id'] ?>"> <span><?= icon('file', 'sm') ?> <?= e($d['label']) ?></span></label>
            <?php endforeach; ?>
            <label class="small muted" style="display:block;margin-top:<?= ($attachDocs ?? []) ? '6px' : '0' ?>">Or a file from your computer (PDF or Word, up to 10 MB): <input type="file" name="attachment" accept=".pdf,.doc,.docx"></label>
          </div>
          <p class="actions"><button class="btn small" type="submit"><?= icon('send', 'sm') ?>Send</button> <a class="btn ghost small" href="<?= $base ?>#tab-email">Cancel</a></p>
        </form>
      </div>
      <?php endif; ?>

      <?php if (!$convs): ?><p class="small muted" style="margin:12px 0 0">No emails yet.<?= $canWrite && !$composeOpen ? ' <a href="' . $base . '?new=1#compose">Write the first one</a>.' : '' ?></p><?php endif; ?>
      <div class="mail-list">
      <?php foreach ($convs as $cv): $last = $cv['last']; $lastOut = $last['direction'] === 'out'; ?>
        <details class="mail-row<?= $cv['unread'] ? ' unread' : '' ?>" id="conv-<?= e(substr(md5($cv['key']), 0, 10)) ?>"<?= $cv['key'] === $openKey ? ' open' : '' ?>>
          <summary>
            <span class="mail-who"><?= $lastOut ? 'You' : e($first) ?><?= count($cv['items']) > 1 ? ' <span class="muted">' . count($cv['items']) . '</span>' : '' ?></span>
            <span class="mail-when"><?= $cv['unread'] ? '<span class="chip yes">new</span> ' : ($cv['to_answer'] ? '<span class="chip flag" style="text-decoration:none">to answer</span> ' : '') ?><?= e(nice_date($last['received_at'])) ?></span>
            <span class="mail-subj"><b><?= e(mb_strimwidth($cv['subject'], 0, 90, '…')) ?></b> <span class="muted">– <?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $last['body']), 0, 110, '…')) ?></span></span>
          </summary>
          <div class="mail-thread">
            <?php foreach ($cv['items'] as $msg): $out = $msg['direction'] === 'out'; ?>
              <div class="cand-msg<?= $out ? ' out' : '' ?><?= $msg['read_at'] ? '' : ' new' ?><?= $msg['removal'] === 'asked' ? ' removal' : '' ?>">
                <p class="small muted" style="margin:0 0 4px"><?= e(nice_date($msg['received_at'], true)) ?> ·
                  <?php if ($out): ?><b>You<?= $msg['sent_by_name'] ? ' (' . e($msg['sent_by_name']) . ')' : '' ?></b><?= $msg['email_status'] ? ' · <span class="' . ($msg['email_status'] === 'failed' ? 'text-bad' : '') . '" title="' . e((string) $msg['last_error']) . '">' . e($stateLabel[$msg['email_status']] ?? $msg['email_status']) . '</span>' : '' ?>
                  <?php else: ?><b><?= $msg['source'] === 'form' ? 'On their application form' : e($first) ?></b><?= $msg['from_email'] ? ' &lt;' . e($msg['from_email']) . '&gt;' : '' ?><?php endif; ?></p>
                <div class="cand-msg-body"><?= nl2br(e($msg['body'])) ?></div>
                <?php if (!empty($msg['attachments'])): ?><p class="small muted" style="margin:6px 0 0"><?php foreach ($msg['attachments'] as $an): ?><span class="chip"><?= icon('file', 'sm') ?> <?= e($an) ?></span> <?php endforeach; ?></p><?php endif; ?>
                <?php if ($msg['removal'] === 'asked'): ?>
                  <form method="post" action="/messages/<?= (int) $msg['id'] ?>/removal" class="actions" style="margin-top:8px;align-items:center"><?= csrf() ?>
                    <span class="small"><b>This looks like a request to remove their details.</b></span>
                    <button class="btn small" type="submit" name="decision" value="confirm">Yes, they asked to be removed</button>
                    <button class="btn ghost small" type="submit" name="decision" value="dismiss">No, it isn't</button>
                  </form>
                <?php elseif ($msg['removal'] === 'confirmed'): ?><p class="small" style="margin:6px 0 0"><span class="chip flag">Removal request confirmed</span></p><?php endif; ?>
              </div>
            <?php endforeach; ?>
            <?php if ($canWrite): ?>
              <p class="actions" style="margin:10px 0 0">
                <?php if ($cv['last_in']): ?><a class="btn small" href="<?= $base ?>?reply=<?= (int) $cv['last_in']['id'] ?>#compose"><?= icon('send', 'sm') ?><?= $cv['form'] ? 'Reply by email' : 'Reply' ?></a>
                <?php else: ?><a class="btn small ghost" href="<?= $base ?>?subject=<?= rawurlencode('Re: ' . $cv['subject']) ?>#compose"><?= icon('send', 'sm') ?>Follow up</a><?php endif; ?>
              </p>
            <?php endif; ?>
          </div>
        </details>
      <?php endforeach; ?>
      </div>
    </div>

    <div class="tab-panel" data-panel="whatsapp" id="tab-whatsapp">
      <div class="mail-head">
        <p class="small muted" style="margin:0"><?= $c['phone'] ? e((string) $c['phone']) : 'No mobile number' ?> · from +91 81228 12340</p>
        <a class="btn ghost small" href="/whatsapp/<?= (int) $c['id'] ?>#bottom">Open the full chat</a>
      </div>
      <div class="wa-chat card" style="margin-top:10px;max-height:52vh">
        <?php if (!$waItems): ?><p class="muted" style="margin:0">No WhatsApp messages with them yet.</p><?php endif; ?>
        <?php foreach ($waItems as $it): $out = $it['dir'] === 'out'; ?>
          <div class="wa-msg <?= $out ? 'wa-out' : 'wa-in' ?><?= $it['kind'] === 'template' ? ' wa-tpl' : '' ?>">
            <div class="wa-text"><?= nl2br(e($it['text'])) ?></div>
            <div class="wa-meta"><?= e(nice_date((string) $it['when'], true)) ?><?php if ($out): ?> · <?= $it['kind'] === 'template' ? 'template' . ($it['status'] ? ', ' . e($waStatus[$it['status']] ?? $it['status']) : '') : ($it['kind'] === 'auto' ? 'automatic reply: ' . e((string) $it['by']) : ($it['kind'] === 'phone' ? 'from your phone' : 'you' . ($it['by'] ? ' (' . e($it['by']) . ')' : ''))) ?><?php endif; ?><?= !empty($it['did']) ? ' · <b>Recruit ' . e($it['did']) . '</b>' : '' ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php $waCan = !\Eshcol\Ats\Services\Contact::silenced($c) && empty($c['whatsapp_off']) && \Eshcol\Ats\Services\WhatsApp::number($c);
        $waDraft = $_SESSION['wa_draft'][(int) $c['id']] ?? ''; unset($_SESSION['wa_draft'][(int) $c['id']]); ?>
      <?php if (!$waCan): ?>
        <p class="small muted">No WhatsApp can be sent: no usable mobile number, or they are marked do not contact or turned WhatsApp off.</p>
      <?php elseif (!empty($waChat['open'])): ?>
        <form method="post" action="/whatsapp/<?= (int) $c['id'] ?>" class="wa-send"><?= csrf() ?><input type="hidden" name="from" value="candidate">
          <textarea name="text" rows="2" maxlength="1000" required placeholder="Write a WhatsApp…" aria-label="Your WhatsApp message"><?= e($waDraft) ?></textarea>
          <button class="btn" type="submit"><?= icon('send', 'sm') ?>Send</button>
        </form>
        <p class="small muted">You can write freely until <?= e(nice_date(date('Y-m-d H:i:s', strtotime((string) $waChat['lastIn']) + 24 * 3600), true)) ?> (24 hours after their last message).</p>
      <?php else: ?>
        <p class="small muted">More than 24 hours since they last wrote<?= !empty($waChat['lastIn']) ? ' (' . e(nice_date((string) $waChat['lastIn'], true)) . ')' : '' ?>, so WhatsApp only allows an approved template: use <b>Call back</b> at the top of this page. Once they reply, you can write here again.</p>
      <?php endif; ?>
    </div>
  </section>
  </div>
