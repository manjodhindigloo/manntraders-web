// Renders the product QR label and lets the user download it as a PNG.
(function () {
  var box = document.getElementById('qrcode');
  if (!box || typeof QRCode === 'undefined') {
    if (box) box.textContent = "QR library could not load.";;
    return;
  }
  new QRCode(box, { text: box.dataset.qr, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });

  var priceToggle = document.getElementById('show-price');
  var priceEl = document.getElementById('label-price');
  if (priceToggle) priceToggle.addEventListener('change', function () {
    priceEl.style.display = priceToggle.checked ? '' : 'none';
  });

  // Draw the label onto a canvas so it downloads as one image
  var btn = document.getElementById('dl-qr');
  if (btn) btn.addEventListener('click', function () {
    var qrCanvas = box.querySelector('canvas');
    var qrImg = box.querySelector('img');
    var src = qrCanvas || qrImg;
    if (!src) return;
    var scale = 3, W = 320, pad = 20;
    var label = document.getElementById('label');
    var lines = [
      { t: label.querySelector('.label-name').textContent, f: 'bold 17px system-ui, sans-serif', c: '#0f172a' },
      { t: label.querySelector('.label-sub').textContent, f: '13px system-ui, sans-serif', c: '#475569' }
    ];
    if (!priceToggle || priceToggle.checked) lines.push({ t: priceEl.textContent, f: 'bold 18px system-ui, sans-serif', c: '#1d4ed8' });
    lines.push({ t: label.querySelector('.label-id').textContent, f: '10px ui-monospace, monospace', c: '#94a3b8' });

    var c = document.createElement('canvas');
    var ctx = c.getContext('2d');
    var H = pad + 220 + 16 + lines.length * 26 + pad;
    c.width = W * scale; c.height = H * scale;
    ctx.scale(scale, scale);
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
    ctx.imageSmoothingEnabled = false;
    ctx.drawImage(src, (W - 220) / 2, pad, 220, 220);
    var y = pad + 220 + 30;
    ctx.textAlign = 'center';
    lines.forEach(function (l) {
      ctx.font = l.f; ctx.fillStyle = l.c;
      var t = l.t;
      while (ctx.measureText(t).width > W - 2 * pad && t.length > 3) t = t.slice(0, -2);
      if (t !== l.t) t = t.slice(0, -1) + '…';
      ctx.fillText(t, W / 2, y);
      y += 26;
    });
    var a = document.createElement('a');
    a.download = btn.dataset.file;
    a.href = c.toDataURL('image/png');
    a.click();
  });
})();
