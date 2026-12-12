<?php /** Settings › WhatsApp answers (12 Dec 2026). @var bool $on @var int $max @var array $entries @var array $rated */ ?>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › WhatsApp answers</p><h1>Answers to candidates</h1></div></div>

<section class="card" style="max-width:900px">
  <p class="small" style="margin-top:0">When a candidate writes on WhatsApp or by email, Recruit waits 10 minutes for the rest of their lines, then:</p>
  <ul class="small">
    <li>"ok", "thank you", "done", an emoji or their phone's away message: marked read, no reply, no Claude.</li>
    <li>Anything else: Claude reads it with their own record, the position's facts for candidates, and the few entries below that match their words. It answers only when those settle it; otherwise the message stays for you.</li>
    <li>Before anything is sent: it must name the facts it used, every number must be in them, and the client is never named before Shortlisted.</li>
  </ul>
  <form method="post" action="/settings/whatsapp-answers/settings" class="row" style="align-items:flex-end"><?= csrf() ?>
    <div class="field"><label><input type="checkbox" name="on" value="1"<?= $on ? ' checked' : '' ?>> Claude answers candidates</label></div>
    <div class="field" style="flex:0 1 200px"><label for="aa-max">Most answers a day</label><input type="number" id="aa-max" name="daily_max" min="0" max="1000" value="<?= (int) $max ?>"></div>
    <div class="field"><button class="btn small" type="submit">Save</button></div>
  </form>
  <p class="small muted" style="margin:6px 0 0">Every answer is on <a href="/reports#answered-by-claude">Reports › Answered by Claude</a>, with 👍 / 👎<?= ($rated['up'] ?? 0) || ($rated['down'] ?? 0) ? ' (so far ' . (int) $rated['up'] . ' 👍, ' . (int) $rated['down'] . ' 👎)' : '' ?>. Position facts are on each position's Details tab.</p>
</section>

<section class="card" style="max-width:900px" id="faq">
  <h2>Candidate FAQ</h2>
  <p class="small muted" style="margin:0 0 8px">"Asked as": the words and phrases, separated by commas, that pick this entry (include Tanglish and short forms). "Leave for you": Claude never answers this kind of question. Untick "In use" to stop using an entry.</p>
  <?php foreach (array_merge($entries, [['id' => 0, 'title' => '', 'asked_as' => '', 'answer' => '', 'action' => 'answer', 'active' => 1]]) as $e): $id = (int) $e['id']; ?>
    <details class="faq-entry" id="faq-<?= $id ?: 'new' ?>" style="border-top:1px solid var(--line, #e5e5e5);padding:8px 0"<?= $id ? '' : '' ?>>
      <summary><?= $id ? '<b>' . e($e['title']) . '</b>' . ($e['action'] === 'for_you' ? ' <span class="chip sand">Leave for you</span>' : '') . (!$e['active'] ? ' <span class="chip">Not in use</span>' : '') : '<b>Add an entry</b>' ?></summary>
      <form method="post" action="/settings/whatsapp-answers/<?= $id ?>" style="margin-top:8px"><?= csrf() ?>
        <div class="field"><label for="t-<?= $id ?>">Question</label><input type="text" id="t-<?= $id ?>" name="title" maxlength="160" value="<?= e($e['title']) ?>" required></div>
        <div class="field"><label for="a-<?= $id ?>">Asked as</label><input type="text" id="a-<?= $id ?>" name="asked_as" maxlength="1000" value="<?= e((string) $e['asked_as']) ?>"></div>
        <div class="field"><label for="n-<?= $id ?>">Answer <span class="hint">what Claude may say, in its own words; or why it is left for you</span></label><textarea id="n-<?= $id ?>" name="answer" rows="3" required><?= e($e['answer']) ?></textarea></div>
        <div class="row" style="align-items:center;gap:14px">
          <label><input type="radio" name="action" value="answer"<?= $e['action'] !== 'for_you' ? ' checked' : '' ?>> Claude answers</label>
          <label><input type="radio" name="action" value="for_you"<?= $e['action'] === 'for_you' ? ' checked' : '' ?>> Leave for you</label>
          <label><input type="checkbox" name="active" value="1"<?= $e['active'] ? ' checked' : '' ?>> In use</label>
          <button class="btn small" type="submit"><?= $id ? 'Save' : 'Add' ?></button>
        </div>
      </form>
    </details>
  <?php endforeach; ?>
</section>
