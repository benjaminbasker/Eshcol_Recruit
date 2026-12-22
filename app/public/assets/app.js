/* Eshcol Recruit - small progressive enhancements. Pages work without it. */
(function () {
  'use strict';
  window.EshcolCsrf = function () {
    var m = document.querySelector('meta[name="csrf"]');
    return m ? m.content : '';
  };

  // Confirm before destructive or bulk actions: <form data-confirm="...">
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) { e.preventDefault(); }
  });

  // Confirm on a specific submit button: <button data-confirm-click="...">
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm-click]');
    if (b && !window.confirm(b.getAttribute('data-confirm-click'))) { e.preventDefault(); }
    var all = e.target.closest('input[data-all]');
    if (all) {
      all.closest('form').querySelectorAll('input[name="ids[]"]').forEach(function (c) { c.checked = all.checked; });
    }
  });

  // Auto-submit selects marked data-autosubmit (e.g. stage changes)
  document.addEventListener('change', function (e) {
    if (e.target.matches('input[type=checkbox][data-autosubmit]')) { e.target.form.submit(); return; } // a tick that saves itself (red list Permanent, 10 Dec 2026)
    if (e.target.matches('select[data-autosubmit]')) {
      // Moving to a closing stage (Not suitable, Withdrew): ask why, for future reference.
      var opt = e.target.options[e.target.selectedIndex];
      if (opt && opt.getAttribute('data-closing') === '1') {
        var note = window.prompt(stagePrompt(opt.textContent.trim(), opt.getAttribute('data-hold') === '1')) || '';
        var h = e.target.form.querySelector('input[name="note"]') || e.target.form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'note' }));
        h.value = note.slice(0, 255);
      }
      // Come back to the same place after the page reloads (17 Nov 2026): the server returns to this row; if the row
      // has left the list (e.g. Not suitable inside "Responded"), the same scroll position is used instead.
      try { sessionStorage.setItem('ats-return', JSON.stringify({ p: location.pathname + location.search, y: window.scrollY, t: Date.now() })); } catch (err) { /* private mode: the row anchor still works */ }
      e.target.form.submit();
    }
  });
})();

// After saving a section (redirect to /page#section), show the confirmation inside that
// section, where the eye is, rather than at the top of the page out of sight.
// "Saved" confirmations fade after a few seconds; errors and notes stay.
(function () {
  var id = decodeURIComponent(location.hash.slice(1));
  var target = id && document.getElementById(id);
  var flashes = document.querySelectorAll('main .flash, .flash');
  if (target && flashes.length && target.tagName === 'TR') {
    // A table row (lists return to the row): the message goes in a full-width row just above it, never inside
    // the row's first cell, which squeezed the table (7 Dec 2026).
    var holder = document.createElement('tr'), cell = document.createElement('td');
    cell.colSpan = target.cells.length || 1;
    holder.appendChild(cell);
    Array.prototype.forEach.call(flashes, function (f) {
      if (f.classList.contains('bell')) { return; }
      f.classList.add('in-section');
      cell.appendChild(f);
    });
    if (cell.childNodes.length) { target.parentNode.insertBefore(holder, target); }
  } else if (target && flashes.length) {
    var anchor = target.querySelector('h2, h3');
    Array.prototype.forEach.call(flashes, function (f) {
      // Standing notes (the bell ones, e.g. "To clarify with the client") stay where they are: only the
      // message about what you just did moves next to the section (16 Nov 2026).
      if (f.classList.contains('bell')) { return; }
      f.classList.add('in-section');
      if (anchor) { anchor.insertAdjacentElement('afterend', f); } else { target.insertBefore(f, target.firstChild); }
    });
  }
  Array.prototype.forEach.call(document.querySelectorAll('.flash.ok'), function (f) {
    if (f.textContent.length > 60) { return; } // longer messages (like a test-email result) stay until you leave
    setTimeout(function () {
      f.classList.add('fade');
      setTimeout(function () { var row = f.closest('tr'); f.remove(); if (row && !row.textContent.trim()) { row.remove(); } }, 700);
    }, 6000);
  });
})();

// Copy buttons: <button data-copy="id-of-textarea">
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]');
  if (!b) { return; }
  var el = document.getElementById(b.getAttribute('data-copy'));
  if (!el) { return; }
  var done = function () { var t = b.textContent; b.textContent = 'Copied ✓'; setTimeout(function () { b.textContent = t; }, 1600); };
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(el.value).then(done, function () { el.select(); document.execCommand('copy'); done(); });
  } else { el.select(); document.execCommand('copy'); done(); }
});

