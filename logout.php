<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

$_SESSION = [];
session_regenerate_id(true);
flash('success', 'You have been logged out.');
redirect('login.php');
