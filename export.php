<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_login();

// This page only collects the choices; products.php?export=… creates the file.
$total = 0;
$cats = [];
try {
    $products = store()->products();
    $total = count($products);
    foreach ($products as $p) {
        if ($p['category'] === '') continue;
        $k = Store::categoryKey($p['category']);
        $cats[$k] = $cats[$k] ?? ['name' => Store::canonCategory($p['category']), 'n' => 0];
        $cats[$k]['n']++;
    }
    uasort($cats, fn($a, $b) => strcasecmp($a['name'], $b['name']));
} catch (Throwable $e) {
    flash('error', 'Could not load products: ' . fb_error($e));
}

page_header('Export file', 'export');
?>
<section class="card form-card">
  <h1>Export file</h1>
  <p class="muted">Download your products as a CSV file, which opens in Excel or Google Sheets.</p>
  <?php if (!$total): ?>
    <p class="empty">There are no products to export.</p>
  <?php else: ?>
  <form method="get" action="products.php">
    <label class="narrow-field">Category
      <select name="category">
        <option value="">All (<?= Store::inr($total) ?>)</option>
        <?php foreach ($cats as $c): ?><option value="<?= h($c['name']) ?>"><?= h($c['name']) ?> (<?= Store::inr($c['n']) ?>)</option><?php endforeach; ?>
      </select>
    </label>
    <label class="narrow-field">Details to include
      <select name="export">
        <option value="1"><?= is_admin() ? 'All details, including purchase prices' : 'All details' ?></option>
        <option value="basic">Name, brand, category and model only</option>
      </select>
    </label>
    <div class="actions">
      <button class="btn btn-primary" type="submit">Export file</button>
    </div>
  </form>
  <?php endif; ?>
</section>
<?php
page_footer();
