<?php
declare(strict_types=1);

/*
 | Import products & stock from Excel / CSV (administrators only).
 |   op=upload → read the file, keep the result in the session, show the preview
 |   op=run    → backup, then save categories, products and purchases
 |   op=cancel → forget the uploaded file
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/importer.php';
require_once __DIR__ . '/../config/backup.php';
require_roles('admin');

$back = '../index.php?page=import_stock';

switch ($op) {
    case 'upload':
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            fail('Choose the Excel (.xlsx) or CSV file first.', $back);
        }
        if ((int)$f['error'] !== UPLOAD_ERR_OK) {
            fail('The file could not be uploaded (error ' . (int)$f['error'] . '). It may be too large.', $back);
        }
        if ((int)$f['size'] > 8 * 1024 * 1024) {
            fail('The file is too large (max 8 MB).', $back);
        }
        $name = basename((string)$f['name']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv'], true)) {
            fail('Use an Excel .xlsx file or a .csv file (old .xls files: open in Excel and "Save as" .xlsx).', $back);
        }
        try {
            $sheets = $ext === 'xlsx' ? import_read_xlsx((string)$f['tmp_name']) : import_read_csv((string)$f['tmp_name'], $name);
            $parsed = import_parse($sheets);
        } catch (Throwable $e) {
            fail('The file could not be read: ' . $e->getMessage(), $back);
        }
        $_SESSION['stock_import'] = ['token' => bin2hex(random_bytes(8)), 'file' => mb_substr($name, 0, 120), 'parsed' => $parsed, 'at' => time()];
        unset($_SESSION['stock_import_done']);
        log_activity('import.upload', 'Uploaded ' . $name . ' for import (' . count($parsed['invoices']) . ' invoice sheet(s))');
        redirect($back);

    case 'cancel':
        unset($_SESSION['stock_import']);
        redirect($back);

    case 'run':
        $imp = $_SESSION['stock_import'] ?? null;
        if (!$imp || !hash_equals((string)$imp['token'], (string)($_POST['token'] ?? ''))) {
            fail('The uploaded file has expired. Please upload it again.', $back);
        }
        $preview = import_preview($imp['parsed']);
        if ($preview['stats']['errors'] > 0) {
            fail('The file still has errors (shown in red). Correct them in Excel and upload it again.', $back);
        }
        $updates = array_values(array_map('strval', (array)($_POST['update'] ?? [])));
        $wantedUpdates = array_filter($preview['invoices'], fn($i) => $i['duplicate'] && in_array($i['sheet'], $updates, true) && ($i['diff']['changes'] || $i['diff']['header']));
        if ($preview['stats']['invoices'] === $preview['stats']['duplicates'] && !$preview['new_categories'] && !$wantedUpdates) {
            fail('Nothing to import: every invoice in this file was imported before' . ($preview['stats']['updates'] ? ' — tick "Update" on the invoice you want to correct.' : ' and nothing changed.'), $back);
        }
        @set_time_limit(300);
        try {
            $backup = backup_to_file($pdo, 'before-import');
        } catch (Throwable $e) {
            fail('Nothing was imported: the safety backup could not be saved (' . $e->getMessage() . ').', $back);
        }
        try {
            $sum = import_run($pdo, $imp['parsed'], (string)$imp['file'], ($_POST['remove_unused'] ?? '') === '1', $updates);
        } catch (Throwable $e) {
            error_log('Import failed: ' . $e->getMessage());
            fail('Nothing was imported: ' . $e->getMessage(), $back);
        }
        $sum['backup'] = $backup;
        $sum['file'] = $imp['file'];
        unset($_SESSION['stock_import']);
        $_SESSION['stock_import_done'] = $sum;
        $_POST['id'] = 0;
        ok('Import finished: ' . $sum['products'] . ' new product(s), ' . $sum['restocked'] . ' restocked, ' . count($sum['purchases']) . ' purchase(s) worth ' . money($sum['total'])
            . ($sum['updated'] ? ', ' . count($sum['updated']) . ' earlier invoice(s) corrected (' . implode(', ', array_column($sum['updated'], 'ref')) . ')' : '')
            . ($sum['skipped'] ? ' (' . count($sum['skipped']) . ' invoice(s) skipped — imported before)' : '') . '. Backup: ' . $backup . '.', $back);

    default:
        fail('Unknown action.', $back);
}
