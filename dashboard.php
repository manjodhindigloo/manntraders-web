<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_login();

try {
    $products = store()->products();
} catch (Throwable $e) {
    $products = [];
    flash('error', 'Could not load products: ' . fb_error($e));
}

$total = count($products);
$brands = [];
$categories = [];
$manual = 0;
$stockValue = 0.0;
$thisMonth = 0;
$monthStart = strtotime(date('Y-m-01 00:00:00'));
foreach ($products as $p) {
    if ($p['brand'] !== '') $brands[mb_strtolower($p['brand'])] = ($brands[mb_strtolower($p['brand'])] ?? ['name' => $p['brand'], 'n' => 0]);
    if ($p['brand'] !== '') $brands[mb_strtolower($p['brand'])]['n']++;
    $ck = Store::categoryKey($p['category']);
    if ($p['category'] !== '') $categories[$ck] = ($categories[$ck] ?? ['name' => Store::canonCategory($p['category']), 'n' => 0]);
    if ($p['category'] !== '') $categories[$ck]['n']++;
    if ($p['added'] !== 'auto') $manual++;
    $stockValue += Store::numeric($p['purchasePrice']);
    if ($p['createdAt'] !== '' && strtotime($p['createdAt']) >= $monthStart) $thisMonth++;
}
usort($brands, fn($a, $b) => $b['n'] <=> $a['n']);
usort($categories, fn($a, $b) => $b['n'] <=> $a['n']);
$recent = array_slice($products, 0, 8, true);

// Purchase value by brand and category (admins only). Empty = all; an unknown name counts as all.
if (is_admin()) {
    $pvBrands = array_column($brands, 'name');
    $pvCats = array_column($categories, 'name');
    usort($pvBrands, 'strcasecmp');
    usort($pvCats, 'strcasecmp');
    $pick = function (string $param, array $names): string {
        $v = is_string($_GET[$param] ?? null) ? trim($_GET[$param]) : '';
        foreach ($names as $n) if (mb_strtolower($n) === mb_strtolower($v)) return $n;
        return '';
    };
    $pvBrand = $pick('brand', $pvBrands);
    $pvCat = $pick('category', $pvCats);
    $pvBy = $pvBrand === '' ? 'brand' : ($pvCat === '' ? 'category' : ''); // what the breakdown lists
    $pvTotal = 0.0; $pvCount = 0; $pvNoPrice = 0; $pvRows = [];
    foreach ($products as $p) {
        if ($pvBrand !== '' && mb_strtolower($p['brand']) !== mb_strtolower($pvBrand)) continue;
        if ($pvCat !== '' && Store::categoryKey($p['category']) !== Store::categoryKey($pvCat)) continue;
        $v = Store::numeric($p['purchasePrice']);
        $pvTotal += $v;
        $pvCount++;
        if ($v <= 0) $pvNoPrice++;
        if ($pvBy === '') continue;
        $name = $pvBy === 'brand' ? $p['brand'] : Store::canonCategory($p['category']);
        $k = mb_strtolower($name);
        $pvRows[$k] = $pvRows[$k] ?? ['name' => $name, 'n' => 0, 'value' => 0.0];
        $pvRows[$k]['n']++;
        $pvRows[$k]['value'] += $v;
    }
    usort($pvRows, fn($a, $b) => $b['value'] <=> $a['value'] ?: strcasecmp($a['name'], $b['name']));
    $pvUrl = fn(string $b, string $c) => 'dashboard.php?' . http_build_query(array_filter(['brand' => $b, 'category' => $c], fn($v) => $v !== '')) . '#purchase-value';
}

page_header('Dashboard', 'dashboard');
?>
<section class="hello">
  <div>
    <h1><?= h($user['storeName']) ?></h1>
    <p class="muted">Store inventory at a glance</p>
  </div>
  <div class="quick">
    <?php if (is_admin()): ?>
      <a class="btn btn-primary" href="product_edit.php">+ Add product</a>
      <a class="btn btn-ghost" href="pricelists.php">Add/Update Bulk Products</a>
    <?php endif; ?>
    <?php if (scan_enabled()): ?><a class="btn btn-ghost" href="scan.php">Scan QR</a><?php endif; ?>
  </div>
</section>

<section class="kpis">
  <a class="kpi" href="products.php"><span>Total products</span><b><?= Store::inr($total) ?></b></a>
  <a class="kpi" href="products.php"><span>Brands</span><b><?= count($brands) ?></b></a>
  <a class="kpi" href="products.php"><span>Categories</span><b><?= count($categories) ?></b></a>
  <div class="kpi"><span>Added this month</span><b><?= Store::inr($thisMonth) ?></b></div>
  <?php if (is_admin()): ?>
  <div class="kpi"><span>Total purchase value</span><b><?= '₹' . Store::inr($stockValue) ?></b></div>
  <?php endif; ?>
  <div class="kpi"><span>Added manually / bulk</span><b><?= Store::inr($manual) ?> / <?= Store::inr($total - $manual) ?></b></div>
