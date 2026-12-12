<?php
// User management (administrators only): every account on the site, whatever its role.
// Nothing is deleted: "remove" sets users.deleted_at and "suspend" sets users.suspended_at; both can be undone.
require __DIR__ . '/lib.php';
require_role('admin');
if (($_SESSION['role'] ?? '') !== 'admin') exit;
$pdo = db();
ensure_user_columns();
$me = current_judge();
if (!$me) { header('Location: login.php?as=admin'); exit; }

const USER_ROLES = ['contestant' => 'Entrant', 'judge' => 'Judge', 'admin' => 'Administrator'];
const PER_PAGE = 25;

/** Redirect back to the list or detail page (keeping the filters) with a message shown once. */
function users_redirect(string $msg, string $to = 'users.php', bool $error = false): never {
    $_SESSION['flash_users'] = [$msg, $error];
    header('Location: ' . $to);
    exit;
}

/** Why this change would leave the site without a working administrator, or null if it is safe. */
function admin_guard(PDO $pdo, array $target, array $me, string $what): ?string {
    if ((int)$target['id'] === (int)$me['id']) {
        return 'You cannot ' . $what . ' your own account. Ask another administrator to do it.';
    }
    if ($target['role'] === 'admin' && $target['deleted_at'] === null && empty($target['suspended_at'])) {
        $others = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND deleted_at IS NULL AND suspended_at IS NULL AND id <> " . (int)$target['id'])->fetchColumn();
        if ($others < 1) return 'There must be at least one active administrator.';
    }
    return null;
}

function find_user(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function user_status(array $u): string {
    if ($u['deleted_at'] !== null) return 'Removed';
    if (!empty($u['suspended_at'])) return 'Suspended';
    return 'Active';
}

/** Query string for the list page, keeping the current search, filters and page. */
function list_url(array $over = []): string {
    $q = array_filter(array_merge([
        'q' => $_GET['q'] ?? '', 'role' => $_GET['role'] ?? '', 'status' => $_GET['status'] ?? '', 'page' => $_GET['page'] ?? '',
    ], $over), fn($v) => $v !== '' && $v !== null);
    return 'users.php' . ($q ? '?' . http_build_query($q) : '');
}

// ---------- actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $back = 'users.php?id=' . $id;
    $u = find_user($pdo, $id);
    if (!$u) users_redirect('That user was not found.', 'users.php', true);
    $fullName = trim($u['first_name'] . ' ' . $u['last_name']);

    switch ($action) {
        case 'edit':
            $v = [];
            foreach (['first_name', 'last_name', 'email', 'username', 'phone'] as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
            $v['email'] = strtolower($v['email']);
            $errs = [];
            if ($v['first_name'] === '' || mb_strlen($v['first_name']) > 80) $errs[] = 'Please enter a first name (80 characters at most).';
            if ($v['last_name'] === '' || mb_strlen($v['last_name']) > 80) $errs[] = 'Please enter a last name (80 characters at most).';
            if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL) || strlen($v['email']) > 190) $errs[] = 'Please enter a valid email address.';
            if (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $v['username'])) $errs[] = 'Username must be 3-40 characters: letters, numbers, dot, dash or underscore.';
            if (mb_strlen($v['phone']) > 40) $errs[] = 'Phone number is too long (40 characters at most).';
            if ($errs) users_redirect(implode(' ', $errs), $back, true);
            try {
                $pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, email = ?, username = ?, phone = ? WHERE id = ?')
                    ->execute([$v['first_name'], $v['last_name'], $v['email'], $v['username'], $v['phone'], $id]);
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    users_redirect(stripos($e->getMessage(), 'username') !== false ? 'That username is already taken.' : 'Another account already uses that email address.', $back, true);
                }
                error_log($e->getMessage());
                users_redirect('Something went wrong saving the changes. Please try again.', $back, true);
            }
            users_redirect('Details saved.', $back);

        case 'role':
            $role = (string)($_POST['role'] ?? '');
            if (!isset(USER_ROLES[$role])) users_redirect('Unknown role.', $back, true);
            if ($role === $u['role']) users_redirect('The role was not changed.', $back);
            if ($err = admin_guard($pdo, $u, $me, 'change the role of')) users_redirect($err, $back, true);
            $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
            if ($role === 'admin') {   // same rule as admins.php: administrators have no judge assignments
                $pdo->prepare('UPDATE judge_assignments SET removed_at = NOW() WHERE person_id = ? AND removed_at IS NULL')->execute([$id]);
            }
            users_redirect($fullName . ' is now ' . strtolower(USER_ROLES[$role]) . (in_array($role, ['judge'], true) ? '. Assign them to contests on the Judges page.' : '.'), $back);

        case 'suspend':
            if ($u['deleted_at'] !== null) users_redirect('Restore this account before suspending it.', $back, true);
            if ($err = admin_guard($pdo, $u, $me, 'suspend')) users_redirect($err, $back, true);
            $pdo->prepare('UPDATE users SET suspended_at = COALESCE(suspended_at, NOW()) WHERE id = ?')->execute([$id]);
            users_redirect($fullName . ' is suspended and can no longer log in.', $back);

        case 'activate':
            $pdo->prepare('UPDATE users SET suspended_at = NULL WHERE id = ?')->execute([$id]);
            users_redirect($fullName . ' is active again.', $back);

        case 'remove':
            if ($err = admin_guard($pdo, $u, $me, 'remove')) users_redirect($err, $back, true);
            $pdo->prepare('UPDATE users SET deleted_at = COALESCE(deleted_at, NOW()) WHERE id = ?')->execute([$id]);
            users_redirect($fullName . ' is removed. Their entries and scores are kept, and the account can be restored.', $back);

        case 'restore':
            $pdo->prepare('UPDATE users SET deleted_at = NULL WHERE id = ?')->execute([$id]);
            users_redirect($fullName . ' is restored.', $back);

        case 'setpw':
            $pw = (string)($_POST['password'] ?? '');
            if ($u['deleted_at'] !== null) users_redirect('Restore this account before changing its password.', $back, true);
            if (strlen($pw) < 8 || strlen($pw) > 72) users_redirect('New password must be 8-72 characters.', $back, true);
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
            ensure_reset_table();
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$id]);   // any emailed link is now void
            users_redirect('Password updated. Pass it on to ' . $fullName . ' securely.', $back);

        case 'resetmail':
            if ($u['deleted_at'] !== null) users_redirect('Restore this account before sending a reset email.', $back, true);
            if (send_password_reset($u)) users_redirect('A password reset email was sent to ' . $u['email'] . '.', $back);
            users_redirect('The email could not be sent. Check the mail settings in config.php, or set a password directly below.', $back, true);
    }
    users_redirect('Unknown action.', 'users.php', true);
}

