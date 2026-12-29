<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_login();

$q        = trim((string) ($_GET['q'] ?? ''));
$brand    = trim((string) ($_GET['brand'] ?? ''));
$category = trim((string) ($_GET['category'] ?? ''));
$sort     = (string) ($_GET['sort'] ?? 'recent');
$page     = max(1, (int) ($_GET['page'] ?? 1));
$perPage  = 50;

try {
    $all = store()->products(isset($_GET['refresh']));
} catch (Throwable $e) {
    $all = [];
    flash('error', 'Could not load products: ' . fb_error($e));
    if (isset($_GET['export'])) redirect('export.php'); // show the error instead of downloading an empty file
}

// Filter options come from the products themselves (like the app's chips)
$brandOpts = [];
$catOpts = [];
foreach ($all as $p) {
    if ($p['brand'] !== '') $brandOpts[mb_strtolower($p['brand'])] = $p['brand'];
    if ($p['category'] !== '') $catOpts[Store::categoryKey($p['category'])] = Store::canonCategory($p['category']);
}
uasort($brandOpts, 'strcasecmp');
uasort($catOpts, 'strcasecmp');

// Search: name, model or brand (same as the app) + description/category
$needle = mb_strtolower($q);
$rows = array_filter($all, function ($p) use ($needle, $brand, $category) {
    if ($brand !== '' && mb_strtolower($p['brand']) !== mb_strtolower($brand)) return false;
    if ($category !== '' && Store::categoryKey($p['category']) !== Store::categoryKey($category)) return false;
    if ($needle === '') return true;
    foreach (['name', 'modelNumber', 'brand', 'category', 'description'] as $f) {
        if (str_contains(mb_strtolower($p[$f]), $needle)) return true;
    }
    return false;
});

$price = fn($p) => Store::numeric($p['finalPrice'] ?: $p['sellingPrice']);
switch ($sort) {
    case 'name':       uasort($rows, fn($a, $b) => strcasecmp($a['name'], $b['name'])); break;
    case 'price_asc':  uasort($rows, fn($a, $b) => $price($a) <=> $price($b)); break;
    case 'price_desc': uasort($rows, fn($a, $b) => $price($b) <=> $price($a)); break;
    case 'model':      uasort($rows, fn($a, $b) => strcasecmp($a['modelNumber'], $b['modelNumber'])); break;
    default:           $sort = 'recent'; // already newest first
}

// CSV export of the current (filtered) list
if (isset($_GET['export'])) {
    $basicOnly = ($_GET['export'] === 'basic');
    $suffix = $basicOnly ? '_basic_' : '_';
    $fname = 'products' . $suffix . preg_replace('/[^A-Za-z0-9_-]/', '_', $user['storeName'])
        . ($category !== '' ? '_' . trim(preg_replace('/[^A-Za-z0-9]+/', '_', $category), '_') : '') . '_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    if ($basicOnly) {
        $cols = ['name', 'brand', 'category', 'modelNumber'];
    } else {
        $cols = is_admin()
            ? ['modelNumber', 'name', 'brand', 'category', 'description', 'purchaseDate', 'purchasePrice', 'sellingPrice', 'discount', 'finalPrice', 'warrantyPeriod', 'remarks']
            : ['modelNumber', 'name', 'brand', 'category', 'description', 'sellingPrice', 'discount', 'finalPrice', 'warrantyPeriod'];
    }

    fputcsv($out, $cols, ',', '"', '');
    foreach ($rows as $p) {
        $line = [];
        foreach ($cols as $c) $line[] = $c === 'finalPrice' ? ProductImport::cleanPrice($p[$c]) : $p[$c];
        fputcsv($out, $line, ',', '"', '');
    }
    fclose($out);
    exit;
}

$count = count($rows);
$pages = max(1, (int) ceil($count / $perPage));
$page = min($page, $pages);
$pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage, true);

function qs(array $over = []): string
{
    $params = array_merge(array_intersect_key($_GET, array_flip(['q', 'brand', 'category', 'sort'])), $over);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return $params ? '?' . http_build_query($params) : '?';
}

