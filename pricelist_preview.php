<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
$uid = $user['uid'];

$pl = $_SESSION['pl'] ?? null;
if (!$pl || empty($pl['profile'])) {
    redirect('pricelists.php');
}
$profile = PriceList::profile($uid, $pl['profile']);
if (!$profile) {
    unset($_SESSION['pl']);
    flash('error', 'That brand profile no longer exists. Please upload again.');
    redirect('pricelists.php');
}

// Recalculate with a different markup / selling-price method
if (isset($_GET['markup']) && is_numeric(str_replace(',', '.', $_GET['markup']))) {
    $_SESSION['pl']['markup'] = $pl['markup'] = (float) str_replace(',', '.', $_GET['markup']);
}
if (isset($_GET['mode'])) {
    $_SESSION['pl']['mode'] = $pl['mode'] = $_GET['mode'] === 'column' ? 'column' : 'markup';
}
$hasSellCol = !empty($profile['map']['sellingPrice']);

// Sheets of a workbook: which to include (remembered in the profile)
$sheetInfo = array_values(array_filter($pl['table']['sheets'] ?? [], fn($s) => $s['used']));
$skipped = array_values(array_filter($pl['table']['sheets'] ?? [], fn($s) => !$s['used'] && $s['why'] !== 'no column headings found'));
if (isset($_GET['sheets_form'])) {
    $keep = array_map('strval', (array) ($_GET['sheets'] ?? []));
    $_SESSION['pl']['skipSheets'] = $pl['skipSheets'] = array_values(array_diff(array_column($sheetInfo, 'name'), $keep));
}
$skipSheets = $pl['skipSheets'] ?? ($profile['skipSheets'] ?? []);
$_SESSION['pl']['skipSheets'] = $skipSheets;

// Categories: which to include (remembered in the profile) and whether to fix existing products' categories
if (isset($_GET['cats_form'])) {
    $all = array_map('strval', (array) ($_GET['allcats'] ?? []));
    $keep = array_map('strval', (array) ($_GET['cats'] ?? []));
    $_SESSION['pl']['skipCategories'] = $pl['skipCategories'] = array_values(array_diff($all, $keep));
    $_SESSION['pl']['fixCategories'] = $pl['fixCategories'] = !empty($_GET['fixcats']);
}
$skipCats = $pl['skipCategories'] ?? ($profile['skipCategories'] ?? []);
$fixCats = (bool) ($pl['fixCategories'] ?? ($profile['fixCategories'] ?? false));
$_SESSION['pl']['skipCategories'] = $skipCats;
$_SESSION['pl']['fixCategories'] = $fixCats;
$profile['skipCategories'] = $skipCats;
$profile['fixCategories'] = $fixCats;

try {
    $products = store()->products(true);
} catch (Throwable $e) {
    flash('error', 'Could not load your products: ' . fb_error($e));
    redirect('pricelists.php');
}
$plan = PriceList::plan($profile, PriceList::withoutSheets($pl['table'], $skipSheets), (float) $pl['markup'], $products, (string) ($pl['mode'] ?? 'markup'));
$mode = $plan['mode'] ?? 'markup';
// Every preview gets its own id: Apply only accepts the preview it was opened from (see pricelist_apply.php)
$planId = bin2hex(random_bytes(16));
$_SESSION['pl']['plan'] = ['id' => $planId, 'new' => $plan['new'], 'changed' => $plan['changed'], 'markup' => $pl['markup'], 'mode' => $mode, 'skipSheets' => $skipSheets,
    'skipCategories' => $skipCats, 'fixCategories' => $fixCats];
// tick list: categories in the ticked sheets, plus unticked ones (so they can be ticked again)
$catList = $plan['categories'] ?? [];
foreach ($skipCats as $sc) if (!isset($catList[$sc])) $catList[$sc] = 0;
ksort($catList, SORT_NATURAL | SORT_FLAG_CASE);
$catChanges = count(array_filter($plan['changed'], fn($c) => !empty($c['catChange'])));

$m = fn($v) => Store::money((string) $v);
$pct = function ($old, $new) {
    $o = (float) $old;
    if ($o <= 0) return '';
    $d = ((float) $new - $o) / $o * 100;
    if (abs($d) < 0.05) return '';
    return '<span class="delta ' . ($d > 0 ? 'up' : 'down') . '">' . ($d > 0 ? '+' : '') . number_format($d, 1) . '%</span>';
};