$flash = $_SESSION['flash_users'] ?? null;
unset($_SESSION['flash_users']);

// ---------- detail page ----------
$viewId = (int)($_GET['id'] ?? 0);
if ($viewId > 0) {
    $u = find_user($pdo, $viewId);
    if (!$u) { http_response_code(404); }
    page_header('User', admin_nav());
    ?>
<p class="note"><a href="<?= h(list_url(['id' => null])) ?>">&larr; All users</a></p>
<?php if ($flash): ?><div class="box <?= $flash[1] ? 'err' : 'ok' ?>"><?= h($flash[0]) ?></div><?php endif; ?>
<?php if (!$u): ?>
  <h1>User not found</h1>
<?php else:
    $isMe = (int)$u['id'] === (int)$me['id'];
    $st = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE person_id = ?');
    $st->execute([$u['id']]);
    $entryCount = (int)$st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM judge_assignments WHERE person_id = ? AND removed_at IS NULL');
    $st->execute([$u['id']]);
    $assignCount = (int)$st->fetchColumn();
    $status = user_status($u);
?>
  <h1><?= h($u['first_name'] . ' ' . $u['last_name']) ?><?= $isMe ? ' (you)' : '' ?></h1>
  <div class="tablewrap"><table style="max-width:640px">
    <tr><th>Status</th><td><?= h($status) ?><?php
        if ($u['deleted_at'] !== null) echo ' since ' . h($u['deleted_at']);
        elseif (!empty($u['suspended_at'])) echo ' since ' . h($u['suspended_at']); ?></td></tr>
    <tr><th>Role</th><td><?= h(USER_ROLES[$u['role']] ?? $u['role']) ?></td></tr>
    <tr><th>Username</th><td><?= h($u['username']) ?></td></tr>
    <tr><th>Email</th><td><?= h($u['email']) ?></td></tr>
    <tr><th>Phone</th><td><?= h($u['phone']) ?></td></tr>
    <tr><th>Joined</th><td><?= h($u['created_at']) ?></td></tr>
    <tr><th>Entries</th><td><?= $entryCount ?></td></tr>
    <?php if ($u['role'] === 'judge'): ?><tr><th>Contest assignments</th><td><?= $assignCount ?> (<a href="judges.php">manage on the Judges page</a>)</td></tr><?php endif; ?>
  </table></div>

  <h2>Edit details</h2>
  <form method="post" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    <div class="row">
      <label>First name <input name="first_name" required maxlength="80" value="<?= h($u['first_name']) ?>"></label>
      <label>Last name <input name="last_name" required maxlength="80" value="<?= h($u['last_name']) ?>"></label>
    </div>
    <div class="row">
      <label>Email <input type="email" name="email" required maxlength="190" value="<?= h($u['email']) ?>"></label>
      <label>Username <input name="username" required maxlength="40" value="<?= h($u['username']) ?>"></label>
    </div>
    <label>Phone <input name="phone" maxlength="40" value="<?= h($u['phone']) ?>"></label>
    <button type="submit">Save details</button>
  </form>

  <h2>Role and access</h2>
  <?php if ($isMe): ?>
    <p class="note">This is your own account, so you cannot change its role, suspend it or remove it. Ask another administrator.</p>
  <?php else: ?>
  <form method="post" onsubmit="return confirm('Change this user\'s role?');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    <label>Role
      <select name="role">
        <?php foreach (USER_ROLES as $k => $label): ?><option value="<?= h($k) ?>"<?= $k === $u['role'] ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select>
    </label>
    <p class="note">Entrants submit poems. Judges score the contests they are assigned to. Administrators manage everything and keep no judge assignments.</p>
    <button type="submit">Change role</button>
  </form>

  <p></p>
  <?php if ($u['deleted_at'] === null): ?>
    <form method="post" style="display:inline-block;margin-right:8px"<?= empty($u['suspended_at']) ? ' onsubmit="return confirm(\'Suspend this account? They will not be able to log in.\');"' : '' ?>>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= empty($u['suspended_at']) ? 'suspend' : 'activate' ?>"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
      <button type="submit"><?= empty($u['suspended_at']) ? 'Suspend account' : 'Activate account' ?></button>
    </form>
  <?php endif; ?>
  <form method="post" style="display:inline-block" onsubmit="return confirm('<?= $u['deleted_at'] === null ? 'Remove this account? Nothing is deleted; it can be restored later.' : 'Restore this account?' ?>');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $u['deleted_at'] === null ? 'remove' : 'restore' ?>"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    <button type="submit" class="<?= $u['deleted_at'] === null ? 'danger' : '' ?>"><?= $u['deleted_at'] === null ? 'Remove account' : 'Restore account' ?></button>
  </form>
  <?php endif; ?>

  <?php if ($u['deleted_at'] === null): ?>
  <h2>Password</h2>
  <form method="post" onsubmit="return confirm('Email a password reset link to <?= h(addslashes($u['email'])) ?>?');">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="resetmail"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    <p class="note" style="margin-top:0">Sends the same single-use reset link the user would get from "Forgot your password?".</p>
    <button type="submit">Email reset link</button>
  </form>
  <p></p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="setpw"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
    <label>Or set a new password directly (8-72 characters) <input type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label>
    <button type="submit">Set password</button>
  </form>
  <?php endif; ?>
<?php endif;
    page_footer();
    exit;
}

