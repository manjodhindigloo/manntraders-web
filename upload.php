<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();

$maxMb = (int) cfg('max_upload_mb');

// ---- Handle actions -------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();

    if (($_POST['action'] ?? '') === 'clear') {
        unset($_SESSION['import'], $_SESSION['result']);
        redirect('upload.php');
    }

    $f = $_FILES['file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        flash('error', 'Please choose a file to upload.');
        redirect('upload.php');
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > $maxMb * 1024 * 1024) {
        flash('error', "The file is too large. Maximum size is {$maxMb} MB.");
        redirect('upload.php');
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        flash('error', 'Upload failed. Please try again.');
        redirect('upload.php');
    }

    $originalName = basename((string) $f['name']);
    try {
        $sheet = SheetReader::read($f['tmp_name'], $originalName);
        $parsed = ProductImport::parse($sheet['rows'], (int) cfg('max_rows'));
    } catch (Throwable $e) {
        flash('error', $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Could not read this file. Make sure it is a valid .xlsx or .csv.');
        redirect('upload.php');
    } finally {
        @unlink($f['tmp_name']);
    }

    unset($_SESSION['result']);
    $_SESSION['import'] = [
        'file'  => $originalName,
        'sheet' => $sheet['sheet'],
    ] + $parsed;
    redirect('upload.php');
}

// ---- Render ---------------------------------------------------------------
$imp = $_SESSION['import'] ?? null;
page_header('Bulk upload', 'upload');
?>

<?php if (!$imp): ?>
<section class="card">
  <h1>Bulk upload products</h1>
  <p class="muted">Products are added to <strong><?= h($user['storeName']) ?></strong>. Existing model numbers are never overwritten without your confirmation.</p>

  <form method="post" enctype="multipart/form-data" class="dropzone" id="dropzone">
    <?= csrf_field() ?>
    <input type="file" name="file" id="file" accept=".xlsx,.xls,.csv" required>
    <label for="file" class="drop-label">
      <span class="drop-icon">⬆</span>
      <span><strong>Choose an .xlsx, .xls or .csv file</strong> or drag it here</span>
      <span class="muted small" id="file-name">Max <?= $maxMb ?> MB · up to <?= (int) cfg('max_rows') ?> rows</span>
    </label>
    <button class="btn btn-primary" type="submit">Check file</button>
  </form>
</section>

<section class="card">
  <h2>File format</h2>
  <p>Row 1 must contain these column names (any order). If the workbook has a sheet called <code>Products</code> it is used; otherwise the first sheet.</p>
  <div class="cols">
    <?php foreach (ProductImport::TEMPLATE_HEADERS as $hdr): ?>
      <span class="chip <?= in_array($hdr, ProductImport::REQUIRED, true) ? 'chip-req' : '' ?>"><?= h($hdr) ?></span>
    <?php endforeach; ?>
  </div>
  <p class="muted small"><span class="chip chip-req">blue</span> = required. Optional: <code>finalPrice</code> (otherwise sellingPrice − discount).</p>
  <a class="btn btn-ghost" href="template.php">Download template (.csv)</a>
</section>

<?php else:
    $products = $imp['products'];
    $errors = $imp['errors'];
    $dups = $imp['duplicates'];
    $missing = $imp['missingHeaders'];
?>
<section class="card">
  <div class="row-between">
    <div>
      <h1>Check before uploading</h1>
      <p class="muted">File <strong><?= h($imp['file']) ?></strong> · sheet <strong><?= h($imp['sheet']) ?></strong> → store <strong><?= h($user['storeName']) ?></strong></p>
    </div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="clear">
      <button class="btn btn-ghost" type="submit">Choose another file</button></form>
  </div>

  <?php if ($missing): ?>
    <div class="alert alert-error">
      Missing required column(s): <strong><?= h(implode(', ', $missing)) ?></strong>.
      Row 1 must contain the column names. <a href="template.php">Download the template</a>.
    </div>
  <?php else: ?>
    <div class="stats">
      <div class="stat stat-ok"><b><?= count($products) ?></b><span>ready to upload</span></div>
      <div class="stat stat-bad"><b><?= count($errors) ?></b><span>rows with errors</span></div>
      <div class="stat stat-warn"><b><?= count($dups) ?></b><span>duplicates in file</span></div>
    </div>

    <?php if ($errors): ?>
      <details class="block" open>
        <summary>Rows with errors (these will be skipped — fix them in the file and upload again)</summary>
        <table class="tbl"><thead><tr><th>Row</th><th>Model</th><th>Problem</th></tr></thead><tbody>
        <?php foreach (array_slice($errors, 0, 300) as $e): ?>
          <tr><td><?= $e['row'] ?: '–' ?></td><td><?= h($e['model'] ?? '') ?></td><td><?= h($e['msg']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php if (count($errors) > 300): ?><p class="muted small">…and <?= count($errors) - 300 ?> more.</p><?php endif; ?>
      </details>
    <?php endif; ?>

    <?php if ($dups): ?>
      <details class="block">
        <summary>Duplicate model numbers in this file (only the first row is used)</summary>
        <table class="tbl"><thead><tr><th>Row</th><th>Model</th><th>First seen in row</th></tr></thead><tbody>
        <?php foreach (array_slice($dups, 0, 300) as $d): ?>
          <tr><td><?= (int) $d['row'] ?></td><td><?= h($d['model']) ?></td><td><?= (int) $d['firstRow'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </details>
    <?php endif; ?>

    <?php if ($products): ?>
      <h2>Products to upload</h2>
      <div class="tbl-wrap">
      <table class="tbl"><thead><tr>
        <th>Row</th><th>Model</th><th>Name</th><th>Brand</th><th>Category</th>
        <th class="num">Purchase</th><th class="num">Selling</th><th class="num">Discount</th><th class="num">Final</th>
      </tr></thead><tbody>
      <?php foreach (array_slice($products, 0, 500) as $p): ?>
        <tr>
          <td><?= (int) $p['row'] ?></td><td><?= h($p['modelNumber']) ?></td><td><?= h($p['name']) ?></td>
          <td><?= h($p['brand']) ?></td><td><?= h($p['category']) ?></td>
          <td class="num"><?= h($p['purchasePrice']) ?></td><td class="num"><?= h($p['sellingPrice']) ?></td>
          <td class="num"><?= h($p['discount']) ?></td><td class="num"><?= h($p['finalPrice']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
      </div>
      <?php if (count($products) > 500): ?><p class="muted small">Showing first 500 of <?= count($products) ?>.</p><?php endif; ?>

      <form method="post" action="import.php" class="actions" data-busy="Uploading… please keep this page open">
        <?= csrf_field() ?>
        <button class="btn btn-primary btn-lg" type="submit">Upload <?= count($products) ?> product<?= count($products) === 1 ? '' : 's' ?></button>
        <span class="muted small">Products that already exist in your store are skipped — you can choose to update them on the next screen.</span>
      </form>
    <?php else: ?>
      <div class="alert alert-error">No valid product rows found. Fix the errors above and upload again.</div>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif;
page_footer();
