<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();

$name = $user['storeName'];
$error = '';
$needsRule = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $name = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['storeName'] ?? '')));
    $len = mb_strlen($name);
    if ($len < 2 || $len > 60) {
        $error = 'Store name must be 2 to 60 characters.';
    } elseif ($name === $user['storeName']) {
        flash('success', 'No change — the store name is already “' . $name . '”.');
        redirect('settings.php');
    } else {
        try {
            store()->updateStoreName($name);
            $_SESSION['user']['storeName'] = $name;
            flash('success', 'Store name changed to “' . $name . '”. It now shows here and in the mobile app (other people see it within an hour, or when they next log in).');
            redirect('settings.php');
        } catch (FirebaseException $e) {
            if ($e->fbCode === 'PERMISSION_DENIED') {
                $needsRule = true;
                $error = 'Firebase did not allow this change. Your Firebase security rules need one small addition (see below) before store admins can rename their store.';
            } else {
                $error = 'Could not save: ' . $e->getMessage();
            }
        }
    }
}

page_header('Store settings', 'settings');
?>
<section class="card form-card">
  <h1>Store settings</h1>
  <p class="muted">Changes here apply to your whole store, on the website and in the mobile app.</p>
  <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

  <form method="post" data-busy="Saving…">
    <?= csrf_field() ?>
    <div class="form-grid">
      <label>Store name
        <input name="storeName" value="<?= h($name) ?>" required minlength="2" maxlength="60" autocomplete="organization">
      </label>
      <div>
        <span class="lbl">Store ID</span>
        <p class="store-id"><code><?= h($user['storeId']) ?></code></p>
        <span class="muted small">Can’t be changed: your products, users and QR codes are linked to it.</span>
      </div>
    </div>
    <div class="actions">
      <button class="btn btn-primary" type="submit">Save store name</button>
    </div>
  </form>

  <?php if ($needsRule): ?>
  <div class="rule-help">
    <h2 class="mt">One-time Firebase change</h2>
    <p>Whoever manages your Firebase project: open <strong>Firebase console → Firestore Database → Rules</strong>, find <code>match /stores/{storeId}</code>, and replace its <code>allow update</code> line with:</p>
<pre>allow update: if (isSuperAdmin()
      && request.resource.data.diff(resource.data).affectedKeys().hasOnly(['isActive'])
      && request.resource.data.isActive is bool)
  || (isStoreAdmin(storeId)
      && request.resource.data.diff(resource.data).affectedKeys().hasOnly(['storeName'])
      && request.resource.data.storeName is string
      && request.resource.data.storeName.size() >= 2
      && request.resource.data.storeName.size() <= 60);</pre>
    <p class="muted small">This lets a store admin change only their own store’s name — nothing else about the store. Click <strong>Publish</strong>, then try again.</p>
  </div>
  <?php endif; ?>
</section>
<?php
page_footer();
