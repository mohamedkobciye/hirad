<?php
declare(strict_types=1);

/*
 | Start fresh: delete all demo / practice data so the shop can enter its real data.
 | Administrators only. Needs the admin's password and the word CLEAR typed in.
 | A full backup is always saved in config/backups/ first — if that fails, nothing is deleted.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/backup.php';
require_roles('admin');

$back = '../index.php?page=start_fresh';
$me = current_user();

if (strtoupper(post_string('confirm_word', 20)) !== 'CLEAR') {
    fail('Type the word CLEAR in the box to confirm.', $back);
}
$hash = (string)q_val('SELECT password_hash FROM users WHERE id = ?', [(int)$me['id']]);
if (!password_verify((string)($_POST['password'] ?? ''), $hash)) {
    log_activity('start_fresh_failed', 'Wrong password when trying to clear all data');
    fail('Your password is not correct. Nothing was deleted.', $back);
}

$deleteUsers = ($_POST['delete_users'] ?? '') === '1';
$deleteCategories = ($_POST['delete_categories'] ?? '') === '1';

@set_time_limit(300);

// 1) Safety backup first
try {
    $file = backup_to_file($pdo, 'before-start-fresh');
} catch (Throwable $e) {
    error_log('Start fresh backup failed: ' . $e->getMessage());
    fail('Nothing was deleted: the safety backup could not be saved (' . $e->getMessage() . '). Use "Download backup" and check that the folder config/ can be written to.', $back);
}

// 2) Clear the data
try {
    $deleted = start_fresh($pdo, (int)$me['id'], $deleteUsers, $deleteCategories);
} catch (Throwable $e) {
    error_log('Start fresh failed: ' . $e->getMessage());
    fail('Clearing stopped with an error: ' . $e->getMessage() . '. Your backup is saved as ' . $file . '.', $back);
}

$total = array_sum($deleted);
$summary = [];
foreach ($deleted as $t => $n) {
    $summary[] = fresh_table_label($t) . ': ' . $n;
}
// The activity log was emptied, so this is its first entry
log_activity('start_fresh', 'Cleared all demo data (' . $total . ' rows). Backup: ' . $file . ($summary ? '. ' . implode(', ', $summary) : ''));
set_flash('success', 'All demo data was cleared (' . number_format($total) . ' records). A backup was saved first as ' . $file . '. You can now enter your real products, customers and stock.');
redirect('../index.php?page=start_fresh&done=1');
