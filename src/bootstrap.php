<?php
declare(strict_types=1);

// ---------------------------------------------------------------------------
// Common setup: config, secure session, helpers, auth guard, layout.
// ---------------------------------------------------------------------------

require_once __DIR__ . '/FirebaseClient.php';
require_once __DIR__ . '/SheetReader.php';
require_once __DIR__ . '/XlsReader.php';
require_once __DIR__ . '/ProductImport.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/PdfTable.php';
require_once __DIR__ . '/PriceList.php';

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Setup needed: copy config.sample.php to config.php and add your Firebase Web API key.');
}
$CONFIG = require $configFile;
// Site name. Older config.php files still say "Mann Traders …" — use the new name for those.
if (trim((string) ($CONFIG['app_name'] ?? '')) === '' || stripos((string) $CONFIG['app_name'], 'Mann Traders') !== false) {
    $CONFIG['app_name'] = 'Inventory Management';
}

// Never print PHP notices/deprecations into pages (they break redirects and
// leak paths). They still go to the server's error log. Set 'debug' => true
// in config.php while developing to see them on screen.
if (empty($CONFIG['debug'])) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
date_default_timezone_set((string) ($CONFIG['timezone'] ?? 'Asia/Kolkata'));
$CONFIG['firebase_api_key'] = trim((string) ($CONFIG['firebase_api_key'] ?? ''), " \t\n\r\0\x0B'\"");
if ($CONFIG['firebase_api_key'] === '' || str_contains($CONFIG['firebase_api_key'], 'PASTE_')) {
    http_response_code(500);
    exit('Setup needed: open config.php (not config.sample.php) and replace PASTE_YOUR_WEB_API_KEY_HERE with your Firebase Web API key.');
}
if (!preg_match('/^AIza[0-9A-Za-z_\-]{35}$/', $CONFIG['firebase_api_key'])) {
    http_response_code(500);
    exit('Setup problem: the firebase_api_key in config.php does not look like a Firebase key. It should start with "AIza" and be 39 characters long. Copy it again from Firebase console -> Project settings -> General -> Web API Key.');
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_name('mt_bulk');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

function cfg(string $key)
{
    global $CONFIG;
    return $CONFIG[$key] ?? null;
}

function firebase(): FirebaseClient
{
    static $fb = null;
    if ($fb === null) {
        $fb = new FirebaseClient(
            (string) cfg('firebase_api_key'),
            (string) cfg('firebase_project_id'),
            (string) cfg('auth_base'),
            (string) cfg('token_base'),
            (string) cfg('firestore_base')
        );
    }
    return $fb;
}

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function require_post_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST'
        || !hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid or expired form. Please go back, refresh the page and try again.');
    }
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

/** Returns the logged-in user (store admin or store staff), or redirects to login. */
function require_login(): array
{
    if (empty($_SESSION['user'])) {
        redirect('login.php');
    }
    // Super admins have no store, so the store pages can't work for them.
    if (!empty($_SESSION['user']['isSuperAdmin']) && basename((string) $_SERVER['SCRIPT_NAME']) !== 'superadmin.php') {
        redirect('superadmin.php');
    }
    return $_SESSION['user'];
}

/** Only super admins may continue. */
function require_super_admin(): array
{
    if (empty($_SESSION['user'])) {
        redirect('login.php');
    }
    if (empty($_SESSION['user']['isSuperAdmin'])) {
        flash('error', 'Only super admins can open that page.');
        redirect('dashboard.php');
    }
    return $_SESSION['user'];
}

function home_page(): string
{
    return !empty($_SESSION['user']['isSuperAdmin']) ? 'superadmin.php' : 'dashboard.php';
}

/** Same as require_login() but only store admins may continue (like the app's isAdmin). */
function require_admin(): array
{
    $u = require_login();
    if (empty($u['isAdmin'])) {
        flash('error', 'Only store admins can do that.');
        redirect('dashboard.php');
    }
    return $u;
}

/** Is the Scan QR page switched on? ('show_scan' in config.php, off by default) */
function scan_enabled(): bool
{
    return !empty(cfg('show_scan'));
}

/** Temporary "Fix Built In Hob spellings" clean-up button — hidden unless 'show_fix_spellings' => true. */
function fix_spellings_enabled(): bool
{
    return !empty(cfg('show_fix_spellings'));
}

function is_admin(): bool
{
    return !empty($_SESSION['user']['isAdmin']);
}

function store(): Store
{
    static $st = null;
    if ($st === null) {
        $u = require_login();
        $st = new Store(firebase(), $u['storeId'], fn() => id_token(), dirname(__DIR__) . '/cache');
    }
    return $st;
}

/** Friendly text for a Firebase error. */
function fb_error(Throwable $e): string
{
    if ($e instanceof FirebaseException && $e->fbCode === 'PERMISSION_DENIED') {
        return 'Permission denied by Firebase. Your account or store may be disabled, or this action is not allowed by the security rules.';
    }
    return $e->getMessage();
}

/**
 * Returns a valid Firebase ID token for the logged-in user,
 * refreshing it when it is about to expire (tokens last 1 hour).
 */
