// Small progressive enhancements — the site works without JavaScript too.
(function () {
  // File picker: show chosen name, drag & drop
  var input = document.getElementById('file');
  var label = document.querySelector('.drop-label');
  var nameEl = document.getElementById('file-name');
  if (input && label) {
    input.addEventListener('change', function () {
      if (input.files.length) nameEl.textContent = input.files[0].name;
    });
    ['dragenter', 'dragover'].forEach(function (ev) {
      label.addEventListener(ev, function (e) { e.preventDefault(); label.classList.add('over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      label.addEventListener(ev, function (e) { e.preventDefault(); label.classList.remove('over'); });
    });
    label.addEventListener('drop', function (e) {
      if (e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        nameEl.textContent = input.files[0].name;
      }
    });
  }

  // Prevent double submits on long operations
  document.querySelectorAll('form[data-busy]').forEach(function (f) {
    f.addEventListener('submit', function () {
      var b = f.querySelector('button[type=submit]');
      if (b) { b.disabled = true; b.textContent = f.getAttribute('data-busy'); }
    });
  });

  // Price-list preview: send the ticked rows as one field each ("0,1,2"), because PHP
  // drops everything after max_input_vars (1000 by default) fields
  document.querySelectorAll('form[data-pack-rows]').forEach(function (f) {
    f.addEventListener('formdata', function (e) {
      ['new', 'changed'].forEach(function (k) {
        var rows = e.formData.getAll(k + '[]');
        e.formData.delete(k + '[]');
        e.formData.set(k + '_rows', rows.join(','));
      });
    });
  });

  // Conflict selection helpers
  var all = document.getElementById('check-all');
  var changed = document.getElementById('check-changed');
  var picks = document.querySelectorAll('.pick');
  if (all) all.addEventListener('change', function () {
    picks.forEach(function (p) { p.checked = all.checked; });
    if (changed) changed.checked = false;
  });
  if (changed) changed.addEventListener('change', function () {
    picks.forEach(function (p) { p.checked = changed.checked ? p.dataset.changed === '1' : true; });
    if (all) all.checked = !changed.checked;
  });
})();

// Confirmation popup for links and buttons: <a|button data-confirm="Question?"
//   data-confirm-title="Title" data-confirm-ok="Button text">
(function () {
  var dlg = null;
  function build() {
    dlg = document.createElement('div');
    dlg.className = 'modal-backdrop';
    dlg.hidden = true;
    dlg.innerHTML =
      '<div class="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">' +
      '<h2 id="modal-title"></h2><p class="modal-msg"></p>' +
      '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-act="cancel">Cancel</button>' +
      '<button type="button" class="btn btn-primary" data-act="ok">OK</button></div></div>';
    document.body.appendChild(dlg);
  }
  function ask(el, onOk) {
    if (!dlg) build();
    var danger = el.classList.contains('btn-danger') || /delete|turn all off/i.test(el.getAttribute('data-confirm'));
    dlg.querySelector('#modal-title').textContent = el.getAttribute('data-confirm-title') || 'Please confirm';
    dlg.querySelector('.modal-msg').textContent = el.getAttribute('data-confirm');
    var ok = dlg.querySelector('[data-act=ok]');
    var cancel = dlg.querySelector('[data-act=cancel]');
    ok.textContent = el.getAttribute('data-confirm-ok') || (danger ? 'Delete' : 'OK');
    ok.className = 'btn ' + (danger ? 'btn-danger-solid' : 'btn-primary');
    var last = document.activeElement;
    function close(result) {
      dlg.hidden = true;
      document.removeEventListener('keydown', onKey, true);
      ok.onclick = cancel.onclick = dlg.onclick = null;
      if (last && last.focus) last.focus();
      if (result) onOk();
    }
    function onKey(e) {
      if (e.key === 'Escape') { e.preventDefault(); close(false); }
      if (e.key === 'Tab') { e.preventDefault(); (document.activeElement === ok ? cancel : ok).focus(); }
    }
    ok.onclick = function () { close(true); };
    cancel.onclick = function () { close(false); };
    dlg.onclick = function (e) { if (e.target === dlg) close(false); };
    document.addEventListener('keydown', onKey, true);
    dlg.hidden = false;
    ok.focus();
  }
  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-confirm]');
    if (!el) return;
    if (el.dataset.confirmed === '1') { delete el.dataset.confirmed; return; }   // second, real click
    e.preventDefault();
    e.stopPropagation();
    ask(el, function () {
      if (el.tagName === 'A') { window.location.href = el.href; return; }
      el.dataset.confirmed = '1';
      var form = el.form || el.closest('form');
      if (form && form.requestSubmit) form.requestSubmit(el.type === 'submit' ? el : undefined);
      else el.click();
    });
  }, true);
})();