// Mobile sidebar, menus that close on outside click, and Escape.
(function () {
  var shell = document.getElementById('shell');
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-nav-open]') && shell) { shell.classList.add('nav-open'); }
    if (e.target.closest('[data-nav-close]') && shell) { shell.classList.remove('nav-open'); }
    document.querySelectorAll('details.menu[open]').forEach(function (d) {
      if (!d.contains(e.target)) { d.removeAttribute('open'); }
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (shell) { shell.classList.remove('nav-open'); }
      document.querySelectorAll('details.menu[open]').forEach(function (d) { d.removeAttribute('open'); });
    }
  });
})();

// Ctrl+K (or /) opens a palette that jumps to any candidate, role, client or reference.
(function () {
  var box = document.getElementById('cmdk');
  if (!box) { return; }
  var input = document.getElementById('cmdk-q');
  var list = document.getElementById('cmdk-results');
  var items = [], active = 0, timer = null, seq = 0;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  // Opened from the quick search: that page's Back returns to the page you searched from (24 Nov 2026).
  function withBack(u) {
    if (!u || u.charAt(0) !== '/' || /[?&]back=/.test(u) || u.split(/[?#]/)[0] === location.pathname) { return u; }
    var parts = u.split('#');
    return parts[0] + (parts[0].indexOf('?') < 0 ? '?' : '&') + 'back=' + encodeURIComponent(location.pathname + location.search) + (parts.length > 1 ? '#' + parts[1] : '');
  }
  function render(results) {
    items = (results || []).map(function (r) { r.url = withBack(r.url); return r; }); active = 0;
    var html = '', group = null;
    items.forEach(function (r, i) {
      if (r.group !== group) { group = r.group; html += '<div class="cmdk-group">' + esc(group) + '</div>'; }
      html += '<a class="cmdk-item" role="option" href="' + esc(r.url) + '" data-i="' + i + '">' +
        '<svg class="i" aria-hidden="true"><use href="#i-' + esc(r.icon || 'arrow-right') + '"/></svg>' +
        '<span class="grow">' + esc(r.title) + (r.sub ? ' <span class="sub">· ' + esc(r.sub) + '</span>' : '') + '</span>' +
        (r.ref ? '<span class="ref">' + esc(r.ref) + '</span>' : '') + '</a>';
    });
    list.innerHTML = html || '<div class="empty small">Nothing found.</div>';
    mark();
  }
  function mark() {
    list.querySelectorAll('.cmdk-item').forEach(function (a) {
      var on = +a.getAttribute('data-i') === active;
      a.classList.toggle('active', on);
      a.setAttribute('aria-selected', on ? 'true' : 'false');
      if (on) { a.scrollIntoView({ block: 'nearest' }); }
    });
  }
  function load() {
    var n = ++seq;
    fetch('/search?q=' + encodeURIComponent(input.value.trim()), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : { results: [] }; })
      .then(function (d) { if (n === seq) { render(d.results); } })
      .catch(function () {});
  }
  function open() { box.classList.add('open'); input.value = ''; load(); setTimeout(function () { input.focus(); }, 10); }
  function close() { box.classList.remove('open'); }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-cmdk-open]')) { e.preventDefault(); open(); }
    else if (e.target === box) { close(); }
  });
  document.addEventListener('keydown', function (e) {
    var typing = /INPUT|TEXTAREA|SELECT/.test((document.activeElement || {}).tagName || '') || (document.activeElement || {}).isContentEditable;
    if ((e.key === 'k' || e.key === 'K') && (e.ctrlKey || e.metaKey)) { e.preventDefault(); box.classList.contains('open') ? close() : open(); return; }
    if (e.key === '/' && !typing && !box.classList.contains('open')) { e.preventDefault(); open(); return; }
    if (!box.classList.contains('open')) { return; }
    if (e.key === 'Escape') { close(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(items.length - 1, active + 1); mark(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, active - 1); mark(); }
    else if (e.key === 'Enter' && items[active]) { e.preventDefault(); location.href = items[active].url; }
  });
  input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 140); });
})();

