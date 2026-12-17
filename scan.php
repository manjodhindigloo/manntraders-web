<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_login();
if (!scan_enabled()) {
    redirect('dashboard.php');   // Scan QR is switched off ('show_scan' in config.php)
}

// Lookup (from camera result or typed code)
$code = trim((string) ($_GET['code'] ?? ''));
if ($code !== '') {
    try {
        $p = store()->findByQr($code);
    } catch (Throwable $e) {
        $p = null;
        flash('error', 'Lookup failed: ' . fb_error($e));
    }
    if ($p) {
        redirect('product.php?id=' . urlencode($p['id']));
    }
    if (str_contains($code, '_') && !str_starts_with($code, $user['storeId'] . '_')) {
        flash('error', 'This QR code belongs to a different store.');
    } elseif (str_starts_with($code, $user['storeId'] . '_')) {
        flash('error', 'No product found for this QR code. It may have been deleted.');
    } else {
        flash('error', 'No product found for “' . $code . '”.');
    }
    redirect('scan.php');
}

page_header('Scan QR', 'scan');
?>
<section class="card narrow-lg">
  <h1>Scan product QR</h1>
  <p class="muted">Point your camera at a product label. Works on phones and laptops with a camera (the site must be opened over https).</p>
  <div id="reader" class="reader"></div>
  <p id="scan-status" class="muted small"></p>
  <button class="btn btn-primary" type="button" id="start-scan">Start camera</button>

  <h2 class="mt">Or type it</h2>
  <form method="get" class="addline">
    <input name="code" placeholder="Model number" required>
    <button class="btn btn-ghost" type="submit">Find</button>
  </form>
</section>
<?php
page_footer('<script src="assets/vendor/html5-qrcode.min.js"></script><script src="assets/scan.js?v=2"></script>');
