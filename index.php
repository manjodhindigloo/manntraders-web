<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

redirect(empty($_SESSION['user']) ? 'login.php' : 'dashboard.php');
