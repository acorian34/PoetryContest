<?php
// Public contest details: description, rules and dates. No login needed.
require __DIR__ . '/lib.php';

$user = current_user();
$c = find_contest((int)($_GET['id'] ?? 0));
if ($c && $c['status'] === 'cancelled') $c = null;   // cancelled contests are not shown publicly

page_header($c ? $c['name'] : 'Contest not found', $user ? user_nav() : '');

if (!$c): ?>
  <h1>Contest not found</h1>
  <p><a href="index.php">Back to the home page</a></p>
<?php page_footer(); exit; endif; ?>

<p><a href="index.php">&larr; All contests</a></p>
<h1><?= h($c['name']) ?></h1>
<p><strong><?= h(status_label($c)) ?></strong> &middot; <?= h(fmt_date($c['start_date'])) ?> to <?= h(fmt_date($c['end_date'])) ?>
  &middot; up to <?= (int)$c['max_entries'] ?> poem(s) per person</p>

<?php if (trim((string)$c['description']) !== ''): ?>
  <h2>About this contest</h2>
  <p><?= nl2br(h($c['description'])) ?></p>
<?php endif; ?>

<?php $cats = array_column(contest_categories((int)$c['id']), 'name'); if ($cats): ?>
  <p class="note">Categories: <?= h(implode(', ', $cats)) ?></p>
<?php endif; ?>

<h2>Contest rules</h2>
<?php if (trim((string)$c['rules']) !== ''): ?>
  <div class="rules"><?= nl2br(h($c['rules'])) ?></div>
<?php else: ?>
  <p class="note">No rules have been posted for this contest yet.</p>
<?php endif; ?>

<p>
<?php if ($user): ?>
  <a class="btn" href="contest.php?id=<?= (int)$c['id'] ?>"><?= $c['accepting'] ? 'Enter this contest' : 'View my entries' ?></a>
  <a class="btn alt" href="dashboard.php">My dashboard</a>
<?php elseif ($c['accepting']): ?>
  <a class="btn" href="register.php">Register to enter</a>
  <a class="btn alt" href="login.php">Log in</a>
<?php endif; ?>
</p>
<?php page_footer();
