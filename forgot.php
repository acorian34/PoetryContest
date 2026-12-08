<?php
require __DIR__ . '/lib.php';

$sent = false;
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $error = 'Please enter a valid email address.';
    } else {
        try {
            ensure_reset_table();
            $st = db()->prepare('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1');
            $st->execute([$email]);
            $u = $st->fetch();
            if ($u) {
                // Do not send more than one email a minute per account.
                $recent = db()->prepare('SELECT 1 FROM password_resets WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE) LIMIT 1');
                $recent->execute([$u['id']]);
                if (!$recent->fetch() && !send_password_reset($u)) error_log('Password reset email could not be sent to user ' . $u['id']);
            }
        } catch (Throwable $e) {
            error_log('Password reset request failed: ' . $e->getMessage());
        }
        $sent = true;   // same answer whether or not the account exists
    }
}

page_header('Forgot password');
?>
<h1>Forgot your password?</h1>
<?php if ($sent): ?>
  <div class="box ok">If an account exists for that email address, we have sent a link to reset the password. The link expires in <?= (int)RESET_TOKEN_MINUTES ?> minutes.</div>
  <p class="note"><a href="login.php">Back to log in</a></p>
<?php else: ?>
  <?php if ($error): ?><div class="box err"><?= h($error) ?></div><?php endif; ?>
  <p>Enter the email address on your account and we will email you a link to choose a new password.</p>
  <form method="post">
    <?= csrf_field() ?>
    <label>Email <input type="email" name="email" required autofocus autocomplete="email" value="<?= h($email) ?>"></label>
    <button type="submit">Send reset link</button>
  </form>
  <p class="note"><a href="login.php">Back to log in</a></p>
<?php endif; ?>
<?php page_footer();