// ---------- list page ----------
$q      = trim((string)($_GET['q'] ?? ''));
$role   = (string)($_GET['role'] ?? '');
$status = (string)($_GET['status'] ?? '');
if (!isset(USER_ROLES[$role])) $role = '';
if (!in_array($status, ['active', 'suspended', 'removed'], true)) $status = '';
$pageNo = max(1, (int)($_GET['page'] ?? 1));

$where = []; $args = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '\\%_') . '%';
    $where[] = "(username LIKE ? OR email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR CONCAT(first_name, ' ', last_name) LIKE ?)";
    array_push($args, $like, $like, $like, $like, $like);
}
if ($role !== '') { $where[] = 'role = ?'; $args[] = $role; }
if ($status === 'active')    $where[] = 'deleted_at IS NULL AND suspended_at IS NULL';
if ($status === 'suspended') $where[] = 'deleted_at IS NULL AND suspended_at IS NOT NULL';
if ($status === 'removed')   $where[] = 'deleted_at IS NOT NULL';
$cond = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$st = $pdo->prepare('SELECT COUNT(*) FROM users' . $cond);
$st->execute($args);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / PER_PAGE));
$pageNo = min($pageNo, $pages);

$st = $pdo->prepare('SELECT id, username, first_name, last_name, email, role, deleted_at, suspended_at, created_at FROM users' . $cond
    . ' ORDER BY last_name, first_name, id LIMIT ' . PER_PAGE . ' OFFSET ' . (($pageNo - 1) * PER_PAGE));