page_header('Check price list', 'prices');
?>
<a class="back" href="pricelists.php">← Add/Update Bulk Products</a>
<section class="card">
  <div class="row-between">
    <div>
      <span class="tag"><?= h(PriceList::label($profile)) ?></span>
      <h1 class="mt-s">Check before updating</h1>
      <p class="muted"><strong><?= h($pl['file']) ?></strong><?= $pl['date'] ? ' · effective ' . h($pl['date']) : '' ?> · <?= count($pl['table']['rows']) ?> rows read<?= count($pl['table']['rows']) !== (int) $plan['rows'] ? ' · ' . (int) $plan['rows'] . ' in the ticked sheets' : '' ?><?= !empty($plan['catSkipped']) ? ' · ' . (int) $plan['catSkipped'] . ' skipped by category' : '' ?></p>
    </div>
    <form method="get" class="markup-form">
      <?php if ($hasSellCol): ?>
      <label>Selling price
        <select name="mode">
          <option value="markup" <?= $mode === 'markup' ? 'selected' : '' ?>>Purchase + markup %</option>
          <option value="column" <?= $mode === 'column' ? 'selected' : '' ?>>List’s “<?= h($profile['map']['sellingPrice']) ?>”</option>
        </select>
      </label>
      <?php endif; ?>
      <label>Markup %<input name="markup" value="<?= h((string) $pl['markup']) ?>" inputmode="decimal"></label>
      <?php if (count($sheetInfo) > 1): ?>
        <input type="hidden" name="sheets_form" value="1">
        <?php foreach ($sheetInfo as $si): if (!in_array($si['name'], $skipSheets, true)): ?><input type="hidden" name="sheets[]" value="<?= h($si['name']) ?>"><?php endif; endforeach; ?>
      <?php endif; ?>
      <button class="btn btn-ghost btn-sm">Recalculate</button>
    </form>
  </div>

  <?php if ($plan['missingColumns']): ?>
    <div class="alert alert-error">These columns from the <?= h(PriceList::label($profile)) ?> profile were not found in this file: <strong><?= h(implode(', ', $plan['missingColumns'])) ?></strong>. The brand may have changed its layout.
      <a href="pricelist_profile.php?id=<?= urlencode($pl['profile']) ?>&amp;from=upload">Fix the profile</a>.</div>
  <?php else: ?>

  <?php if (($pl['detectedBy'] ?? '') === 'columns'): ?>
    <div class="alert alert-warn">The file doesn’t mention <?= h($profile['brand']) ?>, so the <strong><?= h($profile['brand']) ?></strong> profile was picked because the columns match. Please check this really is a <?= h($profile['brand']) ?> price list before applying — if not, go back and choose the right brand.</div>
  <?php endif; ?>
  <?php if (count($sheetInfo) > 1): ?>
  <form method="get" class="sheet-pick">
    <input type="hidden" name="sheets_form" value="1">
    <span class="lbl">Sheets in this file</span>
    <?php foreach ($sheetInfo as $si): ?>
      <label class="check"><input type="checkbox" name="sheets[]" value="<?= h($si['name']) ?>" <?= in_array($si['name'], $skipSheets, true) ? '' : 'checked' ?> onchange="this.form.submit()">
        <?= h($si['name']) ?> <span class="muted">(<?= (int) $si['rows'] ?>)</span></label>
    <?php endforeach; ?>
    <noscript><button class="btn btn-ghost btn-sm">Update</button></noscript>
  </form>
  <?php endif; ?>
  <?php if ($catList && !$plan['missingColumns']): ?>
  <form method="get" class="sheet-pick cat-pick">
    <input type="hidden" name="cats_form" value="1">
    <span class="lbl">Categories <span class="muted small">— untick the ones you don’t sell; their products are skipped</span></span>
    <div class="cat-grid">
    <?php foreach ($catList as $cn => $cnt): $cn = (string) $cn; ?>
      <input type="hidden" name="allcats[]" value="<?= h($cn) ?>">
      <label class="check"><input type="checkbox" name="cats[]" value="<?= h($cn) ?>" <?= in_array($cn, $skipCats, true) ? '' : 'checked' ?> onchange="this.form.submit()">
        <?= h($cn) ?> <span class="muted">(<?= (int) $cnt ?>)</span></label>
    <?php endforeach; ?>
    </div>
    <label class="check fixcats"><input type="checkbox" name="fixcats" value="1" <?= $fixCats ? 'checked' : '' ?> onchange="this.form.submit()">
      Also set these categories on products already in your store <span class="muted small">(otherwise only new products get them)</span></label>
    <noscript><button class="btn btn-ghost btn-sm">Update</button></noscript>
  </form>
  <?php endif; ?>
  <?php foreach ($skipped as $si): ?>
    <div class="alert alert-warn">Sheet “<?= h($si['name']) ?>” was not read: <?= h($si['why']) ?>.</div>
  <?php endforeach; ?>
  <?php if (($pl['mode'] ?? '') === 'column' && !$hasSellCol): ?>
    <div class="alert alert-warn">The <?= h($profile['brand']) ?> profile has no selling-price column, so markup % is used. Add one in the profile to use the list’s own price.</div>
  <?php endif; ?>
  <p class="muted small"><?php if ($mode === 'column'): ?>Selling price = the list’s “<?= h($profile['map']['sellingPrice']) ?>” price, as printed.<?php else: ?>Selling price = purchase + <?= h((string) $pl['markup']) ?>%, rounded up to the next ₹<?= (int) ($profile['rounding'] ?? 10) ?>.<?php endif; ?> Final price keeps each product’s existing discount.
    <a href="pricelist_profile.php?id=<?= urlencode($pl['profile']) ?>&amp;from=upload">Rename categories / edit profile</a></p>

  <div class="stats">
    <div class="stat stat-ok"><b><?= count($plan['new']) ?></b><span>new products</span></div>
    <div class="stat stat-info"><b><?= count($plan['changed']) ?></b><span><?= $catChanges ? 'changes (' . $catChanges . ' category)' : 'price changes' ?></span></div>
    <div class="stat"><b><?= count($plan['same']) ?></b><span>already up to date</span></div>
    <?php $probs = count($plan['errors']) + count($plan['gst']) + count($plan['dupes']) + count($plan['locked']); ?>
    <div class="stat <?= $probs ? 'stat-bad' : '' ?>"><b><?= $probs ?></b><span>skipped (see below)</span></div>
  </div>

  <form method="post" action="pricelist_apply.php" data-busy="Updating products… please keep this page open" data-pack-rows>
    <?= csrf_field() ?>
    <input type="hidden" name="plan_id" value="<?= h($planId) ?>">

    <?php if ($plan['changed']): ?>
    <details class="block" open>
      <summary><?= $catChanges ? 'Changes' : 'Price changes' ?> (<?= count($plan['changed']) ?>)</summary>
      <label class="check"><input type="checkbox" class="toggle-all" data-target="pick-changed" checked> Select all</label>
      <div class="tbl-wrap"><table class="tbl">
        <thead><tr><th class="w1"></th><th>Model</th><th>Product</th><th class="num">Purchase now → new</th><th class="num">Selling now → new</th><th class="num">Final</th></tr></thead>
        <tbody>
        <?php foreach ($plan['changed'] as $i => $it): ?>
          <tr>
            <td><input type="checkbox" name="changed[]" value="<?= $i ?>" class="pick-changed" checked></td>
            <td><?= h($it['modelNumber']) ?></td>
            <td><?= h($it['oldName']) ?><?php if (!empty($it['catChange'])): ?><small class="block">Category: <span class="muted"><?= h($it['oldCategory'] !== '' ? $it['oldCategory'] : '–') ?></span> → <strong><?= h($it['category']) ?></strong></small><?php else: ?><small class="muted block"><?= h($it['category']) ?></small><?php endif; ?></td>
            <?php if (($it['priceChange'] ?? true)): ?>
            <td class="num"><?= h($m($it['oldPurchase'])) ?> → <strong><?= h($m($it['purchasePrice'])) ?></strong> <?= $pct($it['oldPurchase'], $it['purchasePrice']) ?></td>
            <td class="num"><?= h($m($it['oldSelling'])) ?> → <strong><?= h($m($it['sellingPrice'])) ?></strong> <?= $pct($it['oldSelling'], $it['sellingPrice']) ?></td>
            <?php else: ?>
            <td class="num muted"><?= h($m($it['purchasePrice'])) ?> (same)</td>
            <td class="num muted"><?= h($m($it['sellingPrice'])) ?> (same)</td>
            <?php endif; ?>
            <td class="num"><?= h($m($it['finalPrice'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </details>
    <?php endif; ?>

    <?php if ($plan['new']): ?>
    <details class="block" open>
      <summary>New products (<?= count($plan['new']) ?>)</summary>
      <label class="check"><input type="checkbox" class="toggle-all" data-target="pick-new" checked> Select all</label>
      <div class="tbl-wrap tall"><table class="tbl">
        <thead><tr><th class="w1"></th><th>Model</th><th>Product</th><th>Category</th><th class="num">Purchase</th><th class="num">Selling</th></tr></thead>
        <tbody>
        <?php foreach ($plan['new'] as $i => $it): ?>
          <tr>
            <td><input type="checkbox" name="new[]" value="<?= $i ?>" class="pick-new" checked></td>
            <td><?= h($it['modelNumber']) ?></td>
            <td><?= h($it['name']) ?></td>
            <td><?= h($it['category']) ?></td>
            <td class="num"><?= h($m($it['purchasePrice'])) ?></td>
            <td class="num"><strong><?= h($m($it['sellingPrice'])) ?></strong></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </details>
    <?php endif; ?>

    <?php if ($plan['new'] || $plan['changed']): ?>
    <div class="actions">
      <button class="btn btn-primary btn-lg" type="submit">Apply selected changes</button>
      <a class="btn btn-ghost" href="pricelists.php">Cancel</a>
    </div>
    <?php else: ?>
      <div class="alert alert-success">Everything in this price list is already up to date — nothing to change.</div>
    <?php endif; ?>
    <?php /* must stay the last field: if it doesn't arrive, PHP cut the form short (max_input_vars) */ ?>
    <input type="hidden" name="form_end" value="1">
  </form>

  <?php if ($plan['same']): ?>
  <details class="block">
    <summary>Already up to date (<?= count($plan['same']) ?>)</summary>
    <div class="tbl-wrap tall"><table class="tbl"><tbody>
      <?php foreach ($plan['same'] as $it): ?><tr><td><?= h($it['modelNumber']) ?></td><td><?= h($it['oldName']) ?></td><td class="num"><?= h($m($it['sellingPrice'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </details>
  <?php endif; ?>

  <?php if ($plan['notInList']): ?>
  <details class="block">
    <summary>In your store but not in this list (<?= count($plan['notInList']) ?>) — left unchanged</summary>
    <div class="tbl-wrap tall"><table class="tbl"><tbody>
      <?php foreach ($plan['notInList'] as $p): ?><tr><td><?= h($p['modelNumber']) ?></td><td><?= h($p['name']) ?></td><td class="num"><?= h($m($p['finalPrice'] ?: $p['sellingPrice'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </details>
  <?php endif; ?>

  <?php if ($probs): ?>
  <details class="block" open>
    <summary>Skipped rows (<?= $probs ?>)</summary>
    <div class="tbl-wrap"><table class="tbl"><tbody>
      <?php foreach ($plan['errors'] as $e): ?><tr><td>Row <?= (int) $e['row'] ?></td><td><?= h($e['model'] . ' ' . $e['name']) ?></td><td><?= h($e['msg']) ?></td></tr><?php endforeach; ?>
      <?php foreach ($plan['gst'] as $e): ?><tr><td><?= h($e['model']) ?></td><td><?= h($e['name']) ?></td><td>Prices don’t add up (<?= h($e['why']) ?>) — possibly misread, check the file</td></tr><?php endforeach; ?>
      <?php foreach ($plan['dupes'] as $e): ?><tr><td><?= h($e['model']) ?></td><td><?= h($e['name']) ?></td><td>Appears twice in the list — first one used</td></tr><?php endforeach; ?>
      <?php foreach ($plan['locked'] as $e): ?><tr><td><?= h($e['modelNumber']) ?></td><td><?= h($e['oldName']) ?></td><td>Old product without a “created” date — your security rules don’t allow updating it here; edit it in the app</td></tr><?php endforeach; ?>
    </tbody></table></div>
  </details>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php
page_footer();
