<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_login();

$id = (string) ($_GET['id'] ?? '');
try {
    $p = store()->product($id);
} catch (Throwable $e) {
    flash('error', 'Could not load product: ' . fb_error($e));
    redirect('products.php');
}
if (!$p) {
    flash('error', 'Product not found. It may have been deleted.');
    redirect('products.php');
}

// Same QR content as the app: "<storeId>_<docId>"
$qrData = $user['storeId'] . '_' . $p['id'];
$subtitle = 'Model: ' . $p['modelNumber'] . '  •  ' . $p['brand'];

$fmtDate = function (string $iso): string {
    if ($iso === '') return '–';
    $t = strtotime($iso);
    return $t ? date('d M Y, h:i A', $t) : $iso;
};

page_header($p['name'], 'products');
?>
<a class="back" href="products.php">← Products</a>
<div class="grid-2 detail">
  <section class="card">
    <div class="row-between">
      <div>
        <span class="tag"><?= h($p['category']) ?></span>
        <h1 class="mt-s"><?= h($p['name']) ?></h1>
        <p class="muted"><?= h($p['brand']) ?> · Model <strong><?= h($p['modelNumber']) ?></strong></p>
      </div>
      <?php if (is_admin()): ?>
      <div class="quick">
        <a class="btn btn-primary btn-sm" href="product_edit.php?id=<?= urlencode($p['id']) ?>">Edit</a>
        <form method="post" action="product_delete.php">
          <?= csrf_field() ?><input type="hidden" name="ids[]" value="<?= h($p['id']) ?>"><input type="hidden" name="back" value="products.php">
          <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete “<?= h($p['name']) ?>”? This cannot be undone.">Delete</button>
        </form>
      </div>
      <?php endif; ?>
    </div>

    <div class="pricebox">
      <div><span>Final price</span><b><?= h(Store::money($p['finalPrice'] ?: $p['sellingPrice'])) ?></b></div>
      <div><span>Selling price</span><b><?= h(Store::money($p['sellingPrice'])) ?></b></div>
      <div><span>Discount</span><b><?= h(Store::money($p['discount'] ?: '0')) ?></b></div>
      <?php if (is_admin()): ?>
      <div><span>Purchase price</span><b><?= h(Store::money($p['purchasePrice'])) ?></b></div>
      <?php
        $buy = Store::numeric($p['purchasePrice']); $sell = Store::numeric($p['finalPrice'] ?: $p['sellingPrice']);
        if ($buy > 0 && $sell > 0): ?>
      <div><span>Margin</span><b><?= h('₹' . Store::inr($sell - $buy)) ?> <small>(<?= round(($sell - $buy) / $buy * 100, 1) ?>%)</small></b></div>
      <?php endif; endif; ?>
    </div>

    <dl class="facts">
      <dt>Description</dt><dd><?= $p['description'] !== '' ? nl2br(h($p['description'])) : '–' ?></dd>
      <dt>Warranty</dt><dd><?= h($p['warrantyPeriod'] ?: '–') ?></dd>
      <?php if (is_admin()): ?><dt>Purchase date</dt><dd><?= h($p['purchaseDate'] ?: '–') ?></dd><?php endif; ?>
      <dt>Remarks</dt><dd><?= h($p['remarks'] ?: '–') ?></dd>
      <dt>Added</dt><dd><?= $p['added'] === 'auto' ? 'Bulk import' : 'Manually' ?> · <?= h($fmtDate($p['createdAt'])) ?></dd>
      <dt>Last updated</dt><dd><?= h($fmtDate($p['updatedAt'])) ?></dd>
    </dl>
  </section>

  <section class="card" id="qr">
    <h2>QR code label</h2>
    <p class="muted small">Same QR as the app — scanning it in the app or on the Scan page opens this product.</p>
    <div class="label" id="label">
      <div class="label-qr" id="qrcode" data-qr="<?= h($qrData) ?>"></div>
      <div class="label-name"><?= h($p['name']) ?></div>
      <div class="label-sub"><?= h($subtitle) ?></div>
      <div class="label-price" id="label-price"><?= h(Store::money($p['finalPrice'] ?: $p['sellingPrice'])) ?></div>
      <div class="label-id">ID: <?= h($qrData) ?></div>
    </div>
    <label class="check"><input type="checkbox" id="show-price" checked> Show price on label</label>
    <div class="actions">
      <button class="btn btn-primary" type="button" onclick="window.print()">Print label</button>
      <button class="btn btn-ghost" type="button" id="dl-qr" data-file="QR_<?= h(preg_replace('/[^A-Za-z0-9_-]/', '_', $p['modelNumber'])) ?>.png">Download PNG</button>
    </div>
  </section>
</div>
<?php
page_footer('<script src="assets/vendor/qrcode.min.js"></script><script src="assets/label.js?v=2"></script>');
