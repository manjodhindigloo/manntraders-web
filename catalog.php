<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();

$type = ($_GET['type'] ?? $_POST['type'] ?? 'brands') === 'categories' ? 'categories' : 'brands';
$label = $type === 'brands' ? 'brand' : 'category';
$self = 'catalog.php?type=' . $type;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        $cat = store()->catalog($type);
        $defaultsLower = array_map(fn($d) => mb_strtolower($d['name']), $cat['defaults']);
        $customLower = array_map(fn($c) => mb_strtolower($c['name']), $cat['custom']);
        $disabledLower = array_map(fn($d) => mb_strtolower($d['name']), array_filter($cat['defaults'], fn($d) => !$d['enabled']));

        switch ($action) {
            case 'toggle_default':
                $name = trim((string) $_POST['name']);
                store()->setDefaultEnabled($type, $name, !empty($_POST['enabled']), $disabledLower);
                break;

            case 'toggle_custom':
                store()->updateCustom($type, (string) $_POST['id'], ['isEnabled' => !empty($_POST['enabled'])]);
                break;

            case 'all_on':
            case 'all_off':
                $on = $action === 'all_on';
                store()->writePrefs($type, $on ? [] : $defaultsLower);
                foreach ($cat['custom'] as $c) {
                    if ($c['enabled'] !== $on) store()->updateCustom($type, $c['id'], ['isEnabled' => $on]);
                }
                flash('success', $on ? "All {$type} turned on." : "All {$type} turned off.");
                break;

            case 'add':
            case 'rename':
                $name = preg_replace('/\s+/', ' ', trim((string) ($_POST['name'] ?? '')));
                if ($name === '') throw new InvalidArgumentException('Name cannot be empty.');
                if (in_array(mb_strtolower($name), $defaultsLower, true)) throw new InvalidArgumentException("“{$name}” already exists in the default list.");
                if (in_array(mb_strtolower($name), $customLower, true)) throw new InvalidArgumentException("“{$name}” already exists.");
                if ($action === 'add') {
                    store()->addCustom($type, $name);
                    flash('success', ucfirst($label) . " “{$name}” added.");
                } else {
                    store()->updateCustom($type, (string) $_POST['id'], ['name' => $name]);
                    flash('success', "Renamed to “{$name}”.");
                }
                break;

            case 'fix_spellings':   // temporary one-off clean-up (hidden unless 'show_fix_spellings' => true)
                if (!fix_spellings_enabled()) break;
                $r = store()->fixCategorySpellings();
                $parts = [];
                $parts[] = $r['products'] . ' product' . ($r['products'] === 1 ? '' : 's') . ' changed to Built In Hob';
                if ($r['renamed']) $parts[] = $r['renamed'] . ' store categor' . ($r['renamed'] === 1 ? 'y' : 'ies') . ' renamed';
                if ($r['deleted']) $parts[] = $r['deleted'] . ' duplicate categor' . ($r['deleted'] === 1 ? 'y' : 'ies') . ' removed';
                if ($r['defaultsOff']) $parts[] = 'default “Build In Hob” switched off for your store';
                if ($r['added'] || $r['enabled']) $parts[] = '“Built In Hob” added to your categories';
                flash('success', 'Done: ' . implode(', ', $parts) . '.');
                break;

            case 'delete':
                store()->deleteCustom($type, (string) $_POST['id']);
                flash('success', ucfirst($label) . ' deleted.');
                break;
        }
    } catch (Throwable $e) {
        flash('error', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Could not save: ' . fb_error($e));
    }
    redirect($self);
}

try {
    $cat = store()->catalog($type);
} catch (Throwable $e) {
    $cat = ['defaults' => [], 'custom' => [], 'enabled' => [], 'warnings' => ['everything']];
}

page_header('Brands & categories', 'catalog');
?>
<section class="card">
  <div class="row-between">
    <div>
      <h1>Brands &amp; categories</h1>
      <p class="muted">Ticked items appear in the brand/category lists when adding products — here and in the app.</p>
    </div>
    <div class="tabs">
      <a href="catalog.php?type=brands" class="<?= $type === 'brands' ? 'active' : '' ?>">Brands</a>
      <a href="catalog.php?type=categories" class="<?= $type === 'categories' ? 'active' : '' ?>">Categories</a>
    </div>
  </div>

  <?php if ($type === 'categories' && fix_spellings_enabled()): ?>
    <div class="alert alert-info fix-box">
      <div><strong>Temporary clean-up:</strong> change every product and category spelled “Build In Hob”, “Build-in Hob”, “Built-in Hob” or “Built-In Hob” to <strong>Built In Hob</strong> — in Firebase, so the app shows it too.</div>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="type" value="categories"><input type="hidden" name="action" value="fix_spellings">
        <button class="btn btn-primary btn-sm" data-confirm="Change all Build In Hob / Built-in Hob products and categories of your store to “Built In Hob”?">Fix Built In Hob spellings</button></form>
    </div>
  <?php endif; ?>

  <?php if ($cat['warnings']): ?>
    <div class="alert alert-warn">Firebase did not allow reading the <?= h(implode(', ', $cat['warnings'])) ?> for <?= $type ?>, so the app’s built-in list is shown. Changes may also be blocked — ask whoever manages your Firebase security rules to allow store admins to use <code>stores/{store}/<?= $type ?></code> and <code>catalogPreferences</code>.</div>
  <?php endif; ?>

  <form method="post" class="addline">
    <?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="add">
    <input name="name" placeholder="New <?= $label ?> name" required maxlength="60">
    <button class="btn btn-primary" type="submit">Add <?= $label ?></button>
  </form>

  <div class="row-between mt">
    <p class="muted small"><?= count($cat['enabled']) ?> <?= $type ?> turned on</p>
    <div class="quick">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="all_on"><button class="btn btn-ghost btn-sm">Turn all on</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="all_off"><button class="btn btn-ghost btn-sm" data-confirm="Turn off all <?= $type ?>?">Turn all off</button></form>
    </div>
  </div>

  <?php if ($cat['custom']): ?>
  <h2 class="mt">Your <?= $type ?></h2>
  <ul class="catlist">
    <?php foreach ($cat['custom'] as $c): ?>
    <li>
      <form method="post" class="toggle-form">
        <?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="toggle_custom"><input type="hidden" name="id" value="<?= h($c['id']) ?>">
        <label class="check"><input type="checkbox" name="enabled" value="1" <?= $c['enabled'] ? 'checked' : '' ?> onchange="this.form.submit()"> <?= h($c['name']) ?></label>
      </form>
      <details class="inline-edit">
        <summary>Edit</summary>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= h($c['id']) ?>">
          <input name="name" value="<?= h($c['name']) ?>" required maxlength="60"><button class="btn btn-primary btn-sm">Save</button>
        </form>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($c['id']) ?>">
          <button class="btn btn-danger btn-sm" data-confirm="Delete “<?= h($c['name']) ?>”? Products keep their current value.">Delete</button>
        </form>
      </details>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <h2 class="mt">Default <?= $type ?></h2>
  <ul class="catlist">
    <?php foreach ($cat['defaults'] as $d): ?>
    <li>
      <form method="post" class="toggle-form">
        <?= csrf_field() ?><input type="hidden" name="type" value="<?= $type ?>"><input type="hidden" name="action" value="toggle_default"><input type="hidden" name="name" value="<?= h($d['name']) ?>">
        <label class="check"><input type="checkbox" name="enabled" value="1" <?= $d['enabled'] ? 'checked' : '' ?> onchange="this.form.submit()"> <?= h($d['name']) ?></label>
      </form>
      <span class="muted small">default</span>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php
page_footer();
