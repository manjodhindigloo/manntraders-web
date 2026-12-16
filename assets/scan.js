// Camera QR scanning with html5-qrcode; on success opens the product.
(function () {
  var btn = document.getElementById('start-scan');
  var status = document.getElementById('scan-status');
  if (!btn) return;
  if (typeof Html5Qrcode === 'undefined') {
    status.textContent = 'Scanner could not load. You can still type the code below.';
    btn.disabled = true;
    return;
  }
  var scanner = new Html5Qrcode('reader');
  var done = false;
  btn.addEventListener('click', function () {
    btn.disabled = true;
    status.textContent = 'Starting camera…';
    scanner.start(
      { facingMode: 'environment' },
      { fps: 10, qrbox: { width: 240, height: 240 } },
      function (text) {
        if (done) return;
        done = true;
        status.textContent = 'Found: ' + text + ' — opening…';
        scanner.stop().finally(function () {
          window.location = 'scan.php?code=' + encodeURIComponent(text);
        });
      },
      function () { /* keep scanning */ }
    ).then(function () {
      status.textContent = 'Scanning… hold the QR inside the box.';
    }).catch(function (err) {
      btn.disabled = false;
      status.textContent = 'Could not open the camera: ' + err + '. Allow camera access, and make sure the site uses https.';
    });
  });
})();
