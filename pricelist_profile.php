<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
$uid = $user['uid'];

$id = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
$fromUpload = isset($_GET['from']) || isset($_POST['from']);
$pl = $_SESSION['pl'] ?? null;
$profile = $id !== '' ? PriceList::profile($uid, $id) : null;
if ($id !== '' && !$profile) {
    flash('error', 'Profile not found.');
    redirect('pricelists.php');
}

// Column headings to choose from: the uploaded file if there is one, else the ones saved with the profile
$useUpload = $pl && ($fromUpload || ($id !== '' && ($pl['profile'] ?? '') === $id));
$table = $useUpload ? $pl['table'] : null;
$headers = $table['headers'] ?? ($profile['headers'] ?? []);
if (!$headers) {
    flash('error', 'Upload a price list first so its columns can be read.');
    redirect('pricelists.php');
}
$sample = $table ? array_slice($table['rows'], 0, 6) : [];

// Guess sensible defaults for a new brand from the headings
$guess = function (array $words) use ($headers) {
    foreach ($words as $w) {
        foreach ($headers as $h) if (str_contains(PdfTable::norm($h), PdfTable::norm($w))) return $h;
    }
    return '';
};
$p = $profile ?? [
    'brand' => '', 'detect' => '', 'titleCase' => true, 'rounding' => 10, 'markup' => $pl['markup'] ?? 30,
    'map' => [
        'modelNumber'   => $guess(['SAP CODE', 'MODEL', 'ITEM CODE', 'CODE', 'SKU']),
        'name'          => $guess(['DESCRIPTION', 'PRODUCT NAME', 'NAME', 'ITEM']),
        'purchasePrice' => $guess(['WITH GST', 'NET', 'DEALER', 'RETAILER PRICE', 'DP', 'PRICE']),
        'category'      => $guess(['SUB CATEGORY', 'CATEGORY', 'PRODUCT GROUP']),
        '_basic'        => $guess(['BASIC']),
    ],
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $p['brand'] = trim((string) ($_POST['brand'] ?? ''));
    $p['detect'] = strtoupper(trim((string) ($_POST['detect'] ?? '')));
    $p['titleCase'] = !empty($_POST['titleCase']);
    $p['rounding'] = in_array((int) ($_POST['rounding'] ?? 10), [1, 10, 50, 100], true) ? (int) $_POST['rounding'] : 10;
    $p['markup'] = is_numeric($_POST['markup'] ?? '') ? (float) $_POST['markup'] : ($p['markup'] ?? 30);
    $p['map'] = [];
    foreach (PriceList::FIELDS as $field => [$label, $req]) {
        $v = (string) ($_POST['map'][$field] ?? '');
        $p['map'][$field] = in_array($v, $headers, true) ? $v : '';
        if ($req && $p['map'][$field] === '') $errors[] = "Choose the column for “{$label}”.";
    }
    if ($p['brand'] === '') $errors[] = 'Enter the brand name.';
    $used = array_filter($p['map']);
    if (count($used) !== count(array_unique($used))) $errors[] = 'The same column is chosen for two fields.';
    $p['headers'] = $headers;

    if (!$errors) {
        try {
            if ($id !== '') $p['id'] = $id;
            $newId = PriceList::saveProfile($uid, $p);
            flash('success', "Profile for {$p['brand']} saved.");
            if ($fromUpload && $pl) {
                $_SESSION['pl']['profile'] = $newId;
                redirect('pricelist_preview.php');
            }
            redirect('pricelists.php');
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
}

page_header($profile ? 'Edit ' . $profile['brand'] . ' profile' : 'New brand profile', 'prices');
?>
<a class="back" href="pricelists.php">← Price lists</a>
<section class="card">
  <h1><?= $profile ? 'Edit ' . h($profile['brand']) . ' profile' : 'Set up a brand profile' ?></h1>
  <p class="muted">Match the columns of this brand’s price list to the fields in your store. You do this once per brand.<?= $pl ? ' Columns are from <strong>' . h($pl['file']) . '</strong>.' : '' ?></p>
  <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= h($id) ?>">
    <?php if ($fromUpload): ?><input type="hidden" name="from" value="upload"><?php endif; ?>

    <div class="form-grid">
      <label>Brand name (saved on every product) *
        <input name="brand" value="<?= h($p['brand']) ?>" required placeholder="e.g. Sunflame">
      </label>
      <label>Word that appears in this brand’s files (for auto-detect)
        <input name="detect" value="<?= h($p['detect'] ?? '') ?>" placeholder="e.g. SUNFLAME">
      </label>
    </div>

    <h2 class="mt">Columns</h2>
    <div class="map-grid">
      <?php foreach (PriceList::FIELDS as $field => [$label, $req]): ?>
        <label><?= h($label) ?><?= $req ? ' *' : '' ?>
          <select name="map[<?= h($field) ?>]">
            <option value=""><?= $req ? 'Choose column…' : '— not used —' ?></option>
            <?php foreach ($headers as $hd): ?>
              <option <?= ($p['map'][$field] ?? '') === $hd ? 'selected' : '' ?>><?= h($hd) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endforeach; ?>
    </div>

    <h2 class="mt">Prices &amp; names</h2>
    <div class="form-grid">
      <label>Round selling price up to the next
        <select name="rounding">
          <?php foreach ([1 => 'No rounding', 10 => '₹10', 50 => '₹50', 100 => '₹100'] as $v => $lbl): ?>
            <option value="<?= $v ?>" <?= (int) ($p['rounding'] ?? 10) === $v ? 'selected' : '' ?>><?= $lbl ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Usual markup % (pre-filled when uploading)
        <input name="markup" value="<?= h((string) ($p['markup'] ?? 30)) ?>" inputmode="decimal">
      </label>
      <label class="check span-2"><input type="checkbox" name="titleCase" value="1" <?= !empty($p['titleCase']) ? 'checked' : '' ?>> Write categories in normal case (“BUILT IN HOB” → “Built In Hob”)</label>
    </div>

    <?php if ($sample): ?>
      <h2 class="mt">First rows of the file</h2>
      <div class="tbl-wrap"><table class="tbl">
        <thead><tr><?php foreach ($headers as $hd): ?><th><?= h($hd) ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($sample as $r): ?><tr><?php foreach ($r as $v): ?><td><?= h($v) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>

    <div class="actions">
      <button class="btn btn-primary btn-lg" type="submit"><?= $fromUpload ? 'Save profile & continue' : 'Save profile' ?></button>
      <a class="btn btn-ghost" href="pricelists.php">Cancel</a>
    </div>
  </form>
</section>
<?php
page_footer();
