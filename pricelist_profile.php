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
        'modelNumber'   => $guess(['SAP CODE', 'MODEL', 'ITEM CODE', 'CODE', 'SKU', 'PRODUCT']),
        'name'          => $guess(['DESCRIPTION', 'PRODUCT NAME', 'NAME', 'ITEM', 'PRODUCT']),
        'purchasePrice' => $guess(['WITH GST', 'DEALER COST', 'NLC', 'NET LANDING', 'LANDING', 'NET', 'COST', 'DEALER PRICE', 'RETAILER PRICE', 'DP', 'PRICE']),
        'category'      => $guess(['SUB CATEGORY', 'CATEGORY', 'PRODUCT GROUP', 'GROUP HEADING']),
        'sellingPrice'  => $guess(['CUSTOMER PAYS', 'SELLING PRICE', 'NET SELLING']),
        '_margin'       => $guess(['DEALER MARGIN', 'MARGIN']),
        '_basic'        => $guess(['BASIC']),
    ],
];
// New profile for a file that fits a ready-made profile (e.g. IFB washing machines): start from it,
// so the name pattern, model decoding and category names are already filled in.
$fromPreset = null;
if (!$profile && $table) {
    [$key] = PriceList::detectHow(PriceList::presets(), $table);
    if ($key !== null) {
        $p = PriceList::presets()[$key] + ['preset' => $key];
        $p['markup'] = $pl['markup'] ?? $p['markup'];
        $fromPreset = PriceList::label($p);
    }
}
$errors = [];

// Categories in this file (or saved before) for the rename table
$catRows = [];
foreach (($p['categoryMap'] ?? []) as $k => $m) $catRows[$k] = ['from' => $m['from'], 'to' => $m['to'], 'n' => 0];
$catCol = $table ? array_search($p['map']['category'] ?? '', $table['headers'], true) : false;
if ($table && $catCol !== false) {
    foreach ($table['rows'] as $r) {
        $raw = trim((string) ($r[$catCol] ?? ''));
        if ($raw === '') continue;
        $k = PdfTable::norm($raw);
        $catRows[$k] = $catRows[$k] ?? ['from' => $raw, 'to' => '', 'n' => 0];
        $catRows[$k]['n']++;
    }
}
uasort($catRows, fn($a, $b) => strcasecmp($a['from'], $b['from']));

