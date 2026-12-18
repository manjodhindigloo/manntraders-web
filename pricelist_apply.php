<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
require_post_csrf();
@set_time_limit(600);

$pl = $_SESSION['pl'] ?? null;
$plan = $pl['plan'] ?? null;
if (!$pl || !$plan) {
    flash('error', 'Nothing to apply. Please upload the price list again.');
    redirect('pricelists.php');
}

$pick = function (string $key) use ($plan) {
    $out = [];
    foreach (array_unique(array_map('intval', (array) ($_POST[$key] ?? []))) as $i) {
        if (isset($plan[$key][$i])) $out[] = $plan[$key][$i];
    }
    return $out;
};
$new = $pick('new');
$changed = $pick('changed');
if (!$new && !$changed) {
    flash('error', 'No changes were selected.');
    redirect('pricelist_preview.php');
}

$r = store()->applyPriceList($new, $changed);

// remember the markup used for next time
$profile = PriceList::profile($user['uid'], (string) $pl['profile']);
if ($profile) {
    $profile['markup'] = $plan['markup'];
    $profile['sellingMode'] = $plan['mode'] ?? 'markup';
    if (isset($plan['skipSheets'])) $profile['skipSheets'] = $plan['skipSheets'];
    if (isset($plan['skipCategories'])) $profile['skipCategories'] = $plan['skipCategories'];
    if (isset($plan['fixCategories'])) $profile['fixCategories'] = (bool) $plan['fixCategories'];
    $profile['lastUsed'] = date('c');
    try { PriceList::saveProfile($user['uid'], $profile); } catch (Throwable $e) { /* not critical */ }
}

$catFixed = count(array_filter($changed, fn($c) => !empty($c['catChange'])));
$msg = "{$r['created']} new product" . ($r['created'] === 1 ? '' : 's') . " added, {$r['updated']} product" . ($r['updated'] === 1 ? '' : 's') . ' updated'
    . ($catFixed && !$r['error'] ? " ({$catFixed} with a new category)" : '') . '.';
if ($r['error']) {
    flash('error', $msg . ' Then stopped: ' . $r['error'] . ' Upload the same list again to finish — already-updated products will show as up to date.');
} else {
    flash('success', $msg);
    unset($_SESSION['pl']);
}
redirect('products.php?brand=' . urlencode($profile['brand'] ?? ''));
