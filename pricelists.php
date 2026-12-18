<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
$uid = $user['uid'];

/** Shows the "wrong file" popup on the Add/Update Bulk Products page. */
function wrong_file(string $file, string $reason): void
{
    $_SESSION['plPopup'] = [
        'title' => 'This doesn’t look like a product file',
        'msg'   => ($file !== '' ? '“' . $file . '” does' : 'This file does') . ' not seem to be a product price list. ' . $reason,
        'hint'  => 'Please check you picked the right file — a price list should have product or model names and their prices.',
    ];
    redirect('pricelists.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'preset') {
        $preset = PriceList::presets()[(string) ($_POST['preset'] ?? '')] ?? null;
        try {
            if (!$preset) throw new InvalidArgumentException('Unknown ready-made profile.');
            $preset['preset'] = (string) $_POST['preset'];
            $old = PriceList::replacedByPreset($preset, PriceList::profiles($uid));
            PriceList::saveProfile($uid, $preset);
            foreach ($old as $oldId) PriceList::deleteProfile($uid, $oldId);
            flash('success', PriceList::label($preset) . ' profile added' . ($old ? ' (it replaces your earlier ' . $preset['brand'] . ' profile for the same list)' : '') . '. You can now upload ' . PriceList::label($preset) . ' price lists.');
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
            @unlink($f['tmp_name']);
            wrong_file($name, 'Only PDF, Excel (.xlsx or .xls) and CSV price lists can be read.');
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
            @unlink($f['tmp_name']);
            if ($e instanceof RuntimeException && !$e instanceof InvalidArgumentException && str_contains($e->getMessage(), 'extension')) {
                flash('error', $e->getMessage());          // server setup problem, not a wrong file
                redirect('pricelists.php');
            }
            $why = $e instanceof InvalidArgumentException ? $e->getMessage() : 'It could not be read.';
            if (str_starts_with($why, 'Could not open this PDF')) $why = 'It isn’t a proper PDF file — it may be a photo or a damaged file.';
            elseif (str_starts_with($why, 'Could not find the column headings') || str_starts_with($why, 'Could not find a table header')) $why = 'We couldn’t find any column headings (like Model, Product or Price) in it.';
            elseif (str_starts_with($why, 'No text found in this PDF')) $why = 'It looks like a scanned image, so its text can’t be read. Ask the brand for an Excel or digital PDF version.';
            wrong_file($name, $why);
        }
        @unlink($f['tmp_name']);
        if (!$table['rows']) {
            wrong_file($name, 'We couldn’t find any rows of products in it.');
        }

        $profiles = PriceList::profiles($uid);
        $chosen = (string) ($_POST['profile'] ?? 'auto');
        $how = 'chosen';
        $matches = 0;
        $autoAdded = null;
        if ($chosen === 'auto') {
            [$pid, $how, $matches] = PriceList::detectHow($profiles, $table);
            if ($pid === null && $matches === 0) {
                // none of yours fits, but a ready-made profile does (its brand is in the file name or text): add and use it
                $ready = array_filter(PriceList::presets(), fn($pr, $key) => !PriceList::presetAdded($key, $pr, $profiles), ARRAY_FILTER_USE_BOTH);
                [$key, $readyHow] = PriceList::detectHow($ready, $table);
                if ($key !== null && $readyHow === 'keyword') {
                    $preset = $ready[$key] + ['preset' => $key];
                    $preset['preset'] = $key;
                    $old = PriceList::replacedByPreset($preset, $profiles);
                    $pid = PriceList::saveProfile($uid, $preset);
                    foreach ($old as $oldId) PriceList::deleteProfile($uid, $oldId);
                    $profiles = PriceList::profiles($uid);
                    $how = 'keyword';
                    $autoAdded = PriceList::label($preset);
                }
            }
        } else {
            $pid = isset($profiles[$chosen]) ? $chosen : null;
        }
        // No profile fits (or the chosen one's columns are missing): make sure it's a price list at all
        $fits = $pid !== null && !PriceList::resolveColumns($profiles[$pid], $table['headers'])[1];
        if (!$fits) {
            [$ok, $why] = PriceList::looksLikeProductList($table);
            if (!$ok) wrong_file($name, $why);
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
                flash('success', 'None of your brand profiles (' . implode(', ', array_map(fn($p) => PriceList::label($p), $profiles)) . ') fits this file’s columns. If it’s a new brand, tell us once which column is which — it will be remembered. If it belongs to one of those brands, go back and pick it under “Brand profile”.');
            } else {
                flash('success', 'This looks like a new brand. Tell us once which column is which — it will be remembered next time.');
            }
            redirect('pricelist_profile.php?from=upload');
        }
        if ($autoAdded) flash('success', 'This is a ' . $autoAdded . ' price list, so the ready-made ' . $autoAdded . ' profile was added for you. Check the preview below.');
        redirect('pricelist_preview.php');
    }
}

$profiles = PriceList::profiles($uid);
$have = array_map(fn($p) => strtolower($p['brand']), $profiles);
$missingPresets = array_filter(PriceList::presets(), fn($pr, $key) => !PriceList::presetAdded($key, $pr, $profiles), ARRAY_FILTER_USE_BOTH);
$lastMarkup = $profiles ? (reset($profiles)['markup'] ?? 30) : 30;

$popup = $_SESSION['plPopup'] ?? null;
unset($_SESSION['plPopup']);

page_header('Add/Update Bulk Products', 'prices');
?>
<?php if ($popup): ?>
<div class="modal-backdrop" data-notice role="alertdialog" aria-modal="true" aria-labelledby="notice-title">
  <div class="modal modal-notice">
    <div class="notice-icon">!</div>
    <h2 id="notice-title"><?= h($popup['title']) ?></h2>
    <p class="modal-msg"><?= h($popup['msg']) ?></p>
    <p class="modal-msg small"><?= h($popup['hint']) ?></p>
    <div class="modal-actions"><button type="button" class="btn btn-primary" data-close>Choose another file</button></div>
  </div>
</div>
<?php endif; ?>
<section class="card">
  <h1>Add/Update Bulk Products</h1>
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
        <?php foreach ($profiles as $id => $p): ?><option value="<?= h($id) ?>"><?= h(PriceList::label($p)) ?></option><?php endforeach; ?>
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
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preset"><input type="hidden" name="preset" value="<?= h($key) ?>"><button class="btn btn-ghost btn-sm">+ Add ready-made <?= h(PriceList::label($pr)) ?> profile</button></form>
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
          <td><strong><?= h(PriceList::label($p)) ?></strong></td>
          <td><?= h($p['map']['modelNumber'] ?? '–') ?></td>
          <td><?= h(trim((string) ($p['nameTemplate'] ?? '')) !== '' ? $p['nameTemplate'] : (is_array($p['map']['name'] ?? null) ? implode(' + ', $p['map']['name']) : ($p['map']['name'] ?? '–'))) ?></td>
          <td><?= h($p['map']['purchasePrice'] ?? '–') ?></td>
          <td><?= h(($p['map']['category'] ?? '') ?: '–') ?></td>
          <td class="num">₹<?= (int) ($p['rounding'] ?? 10) ?></td>
          <td class="actions-cell">
            <a class="icon-btn" href="pricelist_profile.php?id=<?= urlencode($id) ?>">Edit</a>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($id) ?>">
              <button class="icon-btn" data-confirm="Delete the <?= h(PriceList::label($p)) ?> profile?">Delete</button></form>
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
