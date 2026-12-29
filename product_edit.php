<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();

$id = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
$isEdit = $id !== '';
$existing = null;
if ($isEdit) {
    try {
        $existing = store()->product($id);
    } catch (Throwable $e) {
        flash('error', 'Could not load product: ' . fb_error($e));
        redirect('products.php');
    }
    if (!$existing) {
        flash('error', 'Product not found.');
        redirect('products.php');
    }
}

// Brand / category options: enabled defaults + enabled custom items (like the app)
try { $brandList = store()->catalog('brands')['enabled']; } catch (Throwable $e) { $brandList = Store::FALLBACK_BRANDS; }
try { $catList = store()->catalog('categories')['enabled']; } catch (Throwable $e) { $catList = Store::FALLBACK_CATEGORIES; }

/** "05-12-2026" or "2026-12-05" -> "2026-12-05" for <input type=date>; '' if it isn't a date in one of those formats */
function to_input_date(string $v): string
{
    if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $v, $m)) $v = "$m[3]-$m[2]-$m[1]";
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : '';
}

$f = [
    'modelNumber' => $existing['modelNumber'] ?? '',
    'name' => $existing['name'] ?? '',
    'brand' => $existing['brand'] ?? '',
    'brandOther' => '',
    'category' => $existing['category'] ?? '',
    'categoryOther' => '',
    'description' => $existing['description'] ?? '',
    'purchaseDate' => to_input_date($existing['purchaseDate'] ?? ''),
    'purchasePrice' => ProductImport::cleanPrice($existing['purchasePrice'] ?? ''),
    'mode' => 'fixed',
    'markup' => '',
    'sellingPrice' => ProductImport::cleanPrice($existing['sellingPrice'] ?? ''),
    'discount' => ProductImport::cleanPrice($existing['discount'] ?? ''),
    'warrantyPeriod' => $existing['warrantyPeriod'] ?? '',
    'remarks' => $existing['remarks'] ?? '',
];
$errors = [];
// The date box can't show other formats (e.g. "5/12/2026"): the form shows this text next to it instead
$savedDate = $existing['purchaseDate'] ?? '';
$shownDate = $f['purchaseDate'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    foreach ($f as $k => $_) {
        $f[$k] = trim((string) ($_POST[$k] ?? ''));
    }
    $f['mode'] = $f['mode'] === 'markup' ? 'markup' : 'fixed';

    $brand = $f['brand'] === '__other' ? $f['brandOther'] : $f['brand'];
    $category = Store::canonCategory($f['category'] === '__other' ? $f['categoryOther'] : $f['category']);
    $num = fn($v) => ($c = str_replace(',', '', $v)) === '' ? null : (is_numeric($c) ? (float) $c : false);

    $model = strtoupper($f['modelNumber']);
    if ($model === '') $errors['modelNumber'] = 'Enter the model number';
    if ($f['name'] === '') $errors['name'] = 'Enter the product name';
    if ($brand === '') $errors['brand'] = 'Choose or enter a brand';
    if ($category === '') $errors['category'] = 'Choose or enter a category';

    $purchase = $num($f['purchasePrice']);
    if ($purchase === false || ($purchase !== null && $purchase < 0)) $errors['purchasePrice'] = 'Enter a valid price';
    $discount = $num($f['discount']);
    if ($discount === false || ($discount !== null && $discount < 0)) $errors['discount'] = 'Enter a valid discount';

    if ($f['mode'] === 'markup') {
        $pct = $num($f['markup']);
        if (!$purchase) $errors['purchasePrice'] = 'Enter Purchase Price to calculate percentage';
        if ($pct === null || $pct === false) $errors['markup'] = 'Enter the markup %';
        $selling = (!isset($errors['purchasePrice']) && !isset($errors['markup'])) ? $purchase + $purchase * $pct / 100 : 0;
    } else {
        $selling = $num($f['sellingPrice']);
        if ($selling === null || $selling === false || $selling <= 0) $errors['sellingPrice'] = 'Enter the selling price';
    }

    if (!$errors) {
        try {
            $dup = store()->findByModel($model, $isEdit ? $id : '');
            if ($dup) $errors['modelNumber'] = 'This Model number is already listed (' . $dup['name'] . ')';
        } catch (Throwable $e) {
            $errors['_'] = 'Could not check model number: ' . fb_error($e);
        }
    }

    if (!$errors) {
        $final = max(0, round((float) $selling) - (float) ($discount ?? 0));
        $date = '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f['purchaseDate'], $m)) $date = "$m[3]-$m[2]-$m[1]"; // app format dd-mm-yyyy
        if ($f['purchaseDate'] === $shownDate) $date = $savedDate; // not changed in the form: keep it exactly as saved
        $data = [
            'modelNumber'    => $model,
            'name'           => $f['name'],
            'brand'          => $brand,
            'category'       => $category,
            'description'    => $f['description'],
            'purchaseDate'   => $date,
            'purchasePrice'  => ProductImport::cleanPrice($f['purchasePrice']),
            'sellingPrice'   => (string) (int) round((float) $selling),
            'discount'       => ProductImport::cleanPrice($f['discount']),
            'finalPrice'     => '₹' . (int) round($final),
            'warrantyPeriod' => $f['warrantyPeriod'],
            'remarks'        => $f['remarks'],
        ];
        try {
            if ($isEdit) {
                store()->updateProduct($id, $data);
                flash('success', 'Product updated.');
            } else {
                $id = store()->createProduct($data);
                flash('success', 'Product added. Its QR label is ready to print.');
            }
            redirect('product.php?id=' . urlencode($id) . '#qr');
        } catch (Throwable $e) {
            $errors['_'] = 'Could not save: ' . fb_error($e);
        }
    }
}

