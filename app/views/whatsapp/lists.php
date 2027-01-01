<?php /** WhatsApp to an Excel list (1 Jan 2027). @var array $lists @var array $templates @var array $roles @var array $in @var ?string $error */
$reply = $in['reply'] !== '' ? $in['reply'] : "Thank you for your interest. Please reply here with:\n1. Your area\n2. Your years of experience\n3. A photo of your certificate, if you have one\nWe will call you after that.\n\nநன்றி. உங்கள் ஊர், அனுபவம் (வருடங்கள்), சான்றிதழ் இருந்தால் அதன் புகைப்படம் ஆகியவற்றை இங்கே அனுப்புங்கள். பிறகு உங்களை அழைப்போம்.\n\nEshcol Global Services (P) Ltd\nFollow us on LinkedIn: https://www.linkedin.com/company/eshcolglobal";
?>
<p><a href="/whatsapp">‹ WhatsApp</a></p>
<div class="page-head"><div><p class="eyebrow">WhatsApp</p><h1>Message an Excel list</h1>
  <p class="muted">For people who are not in Recruit. Each number gets one message, in small batches that you send. Wrong numbers, repeats and anyone who asked for no more messages are left out.</p></div></div>

<?php if ($error): ?><div class="flash error" role="alert"><?= e($error) ?> Nothing was added. Choose the file again.</div><?php endif; ?>

<?php if ($lists): ?>
<div class="table-wrap"><table class="list compact"><thead><tr><th>List</th><th>Position</th><th class="num">People</th><th class="num">Sent</th><th class="num">Interested</th><th class="num">Ready to send</th></tr></thead><tbody>
  <?php foreach ($lists as $l): ?>
    <tr><td><a href="/whatsapp/lists/<?= (int) $l['id'] ?>"><?= e($l['name']) ?></a><br><span class="small muted"><?= e(nice_date($l['created_at'])) ?> · <?= e($l['source']) ?></span></td>
      <td><?= e($l['role_title'] ?? '–') ?></td><td class="num"><?= (int) $l['people'] ?></td><td class="num"><?= (int) $l['sent'] ?></td><td class="num"><?= (int) $l['interested'] ?></td><td class="num"><?= (int) $l['ready'] ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>

<form method="post" action="/whatsapp/lists" enctype="multipart/form-data" class="card form" style="margin-top:16px"><?= csrf() ?>
  <h2>Add a list</h2>
  <div class="field"><label for="wl-f">Excel file</label><input type="file" id="wl-f" name="sheet" accept=".xlsx,.csv,.xls" required>
    <span class="hint">Columns for name and mobile number, and area if you have it. Up to <?= number_format(\Eshcol\Ats\Services\SheetReader::MAX_ROWS) ?> rows. Adding a list sends nothing.</span></div>
  <div class="row">
    <div class="field"><label for="wl-n">List name</label><input type="text" id="wl-n" name="name" maxlength="120" value="<?= e($in['name']) ?>" placeholder="e.g. Forklift operators, Jan 2027" required></div>
    <div class="field"><label for="wl-r">Position</label><select id="wl-r" name="role_id"><option value="0">None</option>
      <?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>"<?= selected($in['role_id'], $r['id']) ?>><?= e($r['title'] . ' (' . $r['code'] . ')') ?></option><?php endforeach; ?></select></div>
  </div>
  <div class="row">
    <div class="field"><label for="wl-t">WhatsApp template</label><select id="wl-t" name="template" required><option value="">Choose…</option>
      <?php foreach ($templates as $t): ?><option value="<?= e($t['name']) ?>"<?= selected($in['template'], $t['name']) ?>><?= e($t['name']) ?><?= $t['status'] !== 'APPROVED' ? ' (' . e(strtolower($t['status'])) . ' at Meta)' : '' ?></option><?php endforeach; ?></select>
      <span class="hint"><?= $templates ? 'Marketing templates in your WhatsApp Manager.' : 'No marketing template read yet.' ?> <button class="btn link small" type="submit" name="sync" value="1" formnovalidate>Check with Meta</button></span></div>
    <div class="field"><label for="wl-s">Where the numbers came from</label><input type="text" id="wl-s" name="source" maxlength="160" value="<?= e($in['source']) ?>" placeholder="e.g. Tamil Nadu Private Jobs portal" required></div>
  </div>
  <div class="field"><label for="wl-y">Reply when someone says Interested</label><textarea id="wl-y" name="reply" rows="11" maxlength="<?= \Eshcol\Ats\Services\WaLists::REPLY_MAX ?>"><?= e($reply) ?></textarea>
    <span class="hint">Goes by itself, once, to each person who taps Interested.</span></div>
  <button class="btn primary" type="submit">Add the list</button>
</form>