</section>

<?php if (is_admin()): ?>
<section class="card" id="purchase-value" data-loads>
  <h2>Purchase value by brand and category</h2>
  <form class="exp-pick" method="get" action="dashboard.php#purchase-value">
    <label>Brand
      <select name="brand" onchange="this.form.submit()">
        <option value="">All</option>
        <?php foreach ($pvBrands as $b): ?><option value="<?= h($b) ?>" <?= $b === $pvBrand ? 'selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Category
      <select name="category" onchange="this.form.submit()">
        <option value="">All</option>
        <?php foreach ($pvCats as $c): ?><option value="<?= h($c) ?>" <?= $c === $pvCat ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
      </select>
    </label>
    <noscript><button class="btn btn-primary" type="submit">Show</button></noscript>
    <?php if ($pvBrand !== '' || $pvCat !== ''): ?><a class="btn btn-ghost" href="<?= h($pvUrl('', '')) ?>">Clear</a><?php endif; ?>
  </form>

  <div class="pv-total">
    <span class="muted"><?= h($pvBrand === '' ? 'All brands' : $pvBrand) ?> · <?= h($pvCat === '' ? 'All categories' : $pvCat) ?></span>
    <b>₹<?= Store::inr($pvTotal) ?></b>
    <span class="muted small"><?= Store::inr($pvCount) ?> <?= $pvCount === 1 ? 'product' : 'products' ?><?php if ($pvNoPrice): ?> · <?= Store::inr($pvNoPrice) ?> without a purchase price<?php endif; ?></span>
  </div>

  <?php if ($pvRows): ?>
  <div class="tbl-wrap pv-list">
    <table class="tbl">
      <thead><tr><th><?= $pvBy === 'brand' ? 'Brand' : 'Category' ?></th><th class="num">Products</th><th class="num">Purchase value</th></tr></thead>
      <tbody>
      <?php foreach ($pvRows as $row): ?>
        <tr>
          <td><?php if ($row['name'] === ''): ?><span class="muted">No <?= $pvBy ?></span><?php else: ?><a href="<?= h($pvBy === 'brand' ? $pvUrl($row['name'], $pvCat) : $pvUrl($pvBrand, $row['name'])) ?>"><?= h($row['name']) ?></a><?php endif; ?></td>
          <td class="num"><?= Store::inr($row['n']) ?></td>
          <td class="num">₹<?= Store::inr($row['value']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<div class="grid-2">
  <section class="card">
    <div class="row-between"><h2>Recently updated</h2><a href="products.php">View all →</a></div>
    <?php if (!$recent): ?>
      <p class="muted">No products yet.<?php if (is_admin()): ?> <a href="product_edit.php">Add your first product</a> or <a href="pricelists.php">add products in bulk from a brand price list</a>.<?php endif; ?></p>
    <?php else: ?>
      <ul class="plist">
      <?php foreach ($recent as $p): ?>
        <li><a href="product.php?id=<?= urlencode($p['id']) ?>">
          <span class="pmain"><strong><?= h($p['name']) ?></strong><small><?= h($p['modelNumber']) ?> · <?= h($p['brand']) ?></small></span>
          <span class="pprice"><?= h(Store::money($p['finalPrice'] ?: $p['sellingPrice'])) ?></span>
        </a></li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>By category</h2>
    <?php $max = $categories ? $categories[0]['n'] : 1; ?>
    <?php foreach (array_slice($categories, 0, 10) as $c): ?>
      <a class="bar" href="products.php?category=<?= urlencode($c['name']) ?>">
        <span class="bar-label"><?= h($c['name']) ?></span>
        <span class="bar-track"><span style="width: <?= max(4, round($c['n'] / $max * 100)) ?>%"></span></span>
        <span class="bar-n"><?= $c['n'] ?></span>
      </a>
    <?php endforeach; ?>
    <?php if (!$categories): ?><p class="muted">No categories yet.</p><?php endif; ?>

    <h2 class="mt">Top brands</h2>
    <div class="chips">
      <?php foreach (array_slice($brands, 0, 16) as $b): ?>
        <a class="chip-link" href="products.php?brand=<?= urlencode($b['name']) ?>"><?= h($b['name']) ?> <b><?= $b['n'] ?></b></a>
      <?php endforeach; ?>
    </div>
  </section>
</div>
<?php
page_footer();
