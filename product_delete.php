<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
require_admin();
require_post_csrf();

$ids = array_map('strval', (array) ($_POST['ids'] ?? []));
$back = (string) ($_POST['back'] ?? 'products.php');
if (!preg_match('/^products\.php(\?[^\r\n]*)?$/', $back)) {
    $back = 'products.php'; // only allow local redirects
}

if (!$ids) {
    flash('error', 'No products selected.');
    redirect($back);
}
try {
    $n = store()->deleteProducts($ids);
    flash('success', "$n product" . ($n === 1 ? '' : 's') . ' deleted.');
} catch (Throwable $e) {
    flash('error', 'Delete failed: ' . fb_error($e));
}
redirect($back);
