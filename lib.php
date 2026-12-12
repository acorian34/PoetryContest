<?php
require __DIR__ . '/config.php';

// ---- Session setup (must run before session_start) ----
// Keep sessions in our own folder: on Ubuntu/Debian the shared system session folder is emptied by a cron job
// after about 24 minutes of inactivity, which logs people out. Cookie is site-wide, HTTP-only, and Secure only on https.
$sessDir = DATA_DIR . '/sessions';
if (!is_dir($sessDir)) @mkdir($sessDir, 0700, true);
if (is_dir($sessDir) && is_writable($sessDir)) session_save_path($sessDir);
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
ini_set('session.gc_maxlifetime', '28800');   // 8 hours of inactivity
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,          // until the browser is closed
    'path'     => '/',
    'secure'   => $isHttps,   // never set the Secure flag on plain http, or the browser drops the cookie
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DATA_DIR . '/files')) mkdir(DATA_DIR . '/files', 0755, true);
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

/** SQL condition for "accepting entries now": the admin open switch is on and today is within the start and end dates (inclusive). */
const CONTEST_ACCEPTING = "(status = 'open' AND CURDATE() BETWEEN start_date AND end_date)";

/** All contests, newest first, or only the ones accepting entries. */
function all_contests(bool $openOnly = false): array {
    $sql = 'SELECT *, ' . CONTEST_ACCEPTING . ' AS accepting FROM contests' . ($openOnly ? ' WHERE ' . CONTEST_ACCEPTING : '') . ' ORDER BY id DESC';
    return db()->query($sql)->fetchAll();
}

function find_contest(int $id): ?array {
    $st = db()->prepare('SELECT *, ' . CONTEST_ACCEPTING . ' AS accepting FROM contests WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** The contest chosen with ?contest=ID, limited to the given list (so a judge cannot pick one they are not assigned to).
 *  Falls back to the first contest in the list, or null when the list is empty. */
function selected_contest(array $list): ?array {
    $id = (int)($_GET['contest'] ?? 0);
    foreach ($list as $c) if ((int)$c['id'] === $id) return $c;
    return $list[0] ?? null;
}

/** Small dropdown to switch between contests. */
function contest_picker(array $list, ?int $selectedId): string {
    $html = '<form method="get" class="yearform"><label>Contest <select name="contest" onchange="this.form.submit()">';
    foreach ($list as $c) {
        $html .= '<option value="' . (int)$c['id'] . '"' . ((int)$c['id'] === $selectedId ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    }
    return $html . '</select></label></form>';
}
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** The logged-in entrant (a row from `users` with role contestant), or null. */
function current_user(): ?array {
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            $st = db()->prepare("SELECT * FROM users WHERE id = ? AND role = 'contestant' AND deleted_at IS NULL");
            $st->execute([(int)$_SESSION['user_id']]);
            $user = $st->fetch() ?: null;
            if ($user && !empty($user['suspended_at'])) $user = null;   // suspended by an administrator
        }
    }
    return $user;
}

/**
 * Check an uploaded file is really a PDF, Word (.doc/.docx) or OpenDocument (.odt) file, not just named like one.
 * Returns an error message, or null if the file is acceptable.
 */
function check_upload(string $tmpPath, string $ext): ?string {
    $msg = 'Only ' . strtoupper(implode(', ', ALLOWED_EXT)) . ' files are accepted, and the file must be a valid one.';
    if (!in_array($ext, ALLOWED_EXT, true)) return $msg;
    $head = (string)file_get_contents($tmpPath, false, null, 0, 1024);

    switch ($ext) {
        case 'pdf':
            return strpos($head, '%PDF-') !== false ? null : $msg;
        case 'doc': // legacy Word = OLE2 compound file
            return strncmp($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 8) === 0 ? null : $msg;
        case 'docx':
        case 'odt':
            if (strncmp($head, "PK\x03\x04", 4) !== 0) return $msg; // both are ZIP packages
            if (!class_exists('ZipArchive')) return null;           // zip extension missing: header check only
            $zip = new ZipArchive();
            if ($zip->open($tmpPath) !== true) return $msg;
            $ok = $ext === 'docx'
                ? $zip->locateName('word/document.xml') !== false
                : trim((string)$zip->getFromName('mimetype')) === 'application/vnd.oasis.opendocument.text';
            $zip->close();
            return $ok ? null : $msg;
    }
    return $msg;
}


/** Send the visitor to the login page unless an entrant is logged in. */
function require_user(): array {
    $user = current_user();
    if (!$user) { header('Location: login.php'); exit; }
    return $user;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        exit('Invalid or expired form. Go back, refresh, and try again.');
    }
}