$st->execute($args);
$users = $st->fetchAll();

$counts = $pdo->query("SELECT role, COUNT(*) c FROM users WHERE deleted_at IS NULL GROUP BY role")->fetchAll(PDO::FETCH_KEY_PAIR);

page_header('Users', admin_nav());
?>
<h1>Users (<?= $total ?>)</h1>
<p class="note">Everyone with an account: <?= (int)($counts['contestant'] ?? 0) ?> entrants, <?= (int)($counts['judge'] ?? 0) ?> judges, <?= (int)($counts['admin'] ?? 0) ?> administrators (not counting removed accounts). Nothing is deleted: removed accounts keep their entries and can be restored.</p>
<?php if ($flash): ?><div class="box <?= $flash[1] ? 'err' : 'ok' ?>"><?= h($flash[0]) ?></div><?php endif; ?>

<form method="get" style="max-width:none">
  <div class="row">
    <label>Search <input type="search" name="q" value="<?= h($q) ?>" placeholder="Name, username or email"></label>
    <label>Role
      <select name="role"><option value="">All roles</option>
        <?php foreach (USER_ROLES as $k => $label): ?><option value="<?= h($k) ?>"<?= $k === $role ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select></label>
    <label>Status
      <select name="status"><option value="">All</option>
        <?php foreach (['active' => 'Active', 'suspended' => 'Suspended', 'removed' => 'Removed'] as $k => $label): ?><option value="<?= h($k) ?>"<?= $k === $status ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select></label>
  </div>
  <button type="submit">Filter</button>
  <?php if ($q !== '' || $role !== '' || $status !== ''): ?><a class="btn alt" href="users.php">Clear</a><?php endif; ?>
</form>
<p></p>

<div class="tablewrap">
<table>
  <tr><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th><th>Joined</th><th></th></tr>
  <?php foreach ($users as $r): ?>
  <tr>
    <td><?= h($r['first_name'] . ' ' . $r['last_name']) ?><?= (int)$r['id'] === (int)$me['id'] ? ' (you)' : '' ?></td>
    <td><?= h($r['username']) ?></td>
    <td><?= h($r['email']) ?></td>
    <td><?= h(USER_ROLES[$r['role']] ?? $r['role']) ?></td>
    <td><?= h(user_status($r)) ?></td>
    <td><?= h(substr((string)$r['created_at'], 0, 10)) ?></td>
    <td><a href="<?= h(list_url(['id' => (string)$r['id']])) ?>">Manage</a></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$users): ?><tr><td colspan="7">No users match.</td></tr><?php endif; ?>
</table>
</div>

<?php if ($pages > 1): ?>
<p class="note">
  Page <?= $pageNo ?> of <?= $pages ?>
  <?php if ($pageNo > 1): ?> &middot; <a href="<?= h(list_url(['page' => (string)($pageNo - 1)])) ?>">Previous</a><?php endif; ?>
  <?php if ($pageNo < $pages): ?> &middot; <a href="<?= h(list_url(['page' => (string)($pageNo + 1)])) ?>">Next</a><?php endif; ?>
</p>
<?php endif; ?>
<p class="note">To create a new administrator account, use the <a href="admins.php">Admins</a> page.</p>
<?php page_footer();
