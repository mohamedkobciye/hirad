<?php
declare(strict_types=1);

/*
 | Download a full backup of the database (.sql) — administrators only.
 |   op=download          → a fresh backup made right now
 |   op=saved&file=...    → one of the automatic backups in config/backups/
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/backup.php';
require_roles('admin');

$back = '../index.php?page=start_fresh';

if ($op === 'download') {
    log_activity('export', 'Downloaded a full database backup');
    @set_time_limit(300);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="hirad-backup-' . date('Y-m-d_His') . '.sql"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'wb');
    backup_write($pdo, $out);
    fclose($out);
    exit;
}

if ($op === 'saved') {
    $file = basename((string)($_POST['file'] ?? ''));
    $path = backup_dir() . '/' . $file;
    if (!preg_match('/^[A-Za-z0-9._-]+\.sql$/', $file) || !is_file($path)) {
        fail('That backup file was not found.', $back);
    }
    log_activity('export', 'Downloaded saved backup ' . $file);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

fail('Unknown request.', $back);
