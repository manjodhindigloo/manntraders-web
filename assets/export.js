// Export file page: choose columns and change selling prices for the file only.
(function () {
  var form = document.getElementById('export-form');
  if (!form) return;
  var prices = {};                 // product id -> new price; sent with the form, never saved
  var error = document.getElementById('exp-error');
  var leaving = false;

  function inr(v) {
    if (v === '' || isNaN(Number(v))) return v === '' ? '–' : v;
    var n = Number(v), d = n % 1 ? 2 : 0;
    return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: d, maximumFractionDigits: d });
  }
  function cell(tr, col) { return tr.querySelector('[data-col=' + col + ']'); }
  function clean(v) { return v.replace(/[₹,\s]/g, ''); }
  function valid(v) { return /^\d{1,9}(\.\d{1,2})?$/.test(v) && Number(v) > 0; }

  // Unticked columns are shown greyed out
  function columns() {
    var any = false;
    form.querySelectorAll('input[name="cols[]"]').forEach(function (box) {
      any = any || box.checked;
      form.querySelectorAll('[data-col=' + box.value + ']').forEach(function (c) { c.classList.toggle('exp-off', !box.checked); });
    });
    form.querySelectorAll('button[name=format]').forEach(function (b) { b.disabled = !any; });
    error.textContent = any ? '' : 'Tick at least one column to export.';
  }

  function summary() {
    var n = Object.keys(prices).length;
    document.getElementById('exp-changed').hidden = n === 0;
    document.getElementById('exp-count').textContent = n + (n === 1 ? ' price changed' : ' prices changed');
  }

  function setPrice(tr, v) {
    var final = cell(tr, 'finalPrice');
    if (tr.dataset.final === undefined) tr.dataset.final = final.textContent;
    var changed = v !== null && Number(v) !== Number(tr.dataset.sell || NaN);
    var val = tr.querySelector('.exp-val');
    if (changed) {
      prices[tr.dataset.id] = v;
      val.textContent = inr(v);
      var was = document.createElement('small');
      was.className = 'muted block';
      was.textContent = 'was ' + inr(tr.dataset.sell);
      val.appendChild(was);
      final.textContent = inr(String(Math.max(0, Math.round((Number(v) - (Number(tr.dataset.disc) || 0)) * 100) / 100)));
    } else {
      delete prices[tr.dataset.id];
      val.textContent = inr(tr.dataset.sell);
      final.textContent = tr.dataset.final;
    }
    tr.classList.toggle('changed', changed);
    summary();
  }

  function open(tr) {
    if (tr.querySelector('.exp-input')) return;
    var td = cell(tr, 'sellingPrice');
    var box = document.createElement('span');
    box.className = 'exp-box';
    box.innerHTML = '<input class="exp-input" inputmode="decimal" aria-label="New selling price"><button type="button" class="icon-btn exp-ok">Save</button><button type="button" class="icon-btn exp-cancel">Cancel</button>';
    var input = box.querySelector('input');
    input.value = prices[tr.dataset.id] || tr.dataset.sell;
    td.classList.add('exp-editing');
    td.appendChild(box);
    input.focus();
    input.select();
  }
  function shut(tr) {
    var box = tr.querySelector('.exp-box');
    if (box) box.remove();
    cell(tr, 'sellingPrice').classList.remove('exp-editing');
  }
  function save(tr) {
    var input = tr.querySelector('.exp-input');
    var v = clean(input.value);
    if (!valid(v)) {
      input.classList.add('exp-bad');
      error.textContent = 'Enter a price above 0, for example 12500.';
      input.focus();
      return false;
    }
    error.textContent = '';
    shut(tr);
    setPrice(tr, v);
    return true;
  }

  form.addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    if (e.target.closest('.exp-edit')) open(tr);
    else if (e.target.closest('.exp-ok')) { if (save(tr)) tr.querySelector('.exp-edit').focus(); }
    else if (e.target.closest('.exp-cancel')) { shut(tr); error.textContent = ''; tr.querySelector('.exp-edit').focus(); }
  });
  form.addEventListener('keydown', function (e) {
    if (!e.target.classList.contains('exp-input')) return;
    var tr = e.target.closest('tr');
    if (e.key === 'Enter') { e.preventDefault(); if (save(tr)) tr.querySelector('.exp-edit').focus(); }
    if (e.key === 'Escape') { shut(tr); error.textContent = ''; tr.querySelector('.exp-edit').focus(); }
  });
  form.addEventListener('change', function (e) { if (e.target.name === 'cols[]') columns(); });
  document.getElementById('exp-reset').addEventListener('click', function () {
    form.querySelectorAll('tr.changed').forEach(function (tr) { shut(tr); setPrice(tr, null); });
  });

  form.addEventListener('submit', function (e) {
    // a price still being typed counts too
    var open = form.querySelectorAll('.exp-input');
    for (var i = 0; i < open.length; i++) {
      if (!save(open[i].closest('tr'))) { e.preventDefault(); return; }
    }
    form.elements.prices.value = JSON.stringify(prices);
    leaving = true;                // a download doesn't leave the page, so warn again afterwards
    setTimeout(function () { leaving = false; }, 3000);
  });
  window.addEventListener('beforeunload', function (e) {
    if (!leaving && (Object.keys(prices).length || form.querySelector('.exp-input'))) { e.preventDefault(); e.returnValue = ''; }
  });

  // Start: show Edit buttons and bring back prices the server sent back
  form.querySelectorAll('.exp-edit').forEach(function (b) { b.hidden = false; });
  var kept = JSON.parse(form.dataset.prices || '{}');
  form.querySelectorAll('tr[data-id]').forEach(function (tr) { if (kept[tr.dataset.id]) setPrice(tr, kept[tr.dataset.id]); });
  columns();
})();