function id_token(): string
{
    $u = require_login();
    if (time() > ($u['expiresAt'] - 300)) {
        try {
            $r = firebase()->refresh($u['refreshToken']);
        } catch (FirebaseException $e) {
            logout_and_redirect('Your session expired. Please log in again.');
        }
        $_SESSION['user']['idToken'] = $r['idToken'];
        $_SESSION['user']['refreshToken'] = $r['refreshToken'];
        $_SESSION['user']['expiresAt'] = time() + $r['expiresIn'];
        // pick up a renamed store (checked whenever the hourly login token refreshes)
        if ($u['storeId'] !== '') {   // super admins have no store
            try {
                $st = firebase()->getDocument('stores/' . rawurlencode($u['storeId']), $r['idToken']);
                if (!empty($st['storeName'])) $_SESSION['user']['storeName'] = (string) $st['storeName'];
            } catch (Throwable $e) { /* keep the cached name */ }
        }
    }
    return $_SESSION['user']['idToken'];
}

function logout_and_redirect(string $msg = ''): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    if ($msg !== '') {
        flash('error', $msg);
    }
    redirect('login.php');
}

/**
 * Loads users/{uid} and stores/{storeId}; checks the same conditions as the
 * app's AuthGate and firestore.rules (active user, store_admin, active store).
 * Returns [ok(bool), errorMessage|profileArray].
 */
function load_profile(string $uid, string $idToken): array
{
    $fb = firebase();
    $user = $fb->getDocument("users/$uid", $idToken);
    if ($user === null) {
        return [false, 'No user profile found for this account. Ask your super admin to set it up.'];
    }
    if (($user['isActive'] ?? false) !== true) {
        return [false, 'Your account is disabled. Please contact your super admin.'];
    }
    $role = trim((string) ($user['role'] ?? ''));
        if ($role === 'super_admin') {
        // Super admins have no store: they get the "All stores & users" page (superadmin.php).
        return [true, [
            'role'         => $role,
            'storeId'      => '',
            'storeName'    => 'All stores',
            'name'         => (string) ($user['name'] ?? ''),
            'isAdmin'      => false,
            'isSuperAdmin' => true,
        ]];
    }
    $storeId = trim((string) ($user['storeId'] ?? ''));
    if ($storeId === '') {
        return [false, 'Your account is not linked to a store.'];
    }
    $store = $fb->getDocument('stores/' . rawurlencode($storeId), $idToken);
    if ($store === null || ($store['isActive'] ?? false) !== true) {
        return [false, 'Your store is inactive. Please contact your super admin.'];
    }
    return [true, [
        'role'      => $role,
        'storeId'   => $storeId,
        'storeName' => (string) ($store['storeName'] ?? $storeId),
        'name'      => (string) ($user['name'] ?? ''),
        'isAdmin'   => $role === 'store_admin',
    ]];
}

// ---------------------------------------------------------------------------
// Layout
// ---------------------------------------------------------------------------

function page_header(string $title, string $active = ''): void
{
    $u = $_SESSION['user'] ?? null;
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    $nav = [
        'dashboard' => ['dashboard.php', 'Dashboard', false],
        'products'  => ['products.php', 'Products', false],
        'add'       => ['product_edit.php', 'Add product', true],
        'prices'    => ['pricelists.php', 'Add/Update Bulk Products', true],
        'catalog'   => ['catalog.php', 'Brands & categories', true],
        'settings'  => ['settings.php', 'Store settings', true],
        'export'    => ['export.php', 'Export file as .pdf or .xlsx', true],
    ];

    if (!empty($u['isSuperAdmin'])) {
        $nav = ['superadmin' => ['superadmin.php', 'All stores & users', false]];
    } elseif (scan_enabled()) {
        $nav = array_slice($nav, 0, -2, true) + ['scan' => ['scan.php', 'Scan QR', false]] + array_slice($nav, -2, 2, true);
    }
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#1d4ed8">
<title><?= h($title) ?> · <?= h(cfg('app_name')) ?></title>
<link rel="stylesheet" href="assets/style.css?v=11">
</head>
<body>
<header class="topbar">
  <div class="wrap topbar-inner">
    <a class="brand" href="<?= $u ? h(home_page()) : 'login.php' ?>"><span class="logo">IM</span><span class="brand-text"><?= h(cfg('app_name')) ?></span></a>
    <?php if ($u): ?>
      <button class="menu-btn" type="button" aria-label="Menu" onclick="document.body.classList.toggle('nav-open')">☰</button>
      <div class="who">
        <span class="store"><?php if (!empty($u['isAdmin'])): ?><a class="store-link" href="settings.php" title="Store settings"><?= h($u['storeName']) ?></a><?php else: ?><?= h($u['storeName']) ?><?php endif; ?><small><?= !empty($u['isSuperAdmin']) ? 'Super admin' : (!empty($u['isAdmin']) ? 'Store admin' : 'Store staff') ?></small></span>
        <a class="btn btn-ghost btn-sm" href="logout.php" data-confirm="Are you sure you want to log out?" data-confirm-title="Log out" data-confirm-ok="Log out">Log out</a>
      </div>
    <?php endif; ?>
  </div>
  <?php if ($u): ?>
  <nav class="wrap mainnav">
    <?php foreach ($nav as $key => [$href, $label, $adminOnly]):
        if ($adminOnly && empty($u['isAdmin'])) continue; ?>
      <a href="<?= $href ?>" class="<?= $active === $key ? 'active' : '' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
    <a href="logout.php" class="only-mobile" data-confirm="Are you sure you want to log out?" data-confirm-title="Log out" data-confirm-ok="Log out">Log out</a>
  </nav>
  <?php endif; ?>
</header>
<main class="wrap">
<?php foreach ($flashes as $f): ?>
  <div class="alert alert-<?= h($f['type']) ?>"><?= h($f['msg']) ?></div>
<?php endforeach;
}

function page_footer(string $extraScripts = ''): void
{
    ?></main>
<script src="assets/app.js?v=6"></script>
<?= $extraScripts ?>
</body>
</html><?php
}
