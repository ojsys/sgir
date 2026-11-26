<?php
/**
 * Forgot username or password: emails the username plus a one-time reset link.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/recovery.php';
require_once __DIR__ . '/includes/layout.php';

mat_session();
if (mat_user()) {
    mat_redirect(MAT_URL . '/index.php');
}

$error = '';
$sent  = false;
$login = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = trim($_POST['login'] ?? '');

    // Per-session throttle on top of the per-account cooldown
    $_SESSION['mat_recover'] = array_filter($_SESSION['mat_recover'] ?? [], fn($t) => $t > time() - 900);

    if (!mat_check_csrf()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($login === '') {
        $error = 'Enter your username or email address.';
    } elseif (count($_SESSION['mat_recover']) >= 5) {
        $error = 'Too many requests. Please wait 15 minutes and try again.';
    } else {
        $_SESSION['mat_recover'][] = time();
        mat_request_recovery($pdo, $login);
        $sent = true; // Same answer whether or not an account matched
    }
}

mat_header('Forgot username or password');
?>
<div class="auth-card">
  <div class="auth-brand">
    <span class="brand-mark lg">S</span>
    <div>
      <h1>Account recovery</h1>
      <p>Forgot your username or password?</p>
    </div>
  </div>

  <?php if ($sent): ?>
    <div class="alert alert-success">
      If that matches an account with an email address, we've sent it the username and a link to reset the password.
      The link expires in <?= MAT_RESET_TTL ?> minutes. Check your spam folder if it doesn't arrive.
    </div>
    <a class="btn btn-primary btn-block btn-lg" href="<?= MAT_URL ?>/login.php">Back to sign in</a>
  <?php else: ?>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="form">
      <?= mat_csrf_field() ?>
      <label class="field">
        <span>Username or email address</span>
        <input type="text" name="login" value="<?= e($login) ?>" required autofocus autocapitalize="none" autocomplete="username">
      </label>
      <button class="btn btn-primary btn-block btn-lg" type="submit">Email me my username and a reset link</button>
    </form>
    <p class="muted small center">
      Forgot your username too? Enter your email address.<br>
      No email on your account? Ask an administrator to reset your password under Users &amp; Access.
    </p>
    <p class="small center"><a href="<?= MAT_URL ?>/login.php">Back to sign in</a></p>
  <?php endif; ?>
</div>
<?php mat_footer();
