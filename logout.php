<?php
declare(strict_types=1);

require_once __DIR__ . '/config/helpers.php';

ensure_session();
try {
    if (current_user()) {
        log_activity('logout', 'Signed out');
    }
} catch (Throwable $e) {
    // database down — still log out
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

header('Location: login.php?bye=1');
exit;
