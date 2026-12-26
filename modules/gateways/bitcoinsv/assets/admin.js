(function () {
  'use strict';
  // The footer can be printed more than once, and WHMCS can load the gateway settings after the page: one
  // listener on the document serves every case.
  if (window.bitcoinsvSetupLoaded) { return; }
  window.bitcoinsvSetupLoaded = true;
  var GREEN = '#2e7d32', RED = '#c62828';
  function line(out, text, color) {
    var row = document.createElement('div');
    row.textContent = text;
    if (color) { row.style.color = color; }
    out.appendChild(row);
    return row;
  }
  function show(out, reply) {
    out.textContent = '';
    if (reply.error) { line(out, reply.error, RED); }
    (reply.checks || []).forEach(function (c) {
      var color = c.ok === true ? GREEN : (c.ok === false ? RED : '');
      var mark = c.ok === true ? '\u2714' : (c.ok === false ? '\u2716' : '');
      if (c.marks && c.marks.length) {
        var row = line(out, c.name + ': ', '');
        c.marks.forEach(function (m) {
          var item = document.createElement('span');
          item.textContent = m.label + ' ' + (m.ok ? '\u2714' : '\u2716');
          item.style.color = m.ok ? GREEN : RED;
          item.style.marginRight = '10px';
          row.appendChild(item);
        });
      } else if (c.message === '') {
        line(out, c.name + ' ' + mark, color);
      } else {
        line(out, (mark ? mark + ' ' : '') + c.name + ': ' + c.message, color);
      }
      (c.details || []).forEach(function (d) { line(out, d, RED); });
    });
  }
  function run(box) {
    var button = box.querySelector('[data-bitcoinsv-test]');
    var out = box.querySelector('[data-bitcoinsv-result]');
    var address = box.querySelector('[data-bitcoinsv-address]');
    if (!button || !out || button.disabled) { return; }
    button.disabled = true;
    out.textContent = 'Testing Bitcoin SV (BSV) setup...';
    var body = new URLSearchParams();
    body.set('token', box.getAttribute('data-token') || '');
    body.set('address', address ? address.value : '');
    fetch(box.getAttribute('data-url'), { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' }, body: body })
      .then(function (r) { return r.json(); })
      .then(function (reply) { show(out, reply); })
      .catch(function () {
        out.textContent = '';
        line(out, 'Test Setup failed before it could complete. Check that your admin session is still valid and that WHMCS is open at its System URL.', RED);
      })
      .then(function () { button.disabled = false; });
  }
  function boxOf(target, selector) {
    var node = target && target.closest ? target.closest(selector) : null;
    return node ? node.closest('[data-bitcoinsv-setup]') : null;
  }
  document.addEventListener('click', function (event) {
    var box = boxOf(event.target, '[data-bitcoinsv-test]');
    if (box) { event.preventDefault(); run(box); }
  });
  // Enter in the address field runs the test instead of saving the settings.
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter') { return; }
    var box = boxOf(event.target, '[data-bitcoinsv-address]');
    if (box) { event.preventDefault(); run(box); }
  });
})();
