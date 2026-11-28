<?php
declare(strict_types=1);

/*
 | Shared bootstrap for every form handler in /actions.
 | - only POST requests
 | - must be logged in
 | - CSRF token must match
 */

require_once __DIR__ . '/../config/helpers.php';

ensure_session();

function is_ajax(): bool
{
    return (($_POST['ajax'] ?? '') === '1') || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/** Stop with an error message (flash + redirect, or JSON for ajax). */
function fail(string $message, string $fallback = '../index.php'): never
{
    if (is_ajax()) {
        json_out(['ok' => false, 'error' => $message], 422);
    }
    set_flash('error', $message);
    redirect_back($fallback);
}

function ok(string $message, string $to = ''): never
{
    // Audit trail: every successful change is recorded (user.php logs its own, more detailed entries)
    $area = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php');
    if ($area !== 'user') {
        $id = (int)($_POST['id'] ?? 0);
        log_activity($area . '.' . ((string)($_POST['op'] ?? 'save') ?: 'save'), ($id > 0 ? '#' . $id . ' — ' : '') . $message);
    }
    set_flash('success', $message);
    if ($to !== '') {
        redirect($to);
    }
    redirect_back('../index.php');
}

/** Only allow these roles to run the action. */
function require_roles(string ...$roles): void
{
    if (!has_role(...$roles)) {
        log_activity('access_denied', 'Tried ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? ''), '.php') . '.' . (string)($_POST['op'] ?? '') . ' as ' . role_label(user_role()));
        fail('You do not have permission to do that.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('../index.php');
}
if (!current_user()) {
    if (is_ajax()) {
        json_out(['ok' => false, 'error' => 'Please log in again.'], 401);
    }
    redirect('../login.php');
}
security_headers();
if (!csrf_check()) {
    log_activity('csrf_rejected', 'Form without a valid security token: ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    fail('Your session expired. Please reload the page and try again.');
}

$pdo = db();
$op = (string)($_POST['op'] ?? '');