// Suggestions: categories already used in the store + enabled catalog categories
$storeCats = [];
try {
    foreach (store()->products() as $sp) if ($sp['category'] !== '') $storeCats[Store::categoryKey($sp['category'])] = Store::canonCategory($sp['category']);
    foreach (store()->catalog('categories')['enabled'] as $c) $storeCats[Store::categoryKey($c)] = Store::canonCategory($c);
} catch (Throwable $e) { /* suggestions are optional */ }
uasort($storeCats, 'strcasecmp');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $p['brand'] = trim((string) ($_POST['brand'] ?? ''));
    $p['detect'] = strtoupper(trim((string) ($_POST['detect'] ?? '')));
    $p['label'] = trim((string) ($_POST['label'] ?? ''));
    $p['modelStrip'] = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['modelStrip'] ?? '')));
    $p['titleCase'] = !empty($_POST['titleCase']);
    $p['rounding'] = in_array((int) ($_POST['rounding'] ?? 10), [1, 10, 50, 100], true) ? (int) $_POST['rounding'] : 10;
    $p['markup'] = is_numeric($_POST['markup'] ?? '') ? (float) $_POST['markup'] : ($p['markup'] ?? 30);
    $p['map'] = [];
    foreach (PriceList::FIELDS as $field => [$label, $req]) {
        if ($field === 'name') {
            // the name may be built from up to 3 columns (e.g. Category + CAP/STAR + COLOR)
            $parts = array_values(array_unique(array_filter(array_map('strval', (array) ($_POST['map']['name'] ?? [])), fn($v) => in_array($v, $headers, true))));
            $p['map']['name'] = count($parts) > 1 ? $parts : ($parts[0] ?? '');
            if (!$parts) $errors[] = "Choose the column for “{$label}”.";
            continue;
        }
        $v = (string) ($_POST['map'][$field] ?? '');
        $p['map'][$field] = in_array($v, $headers, true) ? $v : '';
        if ($req && $p['map'][$field] === '') $errors[] = "Choose the column for “{$label}”.";
    }
    $p['nameTitleCase'] = !empty($_POST['nameTitleCase']);
    $p['nameTemplate'] = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nameTemplate'] ?? '')));
    if ($p['nameTemplate'] !== '') {
        // a pattern replaces the name pickers, so they're not required
        $errors = array_values(array_filter($errors, fn($e) => !str_contains($e, 'Product name')));
        if ($p['map']['name'] === '') $p['map']['name'] = $p['map']['modelNumber'];
        $known = array_map(fn($h) => PdfTable::norm($h), [...$headers, PriceList::MODEL_TOKEN, PriceList::IFB_KG_TOKEN]);
        foreach (PriceList::patternColumns($p['nameTemplate']) as $col) {
            if (!in_array(PdfTable::norm($col), $known, true)) $errors[] = "Name pattern: there is no column called “{$col}”.";
        }
    }
    if ($p['brand'] === '') $errors[] = 'Enter the brand name.';
    // the same column may fill two fields (Glen: "Product" is both model number and name)
    $p['headers'] = $headers;
    $p['categoryMap'] = [];
    foreach ((array) ($_POST['cat_from'] ?? []) as $i => $from) {
        $from = trim((string) $from);
        $to = trim(preg_replace('/\s+/', ' ', (string) ($_POST['cat_to'][$i] ?? '')));
        if ($from !== '' && $to !== '') $p['categoryMap'][PdfTable::norm($from)] = ['from' => $from, 'to' => mb_substr($to, 0, 60)];
    }
    $p['categoryRules'] = [];
    foreach ((array) ($_POST['rule_contains'] ?? []) as $i => $w) {
        $w = trim(preg_replace('/\s+/', ' ', (string) $w));
        $to = trim(preg_replace('/\s+/', ' ', (string) ($_POST['rule_to'][$i] ?? '')));
        if ($w !== '' && $to !== '') $p['categoryRules'][] = ['contains' => mb_substr($w, 0, 60), 'to' => mb_substr($to, 0, 60)];
    }
    $p['nameCategoryRules'] = [];
    foreach ((array) ($_POST['nrule_contains'] ?? []) as $i => $w) {
        $w = trim(preg_replace('/\s+/', ' ', (string) $w));
        $to = trim(preg_replace('/\s+/', ' ', (string) ($_POST['nrule_to'][$i] ?? '')));
        if ($w !== '' && $to !== '') $p['nameCategoryRules'][] = ['contains' => mb_substr($w, 0, 60), 'to' => mb_substr($to, 0, 60)];
    }
    $p['splitRules'] = [];
    foreach ((array) ($_POST['split_in'] ?? []) as $i => $in) {
        $in = trim(preg_replace('/\s+/', ' ', (string) $in));
        $w = trim(preg_replace('/\s+/', ' ', (string) ($_POST['split_contains'][$i] ?? '')));
        $to = trim(preg_replace('/\s+/', ' ', (string) ($_POST['split_to'][$i] ?? '')));
        if ($in !== '' && $w !== '' && $to !== '') $p['splitRules'][] = ['in' => mb_substr($in, 0, 60), 'contains' => mb_substr($w, 0, 60), 'to' => mb_substr($to, 0, 60)];
    }
    $p['nameCategoryDefault'] = mb_substr(trim((string) ($_POST['nameCategoryDefault'] ?? '')), 0, 60);
    foreach ($catRows as $k => &$cr) $cr['to'] = $p['categoryMap'][$k]['to'] ?? '';
    unset($cr);

    if (!$errors) {
        try {
            if ($id !== '') $p['id'] = $id;
            $old = ($id === '' && isset($p['preset'])) ? PriceList::replacedByPreset($p, PriceList::profiles($uid)) : [];
            $newId = PriceList::saveProfile($uid, $p);
            foreach ($old as $oldId) PriceList::deleteProfile($uid, $oldId);
            flash('success', 'Profile for ' . PriceList::label($p) . ' saved.');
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

page_header($profile ? 'Edit ' . PriceList::label($profile) . ' profile' : 'New brand profile', 'prices');
?>
<a class="back" href="pricelists.php">← Add/Update Bulk Products</a>
<section class="card">
  <h1><?= $profile ? 'Edit ' . h(PriceList::label($profile)) . ' profile' : 'Set up a brand profile' ?></h1>
  <p class="muted">Match the columns of this brand’s price list to the fields in your store. You do this once per brand.<?= $pl ? ' Columns are from <strong>' . h($pl['file']) . '</strong>.' : '' ?></p>
  <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
  <?php if ($fromPreset): ?><div class="alert alert-success">This file matches the ready-made <strong><?= h($fromPreset) ?></strong> profile, so everything below is already filled in (name pattern, category names, markup). Check it and click Save.</div><?php endif; ?>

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
      <label>Profile name (optional — when one brand sends lists in different layouts)
        <input name="label" value="<?= h($p['label'] ?? '') ?>" placeholder="e.g. IFB Microwave">
      </label>
      <label>Remove these words from model numbers (optional, comma-separated)
        <input name="modelStrip" value="<?= h($p['modelStrip'] ?? '') ?>" placeholder="e.g. MICROWAVE OVEN, MICRO WAVE OVEN">
      </label>
    </div>

    <h2 class="mt">Columns</h2>
    <div class="map-grid">
      <?php foreach (PriceList::FIELDS as $field => [$label, $req]):
        if ($field === 'name'):
          $nameParts = array_values((array) ($p['map']['name'] ?? []));
      ?>
        <div class="name-parts">
          <span class="lbl">Product name *</span>
          <?php for ($n = 0; $n < 3; $n++): ?>
            <select name="map[name][]">
              <option value=""><?= $n === 0 ? 'Choose column…' : '+ add another column (optional)' ?></option>
              <?php foreach ($headers as $hd): ?><option <?= ($nameParts[$n] ?? '') === $hd ? 'selected' : '' ?>><?= h($hd) ?></option><?php endforeach; ?>
            </select>
          <?php endfor; ?>
          <span class="muted small">No name column? Pick several, e.g. Category + CAP/STAR + COLOR.</span>
          <label class="pattern">…or a name pattern (optional — overrides the columns above)
            <input name="nameTemplate" value="<?= h($p['nameTemplate'] ?? '') ?>" placeholder="e.g. IFB Washing Machine {PRODUCT: FL=Front Load, TL=Top Load} {MODEL} {IFB KG} Kg">
            <span class="muted small">Put column names in { }. To swap codes for words: {PRODUCT: FL=Front Load, TL=Top Load}. {Model number} = the model number after removing words; {IFB KG} = capacity read from an IFB model code. Columns: <?= h(implode(', ', array_map(fn($x) => '{' . $x . '}', array_filter($headers, fn($x) => $x !== PriceList::GROUP_COLUMN && $x !== PriceList::SHEET_COLUMN)))) ?></span>
          </label>
        </div>
      <?php continue; endif; ?>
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
      <label class="check span-2"><input type="checkbox" name="nameTitleCase" value="1" <?= !empty($p['nameTitleCase']) ? 'checked' : '' ?>> Write product names in normal case — useful when the name is built from several columns (“DIRECT COOL REFRIGERATOR 175L Inox” → “Direct Cool Refrigerator 175L Inox”)</label>
    </div>

    <?php if (!empty($p['map']['category']) || $catRows): $rules = array_values($p['categoryRules'] ?? []); ?>
      <h2 class="mt">Group categories by word</h2>
      <p class="muted small">Any category <strong>containing</strong> the word is saved as the name you give — e.g. “Hob” → Gas Stove covers “Hob Tops with DB Burners”, “Hobs with Total Brass Burners” and so on. Rules are checked from the top; the first match wins. A name typed in the table below for one category comes first.</p>
      <div class="tbl-wrap"><table class="tbl catmap">
        <thead><tr><th>If the category contains</th><th>Save in your store as</th></tr></thead>
        <tbody>
        <?php for ($ri = 0; $ri < count($rules) + 3; $ri++): ?>
          <tr>
            <td><input name="rule_contains[<?= $ri ?>]" value="<?= h($rules[$ri]['contains'] ?? '') ?>" placeholder="<?= $ri === count($rules) ? 'e.g. Hob' : '' ?>"></td>
            <td><input name="rule_to[<?= $ri ?>]" value="<?= h($rules[$ri]['to'] ?? '') ?>" list="store-cats" placeholder="<?= $ri === count($rules) ? 'e.g. Gas Stove' : '' ?>"></td>
          </tr>
        <?php endfor; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <?php $nrules = array_values($p['nameCategoryRules'] ?? []);
          $usesByName = false; foreach (($p['categoryMap'] ?? []) as $e) if (PdfTable::norm((string) ($e['to'] ?? '')) === PdfTable::norm(PriceList::BY_NAME)) $usesByName = true;
          if ($usesByName || $nrules): ?>
      <h2 class="mt">Category from the product name</h2>
      <p class="muted small">For groups whose category is set to <code><?= h(PriceList::BY_NAME) ?></code> (groups with mixed products, e.g. Glen’s “SA Online”): if the <strong>product name</strong> contains the word, it goes in that category. First match wins.</p>
      <div class="tbl-wrap"><table class="tbl catmap">
        <thead><tr><th>If the product name contains</th><th>Category</th></tr></thead>
        <tbody>
        <?php for ($ri = 0; $ri < count($nrules) + 3; $ri++): ?>
          <tr>
            <td><input name="nrule_contains[<?= $ri ?>]" value="<?= h($nrules[$ri]['contains'] ?? '') ?>"></td>
            <td><input name="nrule_to[<?= $ri ?>]" value="<?= h($nrules[$ri]['to'] ?? '') ?>" list="store-cats"></td>
          </tr>
        <?php endfor; ?>
        </tbody>
      </table></div>
      <label class="mt">Anything else goes in
        <input name="nameCategoryDefault" value="<?= h($p['nameCategoryDefault'] ?? 'Other') ?>" list="store-cats" style="max-width:280px">
      </label>
    <?php endif; ?>
    <?php if (!empty($p['map']['category'])): $splits = array_values($p['splitRules'] ?? []); ?>
      <h2 class="mt">Split a category by model</h2>
      <p class="muted small">When one category in the list holds two kinds of product — e.g. Frost Free holds double door <em>and</em> side-by-side fridges — move the ones whose <strong>model number or name</strong> contains a word. Checked after the renames below.</p>
      <div class="tbl-wrap"><table class="tbl catmap">
        <thead><tr><th>In category</th><th>If model / name contains</th><th>Move to</th></tr></thead>
        <tbody>
        <?php for ($ri = 0; $ri < count($splits) + 2; $ri++): ?>
          <tr>
            <td><input name="split_in[<?= $ri ?>]" value="<?= h($splits[$ri]['in'] ?? '') ?>" list="store-cats" placeholder="<?= $ri === count($splits) ? 'e.g. Double Door Refrigerator' : '' ?>"></td>
            <td><input name="split_contains[<?= $ri ?>]" value="<?= h($splits[$ri]['contains'] ?? '') ?>" placeholder="<?= $ri === count($splits) ? 'e.g. RSB' : '' ?>"></td>
            <td><input name="split_to[<?= $ri ?>]" value="<?= h($splits[$ri]['to'] ?? '') ?>" list="store-cats" placeholder="<?= $ri === count($splits) ? 'e.g. Side-by-Side Refrigerator' : '' ?>"></td>
          </tr>
        <?php endfor; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
    <?php if ($catRows): ?>
      <h2 class="mt">Category names</h2>
      <p class="muted small">How each of this brand’s categories should be named in your store. Leave blank to keep the brand’s name<?= !empty($p['titleCase']) ? ' in normal case' : '' ?>. Applies to <strong>new</strong> products (and to existing ones when you tick “Also set these categories…” on the check page). Grey text = what it becomes now. Type <code><?= h(PriceList::BY_NAME) ?></code> to decide from each product’s name.</p>
      <div class="tbl-wrap tall"><table class="tbl catmap">
        <thead><tr><th>In the price list</th><th class="num">Products</th><th>Save in your store as</th></tr></thead>
        <tbody>
        <?php $i = 0; foreach ($catRows as $k => $cr):
            $default = PriceList::category(['titleCase' => !empty($p['titleCase']), 'categoryRules' => $p['categoryRules'] ?? []], $cr['from'], array_combine(array_map(fn($c) => strtolower(preg_replace('/[^a-z0-9]/i', '', $c)), array_values($storeCats)), array_values($storeCats)) ?: []); ?>
          <tr>
            <td><?= h($cr['from']) ?><input type="hidden" name="cat_from[<?= $i ?>]" value="<?= h($cr['from']) ?>"></td>
            <td class="num"><?= $cr['n'] ?: '–' ?></td>
            <td><input name="cat_to[<?= $i ?>]" value="<?= h($cr['to']) ?>" list="store-cats" placeholder="<?= h($default) ?>"></td>
          </tr>
        <?php $i++; endforeach; ?>
        </tbody>
      </table></div>
    <?php elseif (!empty($p['map']['category'])): ?>
      <p class="muted small mt">Upload this brand’s price list to rename its categories.</p>
    <?php endif; ?>
    <datalist id="store-cats"><?php foreach ($storeCats as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>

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
