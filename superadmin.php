<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$me = require_super_admin();

$PLANS = [
    'basic'    => 'Basic',
    'advanced' => 'Advanced',
    'premium'  => 'Premium',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $tok = id_token();

    try {
        if ($action === 'toggle_store') {
            $sid = trim((string) ($_POST['store_id'] ?? ''));
            $newActive = ($_POST['is_active'] ?? '0') === '1';
            if ($sid !== '') {
                firebase()->commit([[
                    'update' => [
                        'name'   => firebase()->docName('stores/' . $sid),
                        'fields' => FirebaseClient::encodeFields(['isActive' => $newActive]),
                    ],
                    'updateMask' => ['fieldPaths' => ['isActive']],
                    'currentDocument' => ['exists' => true], // never re-create a deleted one
                ]], $tok);
                flash('success', 'Store marked as ' . ($newActive ? 'Active' : 'Inactive') . ' successfully.');
            }
        } elseif ($action === 'update_plan') {
            $sid  = trim((string) ($_POST['store_id'] ?? ''));
            $plan = strtolower(trim((string) ($_POST['plan'] ?? '')));
            if ($sid !== '' && array_key_exists($plan, $PLANS)) {
                firebase()->commit([[
                    'update' => [
                        'name'   => firebase()->docName('stores/' . $sid),
                        'fields' => FirebaseClient::encodeFields(['plan' => $plan]),
                    ],
                    'updateMask' => ['fieldPaths' => ['plan']],
                    'currentDocument' => ['exists' => true], // never re-create a deleted one
                ]], $tok);
                flash('success', 'Store plan updated to ' . $PLANS[$plan] . ' successfully.');
            }
        } elseif ($action === 'toggle_user') {
            $uid = trim((string) ($_POST['user_id'] ?? ''));
            $newActive = ($_POST['is_active'] ?? '0') === '1';
            if ($uid !== '') {
                firebase()->commit([[
                    'update' => [
                        'name'   => firebase()->docName('users/' . $uid),
                        'fields' => FirebaseClient::encodeFields(['isActive' => $newActive]),
                    ],
                    'updateMask' => ['fieldPaths' => ['isActive']],
                    'currentDocument' => ['exists' => true], // never re-create a deleted one
                ]], $tok);
                flash('success', 'User marked as ' . ($newActive ? 'Active' : 'Inactive') . ' successfully.');
            }
        }
    } catch (Throwable $e) {
        $gone = $e instanceof FirebaseException && in_array($e->fbCode, ['NOT_FOUND', 'FAILED_PRECONDITION'], true);
        flash('error', $gone
            ? 'Nothing was changed: that ' . ($action === 'toggle_user' ? 'user' : 'store') . ' no longer exists.'
            : 'Update failed: ' . $e->getMessage());
    }
    redirect('superadmin.php');
}

$stores = [];
$users = [];
$error = '';
$denied = false;

try {
    $tok = id_token();
    $stores = firebase()->listDocuments('stores', $tok);
    $rawUsers = firebase()->listDocuments('users', $tok);
    // Completely ignore super_admin accounts (do not count or display them)
    foreach ($rawUsers as $uid => $u) {
        if (trim((string) ($u['role'] ?? '')) === 'super_admin') {
            continue;
        }
        $users[$uid] = $u;
    }
} catch (Throwable $e) {
    $denied = $e instanceof FirebaseException && $e->fbCode === 'PERMISSION_DENIED';
    $error = $denied
        ? 'Firebase refused to list all stores/users for this account. Your firestore.rules must let a super_admin read the "stores" and "users" collections.'
        : 'Could not load data: ' . $e->getMessage();
}

// Group users under their store; anything else goes to "no store / unknown store".
$byStore = [];
$orphans = [];
foreach ($users as $uid => $u) {
    $u['_uid'] = $uid;
    $sid = trim((string) ($u['storeId'] ?? ''));
    if ($sid !== '' && isset($stores[$sid])) { $byStore[$sid][] = $u; } else { $orphans[] = $u; }
}

// Sort stores by name; users admins-first, then by name.
uasort($stores, fn($a, $b) => strcasecmp((string) ($a['storeName'] ?? ''), (string) ($b['storeName'] ?? '')));
$roleRank = fn($u) => ($u['role'] ?? '') === 'store_admin' ? 0 : 1;
$sortUsers = function (array &$list) use ($roleRank) {
    usort($list, fn($a, $b) => [$roleRank($a), strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''))]
                          <=> [$roleRank($b), 0]);
};
foreach ($byStore as &$list) { $sortUsers($list); } unset($list);

$activeStores = count(array_filter($stores, fn($s) => ($s['isActive'] ?? false) === true));
$activeUsers  = count(array_filter($users, fn($u) => ($u['isActive'] ?? false) === true));

$roleLabel = fn($r) => match ($r) {
    'store_admin' => 'Store admin',
    'store_staff' => 'Store staff',
    default       => $r !== '' ? $r : '—',
};
$pill = fn($on) => '<span class="pill ' . ($on ? 'pill-ok' : 'pill-off') . '">' . ($on ? 'Active' : 'Disabled') . '</span>';