// Pipeline board: drag a card to another column to move the candidate to that stage.
(function () {
  var board = document.querySelector('.board[data-stage-board]');
  if (!board) { return; }
  var dragging = null;
  board.addEventListener('dragstart', function (e) {
    var card = e.target.closest('.kcard');
    if (!card) { return; }
    dragging = card; card.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', card.getAttribute('data-app'));
  });
  board.addEventListener('dragend', function () {
    if (dragging) { dragging.classList.remove('dragging'); }
    dragging = null;
    board.querySelectorAll('.col.over').forEach(function (c) { c.classList.remove('over'); });
  });
  board.addEventListener('dragover', function (e) {
    var col = e.target.closest('.col');
    if (!col || !dragging) { return; }
    e.preventDefault();
    board.querySelectorAll('.col.over').forEach(function (c) { if (c !== col) { c.classList.remove('over'); } });
    col.classList.add('over');
  });
  board.addEventListener('drop', function (e) {
    var col = e.target.closest('.col');
    if (!col || !dragging) { return; }
    e.preventDefault();
    col.classList.remove('over');
    var card = dragging, from = card.closest('.col');
    if (from === col) { return; }
    var body = col.querySelector('.col-body');
    var empty = body.querySelector('.empty-col');
    if (empty) { empty.remove(); }
    body.insertBefore(card, body.firstChild);
    count(from); count(col);
    // A closing stage (Not suitable, Withdrew): ask why, for future reference. Cancel keeps no reason.
    var note = '';
    if (col.classList.contains('closed')) {
      note = window.prompt(stagePrompt(col.getAttribute('data-name'), col.classList.contains('hold'))) || '';
    }
    var fd = new FormData();
    fd.append('_csrf', window.EshcolCsrf());
    fd.append('stage_id', col.getAttribute('data-stage'));
    fd.append('note', note.slice(0, 255));
    fd.append('ajax', '1');
    fetch('/applications/' + card.getAttribute('data-app') + '/stage', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok || j.ok === false) { throw new Error(j.error || ''); } return j; }); })
      .then(function () {
        toast('Moved to ' + col.getAttribute('data-name') + (note ? ', with your reason' : ''));
        if (col.classList.contains('closed')) {
          var tags = card.querySelector('.tags.reason-tags') || (function () { var d = document.createElement('div'); d.className = 'tags reason-tags'; card.appendChild(d); return d; })();
          tags.innerHTML = '';
          var hold = col.classList.contains('hold');
          var s = document.createElement('span'); s.className = 'chip ' + (hold ? 'keep' : 'reason'); s.textContent = note ? note.slice(0, 60) : (hold ? 'kept for later' : 'no reason given'); tags.appendChild(s);
        }
      })
      .catch(function (e) {
        from.querySelector('.col-body').appendChild(card); count(from); count(col);
        toast(e && e.message ? e.message : 'Could not move that card. Please reload and try again.', true);
      });
  });
  function count(col) {
    var n = col.querySelectorAll('.kcard').length;
    var el = col.querySelector('.col-head .n');
    if (el) { el.textContent = n; }
  }
})();

// A small confirmation at the bottom of the screen.
function toast(msg, bad) {
  var t = document.createElement('div');
  t.className = 'toast' + (bad ? ' bad' : '');
  t.setAttribute('role', 'status');
  t.textContent = msg;
  document.body.appendChild(t);
  setTimeout(function () { t.classList.add('show'); }, 10);
  setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 300); }, 2600);
}

