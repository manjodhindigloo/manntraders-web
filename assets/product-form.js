// Live price calculation for the add/edit product form (same maths as the app).
(function () {
  var form = document.getElementById('product-form');
  if (!form) return;
  var $ = function (id) { return document.getElementById(id); };
  var num = function (v) { var n = parseFloat(String(v).replace(/,/g, '')); return isNaN(n) ? 0 : n; };
  var inr = function (n) { return '₹' + Math.round(n).toLocaleString('en-IN'); };

  function mode() { return form.querySelector('input[name=mode]:checked').value; }

  function recalc(fromMode) {
    var purchase = num($('purchasePrice').value);
    var selling;
    if (mode() === 'markup') {
      selling = purchase + purchase * num($('markup').value) / 100;
      $('sellingPrice').value = selling > 0 ? Math.round(selling) : '';
    } else {
      selling = num($('sellingPrice').value);
    }
    var final = Math.max(0, Math.round(selling) - num($('discount').value));
    $('final-price').textContent = inr(final);
    $('final-margin').textContent = purchase > 0 && final > 0
      ? 'Margin ' + inr(final - purchase) + ' (' + ((final - purchase) / purchase * 100).toFixed(1) + '%)'
      : '';
  }

  function applyMode() {
    var m = mode() === 'markup';
    form.querySelectorAll('.mode-markup').forEach(function (el) { el.style.display = m ? '' : 'none'; });
    $('sellingPrice').readOnly = m;
    if (m) {
      // derive % from existing prices, like the app does when switching
      var p = num($('purchasePrice').value), s = num($('sellingPrice').value);
      if (p > 0 && s >= p && !$('markup').value) $('markup').value = ((s - p) / p * 100).toFixed(1);
    }
    recalc();
  }

  ['purchasePrice', 'markup', 'sellingPrice', 'discount'].forEach(function (id) { $(id).addEventListener('input', recalc); });
  form.querySelectorAll('input[name=mode]').forEach(function (r) { r.addEventListener('change', applyMode); });

  // "Other…" brand/category shows a text box
  form.querySelectorAll('select[data-other]').forEach(function (sel) {
    var other = $(sel.dataset.other);
    var sync = function () { other.style.display = sel.value === '__other' ? '' : 'none'; if (sel.value === '__other') other.focus(); };
    sel.addEventListener('change', sync);
    other.style.display = sel.value === '__other' ? '' : 'none';
  });

  applyMode();
})();