/** A contest's categories in display order. */
function contest_categories(int $contestId): array {
    $st = db()->prepare('SELECT * FROM contest_categories WHERE contest_id = ? AND removed_at IS NULL ORDER BY sort_order, id');
    $st->execute([$contestId]);
    return $st->fetchAll();
}

/** Short judging-code prefix for a category name (initials of its words, or its first letters), unique among $used. */
function category_prefix(string $name, array $used): string {
    $ascii = strtoupper((string)preg_replace('/[^A-Za-z0-9 ]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name));
    $words = preg_split('/\s+/', trim($ascii), -1, PREG_SPLIT_NO_EMPTY);
    $base = '';
    foreach ($words as $w) $base .= $w[0];
    if (strlen($base) < 2) $base = substr(str_replace(' ', '', $ascii), 0, 3);
    $base = substr($base !== '' ? $base : 'X', 0, 4);
    $prefix = $base;
    for ($i = 2; in_array($prefix, $used, true); $i++) $prefix = $base . $i;
    return $prefix;
}

/** Entry ID: the contest's ID code plus a random 4-digit number, e.g. SPR26-4821, unique within the contest.
 *  The numbers are random, so they reveal nothing about entry order, and the ID says nothing about who entered. */
function make_code(PDO $pdo, string $contestIdCode, int $contestId): string {
    $exists = $pdo->prepare('SELECT 1 FROM entries WHERE contest_id = ? AND code = ?');
    for ($i = 0; $i < 200; $i++) {
        $code = $contestIdCode . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $exists->execute([$contestId, $code]);
        if (!$exists->fetch()) return $code;
    }
    for ($n = 0; $n <= 9999; $n++) {   // nearly full: take any free number
        $code = $contestIdCode . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
        $exists->execute([$contestId, $code]);
        if (!$exists->fetch()) return $code;
    }
    throw new RuntimeException('This contest has used all 10,000 entry numbers.');
}

/** The logged-in staff member (a row from `users` whose role is judge or admin), or null.
 *  Checked against the database on every request, so demoting a judge takes effect immediately. */
function current_judge(): ?array {
    static $judge = false;
    if ($judge === false) {
        $judge = null;
        if (!empty($_SESSION['judge_id'])) {
            $st = db()->prepare("SELECT * FROM users WHERE id = ? AND role IN ('judge','admin')");
            $st->execute([(int)$_SESSION['judge_id']]);
            $judge = $st->fetch() ?: null;
            if ($judge && (!empty($judge['suspended_at']) || !empty($judge['deleted_at']))) $judge = null;   // suspended or removed
        }
    }
    return $judge;
}

/** Contests the logged-in judge is assigned to (newest first), or null when not restricted (admins). */
function judge_contests(): ?array {
    $j = current_judge();
    if (!$j) return [];
    if ($j['role'] === 'admin') return null;
    $st = db()->prepare('SELECT c.* FROM contests c JOIN judge_assignments a ON a.contest_id = c.id
                         WHERE a.person_id = ? AND a.removed_at IS NULL ORDER BY c.id DESC');
    $st->execute([$j['id']]);
    return $st->fetchAll();
}

/** Whether the logged-in judge may view and score entries of this contest. */
function judge_can_access(int $contestId): bool {
    $list = judge_contests();
    if ($list === null) return true;
    foreach ($list as $c) if ((int)$c['id'] === $contestId) return true;
    return false;
}

/** Send the visitor to the login page unless logged in with the needed role (admin can see judge pages too).
 *  Judges and admins are database users; the role is re-read on every request so changes take effect immediately. */
function require_role(string $role): void {
    if (!empty($_SESSION['judge_id'])) {
        $j = current_judge();
        if ($j) {
            $_SESSION['role'] = $j['role'];
        } else {
            unset($_SESSION['role'], $_SESSION['judge_id']); // account removed or demoted
        }
    }
    $have = $_SESSION['role'] ?? '';
    if ($have !== $role && $have !== 'admin') {
        header('Location: login.php?as=' . $role);
        exit;
    }
}

function page_header(string $title, string $extraNav = ''): void { ?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> - <?= h(CONTEST_NAME) ?></title>
<link rel="icon" type="image/png" href="images/logo.png">
<link rel="stylesheet" href="style.css">
</head><body>
<header><div class="wrap"><a href="index.php" class="brand"><img src="images/logo.png" alt="" class="logo"><?= h(CONTEST_NAME) ?></a><?= $extraNav ?></div></header>
<main class="wrap">
<?php }

function page_footer(): void { ?>
</main></body></html>
<?php }

/** Navigation links shared by the administrator pages. */
function admin_nav(): string {
    return '<nav><a href="admin.php">Entries</a> <a href="contests.php">Contests</a> <a href="judges.php">Judges</a> '
         . '<a href="announcements.php">News</a> <a href="admins.php">Admins</a> <a href="users.php">Users</a> <a href="report.php">Report</a> <a href="login.php?logout=1">Log out</a></nav>';
}

/** Status label for a contest row (needs the `accepting` column): the admin's status flag, plus whether the dates allow entries. */
function status_label(array $c): string {
    if ($c['accepting']) return 'Open';
    if ($c['status'] !== 'open') return ucfirst($c['status']);   // Closed, Cancelled, Delayed, Postponed
    return $c['start_date'] > date('Y-m-d') ? 'Open (not started yet)' : 'Closed (ended)';
}

/** Navigation for logged-in entrants. */
function user_nav(): string {
    return '<nav><a href="dashboard.php">Dashboard</a> <a href="history.php">My history</a> '
         . '<a href="profile.php">My profile</a> <a href="login.php?logout=1">Log out</a></nav>';
}

function fmt_date(string $d): string { return date('M j, Y', strtotime($d)); }

/** Contest status flags. Only "open" contests accept entries, and only between their start and end dates. */
const CONTEST_STATUSES = ['open', 'closed', 'cancelled', 'delayed', 'postponed'];


// ---- Email (PHPMailer, vendored in /phpmailer; no Composer needed) ----

/**
 * Send one plain-text + HTML email. Returns true on success, false on any failure
 * (failures are logged, never thrown), so callers can carry on regardless.
 * $htmlBody must already have any user-supplied values escaped with h().
 */
function send_mail(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody): bool {
    if (!MAIL_ENABLED || MAIL_HOST === '') return false;
    try {
        require_once __DIR__ . '/phpmailer/Exception.php';
        require_once __DIR__ . '/phpmailer/PHPMailer.php';
        require_once __DIR__ . '/phpmailer/SMTP.php';
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host       = MAIL_HOST;
        $m->Port       = MAIL_PORT;
        $m->SMTPAuth   = MAIL_USERNAME !== '';
        $m->Username   = MAIL_USERNAME;
        $m->Password   = MAIL_PASSWORD;
        $m->SMTPSecure = MAIL_ENCRYPTION;
        $m->SMTPAutoTLS = MAIL_ENCRYPTION !== '';
        $m->Timeout    = 10;
        $m->CharSet    = 'UTF-8';
        $m->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $m->addAddress($toEmail, str_replace(["\r", "\n"], ' ', $toName));
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body    = $htmlBody;
        $m->AltBody = $textBody;
        $m->send();
        return true;
    } catch (\Throwable $e) {
        error_log('Mail to ' . $toEmail . ' failed: ' . $e->getMessage());
        return false;
    }
}

/** Welcome notice sent to a newly registered entrant. */
function send_registration_notice(array $u): bool {
    $name  = trim($u['first_name'] . ' ' . $u['last_name']);
    $login = (isset($_SERVER['HTTP_HOST']) ? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/login.php' : '');
    $html = '<p>Hello ' . h($u['first_name']) . ',</p>'
          . '<p>Thank you for registering with ' . h(CONTEST_NAME) . '. Your account has been created.</p>'
          . '<p>Name: ' . h($name) . '<br>Username: ' . h($u['username']) . '<br>Email: ' . h($u['email']) . '</p>'
          . ($login !== '' ? '<p>You can log in at <a href="' . h($login) . '">' . h($login) . '</a>.</p>' : '')
          . '<p>If you did not create this account, please contact the contest organisers.</p>';
    $text = "Hello {$u['first_name']},\n\nThank you for registering with " . CONTEST_NAME . ". Your account has been created.\n\n"
          . "Name: $name\nUsername: {$u['username']}\nEmail: {$u['email']}\n\n"
          . ($login !== '' ? "You can log in at $login\n\n" : '')
          . "If you did not create this account, please contact the contest organisers.\n";
    return send_mail($u['email'], $name, 'Welcome to ' . CONTEST_NAME, $html, $text);
}


// ---- User management ----

/** Add users.suspended_at if the database does not have it yet, so an existing database needs no manual migration. */
function ensure_user_columns(): void {
    static $done = false;
    if ($done) return;
    $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'suspended_at'")->fetchColumn();
    if (!(int)$has) db()->exec('ALTER TABLE users ADD COLUMN suspended_at TIMESTAMP NULL AFTER deleted_at');
    $done = true;
}


// ---- Password reset ----

/** Create the password_resets table if it is missing, so existing databases need no manual migration. */
function ensure_reset_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS password_resets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_reset_token (token_hash),
        KEY idx_reset_user (user_id),
        CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $done = true;
}

/** Base URL of the site folder (APP_BASE_URL, or derived from the request), without a trailing slash. */
function app_base_url(): string {
    if (APP_BASE_URL !== '') return rtrim(APP_BASE_URL, '/');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
}

/** Create a single-use reset token for a user (replacing any earlier ones) and email the link. Returns true if the email was sent. */
function send_password_reset(array $u): bool {
    ensure_reset_table();
    $pdo = db();
    $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$u['id']]);
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int)RESET_TOKEN_MINUTES . ' MINUTE))')
        ->execute([$u['id'], hash('sha256', $token)]);
    $link = app_base_url() . '/reset.php?token=' . $token;
    $name = trim($u['first_name'] . ' ' . $u['last_name']);
    $mins = (int)RESET_TOKEN_MINUTES;
    $html = '<p>Hello ' . h($u['first_name']) . ',</p>'
          . '<p>We received a request to reset the password for your ' . h(CONTEST_NAME) . ' account (username: ' . h($u['username']) . ').</p>'
          . '<p><a href="' . h($link) . '">Choose a new password</a></p>'
          . '<p>Or copy this address into your browser:<br>' . h($link) . '</p>'
          . '<p>The link works once and expires in ' . $mins . ' minutes. If you did not ask for this, you can ignore this email and your password will stay the same.</p>';
    $text = "Hello {$u['first_name']},\n\nWe received a request to reset the password for your " . CONTEST_NAME . " account (username: {$u['username']}).\n\n"
          . "Choose a new password: $link\n\nThe link works once and expires in $mins minutes. If you did not ask for this, ignore this email and your password will stay the same.\n";
    return send_mail($u['email'], $name, 'Reset your password - ' . CONTEST_NAME, $html, $text);
}

