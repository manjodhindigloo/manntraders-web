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
            $changed = store()->updateStoreName($name);
            $_SESSION['user']['storeName'] = $name;
            if (!$changed) {
                flash('success', 'No change — the store name is already “' . $name . '”.');
                redirect('settings.php');
            }
            flash('success', 'Store name changed to “' . $name . '”. It now shows here and in the mobile app (other people see it within an hour, or when they next log in).');
            redirect('settings.php');
        } catch (FirebaseException | RuntimeException $e) {
            if ($e instanceof FirebaseException && $e->fbCode === 'PERMISSION_DENIED') {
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
    <label class="narrow-field">Store name
      <input name="storeName" value="<?= h($name) ?>" required minlength="2" maxlength="60" autocomplete="organization">
    </label>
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
      && request.resource.data.diff(resource.data).affectedKeys()
           .hasOnly(['storeName', 'originalName', 'StoreNameUpdatedAt'])
      && request.resource.data.storeName is string
      && request.resource.data.storeName.size() >= 2
      && request.resource.data.storeName.size() <= 60
      && request.resource.data.StoreNameUpdatedAt == request.time
      && (request.resource.data.get('originalName', '') == resource.data.get('originalName', '')
          || (resource.data.get('originalName', '') == ''
              && request.resource.data.originalName == resource.data.storeName)));</pre>
    <p class="muted small">This lets a store admin change only their own store’s name. The first rename also saves the name the store was created with in <code>originalName</code> (it can never be changed afterwards), and every rename records <code>StoreNameUpdatedAt</code>. Nothing else about the store can be changed. Click <strong>Publish</strong>, then try again.</p>
  </div>
  <?php endif; ?>
</section>
<?php
page_footer();