// Tabs: <nav data-tabs> with <a data-tab="x"> and <section data-panel="x">. Without JavaScript every
// panel shows. A link to #something inside a panel (after a save) opens that panel. Several tab bars can share
// a page (e.g. the candidate page's sections, and the CV report's Summary / AI analysis inside one of them):
// each bar controls only the panels named in its own links. data-default names the panel shown first.
(function () {
  var navs = Array.prototype.slice.call(document.querySelectorAll('[data-tabs]'));
  if (!navs.length) { return; }
  var groups = navs.map(function (nav) {
    var names = Array.prototype.map.call(nav.querySelectorAll('[data-tab]'), function (a) { return a.getAttribute('data-tab'); });
    var panels = Array.prototype.filter.call(document.querySelectorAll('[data-panel]'), function (p) { return names.indexOf(p.getAttribute('data-panel')) !== -1; });
    return { nav: nav, names: names, panels: panels };
  }).filter(function (g) { return g.panels.length; });
  if (!groups.length) { return; }
  document.body.classList.add('js-tabs');
  // Screen readers hear a tab list, its tabs and their panels (a11y pass, 15 Dec 2026).
  groups.forEach(function (g) {
    g.nav.setAttribute('role', 'tablist');
    g.nav.querySelectorAll('[data-tab]').forEach(function (a) { a.setAttribute('role', 'tab'); });
    g.panels.forEach(function (p) { p.setAttribute('role', 'tabpanel'); });
  });
  // A panel with data-lazy="url" is fetched the first time it is shown (the position page's Claude tab,
  // 14 Nov 2026). Its scripts are re-created so they run, and a #link into it is followed once it is in.
  function load(p) {
    var url = p.getAttribute('data-lazy');
    if (!url || p.getAttribute('data-loaded')) { return; }
    p.setAttribute('data-loaded', '1');
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
      .then(function (html) {
        p.innerHTML = html;
        p.querySelectorAll('script').forEach(function (old) {
          var s = document.createElement('script');
          if (old.src) { s.src = old.src; } else { s.textContent = old.textContent; }
          old.parentNode.replaceChild(s, old);
        });
        var id = decodeURIComponent(location.hash.slice(1));
        var el = id && id !== p.id && document.getElementById(id);
        if (el && p.contains(el)) { el.scrollIntoView({ block: 'start' }); }
      })
      .catch(function () {
        p.removeAttribute('data-loaded');
        p.innerHTML = '<div class="card"><p class="muted" style="margin:0">Could not load this just now. <a href="' + url + '">Open it on its own</a>, or reload the page.</p></div>';
      });
  }
  function show(g, name, push) {
    g.panels.forEach(function (p) { var on = p.getAttribute('data-panel') === name; p.classList.toggle('on', on); if (on) { load(p); } });
    g.nav.querySelectorAll('[data-tab]').forEach(function (a) {
      var on = a.getAttribute('data-tab') === name;
      a.classList.toggle('on', on);
      a.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    if (push) { history.replaceState(null, '', '#tab-' + name); }
  }
  function fromHash() {
    var id = decodeURIComponent(location.hash.slice(1));
    var el = id && document.getElementById(id);
    groups.forEach(function (g) {
      // Open the panel of this group that holds the target (directly, or the outer panel around it).
      var hit = null;
      if (el) {
        g.panels.forEach(function (p) { if (p === el || p.contains(el)) { hit = p; } });
      }
      var current = g.panels.filter(function (p) { return p.classList.contains('on'); })[0];
      show(g, hit ? hit.getAttribute('data-panel') : (current ? current.getAttribute('data-panel') : (g.nav.getAttribute('data-default') || g.panels[0].getAttribute('data-panel'))), false);
    });
    if (el && !el.matches('[data-panel]')) { setTimeout(function () { el.scrollIntoView({ block: 'start' }); }, 0); }
    // A link to a folded section (the candidate's Email button, 30 Nov 2026: "#compose") unfolds it, cursor in the box.
    if (el && el.tagName === 'DETAILS') {
      el.open = true;
      var box = el.querySelector('textarea');
      if (box) { setTimeout(function () { box.focus({ preventScroll: true }); }, 0); }
    }
  }
  groups.forEach(function (g) {
    g.nav.addEventListener('click', function (e) {
      var a = e.target.closest('[data-tab]');
      if (!a) { return; }
      e.preventDefault();
      show(g, a.getAttribute('data-tab'), true);
    });
  });
  window.addEventListener('hashchange', fromHash);
  fromHash();
})();

// The question asked when a candidate leaves the pipeline: why not suitable, or why keep them for later.
function stagePrompt(stage, hold) {
  return hold
    ? 'Keeping them for a future requirement. A short note for later (optional): why they are worth keeping.\nFor example: Good accountant, but expects 6 LPA against a 4.2 budget'
    : 'Why ' + stage.toLowerCase() + '? A short remark for future reference (optional).\nFor example: Qualification below the requirement: BBM and MBA; minimum is B.Com';
}

// "Tick all" boxes: <input type="checkbox" data-check-all="fix[]"> ticks or unticks every box of that name (14 Nov 2026).
document.addEventListener('change', function (e) {
  var name = e.target && e.target.getAttribute && e.target.getAttribute('data-check-all');
  if (!name) { return; }
  document.querySelectorAll('input[type="checkbox"][name="' + name.replace(/"/g, '') + '"]').forEach(function (c) { c.checked = e.target.checked; });
});

// "Why this score" is fetched the first time it is opened (B12, 14 Nov 2026), so a position page with hundreds
// of candidates doesn't carry hundreds of collapsed explanations. The answer is the app's own HTML.
document.addEventListener('toggle', function (e) {
  var d = e.target;
  if (!d || d.tagName !== 'DETAILS' || !d.open) { return; }
  var box = d.querySelector('[data-why]');
  if (!box || box.getAttribute('data-loaded')) { return; }
  box.setAttribute('data-loaded', '1');
  fetch(box.getAttribute('data-why'), { credentials: 'same-origin' })
    .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
    .then(function (html) { box.innerHTML = html; })
    .catch(function () { box.removeAttribute('data-loaded'); box.innerHTML = '<span class="small muted">Could not load this just now. Close and open it again.</span>'; });
}, true);

// My day: tabs over "Waiting on you" (All / Client decisions / Interviews / ...), 14 Nov 2026.
document.addEventListener('click', function (e) {
  var b = e.target.closest && e.target.closest('[data-todo-tab]');
  if (!b) { return; }
  var name = b.getAttribute('data-todo-tab');
  b.parentNode.querySelectorAll('[data-todo-tab]').forEach(function (x) { x.classList.toggle('on', x === b); });
  document.querySelectorAll('[data-todo-group]').forEach(function (g) { g.hidden = name !== 'all' && g.getAttribute('data-todo-group') !== name; });
});

// "Back to the role" from a candidate (17 Nov 2026): go back to the same list you came from (Responded, a stage
// filter, the board…) and land on their row. The server link is /roles/{id}#app-{application}; when the page you
// came from was that role page, its address (with its filters) is used instead, keeping the row anchor.
(function () {
  var a = document.querySelector('.back-btn[data-back-role]');
  if (!a || !document.referrer) { return; }
  try {
    var from = new URL(document.referrer);
    if (from.origin === location.origin && from.pathname === '/roles/' + a.getAttribute('data-back-role')) {
      var app = a.getAttribute('data-back-app');
      a.setAttribute('href', from.pathname + from.search + (app ? '#app-' + app : (from.hash || '')));
    }
  } catch (e) { /* an odd referrer: keep the server link */ }
})();
// After a stage change from a list's dropdown (17 Nov 2026): land on the row (#app-…), or, when it has left the list,
// at the scroll position you were at. Only for the same page, within a minute.
(function () {
  var raw = null;
  try { raw = sessionStorage.getItem('ats-return'); sessionStorage.removeItem('ats-return'); } catch (e) { return; }
  if (!raw) { return; }
  var r;
  try { r = JSON.parse(raw); } catch (e) { return; }
  if (!r || r.p !== location.pathname + location.search || Date.now() - r.t > 60000) { return; }
  var id = decodeURIComponent(location.hash.slice(1));
  if (id && document.getElementById(id)) { return; } // the row is still here: the tab script scrolls to it
  window.scrollTo(0, r.y || 0);
})();

// The locality drop-down follows the City box (17 Nov 2026): type or change the city (Chennai, "Madras",
// "Chennai, Tamil Nadu") and the list offers that city's localities. Data: <script id="locality-map"> on the page.
(function () {
  var el = document.getElementById('locality-map');
  var city = document.getElementById('location');
  var list = document.getElementById('locality_list');
  if (!el || !city || !list) { return; }
  var map;
  try { map = JSON.parse(el.textContent); } catch (e) { return; }
  function cityOf(box) {
    var v = (box || '').toLowerCase().trim();
    var parts = [v].concat(v.split(',').map(function (p) { return p.trim(); }).filter(Boolean).reverse());
    for (var i = 0; i < parts.length; i++) { if (map.alias[parts[i]]) { return map.alias[parts[i]]; } }
    return '';
  }
  var shown = null;
  function refill() {
    var c = cityOf(city.value);
    if (!c || c === shown) { return; }
    shown = c;
    list.innerHTML = '';
    (map.cities[c] || []).forEach(function (name) { var o = document.createElement('option'); o.value = name; list.appendChild(o); });
  }
  city.addEventListener('input', refill);
  city.addEventListener('change', refill);
  refill();
})();

// The day-and-time picker (23 Nov 2026): says what will be added, "6 times: Tue 24 Nov, Wed 25 Nov at 6:00 PM, 6:30 PM, 7:00 PM".
(function () {
  document.querySelectorAll('[data-time-picker]').forEach(function (tp) {
    var out = tp.querySelector('[data-tp-summary]');
    function txt(input) { return input.parentNode.textContent.replace(/\s*today\s*/, '').trim(); }
    function fmtTime(v) { var p = v.split(':'), h = +p[0], m = p[1]; return ((h % 12) || 12) + ':' + m + (h < 12 ? ' AM' : ' PM'); }
    function fmtDay(v) { var d = new Date(v + 'T00:00:00'); return isNaN(d) ? v : d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }).replace(',', ''); }
    function refresh() {
      var days = [].map.call(tp.querySelectorAll('input[name="date[]"]:checked'), txt);
      var od = tp.querySelector('input[name="other_date"]'); if (od && od.value) { days.push(fmtDay(od.value)); }
      var times = [].map.call(tp.querySelectorAll('input[name="clock[]"]:checked'), txt);
      var ot = tp.querySelector('input[name="other_time"]'); if (ot && ot.value) { times.push(fmtTime(ot.value)); }
      var n = days.length * times.length;
      out.textContent = !days.length && !times.length ? 'Tick the days and the times the client gave you.'
        : !days.length ? 'Now tick a day.' : !times.length ? 'Now tick the times.'
        : n + ' time' + (n === 1 ? '' : 's') + ' will be added: ' + days.join(', ') + ' at ' + times.join(', ') + '.';
    }
    tp.addEventListener('change', refresh);
    tp.addEventListener('input', refresh);
    refresh();
  });
})();

// Back to where you were (Benjamin's rule, 24 Nov 2026): leaving a page by a link or a form remembers how far down
// you were; coming back to that same page (its Back button, or after an action sends you back) puts you there again,
// not at the top. The exact spot wins; when there is none (another tab, after 30 minutes), the #section in the address
// (the part of the page the link was in) is the fallback, and the browser lands on that section. This tab only.
(function () {
  var KEY = 'ats-where';
  function load() { try { return JSON.parse(sessionStorage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; } }
  function save(m) { try { sessionStorage.setItem(KEY, JSON.stringify(m)); } catch (e) { /* private mode: top of the page, as before */ } }
  function here() { return location.pathname + location.search.replace(/([?&])back=[^&]*&?/, '$1').replace(/[?&]$/, ''); }
  function remember() {
    var m = load(), now = Date.now();
    Object.keys(m).forEach(function (k) { if (now - m[k].t > 1800000) { delete m[k]; } });
    m[here()] = { y: window.scrollY, t: now };
    save(m);
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href^="/"]');
    if (a && !a.hasAttribute('download') && a.target !== '_blank') { remember(); }
  }, true);
  document.addEventListener('submit', remember, true);
  window.addEventListener('load', function () {
    var m = load(), k = here(), r = m[k];
    if (!r || Date.now() - r.t > 1800000 || !r.y) {
      // No saved spot: the #section. If it has gone (the last item in it was dealt with), the section around it:
      // #waiting-contact-changes-to-approve → #waiting-contact-changes-to → … → #waiting (the Waiting on you card).
      var id = decodeURIComponent((location.hash || '').slice(1));
      if (id && !document.getElementById(id)) {
        var parts = id.split('-');
        while (parts.length > 1) {
          parts.pop();
          var el = document.getElementById(parts.join('-'));
          if (el) { el.scrollIntoView(); break; }
        }
      }
      return;
    }
    delete m[k]; save(m);
    window.scrollTo(0, r.y);
  });
})();

