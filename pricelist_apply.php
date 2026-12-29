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

// The session holds only the latest preview. If another list was opened or this one was
// recalculated since (e.g. in a second tab), the ticked row numbers belong to a different plan.
if (!hash_equals((string) ($plan['id'] ?? ''), (string) ($_POST['plan_id'] ?? '')) || empty($plan['id'])) {
    flash('error', 'Nothing was saved: another price list or preview was opened after this one (perhaps in another tab). This is the latest preview — check it and apply again, or upload your list again.');
    redirect('pricelist_preview.php');
}
// PHP silently drops fields beyond max_input_vars; never apply part of what was ticked.
if (empty($_POST['form_end'])) {
    flash('error', 'Nothing was saved: too many rows were ticked for your server to receive at once. Turn on JavaScript or update your browser, or raise max_input_vars in your hosting panel’s PHP settings.');
    redirect('pricelist_preview.php');
}

// Ticked rows arrive as one "0,1,2" field (packed by assets/app.js), or as one field per row without JavaScript.
$pick = function (string $key) use ($plan) {
    $rows = isset($_POST[$key . '_rows'])
        ? array_filter(explode(',', (string) $_POST[$key . '_rows']), 'ctype_digit')
        : (array) ($_POST[$key] ?? []);
    $out = [];
    foreach (array_unique(array_map('intval', $rows)) as $i) {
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