// Keep a brand/category that isn't in the list (e.g. old product) selectable
$selBrand = $f['brand'];
if ($selBrand !== '' && $selBrand !== '__other' && !in_array(mb_strtolower($selBrand), array_map('mb_strtolower', $brandList), true)) $brandList[] = $selBrand;
$catList = Store::mergeCategories($catList);
if ($f['category'] !== '__other') $f['category'] = Store::canonCategory($f['category']);
$selCat = $f['category'];
if ($selCat !== '' && $selCat !== '__other' && !in_array(mb_strtolower($selCat), array_map('mb_strtolower', $catList), true)) $catList[] = $selCat;

$err = fn($k) => isset($errors[$k]) ? '<span class="field-err">' . h($errors[$k]) . '</span>' : '';

page_header($isEdit ? 'Edit product' : 'Add product', $isEdit ? 'products' : 'add');
?>
<a class="back" href="<?= $isEdit ? 'product.php?id=' . urlencode($id) : 'products.php' ?>">← Back</a>
<section class="card form-card">
  <h1><?= $isEdit ? 'Edit product' : 'Add product' ?></h1>
  <?php if (isset($errors['_'])): ?><div class="alert alert-error"><?= h($errors['_']) ?></div><?php endif; ?>
  <?php if ($errors && !isset($errors['_'])): ?><div class="alert alert-error">Please fix the highlighted fields.</div><?php endif; ?>

  <form method="post" id="product-form" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= h($id) ?>">

    <div class="form-grid">
      <label class="<?= isset($errors['modelNumber']) ? 'has-err' : '' ?>">Model number *
        <input name="modelNumber" value="<?= h($f['modelNumber']) ?>" required style="text-transform:uppercase" autocomplete="off">
        <?= $err('modelNumber') ?>
      </label>
      <label class="<?= isset($errors['name']) ? 'has-err' : '' ?>">Product name *
        <input name="name" value="<?= h($f['name']) ?>" required>
        <?= $err('name') ?>
      </label>

      <label class="<?= isset($errors['brand']) ? 'has-err' : '' ?>">Brand *
        <select name="brand" data-other="brandOther">
          <option value="">Select brand</option>
          <?php foreach ($brandList as $b): ?><option <?= mb_strtolower($b) === mb_strtolower($selBrand) ? 'selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?>
          <option value="__other" <?= $selBrand === '__other' ? 'selected' : '' ?>>Other…</option>
        </select>
        <input name="brandOther" id="brandOther" value="<?= h($f['brandOther']) ?>" placeholder="Enter brand name" class="other-input">
        <?= $err('brand') ?>
      </label>
      <label class="<?= isset($errors['category']) ? 'has-err' : '' ?>">Category *
        <select name="category" data-other="categoryOther">
          <option value="">Select category</option>
          <?php foreach ($catList as $c): ?><option <?= mb_strtolower($c) === mb_strtolower($selCat) ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
          <option value="__other" <?= $selCat === '__other' ? 'selected' : '' ?>>Other…</option>
        </select>
        <input name="categoryOther" id="categoryOther" value="<?= h($f['categoryOther']) ?>" placeholder="Enter category name" class="other-input">
        <?= $err('category') ?>
      </label>

      <label class="span-2">Description
        <textarea name="description" rows="2"><?= h($f['description']) ?></textarea>
      </label>

      <label>Purchase date
        <input type="date" name="purchaseDate" value="<?= h($f['purchaseDate']) ?>">
        <?php if ($savedDate !== '' && $shownDate === ''): ?><small class="muted">Saved as “<?= h($savedDate) ?>”. It is kept unless you pick a new date.</small><?php endif; ?>
      </label>
      <label class="<?= isset($errors['purchasePrice']) ? 'has-err' : '' ?>">Purchase price (₹)
        <input name="purchasePrice" id="purchasePrice" value="<?= h($f['purchasePrice']) ?>" inputmode="decimal">
        <?= $err('purchasePrice') ?>
      </label>

      <div class="span-2">
        <span class="lbl">Selling price</span>
        <div class="seg">
          <label><input type="radio" name="mode" value="fixed" <?= $f['mode'] === 'fixed' ? 'checked' : '' ?>> Fixed price</label>
          <label><input type="radio" name="mode" value="markup" <?= $f['mode'] === 'markup' ? 'checked' : '' ?>> % Markup</label>
        </div>
      </div>
      <label class="mode-markup <?= isset($errors['markup']) ? 'has-err' : '' ?>">Profit / markup percentage (%) *
        <input name="markup" id="markup" value="<?= h($f['markup']) ?>" inputmode="decimal" placeholder="e.g. 15">
        <?= $err('markup') ?>
      </label>
      <label class="<?= isset($errors['sellingPrice']) ? 'has-err' : '' ?>">Selling price (₹) *
        <input name="sellingPrice" id="sellingPrice" value="<?= h($f['sellingPrice']) ?>" inputmode="decimal">
        <?= $err('sellingPrice') ?>
      </label>
      <label class="<?= isset($errors['discount']) ? 'has-err' : '' ?>">Discount (₹)
        <input name="discount" id="discount" value="<?= h($f['discount']) ?>" inputmode="decimal">
        <?= $err('discount') ?>
      </label>

      <div class="final-box span-2">
        <span>Final selling price</span>
        <b id="final-price">₹0</b>
        <small id="final-margin" class="muted"></small>
      </div>

      <label>Warranty period
        <input name="warrantyPeriod" value="<?= h($f['warrantyPeriod']) ?>" placeholder="e.g. 1 Year">
      </label>
      <label>Remarks
        <input name="remarks" value="<?= h($f['remarks']) ?>">
      </label>
    </div>

    <div class="actions">
      <button class="btn btn-primary btn-lg" type="submit"><?= $isEdit ? 'Save changes' : 'Add product & create QR' ?></button>
      <a class="btn btn-ghost" href="<?= $isEdit ? 'product.php?id=' . urlencode($id) : 'products.php' ?>">Cancel</a>
    </div>
  </form>
</section>
<?php
page_footer('<script src="assets/product-form.js?v=2"></script>');
