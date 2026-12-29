<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/ProductExport.php';
require __DIR__ . '/src/PdfTableWriter.php';
require __DIR__ . '/src/XlsxWriter.php';
$user = require_admin();

// Prices typed on this page go into the file only: nothing here writes to Firebase.
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) require_post_csrf();
$category = (string) (($isPost ? $_POST['category'] ?? '' : $_GET['category'] ?? ''));

try {
    $products = store()->products();
} catch (Throwable $e) {
    $products = [];
    flash('error', 'Could not load products: ' . fb_error($e));
}
$cats = ProductExport::categories($products);
if ($category !== '' && $category !== ProductExport::ALL && !isset($cats[$category])) {
    if ($products) flash('error', 'That category has no products any more. Please choose another one.');
    $category = '';
}
$catName = $category === ProductExport::ALL ? 'All products' : ($cats[$category]['name'] ?? '');
$rows = $category !== '' ? ProductExport::rows($products, $category) : [];
$sig = ProductExport::signature($rows);

$cols = array_keys(array_filter(ProductExport::COLUMNS, fn($c) => $c[2]));
$prices = [];

if ($isPost && $rows) {
    $cols = array_values(array_intersect(array_keys(ProductExport::COLUMNS), array_map('strval', (array) ($_POST['cols'] ?? []))));
    $parsed = ProductExport::parsePrices((string) ($_POST['prices'] ?? ''));
    $prices = array_intersect_key($parsed ?? [], array_column($rows, 'id', 'id'));
    if (!$cols) {
        flash('error', 'Tick at least one column to export.');
    } elseif ($parsed === null) {
        flash('error', 'One of the changed prices isn’t a valid number, so no file was made. Please enter your price changes again.');
    } elseif (!hash_equals($sig, (string) ($_POST['sig'] ?? ''))) {
        flash('error', 'Some products changed since you opened this list, so no file was made. This is the latest list, with your price changes kept — check it and export again.');
    } else {
        try {
            @set_time_limit(300);
            $out = ProductExport::withPrices($rows, $prices);
            $pdf = ($_POST['format'] ?? '') === 'pdf';
            $n = count($out);
            $body = $pdf
                ? ProductExport::pdf($user['storeName'] . ' – ' . $catName, date('d M Y') . '  ·  ' . Store::inr($n) . ' product' . ($n === 1 ? '' : 's'), $out, $cols)
                : ProductExport::xlsx($catName, $out, $cols);
            $fname = 'products_' . trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $catName), '_') . '_' . date('Y-m-d') . ($pdf ? '.pdf' : '.xlsx');
            header('Content-Type: ' . ($pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            header('Content-Length: ' . strlen($body));
            echo $body;
            exit;
        } catch (Throwable $e) {
            flash('error', 'Could not create the file: ' . $e->getMessage());
        }
    }
}

page_header('Export file', 'export');
?>
<section class="card">
  <h1>Export file as .pdf or .xlsx</h1>
  <p class="muted">Choose a category, check the list, then download it.</p>
  <form method="get" class="exp-pick">
    <label>Category
      <select name="category" required>
        <option value="">Select category</option>
        <option value="<?= ProductExport::ALL ?>" <?= $category === ProductExport::ALL ? 'selected' : '' ?>>All (<?= count($products) ?>)</option>
        <?php foreach ($cats as $k => $c): ?><option value="<?= h($k) ?>" <?= (string) $k === $category ? 'selected' : '' ?>><?= h($c['name']) ?> (<?= $c['n'] ?>)</option><?php endforeach; ?>
      </select>
    </label>
    <button class="btn btn-primary" type="submit">Show products</button>
  </form>
</section>

<?php if ($category !== '' && !$rows): ?>
<section class="card"><p class="empty">There are no products to export.</p></section>
<?php elseif ($rows): ?>
<section class="card">
  <h2><?= h($catName) ?> <span class="muted">(<?= Store::inr(count($rows)) ?>)</span></h2>
  <p class="muted small">Untick a column to leave it out of the file. Purchase date, purchase price and remarks start unticked because they’re private to your store.</p>
  <form method="post" action="export.php" id="export-form" data-prices="<?= h(json_encode((object) $prices)) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="category" value="<?= h($category) ?>">
    <input type="hidden" name="sig" value="<?= h($sig) ?>">
    <input type="hidden" name="prices" value="">
    <fieldset class="exp-bulk" id="exp-bulk" hidden>
      <legend>Change all selling prices <span class="muted small">(optional)</span></legend>
      <label class="check"><input type="radio" name="bulk" value="percent"> <span>Percentage <small class="muted block">Purchase price + %</small></span></label>
      <label class="check"><input type="radio" name="bulk" value="margin"> <span>Margin <small class="muted block">Purchase price + ₹ amount</small></span></label>
      <label class="exp-amount" data-for="percent" hidden>Enter percentage <span><input id="exp-percent" value="20" inputmode="decimal" autocomplete="off"> %</span></label>
      <label class="exp-amount" data-for="margin" hidden>Enter margin <span>₹ <input id="exp-margin" placeholder="e.g. 500" inputmode="decimal" autocomplete="off"></span></label>
      <button class="btn btn-primary btn-sm" type="button" id="exp-apply" hidden>Update prices</button>
      <span class="exp-note" id="exp-note" role="status"></span>
    </fieldset>
    <div class="alert alert-info fix-box" id="exp-changed" hidden>
      <span><strong id="exp-count"></strong> for this file only. Prices in your store stay the same.</span>
      <button class="btn btn-ghost btn-sm" type="button" id="exp-reset">Undo all</button>
    </div>
    <div class="tbl-wrap exp-list"><table class="tbl">
      <thead><tr>
        <?php foreach (ProductExport::COLUMNS as $f => [$label, $isPrice]): ?>
          <th data-col="<?= $f ?>" class="<?= $isPrice ? 'num' : '' ?>"><label class="check"><input type="checkbox" name="cols[]" value="<?= $f ?>" <?= in_array($f, $cols, true) ? 'checked' : '' ?>> <?= h($label) ?></label></th>
        <?php endforeach; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr data-id="<?= h($r['id']) ?>" data-buy="<?= h($r['purchasePrice']) ?>" data-sell="<?= h($r['sellingPrice']) ?>" data-disc="<?= h($r['discount']) ?>">
          <?php foreach (ProductExport::COLUMNS as $f => [, $isPrice]): ?>
            <?php if ($f === 'sellingPrice'): ?>
          <td data-col="<?= $f ?>" class="num exp-sell"><span class="exp-val"><?= h(Store::money($r[$f])) ?></span> <button type="button" class="icon-btn exp-edit" aria-label="Edit selling price of <?= h($r['name']) ?>" hidden>Edit</button></td>
            <?php else: ?>
          <td data-col="<?= $f ?>" class="<?= $isPrice ? 'num' : 'exp-' . $f ?>"><?= h($isPrice ? Store::money($r[$f]) : $r[$f]) ?></td>
            <?php endif; ?>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <span class="field-err" id="exp-error" role="alert"></span>
    <div class="actions">
      <button class="btn btn-primary btn-lg" type="submit" name="format" value="pdf">Export .pdf</button>
      <button class="btn btn-primary btn-lg" type="submit" name="format" value="xlsx">Export .xlsx</button>
    </div>
  </form>
</section>
<?php endif; ?>
<?php
page_footer('<script src="assets/export.js?v=3"></script>');