// Message templates (30 Nov 2026): choosing one fills the subject and message and ticks that position's JD and
// company profile. Asks first before replacing words already typed.
(function () {
  var sel = document.querySelector('select[data-msg-template]');
  if (!sel) { return; }
  sel.addEventListener('change', function () {
    var o = sel.options[sel.selectedIndex];
    var form = sel.form;
    // "Also send it on WhatsApp" goes with the template only (it is the WhatsApp version of it).
    var wa = form.querySelector('[data-wa-also]');
    if (wa) {
      wa.hidden = !o || o.value === '';
      wa.querySelector('input[name="wa_app"]').value = o && o.value !== '' ? (o.getAttribute('data-app') || '') : '';
    }
    if (!o || o.value === '') { return; }
    var body = form.querySelector('textarea[name="body"]');
    var subj = form.querySelector('input[name="subject"]');
    if (body.value.trim() !== '' && !window.confirm('Replace what you have typed with this template?')) {
      sel.value = '';
      if (wa) { wa.hidden = true; wa.querySelector('input[name="wa_app"]').value = ''; }
      return;
    }
    body.value = o.getAttribute('data-body') || '';
    if (subj) { subj.value = o.getAttribute('data-subject') || subj.value; }
    var docs = (o.getAttribute('data-docs') || '').split(',').filter(Boolean);
    form.querySelectorAll('input[name="doc[]"]').forEach(function (cb) { cb.checked = docs.indexOf(cb.value) !== -1; });
    body.focus();
  });
})();

