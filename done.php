<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
require_admin();

unset($_SESSION['result'], $_SESSION['import']);
redirect('upload.php');
