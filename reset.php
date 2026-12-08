<?php
require __DIR__ . '/lib.php';
header('Referrer-Policy: no-referrer');   // keep the token out of Referer headers
header('Cache-Control: no-store');

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$user = null;
try { $user = reset_token_user($token); } catch (Throwable $e) { error_log('Reset lookup failed: ' . $e->getMessage()); }

$errors = [];
$done = false;

if ($user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $password  = (string)($_POST['password'] ?? '');
    $password2 = (string)($_POST['password2'] ?? '');
    if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';
    elseif (strlen($password) > 72) $errors[] = 'Password must be 72 characters or fewer.';
    elseif ($password !== $password2) $errors[] = 'The two passwords do not match.';

    if (!$errors) {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            // Deleting the token first makes it single use even if the form is submitted twice at once.
            $del = $pdo->prepare('DELETE FROM password_resets WHERE token_hash = ?');
            $del->execute([hash('sha256', $token)]);
            if ($del->rowCount() !== 1) { $pdo->rollBack(); $user = null; }
            else {
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$user['id']]);   // invalidate any other tokens
                $pdo->commit();
                $done = true;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Password reset failed: ' . $e->getMessage());
            $errors[] = 'Something went wrong. Please try again.';
        }
    }
}

page_header('Reset password');
?>
<h1>Reset your password</h1>
<?php if ($done): ?>
  <div class="box ok">Your password has been changed. You can now <a href="login.php">log in</a>.</div>
<?php elseif (!$user): ?>
  <div class="box err">This reset link is invalid or has expired. <a href="forgot.php">Request a new one</a>.</div>
<?php else: ?>
  <?php if ($errors): ?><div class="box err"><ul><?php foreach ($errors as $e) echo '<li>' . h($e) . '</li>'; ?></ul></div><?php endif; ?>
  <p>Choose a new password for the account <strong><?= h($user['username']) ?></strong>.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <div class="row">
      <label>New password (8+ characters) <input type="password" name="password" required autofocus autocomplete="new-password"></label>
      <label>Confirm password <input type="password" name="password2" required autocomplete="new-password"></label>
    </div>
    <button type="submit">Change password</button>
  </form>
<?php endif; ?>
<?php page_footer();
