<?php
require __DIR__ . '/lib.php';
require_role('admin');
ensure_announcements_table();
$pdo = db();

$notice = $_SESSION['flash_news'] ?? null;
unset($_SESSION['flash_news']);
$errors = [];
$v = ['title' => '', 'body' => '', 'publish_date' => date('Y-m-d'), 'is_published' => 1, 'is_pinned' => 0];
$editId = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $v = [
            'title'        => trim($_POST['title'] ?? ''),
            'body'         => trim($_POST['body'] ?? ''),
            'publish_date' => trim($_POST['publish_date'] ?? ''),
            'is_published' => isset($_POST['is_published']) ? 1 : 0,
            'is_pinned'    => isset($_POST['is_pinned']) ? 1 : 0,
        ];
        if ($v['title'] === '' || mb_strlen($v['title']) > 150) $errors[] = 'Enter a title of up to 150 characters.';
        if ($v['body'] === '' || mb_strlen($v['body']) > 10000) $errors[] = 'Enter the announcement text (up to 10,000 characters).';
        $d = DateTime::createFromFormat('Y-m-d', $v['publish_date']);
        if (!$d || $d->format('Y-m-d') !== $v['publish_date']) $errors[] = 'Enter a valid date.';
        if (!$errors) {
            if ($id) {
                $pdo->prepare('UPDATE announcements SET title = ?, body = ?, publish_date = ?, is_published = ?, is_pinned = ? WHERE id = ? AND removed_at IS NULL')
                    ->execute([$v['title'], $v['body'], $v['publish_date'], $v['is_published'], $v['is_pinned'], $id]);
                $_SESSION['flash_news'] = 'Announcement updated.';
            } else {
                $pdo->prepare('INSERT INTO announcements (title, body, publish_date, is_published, is_pinned) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$v['title'], $v['body'], $v['publish_date'], $v['is_published'], $v['is_pinned']]);
                $_SESSION['flash_news'] = 'Announcement created.';
            }
            header('Location: announcements.php');
            exit;
        }
        $editId = $id;
    } elseif (in_array($action, ['delete', 'restore'], true) && $id) {
        // Nothing is deleted from the database: "delete" flags the announcement as removed, and it can be restored.
        $pdo->prepare('UPDATE announcements SET removed_at = ' . ($action === 'restore' ? 'NULL' : 'NOW()') . ' WHERE id = ?')->execute([$id]);
        $_SESSION['flash_news'] = $action === 'restore' ? 'Announcement restored.' : 'Announcement deleted (kept on record; you can restore it below).';
        header('Location: announcements.php');
        exit;
    } elseif (in_array($action, ['publish', 'unpublish'], true) && $id) {
        $pdo->prepare('UPDATE announcements SET is_published = ? WHERE id = ?')->execute([$action === 'publish' ? 1 : 0, $id]);
        $_SESSION['flash_news'] = $action === 'publish' ? 'Announcement published.' : 'Announcement unpublished.';
        header('Location: announcements.php');
        exit;
    }
}

if ($editId && !$errors) {
    $st = $pdo->prepare('SELECT * FROM announcements WHERE id = ? AND removed_at IS NULL');
    $st->execute([$editId]);
    $row = $st->fetch();
    if ($row) $v = $row; else $editId = 0;
}
$creating = isset($_GET['new']);

$active = $pdo->query('SELECT *, (publish_date <= CURDATE()) AS is_due FROM announcements WHERE removed_at IS NULL ORDER BY is_pinned DESC, publish_date DESC, id DESC')->fetchAll();
$removed = $pdo->query('SELECT * FROM announcements WHERE removed_at IS NOT NULL ORDER BY removed_at DESC')->fetchAll();

page_header('News', admin_nav());
?>
<?php if ($notice): ?><div class="box ok"><?= h($notice) ?></div><?php endif; ?>
<?php if ($errors): ?>
  <div class="box err"><ul><?php foreach ($errors as $e) echo '<li>' . h($e) . '</li>'; ?></ul></div>
<?php endif; ?>

<?php if ($creating || $editId || $errors): ?>
<p><a href="announcements.php">&larr; All announcements</a></p>
<h1><?= $editId ? 'Edit announcement' : 'New announcement' ?></h1>
<form method="post" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= (int)$editId ?>">
  <label>Title <input name="title" required maxlength="150" value="<?= h($v['title']) ?>"></label>
  <label>Text <textarea name="body" rows="8" maxlength="10000" required style="width:100%"><?= h($v['body']) ?></textarea></label>
  <label>Date shown <input type="date" name="publish_date" required value="<?= h($v['publish_date']) ?>"></label>
  <p class="note">A future date schedules the announcement: it appears on the site on that date.</p>
  <label class="check"><input type="checkbox" name="is_published" value="1"<?= $v['is_published'] ? ' checked' : '' ?>> Published (visible to visitors and entrants)</label>
  <label class="check"><input type="checkbox" name="is_pinned" value="1"<?= $v['is_pinned'] ? ' checked' : '' ?>> Pinned (shown at the top)</label>
  <button type="submit">Save announcement</button>
</form>
<?php else: ?>
<h1>News and announcements</h1>
<p><a class="btn" href="announcements.php?new=1">New announcement</a></p>
<p class="note">Published announcements appear on the home page and on every entrant's dashboard.</p>
<div class="tablewrap">
<table>
  <tr><th>Title</th><th>Date</th><th>Status</th><th>Pinned</th><th></th></tr>
  <?php foreach ($active as $a): ?>
  <tr>
    <td><strong><?= h($a['title']) ?></strong></td>
    <td><?= h(fmt_date($a['publish_date'])) ?></td>
    <td><?= !$a['is_published'] ? 'Draft (hidden)' : ($a['is_due'] ? 'Live' : 'Scheduled') ?></td>
    <td><?= $a['is_pinned'] ? 'Yes' : '' ?></td>
    <td>
      <a href="announcements.php?id=<?= (int)$a['id'] ?>">Edit</a>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button type="submit" name="action" value="<?= $a['is_published'] ? 'unpublish' : 'publish' ?>"><?= $a['is_published'] ? 'Unpublish' : 'Publish' ?></button></form>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete this announcement? It is kept on record and can be restored.');"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button type="submit" name="action" value="delete" class="danger">Delete</button></form>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$active): ?><tr><td colspan="5">No announcements yet.</td></tr><?php endif; ?>
</table>
</div>
<?php if ($removed): ?>
<h2>Deleted announcements (<?= count($removed) ?>)</h2>
<div class="tablewrap">
<table>
  <tr><th>Title</th><th>Date</th><th>Deleted</th><th></th></tr>
  <?php foreach ($removed as $a): ?>
  <tr>
    <td><?= h($a['title']) ?></td>
    <td><?= h(fmt_date($a['publish_date'])) ?></td>
    <td><?= h($a['removed_at']) ?></td>
    <td><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button type="submit" name="action" value="restore">Restore</button></form></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
<?php page_footer();
