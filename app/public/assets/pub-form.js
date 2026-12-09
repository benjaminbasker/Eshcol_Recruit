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
