/*
 * Details form: reads a salary back as the candidate types it (test report S1, 9 Dec 2026), so "18" in lakhs a year
 * shows "= about Rs 1,50,000 a month" and a slip is seen before sending. Monthly fields show the yearly figure.
 */
(function () {
  'use strict';
  function rupees(n) {
    var s = String(Math.round(n));
    if (s.length <= 3) { return '₹' + s; }
    var last = s.slice(-3), rest = s.slice(0, -3);
    return '₹' + rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + last;
  }
  function num(v, monthly) {
    v = String(v || '').trim();
    if (!monthly && /^\d+,\d{1,2}$/.test(v)) { v = v.replace(',', '.'); } // "4,5" lakhs is 4.5, as the server reads it
    v = v.toLowerCase().replace(/[₹,\s]|rs\.?|inr|lakhs?|lpa|lac|per annum|a month|month|\/-/g, '');
    var k = /^(\d+(?:\.\d+)?)(k|thousand)$/.exec(v);
    if (monthly && k) { return parseFloat(k[1]) * 1000; }
    return /^\d+(\.\d+)?$/.test(v) ? parseFloat(v) : null;
  }
  function lakhs(n) {
    return (Math.round(n * 100) / 100).toString() + (n === 1 ? ' lakh' : ' lakhs');
  }
  function say(input) {
    var out = document.getElementById(input.id + '_say');
    if (!out) { return; }
    var monthly = input.getAttribute('data-pay') === 'month';
    var v = num(input.value, monthly);
    if (v === null || v <= 0) { out.textContent = ''; return; }
    if (monthly) {
      out.textContent = v < 1000 ? 'Please enter the full amount, for example 18000.' : '= ' + rupees(v) + ' a month, about ' + lakhs(v * 12 / 100000) + ' a year.';
    } else {
      var m = v * 100000 / 12;
      out.textContent = '= ' + lakhs(v) + ' a year, about ' + rupees(m) + ' a month.' + (v >= 10 && v < 100 ? ' If you meant ' + rupees(v * 1000) + ' a month, enter ' + (Math.round(v * 1000 * 12 / 1000) / 100) + '.' : '');
    }
  }
  var fields = document.querySelectorAll('input[data-pay]');
  for (var i = 0; i < fields.length; i++) {
    fields[i].addEventListener('input', function (e) { say(e.target); });
    say(fields[i]);
  }
})();

/*
 * Area type-ahead (11 Dec 2026): as they type their area, places of that name across India show with their district
 * and state, nearest their city first; picking one fills the PIN too when we know it. Many areas share a name
 * (four Kolathurs around Chennai), so seeing the district tells them which to pick.
 */
(function () {
  'use strict';
  var form = document.querySelector('form[data-places]');
  var box = document.getElementById('f_locality');
  if (!form || !box || !window.fetch) { return; }
  var pin = document.getElementById('f_pin');
  var city = document.getElementById('f_location');
  var url = form.getAttribute('data-places');
  box.removeAttribute('list'); // the short list from our own records gives way to this one
  box.setAttribute('autocomplete', 'off');
  box.setAttribute('role', 'combobox');
  box.setAttribute('aria-autocomplete', 'list');
  box.setAttribute('aria-expanded', 'false');
  var wrap = document.createElement('div');
  wrap.className = 'pub-ta';
  box.parentNode.insertBefore(wrap, box);
  wrap.appendChild(box);
  var list = document.createElement('ul');
  list.className = 'pub-ta-list';
  list.id = 'f_locality_options';
  list.setAttribute('role', 'listbox');
  list.hidden = true;
  wrap.appendChild(list);
  box.setAttribute('aria-controls', list.id);
  var items = [], active = -1, timer = null, asked = '', cache = {};

  function close() {
    list.hidden = true; active = -1; box.setAttribute('aria-expanded', 'false'); box.removeAttribute('aria-activedescendant');
  }
  function mark(i) {
    var li = list.children;
    for (var j = 0; j < li.length; j++) { li[j].setAttribute('aria-selected', j === i ? 'true' : 'false'); }
    active = i;
    if (i >= 0 && li[i]) { box.setAttribute('aria-activedescendant', li[i].id); li[i].scrollIntoView({ block: 'nearest' }); }
  }
  function pick(i) {
    var p = items[i];
    if (!p) { return; }
    box.value = p.name;
    if (pin && p.pin) { pin.value = p.pin; }
    close();
    if (pin && !p.pin) { pin.focus(); }
  }
  function show(places) {
    items = places || [];
    list.innerHTML = '';
    if (!items.length) { close(); return; }
    items.forEach(function (p, i) {
      var li = document.createElement('li');
      li.id = 'f_locality_opt' + i;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', 'false');
      var b = document.createElement('strong');
      b.textContent = p.name;
      var w = document.createElement('span');
      w.className = 'pub-ta-where';
      w.textContent = [p.district, p.state].filter(Boolean).join(', ') + (p.pin ? ' · PIN ' + p.pin : '');
      li.appendChild(b); li.appendChild(w);
      li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(i); });
      list.appendChild(li);
    });
    var credit = document.createElement('li');
    credit.className = 'pub-ta-credit';
    credit.setAttribute('role', 'presentation');
    credit.textContent = 'Places © OpenStreetMap contributors, India Post';
    list.appendChild(credit);
    list.hidden = false; active = -1; box.setAttribute('aria-expanded', 'true');
  }
  function ask() {
    var s = box.value.trim();
    if (s.length < 2) { close(); return; }
    var key = s.toLowerCase() + '|' + (city ? city.value.trim().toLowerCase() : '');
    if (cache[key]) { show(cache[key]); return; }
    asked = key;
    fetch(url + '?s=' + encodeURIComponent(s) + '&city=' + encodeURIComponent(city ? city.value.trim() : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : { places: [] }; })
      .then(function (d) { cache[key] = d.places || []; if (asked === key) { show(cache[key]); } })
      .catch(function () { close(); });
  }
  box.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(ask, 250); });
  box.addEventListener('keydown', function (e) {
    if (list.hidden) { return; }
    if (e.key === 'ArrowDown') { e.preventDefault(); mark(Math.min(active + 1, items.length - 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); mark(Math.max(active - 1, 0)); }
    else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(active); }
    else if (e.key === 'Escape') { close(); }
  });
  box.addEventListener('blur', function () { setTimeout(close, 150); });
})();
