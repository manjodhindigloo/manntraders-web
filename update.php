<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
require_post_csrf();
@set_time_limit(600);

$r = $_SESSION['result'] ?? null;
if (!$r || empty($r['conflicts'])) {
    redirect('upload.php');
}

$picked = array_unique(array_map('intval', (array) ($_POST['pick'] ?? [])));
$rows = [];
foreach ($picked as $i) {
    if (isset($r['conflicts'][$i])) {
        $rows[] = $r['conflicts'][$i];
    }
}
if (!$rows) {
    flash('error', 'No products were selected.');
    redirect('results.php');
}

$fb = firebase();
$updated = 0;
try {
    foreach (array_chunk($rows, 200) as $chunk) {
        $writes = array_map(
            fn($c) => ProductImport::updateWrite($fb, $user['storeId'], (string) $c['existingDocId'], $c['product']),
            $chunk
        );
        $fb->commit($writes, id_token());
        $updated += count($chunk);
    }
    flash('success', "$updated existing product" . ($updated === 1 ? '' : 's') . ' updated.');
} catch (FirebaseException $e) {
    $msg = $e->fbCode === 'PERMISSION_DENIED'
        ? 'Permission denied by Firebase. (Very old products without a "createdAt" date cannot be updated under the current security rules — edit those in the app.)'
        : $e->getMessage();
    flash('error', "Updated $updated, then stopped: $msg");
}

$_SESSION['result']['updated'] = $updated;
store()->clearCache();
redirect('results.php');