$userRows = function (array $list) use ($roleLabel, $pill) {
    if (!$list) { echo '<p class="muted small">No users in this store yet.</p>'; return; }
    echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th></tr></thead><tbody>';
    foreach ($list as $u) {
        $uActive = ($u['isActive'] ?? false) === true;
        $uName = (string) (($u['name'] ?? '') !== '' ? $u['name'] : ($u['displayName'] ?? $u['_uid']));
        $uConfirm = 'Mark “' . $uName . '” as ' . ($uActive ? 'Inactive' : 'Active') . '?';
        $uTitle   = $uActive ? 'Disable user' : 'Activate user';
        $uOk      = $uActive ? 'Disable' : 'Activate';

        echo '<tr>'
           . '<td>' . h($uName) . '</td>'
           . '<td>' . h($u['email'] ?? '—') . '</td>'
           . '<td>' . h($roleLabel((string) ($u['role'] ?? ''))) . '</td>'
           . '<td>'
           . '<form method="post" action="superadmin.php" style="display:inline-flex; gap:8px; align-items:center; margin:0;">'
           . $pill($uActive)
           . csrf_field()
           . '<input type="hidden" name="action" value="toggle_user">'
           . '<input type="hidden" name="user_id" value="' . h($u['_uid']) . '">'
           . '<input type="hidden" name="is_active" value="' . ($uActive ? '0' : '1') . '">'
           . '<button type="submit" class="btn btn-ghost btn-sm"'
           . ' data-confirm="' . h($uConfirm) . '"'
           . ' data-confirm-title="' . h($uTitle) . '"'
           . ' data-confirm-ok="' . h($uOk) . '">'
           . ($uActive ? 'Disable' : 'Activate')
           . '</button>'
           . '</form>'
           . '</td>'
           . '</tr>';
    }
    echo '</tbody></table></div>';
};

page_header('All stores & users', 'superadmin');
?>
<section class="hello">
  <div>
    <h1>All stores &amp; users</h1>
    <p class="muted">Manage store status, subscription plans, and user access</p>
  </div>
  <div class="quick"><a class="btn btn-ghost" href="superadmin.php">Refresh</a></div>
</section>

<?php if ($error): ?>
  <div class="alert alert-error"><?= h($error) ?></div>
<?php endif; ?>

<?php if (!$error): ?>
<section class="kpis">
  <div class="kpi"><span>Stores</span><b><?= count($stores) ?></b></div>
  <div class="kpi"><span>Active stores</span><b><?= $activeStores ?></b></div>
  <div class="kpi"><span>Users</span><b><?= count($users) ?></b></div>
  <div class="kpi"><span>Active users</span><b><?= $activeUsers ?></b></div>
</section>

<?php if (!$stores): ?>
  <section class="card"><p class="muted">No stores found.</p></section>
<?php endif; ?>

<?php foreach ($stores as $sid => $s):
    $list = $byStore[$sid] ?? [];
    $admins = count(array_filter($list, fn($u) => ($u['role'] ?? '') === 'store_admin'));
    $storeActive = ($s['isActive'] ?? false) === true;
    $storeName   = (string) ($s['storeName'] ?? $sid);
    $rawPlan     = strtolower(trim((string) ($s['plan'] ?? 'basic')));
    $currentPlan = array_key_exists($rawPlan, $PLANS) ? $rawPlan : 'basic';
    $storeConfirm = 'Mark “' . $storeName . '” as ' . ($storeActive ? 'Inactive' : 'Active') . '?';
    $storeTitle   = $storeActive ? 'Set store inactive' : 'Set store active';
    $storeOk      = $storeActive ? 'Set Inactive' : 'Set Active';
?>
  <details class="card store-card">
    <summary>
      <span class="store-name"><?= h($storeName) ?></span>
      <?= $pill($storeActive) ?>
      <span class="muted small"><?= count($list) ?> user<?= count($list) === 1 ? '' : 's' ?> · <?= $admins ?> admin<?= $admins === 1 ? '' : 's' ?></span>
    </summary>
    <p class="muted small">Store ID: <code><?= h($sid) ?></code></p>
    <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin:10px 0;">
      <!-- Toggle Active / Inactive -->
      <form method="post" action="superadmin.php" style="margin:0;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="toggle_store">
        <input type="hidden" name="store_id" value="<?= h($sid) ?>">
        <input type="hidden" name="is_active" value="<?= $storeActive ? '0' : '1' ?>">
        <button type="submit"
                class="btn <?= $storeActive ? 'btn-ghost' : '' ?>"
                data-confirm="<?= h($storeConfirm) ?>"
                data-confirm-title="<?= h($storeTitle) ?>"
                data-confirm-ok="<?= h($storeOk) ?>">
          <?= $storeActive ? 'Set Inactive' : 'Set Active' ?>
        </button>
      </form>

      <!-- Update Current Plan Dropdown -->
      <form method="post" action="superadmin.php" style="display:flex; gap:6px; align-items:center; margin:0;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_plan">
        <input type="hidden" name="store_id" value="<?= h($sid) ?>">
        <label class="muted small" for="plan-<?= h($sid) ?>">Current Plan:</label>
        <select id="plan-<?= h($sid) ?>" name="plan" onchange="this.form.submit()">
          <?php foreach ($PLANS as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $currentPlan === $key ? 'selected' : '' ?>>
              <?= h($label) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
    <?php $userRows($list); ?>
  </details>
<?php endforeach; ?>

<?php if ($orphans): ?>
  <details class="card store-card">
    <summary><span class="store-name">Users without a valid store</span>
      <span class="muted small"><?= count($orphans) ?> user<?= count($orphans) === 1 ? '' : 's' ?></span></summary>
    <p class="muted small">These users have no <code>storeId</code>, or it points to a store that doesn't exist.</p>
    <?php $userRows($orphans); ?>
  </details>
<?php endif; ?>
<?php endif; ?>
<?php page_footer();