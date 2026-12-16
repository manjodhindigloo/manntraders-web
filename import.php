<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
$user = require_admin();
require_post_csrf();
@set_time_limit(600);

$imp = $_SESSION['import'] ?? null;
if (!$imp || empty($imp['products'])) {
    flash('error', 'Nothing to upload. Please choose a file first.');
    redirect('upload.php');
}

$fb = firebase();
$storeId = $user['storeId'];
$listPath = 'stores/' . rawurlencode($storeId) . '/products';

try {
    $token = id_token();

    // 1. Load existing products once (only the fields we need).
    $existing = $fb->listDocuments($listPath, $token, ['modelNumber', 'name', 'sellingPrice', 'purchasePrice']);

    // Index by doc id AND normalized model number, remembering the REAL doc id.
    $byKey = [];
    foreach ($existing as $docId => $data) {
        $docId = (string) $docId; // PHP turns numeric keys like "3011411" into ints
        $byKey[$docId] = $docId;
        $m = (string) ($data['modelNumber'] ?? '');
        if ($m !== '') {
            $byKey[ProductImport::normalizeDocId($m)] = $docId;
        }
    }

    // 2. Split into new vs already existing.
    $new = [];
    $conflicts = [];
    foreach ($imp['products'] as $p) {
        $hit = $byKey[$p['docId']] ?? null;
        if ($hit !== null) {
            $old = $existing[$hit];
            $conflicts[] = [
                'existingDocId' => (string) $hit,
                'product' => $p,
                'old' => [
                    'name' => (string) ($old['name'] ?? ''),
                    'sellingPrice' => (string) ($old['sellingPrice'] ?? ''),
                    'purchasePrice' => (string) ($old['purchasePrice'] ?? ''),
                ],
            ];
        } else {
            $new[] = $p;
        }
    }

    // 3. Write new products in batches (each batch is all-or-nothing).
    $added = 0;
    $failed = null;
    foreach (array_chunk($new, 200) as $chunk) {
        $writes = array_map(fn($p) => ProductImport::createWrite($fb, $storeId, $p), $chunk);
        try {
            $fb->commit($writes, id_token());
            $added += count($chunk);
        } catch (FirebaseException $e) {
            $failed = $e;
            break;
        }
    }
} catch (FirebaseException $e) {
    $msg = $e->fbCode === 'PERMISSION_DENIED'
        ? 'Permission denied by Firebase. Your account or store may have been disabled, or you are not a store admin.'
        : 'Could not upload: ' . $e->getMessage();
    flash('error', $msg);
    redirect('upload.php');
}

$_SESSION['result'] = [
    'file'      => $imp['file'],
    'total'     => count($imp['products']),
    'added'     => $added,
    'notAdded'  => count($new) - $added,
    'error'     => $failed ? ($failed->fbCode === 'PERMISSION_DENIED'
                      ? 'Permission denied by Firebase while saving.'
                      : $failed->getMessage()) : null,
    'conflicts' => $conflicts,
    'updated'   => 0,
    'errorsInFile' => count($imp['errors']),
];
unset($_SESSION['import']);
store()->clearCache();
redirect('results.php');