// The screening checklist's thumbs up / down (4 Dec 2026): saved without leaving the page.
(function () {
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.matches || !f.matches('form[data-checklist-rate]')) { return; }
    var btn = ev.submitter;
    if (!btn || !btn.value) { return; }
    ev.preventDefault();
    var fd = new FormData(f);
    fd.append('verdict', btn.value);
    fd.append('ajax', '1');
    fetch(f.action, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
      .then(function () {
        f.querySelectorAll('button[name="verdict"]').forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
        toast(btn.value === 'up' ? 'Thanks: marked as right' : 'Thanks: marked as wrong. It shows on Reports');
      })
      .catch(function () { toast('Could not save that. Please reload and try again.', true); });
  });
})();
// Enter in the checklist's note means "wrong" (the note is what's wrong), not the first button.
document.addEventListener('keydown', function (ev) {
  if (ev.key === 'Enter' && ev.target.matches && ev.target.matches('.checklist-note')) {
    ev.preventDefault();
    var b = ev.target.form.querySelector('button[value="down"]');
    if (b) { b.click(); }
  }
});

// Settings (6 Dec 2026): each area has its own address; an old link to "/settings#email" opens "/settings/email".
// "Find a setting" in the sidebar filters the list as you type.
(function () {
  var old = { stages: 'stages', users: 'users', retention: 'retention', system: 'system', jobs: 'system#jobs', routing: 'routing', inbox: 'inbox', ai: 'ai', email: 'email', bounces: 'email-delivery', dictionary: 'dictionary' };
  var h = (location.hash || '').slice(1);
  if (location.pathname === '/settings' && old[h]) {
    location.replace('/settings/' + old[h]);
    return;
  }
  var find = document.querySelector('[data-settings-find]');
  if (!find) {
    return;
  }
  // On a phone the sidebar is one row: bring the open page into view.
  var open = document.querySelector('.settings-rail a.on');
  if (open && window.matchMedia('(max-width: 860px)').matches) {
    open.scrollIntoView({ block: 'nearest', inline: 'center' });
  }
  find.addEventListener('input', function () {
    var q = find.value.trim().toLowerCase();
    var any = false;
    document.querySelectorAll('[data-settings-group]').forEach(function (g) {
      var shown = 0;
      g.querySelectorAll('a[data-k]').forEach(function (a) {
        var hit = q === '' || a.getAttribute('data-k').indexOf(q) !== -1;
        a.hidden = !hit;
        shown += hit ? 1 : 0;
      });
      g.hidden = shown === 0;
      any = any || shown > 0;
    });
    document.querySelector('[data-settings-none]').hidden = any;
  });
  find.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      var first = document.querySelector('.settings-rail a[data-k]:not([hidden])');
      if (first) { e.preventDefault(); location.href = first.getAttribute('href'); }
    }
  });
})();

