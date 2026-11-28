<?php
declare(strict_types=1);

require_once __DIR__ . '/config/helpers.php';
require_once __DIR__ . '/components/icons.php';

try {
    db()->query('SELECT 1 FROM users LIMIT 1');
} catch (Throwable $e) {
    if (!is_file(__DIR__ . '/config/installed.lock')) {
        redirect('install.php');
    }
    error_log(APP_NAME . ' DB error: ' . $e->getMessage());
    http_response_code(503);
    exit('<p style="font-family:sans-serif;text-align:center;margin-top:60px">The database is not available right now. Please try again in a minute.</p>');
}

ensure_session();
security_headers();
if (current_user()) {
    redirect('index.php');
}

$error = '';
$notice = get_flash();
$username = '';
const LOGIN_MAX_FAILS = 5;      // failed tries allowed ...
const LOGIN_WINDOW_MIN = 15;    // ... within this many minutes (per IP and per username)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = strtolower(post_string('username', 60));
    $password = (string)($_POST['password'] ?? '');

    if (!csrf_check()) {
        $error = 'Your session expired. Please try again.';
    } elseif (recent_failures('login', LOGIN_WINDOW_MIN, $username) >= LOGIN_MAX_FAILS) {
        $error = 'Too many failed attempts. For security, wait ' . LOGIN_WINDOW_MIN . ' minutes before trying again.';
        log_activity('login_blocked', 'Too many failed attempts for "' . $username . '"', 0, $username);
    } else {
        $user = q_row('SELECT id, username, password_hash, active, session_version FROM users WHERE username = ?', [$username]);
        if ($user && (int)$user['active'] === 1 && password_verify($password, $user['password_hash'])) {
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            start_user_session($user);
            record_attempt('login', $username, true);
            q('UPDATE users SET last_login = NOW() WHERE id = ?', [$user['id']]);
            log_activity('login', 'Signed in', (int)$user['id'], $user['username']);
            set_flash('success', 'Welcome back!');
            redirect('index.php');
        }
        record_attempt('login', $username, false);
        log_activity('login_failed', 'Wrong password or disabled account for "' . $username . '"', 0, $username);
        $left = LOGIN_MAX_FAILS - recent_failures('login', LOGIN_WINDOW_MIN, $username);
        $error = ($user && (int)$user['active'] !== 1)
            ? 'This account is disabled. Contact the administrator.'
            : 'Wrong username or password.' . ($left > 0 && $left <= 2 ? ' ' . $left . ' attempt(s) left before a ' . LOGIN_WINDOW_MIN . '-minute lock.' : '');
    }
}
$shop = shop_name();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sign in · <?= h($shop) ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body class="auth-body">
<div class="auth">
    <section class="auth-hero">
        <div class="auth-hero-inner">
            <img src="assets/images/logo.png" alt="<?= h($shop) ?> logo" class="auth-logo">
            <h2>Good ideas start here.</h2>
            <span class="rainbow-bar" aria-hidden="true"></span>
            <ul class="auth-points">
                <li><?= icon('cart') ?> Sell printing, stationery, books, ICT services & electronics with printed receipts</li>
                <li><?= icon('cash-in') ?> Buy stock and used devices with IMEI & seller ID records</li>
                <li><?= icon('credit') ?> Track credit sales and loans (deyn) with due dates and reminders</li>
                <li><?= icon('chart') ?> See profit by department, best sellers and stock value at a glance</li>
            </ul>
        </div>
    </section>
    <section class="auth-form-wrap">
        <form method="post" class="auth-form" autocomplete="on">
            <img src="assets/images/logo-mark.png" alt="" class="auth-mark">
            <h1>Sign in</h1>
            <p class="muted">Welcome to <?= h($shop) ?>. Please log in to continue.</p>

            <?php if ($notice): ?>
                <div class="alert alert-info"><?= icon('info') ?> <?= h($notice['message']) ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['bye'])): ?>
                <div class="alert alert-info"><?= icon('check') ?> You have been logged out.</div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-error"><?= icon('alert') ?> <?= h($error) ?></div>
            <?php endif; ?>

            <?= csrf_field() ?>
            <label class="field">
                <span>Username</span>
                <input type="text" name="username" value="<?= h($username) ?>" required autofocus autocomplete="username">
            </label>
            <label class="field">
                <span>Password</span>
                <div class="input-group">
                    <input type="password" name="password" required autocomplete="current-password" id="pw">
                    <button type="button" class="input-addon" data-toggle-password="pw" aria-label="Show password"><?= icon('eye') ?></button>
                </div>
            </label>
            <button class="btn btn-primary btn-block btn-lg" type="submit">Sign in <?= icon('arrow-right') ?></button>
        </form>
    </section>
</div>
<script src="assets/js/app.js?v=<?= h(APP_VERSION) ?>"></script>
</body>
</html>
