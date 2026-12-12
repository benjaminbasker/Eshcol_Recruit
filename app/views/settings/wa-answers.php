<?php /** Settings › WhatsApp answers (12 Dec 2026). @var bool $on @var int $max @var array $entries @var array $services @var bool $strangers @var array $rated */ ?>
<div class="page-head"><div><p class="eyebrow"><a href="/settings">Settings</a> › WhatsApp answers</p><h1>Answers on WhatsApp</h1></div></div>

<section class="card" style="max-width:900px">
  <p class="small" style="margin-top:0">When a candidate writes on WhatsApp or by email, Recruit waits 10 minutes for the rest of their lines, then:</p>
  <ul class="small">
    <li>"ok", "thank you", "done", an emoji or their phone's away message: marked read, no reply, no Claude.</li>
    <li>Anything else: Claude reads it with their own record, the position's facts for candidates, and the few entries below that match their words. It answers only when those settle it; otherwise the message stays for you.</li>
    <li>Numbers not in Recruit, when no keyword reply settles it (a message of 5 words or more always comes here): Claude places who wrote. Job seekers get an answer from the Candidate FAQ; companies and property owners a short reply from Our services below (never a price), and the enquiry comes to you on My day and by email; suppliers and anything unclear stay for you.</li>
    <li>Before anything is sent: it must name the facts it used, every number must be in them, and the client is never named before Shortlisted.</li>
  </ul>
  <form method="post" action="/settings/whatsapp-answers/settings" class="row" style="align-items:flex-end"><?= csrf() ?>
    <div class="field"><label><input type="checkbox" name="on" value="1"<?= $on ? ' checked' : '' ?>> Claude answers candidates</label></div>
    <div class="field"><label><input type="checkbox" name="strangers" value="1"<?= $strangers ? ' checked' : '' ?>> …and numbers not in Recruit</label></div>
    <div class="field" style="flex:0 1 200px"><label for="aa-max">Most answers a day</label><input type="number" id="aa-max" name="daily_max" min="0" max="1000" value="<?= (int) $max ?>"></div>
    <div class="field"><button class="btn small" type="submit">Save</button></div>
  </form>
  <p class="small muted" style="margin:6px 0 0">Every answer is on <a href="/reports#answered-by-claude">Reports › Answered by Claude</a> (numbers not in Recruit just below it), with 👍 / 👎<?= ($rated['up'] ?? 0) || ($rated['down'] ?? 0) ? ' (so far ' . (int) $rated['up'] . ' 👍, ' . (int) $rated['down'] . ' 👎)' : '' ?>. Position facts are on each position's Details tab.</p>
  <p class="small" style="margin:6px 0 0"><a href="/settings/whatsapp-answers/trial"><b>Trial</b></a>: Claude reads the last 30 days of messages again, sends nothing, and you mark each result.</p>
</section>

<?php foreach (['candidate' => ['faq', 'Candidate FAQ', 'For job seekers. '], 'services' => ['services', 'Our services', 'For companies and property owners writing from numbers not in Recruit (taken from the keyword replies you approved on 4 Dec). Claude never quotes a price; the enquiry comes to you. ']] as $sec => [$anchor, $heading, $intro]): ?>
<section class="card" style="max-width:900px" id="<?= $anchor ?>">
  <h2><?= e($heading) ?></h2>
  <p class="small muted" style="margin:0 0 8px"><?= e($intro) ?>"Asked as": the words and phrases, separated by commas, that pick this entry (include Tanglish and short forms). "Leave for you": Claude never answers this kind of question. Untick "In use" to stop using an entry.</p>
  <?php foreach (array_merge($sec === 'services' ? $services : $entries, [['id' => 0, 'title' => '', 'asked_as' => '', 'answer' => '', 'action' => 'answer', 'active' => 1]]) as $e): $id = (int) $e['id']; ?>
    <details class="faq-entry" id="faq-<?= $id ?: 'new-' . $sec ?>" style="border-top:1px solid var(--line, #e5e5e5);padding:8px 0">
      <summary><?= $id ? '<b>' . e($e['title']) . '</b>' . ($e['action'] === 'for_you' ? ' <span class="chip sand">Leave for you</span>' : '') . (!$e['active'] ? ' <span class="chip">Not in use</span>' : '') : '<b>Add an entry</b>' ?></summary>
      <form method="post" action="/settings/whatsapp-answers/<?= $id ?>" style="margin-top:8px"><?= csrf() ?><input type="hidden" name="section" value="<?= $sec ?>">
        <div class="field"><label for="t-<?= $id ?: $sec ?>">Question</label><input type="text" id="t-<?= $id ?: $sec ?>" name="title" maxlength="160" value="<?= e($e['title']) ?>" required></div>
        <div class="field"><label for="a-<?= $id ?: $sec ?>">Asked as</label><input type="text" id="a-<?= $id ?: $sec ?>" name="asked_as" maxlength="1000" value="<?= e((string) $e['asked_as']) ?>"></div>
        <div class="field"><label for="n-<?= $id ?: $sec ?>">Answer <span class="hint">what Claude may say, in its own words; or why it is left for you</span></label><textarea id="n-<?= $id ?: $sec ?>" name="answer" rows="3" required><?= e($e['answer']) ?></textarea></div>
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
<?php endforeach; ?>
