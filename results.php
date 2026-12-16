<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();

$r = $_SESSION['result'] ?? null;
if (!$r) {
    redirect('upload.php');
}
$conflicts = $r['conflicts'];

page_header('Upload result', 'upload');
?>
<section class="card">
  <h1>Upload finished</h1>
  <p class="muted">File <strong><?= h($r['file']) ?></strong> → store <strong><?= h($user['storeName']) ?></strong></p>

  <div class="stats">
    <div class="stat stat-ok"><b><?= (int) $r['added'] ?></b><span>new products added</span></div>
    <div class="stat stat-warn"><b><?= count($conflicts) ?></b><span>already in store<?= $r['updated'] ? ' (' . (int) $r['updated'] . ' updated)' : '' ?></span></div>
    <?php if ($r['errorsInFile']): ?>
      <div class="stat stat-bad"><b><?= (int) $r['errorsInFile'] ?></b><span>rows skipped (errors)</span></div>
    <?php endif; ?>
  </div>

  <?php if ($r['error']): ?>
    <div class="alert alert-error">
      Stopped early: <?= h($r['error']) ?> — <?= (int) $r['notAdded'] ?> new product(s) were not saved.
      Upload the same file again to retry (already-saved products will simply show as existing).
    </div>
  <?php endif; ?>
</section>

<?php if ($conflicts && !$r['updated']): ?>
<section class="card">
  <h2><?= count($conflicts) ?> product<?= count($conflicts) === 1 ? '' : 's' ?> already exist</h2>
  <p class="muted">These model numbers are already in your store, so they were skipped. Tick the ones you want to update with the values from your file.</p>

  <form method="post" action="update.php" data-busy="Updating… please keep this page open">
    <?= csrf_field() ?>
    <div class="row-between">
      <label class="check"><input type="checkbox" id="check-all" checked> Select all</label>
      <label class="check"><input type="checkbox" id="check-changed"> Only rows where price changed</label>
    </div>
    <div class="tbl-wrap">
    <table class="tbl"><thead><tr>
      <th></th><th>Model</th><th>Name</th>
      <th class="num">Selling (now → file)</th><th class="num">Purchase (now → file)</th>
    </tr></thead><tbody>
    <?php foreach ($conflicts as $i => $c):
        $p = $c['product']; $o = $c['old'];
        $changed = ProductImport::cleanPrice($o['sellingPrice']) !== $p['sellingPrice']
                || ProductImport::cleanPrice($o['purchasePrice']) !== $p['purchasePrice'];
    ?>
      <tr class="<?= $changed ? 'changed' : '' ?>">
        <td><input type="checkbox" name="pick[]" value="<?= (int) $i ?>" class="pick" data-changed="<?= $changed ? 1 : 0 ?>" checked></td>
        <td><?= h($p['modelNumber']) ?></td>
        <td><?= h($p['name']) ?></td>
        <td class="num"><?= h($o['sellingPrice'] ?: '–') ?> → <strong><?= h($p['sellingPrice']) ?></strong></td>
        <td class="num"><?= h($o['purchasePrice'] ?: '–') ?> → <strong><?= h($p['purchasePrice'] ?: '–') ?></strong></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
    </div>
    <div class="actions">
      <button class="btn btn-primary btn-lg" type="submit">Update selected</button>
      <a class="btn btn-ghost" href="done.php">Skip — keep existing</a>
    </div>
  </form>
</section>
<?php else: ?>
<section class="card actions">
  <a class="btn btn-primary" href="done.php">Upload another file</a>
  <a class="btn btn-ghost" href="products.php">View products</a>
</section>
<?php endif;
page_footer();
