<?php
declare(strict_types=1);

if (version_compare(PHP_VERSION, '8.1.0', '<')) {
    header('Location: install.php');
    exit;
}

require_once __DIR__ . '/config/helpers.php';

// Database not ready?
try {
    db()->query('SELECT 1 FROM users LIMIT 1');
} catch (Throwable $e) {
    if (!is_file(__DIR__ . '/config/installed.lock')) {
        redirect('install.php');
    }
    error_log(APP_NAME . ' DB error: ' . $e->getMessage());
    http_response_code(503);
    exit('<div style="font-family:sans-serif;max-width:520px;margin:60px auto;padding:24px;border:1px solid #eee;border-radius:12px">'
        . '<h2 style="color:#0a8a4f">Database not available</h2>'
        . '<p>The system cannot reach its database right now. Please try again in a minute.</p>'
        . '<p style="color:#666;font-size:13px">Administrator: check the database details in <code>config/db_config.php</code> and that the database server is running.</p></div>');
}

ensure_session();
security_headers();
if (!current_user()) {
    redirect('login.php');
}

require_once __DIR__ . '/components/layout.php';

$page = (string)($_GET['page'] ?? 'dashboard');
if (!array_key_exists($page, page_roles()) || !is_file(__DIR__ . '/pages/' . $page . '.php')) {
    $page = 'dashboard';
}

if (!can_view($page)) {
    log_activity('access_denied', 'Tried to open page "' . $page . '" as ' . role_label(user_role()));
    set_flash('error', 'You do not have permission to open that page.');
    redirect('index.php');
}

$pdo = db();
require __DIR__ . '/pages/' . $page . '.php';