// Products page: select rows for bulk delete
(function () {
  var all = document.getElementById('sel-all');
  var bar = document.getElementById('bulkbar');
  var count = document.getElementById('bulk-count');
  var boxes = document.querySelectorAll('.sel');
  if (!bar) return;
  function update() {
    var n = document.querySelectorAll('.sel:checked').length;
    bar.hidden = n === 0;
    count.textContent = n + ' selected';
  }
  boxes.forEach(function (b) { b.addEventListener('change', update); });
  if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); update(); });
})();

// Server-rendered notice popups (e.g. wrong file on Add/Update Bulk Products)
document.querySelectorAll('.modal-backdrop[data-notice]').forEach(function (n) {
  var btn = n.querySelector('[data-close]');
  function close() {
    n.hidden = true;
    document.removeEventListener('keydown', onKey, true);
    var file = document.querySelector('input[type=file]');
    if (file) file.focus();
  }
  function onKey(e) { if (e.key === 'Escape' || e.key === 'Enter') { e.preventDefault(); close(); } }
  if (btn) { btn.addEventListener('click', close); btn.focus(); }
  n.addEventListener('click', function (e) { if (e.target === n) close(); });
  document.addEventListener('keydown', onKey, true);
});

// "Select all" checkboxes for groups: <input class="toggle-all" data-target="cls">
document.querySelectorAll('.toggle-all').forEach(function (t) {
  t.addEventListener('change', function () {
    document.querySelectorAll('.' + t.dataset.target).forEach(function (b) { b.checked = t.checked; });
  });
});

// Login: eye button shows / hides the password while typing
document.querySelectorAll('.pw-field').forEach(function (box) {
  var input = box.querySelector('input');
  var btn = box.querySelector('.pw-toggle');
  function show(on) {
    input.type = on ? 'text' : 'password';
    btn.classList.toggle('is-shown', on);
    btn.title = on ? 'Hide password' : 'Show password';
    btn.setAttribute('aria-label', btn.title);
  }
  btn.hidden = false;   // without JavaScript the button stays hidden
  btn.addEventListener('mousedown', function (e) { e.preventDefault(); });   // keep the cursor in the box
  btn.addEventListener('click', function () {
    var start = input.selectionStart, end = input.selectionEnd;
    show(input.type === 'password');
    if (document.activeElement === input) input.setSelectionRange(start, end);
  });
  // send it as a password field, so browsers never remember it as ordinary text
  input.form.addEventListener('submit', function () { show(false); });
});

// Loader while a new list is fetched: filters, search, Clear and page links inside [data-loads]
(function () {
  var areas = document.querySelectorAll('[data-loads]');
  if (!areas.length) return;
  var box = document.createElement('div');
  box.className = 'loader';
  box.setAttribute('role', 'status');
  document.body.appendChild(box);
  var timer;
  function hide() { clearTimeout(timer); box.classList.remove('is-on'); box.textContent = ''; }
  function show() {
    box.innerHTML = '<div class="loader-box"><span class="spinner" aria-hidden="true"></span>Loading…</div>';
    box.classList.add('is-on');
    clearTimeout(timer);
    timer = setTimeout(hide, 30000);   // never leave the page blocked if loading was stopped
  }
  areas.forEach(function (area) {
    area.addEventListener('change', function (e) { if (e.target.hasAttribute('onchange')) show(); });   // dropdowns that send the form
    area.addEventListener('submit', show);
    area.addEventListener('click', function (e) {
      var a = e.target.closest('a[href]');
      // not for links opened in a new tab, or pointing at this same page
      if (a && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey && a.href !== location.href) show();
    });
  });
  window.addEventListener('pageshow', hide);   // coming back with the Back button
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
})();
