<?php
require __DIR__ . '/lib.php';

// Logged-in visitors stay on the home page; they get a link back to their own area instead of being redirected.
$user = current_user();
$staff = $user ? null : current_judge();

page_header('Welcome', $user ? user_nav() : '');
$lists = public_contests();
?>
<div class="hero">
  <img src="images/logo.png" alt="<?= h(CONTEST_NAME) ?> emblem" class="biglogo">
  <div>
    <h1><?= h(CONTEST_NAME) ?></h1>
    <p class="lead">Register for a free account, then enter one or more of the contests. All contests are judged anonymously.</p>
  </div>
</div>

<?php if ($user): ?>
  <div class="box ok">You are logged in as <?= h($user['first_name']) ?>. <a class="btn" href="dashboard.php">Go to my dashboard</a></div>
<?php elseif ($staff): ?>
  <div class="box ok">You are logged in as <?= h($staff['role']) ?>. <a class="btn" href="<?= $staff['role'] === 'admin' ? 'admin.php' : 'judge.php' ?>">Go to the <?= h($staff['role']) ?> area</a></div>
<?php endif; ?>

<?= announcements_html() ?>

<h2>Upcoming and open contests</h2>
<?php if (!$lists['current']): ?>
  <p class="note">No contests are scheduled right now. Please check back soon.</p>
<?php else: ?>
  <ul>
  <?php foreach ($lists['current'] as $c): ?>
    <li><a href="contest_info.php?id=<?= (int)$c['id'] ?>"><strong><?= h($c['name']) ?></strong></a>
      &mdash; <?= h(status_label($c)) ?><br>
      <span class="note"><?= h(fmt_date($c['start_date'])) ?> to <?= h(fmt_date($c['end_date'])) ?> &middot; <a href="contest_info.php?id=<?= (int)$c['id'] ?>">Details and rules</a></span></li>
  <?php endforeach; ?>
  </ul>
<?php endif; ?>

<?php if ($lists['recent']): ?>
  <h2>Recently ended</h2>
  <ul>
  <?php foreach ($lists['recent'] as $c): ?>
    <li><a href="contest_info.php?id=<?= (int)$c['id'] ?>"><?= h($c['name']) ?></a>
      <span class="note">(<?= h(fmt_date($c['start_date'])) ?> to <?= h(fmt_date($c['end_date'])) ?>)</span></li>
  <?php endforeach; ?>
  </ul>
<?php endif; ?>

<?php if (!$user && !$staff): ?>
<p>
  <a class="btn" href="register.php">Register</a>
  <a class="btn alt" href="login.php">Log in</a>
</p>
<p class="note"><a href="login.php?as=judge">Judge login</a> &middot; <a href="login.php?as=admin">Admin login</a></p>
<?php endif; ?>
<?php page_footer();