page_header('Products', 'products');
?>
<section class="card">
  <div class="row-between">
    <div><h1>Products</h1><p class="muted"><?= Store::inr($count) ?> of <?= Store::inr(count($all)) ?> products</p></div>
    <div class="quick">
      <a class="btn btn-ghost btn-sm" href="<?= h(qs(['export' => 1])) ?>">Export CSV</a>
      <a class="btn btn-ghost btn-sm" href="<?= h(qs(['export' => 'basic'])) ?>">Export (Name, Brand, Category, Model)</a>
      <?php if (is_admin()): ?><a class="btn btn-primary btn-sm" href="product_edit.php">+ Add product</a><?php endif; ?>
    </div>
  </div>

  <form class="filters" method="get">
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search by name, model, or brand…" autofocus>
    <select name="brand" onchange="this.form.submit()">
      <option value="">All brands</option>
      <?php foreach ($brandOpts as $b): ?><option <?= mb_strtolower($b) === mb_strtolower($brand) ? 'selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?>
    </select>
    <select name="category" onchange="this.form.submit()">
      <option value="">All categories</option>
      <?php foreach ($catOpts as $c): ?><option <?= Store::categoryKey($c) === Store::categoryKey($category) ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
    </select>
    <select name="sort" onchange="this.form.submit()">
      <?php foreach (['recent' => 'Recently updated', 'name' => 'Name A–Z', 'model' => 'Model A–Z', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low'] as $k => $label): ?>
        <option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $label ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-primary" type="submit">Search</button>
    <?php if ($q !== '' || $brand !== '' || $category !== ''): ?><a class="btn btn-ghost" href="products.php">Clear</a><?php endif; ?>
  </form>

  <?php if (!$pageRows): ?>
    <p class="empty">No products found<?= $q !== '' ? ' for “' . h($q) . '”' : '' ?>.</p>
  <?php else: ?>
  <form method="post" action="product_delete.php" id="bulk-form">
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= h('products.php' . qs(['page' => $page])) ?>">
    <?php if (is_admin()): ?>
    <div class="bulkbar" id="bulkbar" hidden>
      <span id="bulk-count">0 selected</span>
      <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete the selected products? This cannot be undone.">Delete selected</button>
    </div>
    <?php endif; ?>
    <div class="tbl-wrap">
    <table class="tbl tbl-products">
      <thead><tr>
        <?php if (is_admin()): ?><th class="w1"><input type="checkbox" id="sel-all" title="Select all on this page"></th><?php endif; ?>
        <th>Product</th><th>Brand</th><th>Category</th>
        <?php if (is_admin()): ?><th class="num">Purchase</th><?php endif; ?>
        <th class="num">Selling</th><th class="num">Final</th><th class="w1"></th>
      </tr></thead>
      <tbody>
      <?php foreach ($pageRows as $p): ?>
        <tr>
          <?php if (is_admin()): ?><td><input type="checkbox" name="ids[]" value="<?= h($p['id']) ?>" class="sel"></td><?php endif; ?>
          <td data-label="Product"><a class="pname" href="product.php?id=<?= urlencode($p['id']) ?>"><?= h($p['name']) ?></a><small class="muted block"><?= h($p['modelNumber']) ?></small></td>
          <td data-label="Brand"><?= h($p['brand']) ?></td>
          <td data-label="Category"><?= h(Store::canonCategory($p['category'])) ?></td>
          <?php if (is_admin()): ?><td class="num" data-label="Purchase"><?= h(Store::money($p['purchasePrice'])) ?></td><?php endif; ?>
          <td class="num" data-label="Selling"><?= h(Store::money($p['sellingPrice'])) ?></td>
          <td class="num" data-label="Final"><strong><?= h(Store::money($p['finalPrice'] ?: $p['sellingPrice'])) ?></strong></td>
          <td class="actions-cell">
            <a class="icon-btn" href="product.php?id=<?= urlencode($p['id']) ?>#qr" title="QR label">QR</a>
            <?php if (is_admin()): ?><a class="icon-btn" href="product_edit.php?id=<?= urlencode($p['id']) ?>" title="Edit">Edit</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </form>

  <?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?><a href="<?= h(qs(['page' => $page - 1])) ?>">← Prev</a><?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= h(qs(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
  </nav>
  <?php endif; ?>
  <?php endif; ?>
  <p class="muted small">List refreshes automatically every minute. <a href="<?= h(qs(['refresh' => 1])) ?>">Refresh now</a></p>
</section>
<?php
page_footer();