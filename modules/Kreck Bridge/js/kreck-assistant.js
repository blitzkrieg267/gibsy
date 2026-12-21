/* KRECK AI Assistant — chat UI shared by the menu page and the floating button.
   Everything the server or the person writes is put on the page with textContent only (never innerHTML). */
(function () {
  'use strict';
  var MAXTURNS = 6;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }

  function init(root) {
    if (!root || root.getAttribute('data-kai-ready')) { return; }
    root.setAttribute('data-kai-ready', '1');
    var ajax = root.getAttribute('data-ajax');
    var token = root.getAttribute('data-token');
    var mode = root.getAttribute('data-mode') === 'drawer' ? 'drawer' : 'page';
    var admin = root.getAttribute('data-admin') === '1';
    var title = root.getAttribute('data-title') || 'KRECK Assistant';
    var examples = [];
    try { examples = JSON.parse(root.getAttribute('data-examples') || '[]'); } catch (e) { examples = []; }
    var store = 'kreckAssistantHistory';
    var history = [];
    try { history = JSON.parse(window.sessionStorage.getItem(store) || '[]'); if (!Array.isArray(history)) { history = []; } } catch (e) { history = []; }
    var busy = false;

    var panel = el('div', 'kai ' + (mode === 'drawer' ? 'kai-drawer' : 'kai-page'));
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', title);
    var head = el('div', 'kai-head');
    head.appendChild(el('b', '', title));
    var clear = el('button', '', 'New chat'); clear.type = 'button';
    head.appendChild(clear);
    var close = null;
    if (mode === 'drawer') { close = el('button', '', 'Close'); close.type = 'button'; head.appendChild(close); }
    var msgs = el('div', 'kai-msgs'); msgs.setAttribute('role', 'log'); msgs.setAttribute('aria-live', 'polite');
    var chips = el('div', 'kai-chips');
    var form = el('form', 'kai-form');
    var input = el('textarea', 'kai-in'); input.rows = 1; input.maxLength = 1000; input.placeholder = 'Ask a question…';
    input.setAttribute('aria-label', 'Your question');
    var send = el('button', 'kai-send', 'Send'); send.type = 'submit';
    form.appendChild(input); form.appendChild(send);
    var note = el('div', 'kai-note', 'The assistant can make mistakes. For anything important, check with the school office.');
    panel.appendChild(head); panel.appendChild(msgs); panel.appendChild(chips); panel.appendChild(form); panel.appendChild(note);

    var fab = null;
    if (mode === 'drawer') {
      fab = el('button', 'kai kai-fab', 'Ask KRECK'); fab.type = 'button';
      fab.setAttribute('aria-label', 'Open the AI Assistant');
      root.appendChild(fab);
    }
    root.appendChild(panel);

    function add(cls, text) { var m = el('div', 'kai-m ' + cls, text); msgs.appendChild(m); msgs.scrollTop = msgs.scrollHeight; return m; }
    function saveHistory() { try { window.sessionStorage.setItem(store, JSON.stringify(history.slice(-MAXTURNS))); } catch (e) {} }
    function greet() {
      msgs.textContent = '';
      add('kai-a', 'Hi! I can answer questions about your school data. Try one of the questions below, or type your own.');
      chips.textContent = '';
      examples.forEach(function (q) {
        var c = el('button', 'kai-chip', q); c.type = 'button';
        c.addEventListener('click', function () { ask(q); });
        chips.appendChild(c);
      });
    }
    function redraw() {
      greet();
      history.forEach(function (t) { add('kai-u', t.q); add('kai-a', t.a); });
      if (history.length) { chips.textContent = ''; }
    }

    function ask(text) {
      text = (text || '').replace(/\s+/g, ' ').trim();
      if (!text || busy) { return; }
      busy = true; send.disabled = true; input.value = ''; chips.textContent = '';
      add('kai-u', text);
      var wait = add('kai-wait', 'Thinking…'); wait.className = 'kai-wait';
      var ctl = window.AbortController ? new AbortController() : null;
      var timer = window.setTimeout(function () { if (ctl) { ctl.abort(); } }, 150000);
      fetch(ajax, {
        method: 'POST', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined,
        headers: { 'Content-Type': 'application/json', 'X-Kreck-Token': token },
        body: JSON.stringify({ op: 'ask', message: text, history: history.slice(-MAXTURNS) })
      }).then(function (r) { return r.json().catch(function () { return { success: false, message: 'The server sent an unexpected answer.' }; }); })
        .then(function (d) {
          wait.remove();
          if (d && d.success) {
            add('kai-a', String(d.reply || ''));
            history.push({ q: text, a: String(d.reply || '').slice(0, 600) });
            history = history.slice(-MAXTURNS); saveHistory();
          } else {
            add('kai-e', String((d && d.message) || 'The assistant could not answer right now.'));
            if (d && d.hint) { add('kai-t', String(d.hint)); }
          }
          if (admin && d && d.trace) { add('kai-t', String(d.trace)); }
        })
        .catch(function (e) { wait.remove(); add('kai-e', e && e.name === 'AbortError' ? 'The model took too long to answer. Please try again.' : 'Could not reach the server. Please try again.'); })
        .then(function () { window.clearTimeout(timer); busy = false; send.disabled = false; input.focus(); });
    }

    form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(input.value); } });
    clear.addEventListener('click', function () { history = []; saveHistory(); redraw(); input.focus(); });
    if (fab) {
      fab.addEventListener('click', function () { panel.classList.toggle('kai-open'); if (panel.classList.contains('kai-open')) { input.focus(); } });
      close.addEventListener('click', function () { panel.classList.remove('kai-open'); fab.focus(); });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { panel.classList.remove('kai-open'); } });
    }
    redraw();
  }

  window.KreckAssistant = { init: init };
  function boot() { var roots = document.querySelectorAll('.kai-root'); for (var i = 0; i < roots.length; i++) { init(roots[i]); } }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
