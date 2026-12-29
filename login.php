<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

if (!empty($_SESSION['user'])) {
    redirect(home_page());
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_post_csrf();
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    // simple brute-force brake per session
    $_SESSION['login_fails'] = $_SESSION['login_fails'] ?? 0;
    if ($_SESSION['login_fails'] >= 5 && time() - ($_SESSION['login_last_fail'] ?? 0) < 60) {
        $error = 'Too many attempts. Please wait a minute and try again.';
    } elseif ($email === '' || $password === '') {
        $error = 'Enter your email and password.';
    } else {
        try {
            $auth = firebase()->signIn($email, $password);
            [$ok, $profile] = load_profile($auth['uid'], $auth['idToken']);
            if (!$ok) {
                $error = $profile;
            } else {
                session_regenerate_id(true);
                $_SESSION['login_fails'] = 0;
                $_SESSION['user'] = $profile + [
                    'uid'          => $auth['uid'],
                    'email'        => $email,
                    'idToken'      => $auth['idToken'],
                    'refreshToken' => $auth['refreshToken'],
                    'expiresAt'    => time() + $auth['expiresIn'],
                ];
                redirect("dashboard.php");
            }
        } catch (FirebaseException $e) {
            $_SESSION['login_fails']++;
            $_SESSION['login_last_fail'] = time();
            $error = match (true) {
                in_array($e->fbCode, ['INVALID_LOGIN_CREDENTIALS', 'INVALID_PASSWORD', 'EMAIL_NOT_FOUND', 'INVALID_EMAIL'], true)
                    => 'Incorrect email or password.',
                $e->fbCode === 'USER_DISABLED' => 'This account has been disabled.',
                $e->fbCode === 'TOO_MANY_ATTEMPTS_TRY_LATER' => 'Too many attempts. Please try again later.',
                $e->fbCode === 'PERMISSION_DENIED' && str_contains($e->getMessage(), 'blocked')
                    => 'Server setup problem: this API key is restricted and blocks requests from this server. Google says: ' . $e->getMessage(),
                $e->fbCode === 'PERMISSION_DENIED' => 'Your account does not have access. Please contact your super admin.',
                str_contains($e->getMessage(), 'API key') || $e->fbCode === 'API_KEY_INVALID'
                    => 'Server setup problem with the Firebase API key in config.php. Google says: ' . $e->getMessage(),
                default => 'Login failed: ' . $e->getMessage(),
            };
        }
    }
}

page_header('Log in');
?>
<section class="card narrow">
  <h1>Log in</h1>
  <p class="muted">Use the same email and password you use in the mobile app.</p>
  <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
  <form method="post" autocomplete="on">
    <?= csrf_field() ?>
    <label>Email
      <input type="email" name="email" value="<?= h($email) ?>" required autofocus>
    </label>
    <label for="password" class="pw-label">Password</label>
    <div class="pw-field">
      <input type="password" name="password" id="password" required autocomplete="current-password" autocapitalize="none" spellcheck="false">
      <button type="button" class="pw-toggle" aria-label="Show password" title="Show password" aria-controls="password" hidden>
        <svg class="eye" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="eye-slash" d="M4 4l16 16"/></svg>
      </button>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Log in</button>
  </form>
</section>
<?php
page_footer();
