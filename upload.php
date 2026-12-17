<?php
declare(strict_types=1);
// The old "Bulk upload" page was replaced by "Add/Update Bulk Products".
require __DIR__ . '/src/bootstrap.php';
require_admin();
redirect('pricelists.php');
