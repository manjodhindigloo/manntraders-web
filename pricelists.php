<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
$uid = $user['uid'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'preset') {
        $preset = PriceList::presets()[(string) ($_POST['preset'] ?? '')] ?? null;
        try {
            if (!$preset) throw new InvalidArgumentException('Unknown ready-made profile.');
            PriceList::saveProfile($uid, $preset);
            flash('success', $preset['brand'] . ' profile added. You can now upload ' . $preset['brand'] . ' price lists.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('pricelists.php');
    }

    if ($action === 'delete') {
        PriceList::deleteProfile($uid, (string) ($_POST['id'] ?? ''));
        flash('success', 'Profile deleted.');
        redirect('pricelists.php');
    }

    if ($action === 'upload') {
        @set_time_limit(300);
        $f = $_FILES['file'] ?? null;
        $maxMb = (int) cfg('max_upload_mb');
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            flash('error', ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? "The file is too large (max {$maxMb} MB)." : 'Please choose a price-list file.');
            redirect('pricelists.php');
        }
        $name = basename((string) $f['name']);
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['pdf', 'xlsx', 'xls', 'csv'], true)) {
            flash('error', 'Upload a .pdf, .xlsx, .xls or .csv price list.');
            redirect('pricelists.php');
        }
        $mode = ($_POST['mode'] ?? 'markup') === 'column' ? 'column' : 'markup';
        $markup = str_replace(',', '.', trim((string) ($_POST['markup'] ?? '')));
        if ($mode === 'column' && $markup === '') $markup = '0';
        if (!is_numeric($markup) || (float) $markup < 0 || (float) $markup > 500) {
            flash('error', 'Enter the markup % (for example 30).');
            redirect('pricelists.php');
        }
        try {
            $table = PriceList::readTable($f['tmp_name'], $name);
        } catch (Throwable $e) {
            flash('error', $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'Could not read this file.');
            redirect('pricelists.php');
        } finally {
            @unlink($f['tmp_name']);
        }
        if (!$table['rows']) {
            flash('error', 'No product rows were found in this file.');
            redirect('pricelists.php');
        }

        $profiles = PriceList::profiles($uid);
        $chosen = (string) ($_POST['profile'] ?? 'auto');
        $how = 'chosen';
        $matches = 0;
        if ($chosen === 'auto') {
            [$pid, $how, $matches] = PriceList::detectHow($profiles, $table);
        } else {
            $pid = isset($profiles[$chosen]) ? $chosen : null;
        }

        $_SESSION['pl'] = [
            'file'    => $name,
            'table'   => $table,
            'date'    => PriceList::effectiveDate($table['text']),
            'markup'  => (float) $markup,
            'mode'    => $mode,
            'profile' => $pid,
            'detectedBy' => $how,
        ];
        if ($pid === null) {
            if ($chosen !== 'auto') {
                flash('success', 'Check the column choices for this file.');
            } elseif ($matches > 1) {
                flash('error', 'More than one of your brand profiles fits this file, so the brand couldn’t be chosen automatically. Go back and pick the brand under “Brand profile”, or set it up below.');
            } elseif ($profiles) {
                flash('success', 'None of your brand profiles (' . implode(', ', array_map(fn($p) => $p['brand'], $profiles)) . ') fits this file’s columns. If it’s a new brand, tell us once which column is which — it will be remembered. If it belongs to one of those brands, go back and pick it under “Brand profile”.');
            } else {
                flash('success', 'This looks like a new brand. Tell us once which column is which — it will be remembered next time.');
            }
            redirect('pricelist_profile.php?from=upload');
        }
        redirect('pricelist_preview.php');
    }
}

$profiles = PriceList::profiles($uid);
$have = array_map(fn($p) => strtolower($p['brand']), $profiles);
$missingPresets = array_filter(PriceList::presets(), fn($pr) => !in_array(strtolower($pr['brand']), $have, true));
$lastMarkup = $profiles ? (reset($profiles)['markup'] ?? 30) : 30;

page_header('Price lists', 'prices');
?>
<section class="card">
  <h1>Update prices from a brand price list</h1>
  <p class="muted">Upload the price list a brand sends you (PDF or Excel). New products are added; prices of existing products are updated. Products that are not in the list are left untouched.</p>

  <?php if (!PriceList::storageOk()): ?>
    <div class="alert alert-error">The <code>data/profiles</code> folder isn’t writable, so brand profiles can’t be saved. Make it writable by PHP on your server.</div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" class="pl-upload" data-busy="Reading price list…">
    <?= csrf_field() ?><input type="hidden" name="action" value="upload">
    <label>Price list file (.pdf, .xlsx, .xls, .csv)
      <input type="file" name="file" accept=".pdf,.xlsx,.xls,.csv" required>
    </label>
    <label>Brand profile
      <select name="profile">
        <option value="auto">Detect automatically</option>
        <?php foreach ($profiles as $id => $p): ?><option value="<?= h($id) ?>"><?= h($p['brand']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <div class="sell-mode">
      <span class="lbl">Selling price</span>
      <label class="check"><input type="radio" name="mode" value="markup" checked> Purchase + markup %</label>
      <label class="check"><input type="radio" name="mode" value="column"> Use the list’s selling price (e.g. Glen “Customer Pays”)</label>
    </div>
    <label>Markup %
      <input name="markup" value="<?= h((string) $lastMarkup) ?>" inputmode="decimal">
    </label>
    <button class="btn btn-primary btn-lg" type="submit">Read price list</button>
  </form>
  <p class="muted small">Markup: selling price = purchase price + markup %, rounded up to the next ₹10 (per profile). List’s selling price: the price printed in the list is used as it is — only for profiles that have a selling-price column. You’ll see every change before anything is saved.</p>
</section>

<section class="card">
  <div class="row-between">
    <div><h2>Your brand profiles</h2><p class="muted small">A profile remembers which column of a brand’s list is the model number, name, price and category. Only you see your profiles.</p></div>
    <div class="quick">
    <?php foreach ($missingPresets as $key => $pr): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preset"><input type="hidden" name="preset" value="<?= h($key) ?>"><button class="btn btn-ghost btn-sm">+ Add ready-made <?= h($pr['brand']) ?> profile</button></form>
    <?php endforeach; ?>
    </div>
  </div>
  <?php if (!$profiles): ?>
    <p class="empty">No profiles yet. Upload a price list above — if the brand is new you’ll be asked to match its columns once.</p>
  <?php else: ?>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Brand</th><th>Model number</th><th>Name</th><th>Purchase price</th><th>Category</th><th class="num">Rounding</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($profiles as $id => $p): ?>
        <tr>
          <td><strong><?= h($p['brand']) ?></strong></td>
          <td><?= h($p['map']['modelNumber'] ?? '–') ?></td>
          <td><?= h(is_array($p['map']['name'] ?? null) ? implode(' + ', $p['map']['name']) : ($p['map']['name'] ?? '–')) ?></td>
          <td><?= h($p['map']['purchasePrice'] ?? '–') ?></td>
          <td><?= h(($p['map']['category'] ?? '') ?: '–') ?></td>
          <td class="num">₹<?= (int) ($p['rounding'] ?? 10) ?></td>
          <td class="actions-cell">
            <a class="icon-btn" href="pricelist_profile.php?id=<?= urlencode($id) ?>">Edit</a>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($id) ?>">
              <button class="icon-btn" data-confirm="Delete the <?= h($p['brand']) ?> profile?">Delete</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php
page_footer();