// 👍 / 👎 / 💬 on each checklist point (12 Dec 2026): saved without leaving the page. 👎 opens the comment box;
// Enter (or leaving the box) saves the comment and keeps the thumb already given.
(function () {
  function save(f, verdict, withNote) {
    var fd = new FormData(f);
    fd.set('verdict', verdict);
    if (!withNote) { fd.delete('note'); }
    fd.append('ajax', '1');
    return fetch(f.action, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
      .then(function (j) { if (!j.ok) { throw new Error(); } return j; })
      .catch(function () { toast('Could not save that. Please reload and try again.', true); throw new Error(); });
  }
  function openNote(f) {
    var n = f.closest('li').querySelector('.ck-note'), c = f.querySelector('[data-ck-comment]');
    n.hidden = false; c.setAttribute('aria-expanded', 'true'); n.focus();
  }
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.matches || !f.matches('form[data-checklist-point]')) { return; }
    ev.preventDefault();
    var btn = ev.submitter;
    if (!btn || !btn.value) { return; }
    save(f, btn.value, false).then(function () {
      f.querySelectorAll('button[name="verdict"]').forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
      var n = f.closest('li').querySelector('.ck-note');
      if (btn.value === 'down' && !n.value) { openNote(f); }
      else { toast(btn.value === 'up' ? 'Thanks: that point is right' : 'Thanks: that point is wrong'); }
    }, function () {});
  });
  document.addEventListener('click', function (ev) {
    var c = ev.target.closest && ev.target.closest('[data-ck-comment]');
    if (!c) { return; }
    var f = c.form, n = f.closest('li').querySelector('.ck-note');
    if (n.hidden) { openNote(f); } else if (!n.value) { n.hidden = true; c.setAttribute('aria-expanded', 'false'); }
    else { n.focus(); }
  });
  function saveNote(n) {
    if (n.value === n.defaultValue) { return; }
    save(n.form, '', true).then(function () { n.defaultValue = n.value; toast('Comment saved'); }, function () {});
  }
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && ev.target.matches && ev.target.matches('.ck-note')) { ev.preventDefault(); saveNote(ev.target); }
  });
  document.addEventListener('focusout', function (ev) {
    if (ev.target.matches && ev.target.matches('.ck-note')) { saveNote(ev.target); }
  });
})();

// Candidate page score sliders (14 Dec 2026): each part can be moved to your own points; the total and the ring follow.
// Saving posts the parts; parts left at Recruit's points stay Recruit's.
document.querySelectorAll('[data-score-form]').forEach(function (form) {
  var max = parseFloat(form.getAttribute('data-max')) || 100;
  var ring = document.getElementById(form.getAttribute('data-ring'));
  function fmt(v) { return (Math.round(v * 10) / 10).toString(); }
  // Green 70% and up, orange 40 to 69, red below 40 (15 Dec 2026).
  function paint(el, pct) { el.classList.remove('sl-g', 'sl-o', 'sl-r'); el.classList.add(pct >= 70 ? 'sl-g' : (pct >= 40 ? 'sl-o' : 'sl-r')); }
  function total() {
    var t = 0, own = false;
    form.querySelectorAll('input[type=range]').forEach(function (r) {
      var v = parseFloat(r.value), calc = parseFloat(r.getAttribute('data-calc'));
      t += v;
      var box = r.closest('.cp-sl');
      box.querySelector('output').textContent = fmt(v);
      paint(box, v * 100 / (parseFloat(r.getAttribute('data-full')) || parseFloat(r.max) || 1));
      var yours = box.querySelector('.cp-yours');
      if (Math.abs(v - calc) > 0.01) { own = true; yours.textContent = '· yours (Recruit: ' + fmt(calc) + ')'; } else { yours.textContent = ''; }
    });
    var s = Math.round(t * 100 / max);
    form.querySelector('[data-total]').textContent = s;
    paint(form.querySelector('[data-total]'), s);
    form.querySelector('[data-total-note]').textContent = own ? 'Includes your own points' : 'Worked out by Recruit';
    if (ring) { ring.style.setProperty('--v', Math.min(s, 100) + '%'); ring.querySelector('b').textContent = s; }
  }
  form.addEventListener('input', function (e) { if (e.target.matches('input[type=range]')) { total(); } });
});