/** The user row for a valid, unexpired reset token, or null. */
function reset_token_user(string $token): ?array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    ensure_reset_table();
    $st = db()->prepare('SELECT u.* FROM password_resets r JOIN users u ON u.id = r.user_id
                         WHERE r.token_hash = ? AND r.expires_at > NOW() AND u.deleted_at IS NULL');
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}


// ---- News and announcements ----

/** Create the announcements table if it is missing, so an existing database needs no manual migration. */
function ensure_announcements_table(): void {
    static $done = false;
    if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS announcements (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title        VARCHAR(150) NOT NULL,
        body         TEXT         NOT NULL,
        publish_date DATE         NOT NULL,
        is_published TINYINT(1)   NOT NULL DEFAULT 1,
        is_pinned    TINYINT(1)   NOT NULL DEFAULT 0,
        removed_at   TIMESTAMP NULL,
        created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_ann_public (is_published, removed_at, publish_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $done = true;
}

/** Announcements visible to the public: published, not removed, and with a publish date of today or earlier. Pinned first, then newest. */
function public_announcements(int $limit = 10): array {
    ensure_announcements_table();
    return db()->query('SELECT * FROM announcements WHERE is_published = 1 AND removed_at IS NULL AND publish_date <= CURDATE()
                        ORDER BY is_pinned DESC, publish_date DESC, id DESC LIMIT ' . (int)$limit)->fetchAll();
}

/** HTML block listing the public announcements (empty string when there are none). All values are escaped. */
function announcements_html(): string {
    $list = public_announcements();
    if (!$list) return '';
    $html = '<section class="news"><h2>News and announcements</h2>';
    foreach ($list as $a) {
        $html .= '<article class="newsitem' . ($a['is_pinned'] ? ' pinned' : '') . '"><h3>' . h($a['title']) . '</h3>'
               . '<div class="note">' . ($a['is_pinned'] ? 'Pinned &middot; ' : '') . h(fmt_date($a['publish_date'])) . '</div>'
               . '<p>' . nl2br(h($a['body'])) . '</p></article>';
    }
    return $html . '</section>';
}

// ---- Public contest listing (home page and contest_info.php) ----

/** Contests shown to the public: everything except cancelled contests, split into current/upcoming and recently ended (last 60 days).
 *  Contests are never deleted, so "not removed" means "not cancelled". Needs the `accepting` column from all_contests(). */
function public_contests(): array {
    $today = date('Y-m-d');
    $cut = date('Y-m-d', strtotime('-60 days'));
    $current = $recent = [];
    foreach (all_contests() as $c) {
        if ($c['status'] === 'cancelled') continue;
        if ($c['end_date'] >= $today) $current[] = $c;
        elseif ($c['end_date'] >= $cut) $recent[] = $c;
    }
    usort($current, fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
    return ['current' => $current, 'recent' => $recent];
}
