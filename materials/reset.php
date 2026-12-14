<?php
/**
 * Choose a new password from an emailed one-time link.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/recovery.php';
require_once __DIR__ . '/includes/layout.php';

mat_session();
header('Referrer-Policy: no-referrer'); // keep the token out of Referer headers

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$reset = mat_find_reset($pdo, $token);
$error = '';
$welcome = isset($_GET['welcome']) || isset($_POST['welcome']);

if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pw  = $_POST['password'] ?? '';
    $pw2 = $_POST['password2'] ?? '';
    if (!mat_check_csrf()) {
        $error = 'Your session expired. Please try again.';
    } elseif (strlen($pw) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($pw !== $pw2) {
        $error = 'The two passwords do not match.';
    } else {
        mat_complete_reset($pdo, $reset, $pw);
        mat_logout(); // drop any session in this browser before signing in fresh
        mat_redirect(MAT_URL . '/login.php?reset=1');
    }
}

mat_header('Reset password');
?>
<div class="auth-card">
  <div class="auth-brand">
    <span class="brand-mark lg">S</span>
    <div>
      <h1><?= $welcome ? 'Welcome! Set your password' : 'Choose a new password' ?></h1>
      <p><?= $reset ? 'For username ' . e($reset['username']) : 'Reset link' ?></p>
    </div>
  </div>

  <?php if (!$reset): ?>
    <div class="alert alert-error">This reset link is invalid, has expired or has already been used.</div>
    <a class="btn btn-primary btn-block btn-lg" href="<?= MAT_URL ?>/forgot.php">Request a new link</a>
  <?php else: ?>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="form" action="<?= MAT_URL ?>/reset.php">
      <?= mat_csrf_field() ?>
      <input type="hidden" name="token" value="<?= e($token) ?>">
      <?php if ($welcome): ?><input type="hidden" name="welcome" value="1"><?php endif; ?>
      <input type="text" name="username" value="<?= e($reset['username']) ?>" autocomplete="username" hidden>
      <div class="grid-2">
        <label class="field"><span>New password</span><input type="password" name="password" minlength="8" required autofocus autocomplete="new-password"></label>
        <label class="field"><span>Confirm password</span><input type="password" name="password2" minlength="8" required autocomplete="new-password"></label>
      </div>
      <button class="btn btn-primary btn-block btn-lg" type="submit">Set new password</button>
    </form>
  <?php endif; ?>
</div>
<?php mat_footer();
