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

// Confirm dangerous actions: <button data-confirm="...">
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-confirm]');
  if (b && !window.confirm(b.getAttribute('data-confirm'))) { e.preventDefault(); e.stopPropagation(); }
}, true);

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

// "Select all" checkboxes for groups: <input class="toggle-all" data-target="cls">
document.querySelectorAll('.toggle-all').forEach(function (t) {
  t.addEventListener('change', function () {
    document.querySelectorAll('.' + t.dataset.target).forEach(function (b) { b.checked = t.checked; });
  });
});