// Position page (15 Dec 2026): find, sort and filter the ranked rows in place. Nothing is sent; "Best fit" is the page's own order.
document.querySelectorAll('[data-ck-tools]').forEach(function (bar) {
  var wrap = bar.nextElementSibling; while (wrap && !wrap.querySelector('table.ck-table')) { wrap = wrap.nextElementSibling; }
  if (!wrap) { return; }
  var body = wrap.querySelector('tbody'), none = wrap.parentNode.querySelector('[data-ck-none]');
  var q = bar.querySelector('[data-ck-q]'), sort = bar.querySelector('[data-ck-sort]'), show = bar.querySelector('[data-ck-show]');
  var rows = Array.prototype.slice.call(body.querySelectorAll('tr.ck-row'));
  var dividers = Array.prototype.slice.call(body.querySelectorAll('tr.ck-divider'));
  var plain = Array.prototype.slice.call(body.querySelectorAll('tr:not(.ck-row):not(.ck-divider)'));
  var n = function (r, k) { return parseFloat(r.dataset[k]) || 0; };
  function draw() {
    var s = sort.value, f = show.value, t = q.value.trim().toLowerCase(), seen = 0;
    var order = rows.slice();
    if (s !== 'rank') {
      order.sort(function (a, b) {
        if (s === 'met') { return n(b, 'met') - n(a, 'met') || n(a, 'miss') - n(b, 'miss') || n(a, 'rank') - n(b, 'rank'); }
        return n(a, s) - n(b, s) || n(a, 'rank') - n(b, 'rank');
      });
      order.forEach(function (r) { body.appendChild(r); });
    } else {
      // Back to the page's own order, dividers in place.
      rows.forEach(function (r) { body.appendChild(r); });
      dividers.forEach(function (d) {
        var at = rows.filter(function (r) { return r.dataset.claude === '0' && parseInt(r.dataset.rank, 10) === parseInt(d.dataset.before, 10); })[0];
        if (at) { body.insertBefore(d, at); }
      });
    }
    rows.forEach(function (r) {
      var ok = (!t || r.dataset.name.indexOf(t) > -1)
        && (f === 'all' || (f === 'clean' ? r.dataset.miss === '0' : f === 'miss' ? r.dataset.miss !== '0' : r.dataset.claude === '0'));
      r.hidden = !ok; if (ok) { seen++; }
    });
    dividers.forEach(function (d) { d.hidden = s !== 'rank' || f === 'kw'; });
    plain.forEach(function (p) { p.hidden = s !== 'rank' || !!t || f !== 'all'; });
    if (none) { none.hidden = seen > 0; }
  }
  // Remember which row each divider sits above, for "Best fit".
  dividers.forEach(function (d) { var nx = d.nextElementSibling; if (nx && nx.dataset.rank) { d.dataset.before = nx.dataset.rank; } });
  q.addEventListener('input', draw); sort.addEventListener('change', draw); show.addEventListener('change', draw);
});

// One day and one time as buttons (22 Dec 2026): a button clears its "Another day/time" box, and typing there
// clears the buttons, so only one choice is ever sent.
document.addEventListener('change', function (e) {
  var t = e.target, box = t && t.closest && t.closest('[data-when-picker]');
  if (!box) { return; }
  var pairs = { when_date: 'when_date_other', when_time: 'when_time_other' };
  if (t.type === 'radio' && pairs[t.name]) {
    var o = box.querySelector('input[name="' + pairs[t.name] + '"]');
    if (o) { o.value = ''; }
  } else if (t.name === 'when_date_other' || t.name === 'when_time_other') {
    if (t.value) {
      var radio = t.name === 'when_date_other' ? 'when_date' : 'when_time';
      box.querySelectorAll('input[name="' + radio + '"]').forEach(function (r) { r.checked = false; });
    }
  }
});
