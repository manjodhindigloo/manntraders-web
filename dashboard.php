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
    if ($p['category'] !== '') $categories[mb_strtolower($p['category'])] = ($categories[mb_strtolower($p['category'])] ?? ['name' => $p['category'], 'n' => 0]);
    if ($p['category'] !== '') $categories[mb_strtolower($p['category'])]['n']++;
    if ($p['added'] !== 'auto') $manual++;
    $stockValue += Store::numeric($p['purchasePrice']);
    if ($p['createdAt'] !== '' && strtotime($p['createdAt']) >= $monthStart) $thisMonth++;
}
usort($brands, fn($a, $b) => $b['n'] <=> $a['n']);
usort($categories, fn($a, $b) => $b['n'] <=> $a['n']);
$recent = array_slice($products, 0, 8, true);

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
