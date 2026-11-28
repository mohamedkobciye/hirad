<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | Database backup + "Start fresh" (clear demo / practice data)
 |--------------------------------------------------------------------------
 | backup_write()  writes a complete .sql copy of the database (structure +
 |                 data). It can be imported again in phpMyAdmin → Import.
 | start_fresh()   empties every business table so you can enter your real
 |                 data. Kept: shop settings, categories (optional), your own
 |                 admin account (and other users if you choose).
 */

/** Tables that are never emptied by "Start fresh". */
const FRESH_KEEP_TABLES = ['settings', 'users', 'categories', 'services'];

/** Folder for automatic backups (inside config/, which the web server blocks). */
function backup_dir(): string
{
    return __DIR__ . '/backups';
}

/** All tables of the current database. */
function db_tables(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Write a full SQL dump to an open stream ($out from fopen or php://output).
 * Rows are streamed one by one, so large databases do not run out of memory.
 */
function backup_write(PDO $pdo, $out): void
{
    $w = static function (string $s) use ($out): void {
        if (fwrite($out, $s) === false) {
            throw new RuntimeException('Could not write the backup.');
        }
    };
    $w("-- " . APP_NAME . " — database backup\n");
    $w('-- Database: ' . DB_NAME . ' · made ' . date('Y-m-d H:i:s') . "\n");
    $w("-- Restore: phpMyAdmin → select the database → Import → choose this file.\n\n");
    $w("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+03:00';\n\n");

    $pdo->exec("SET time_zone = '+03:00'");
    foreach (db_tables($pdo) as $table) {
        $qt = '`' . str_replace('`', '``', $table) . '`';
        $create = $pdo->query('SHOW CREATE TABLE ' . $qt)->fetch(PDO::FETCH_NUM);
        $w("-- ----------------------------------------\n-- Table $table\n-- ----------------------------------------\n");
        $w("DROP TABLE IF EXISTS $qt;\n" . $create[1] . ";\n\n");

        $st = $pdo->query('SELECT * FROM ' . $qt, PDO::FETCH_ASSOC);
        $batch = [];
        $cols = null;
        while ($row = $st->fetch()) {
            if ($cols === null) {
                $cols = '(' . implode(', ', array_map(fn($c) => '`' . str_replace('`', '``', (string)$c) . '`', array_keys($row))) . ')';
            }
            $vals = [];
            foreach ($row as $v) {
                $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
            }
            $batch[] = '(' . implode(', ', $vals) . ')';
            if (count($batch) >= 200) {
                $w("INSERT INTO $qt $cols VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            $w("INSERT INTO $qt $cols VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        $w("\n");
    }
    $w("SET FOREIGN_KEY_CHECKS = 1;\n");
}

/** Save an automatic backup file in config/backups/. Returns the file name. */
function backup_to_file(PDO $pdo, string $label = 'backup'): string
{
    $dir = backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        throw new RuntimeException('The folder config/backups could not be created.');
    }
    // Keep the folder private even on servers that ignore the main .htaccess rules
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . '/index.php')) {
        @file_put_contents($dir . '/index.php', "<?php http_response_code(404);\n");
    }
    $name = $label . '-' . date('Y-m-d_His') . '-' . bin2hex(random_bytes(3)) . '.sql';
    $fh = @fopen($dir . '/' . $name, 'wb');
    if (!$fh) {
        throw new RuntimeException('The backup file could not be written in config/backups.');
    }
    try {
        backup_write($pdo, $fh);
    } finally {
        fclose($fh);
    }
    if (filesize($dir . '/' . $name) < 100) {
        @unlink($dir . '/' . $name);
        throw new RuntimeException('The backup file is empty.');
    }
    return $name;
}

/** Saved automatic backups, newest first: [['name' => ..., 'size' => bytes, 'time' => unix], ...] */
function backup_list(): array
{
    $files = glob(backup_dir() . '/*.sql') ?: [];
    $list = [];
    foreach ($files as $f) {
        $list[] = ['name' => basename($f), 'size' => (int)filesize($f), 'time' => (int)filemtime($f)];
    }
    usort($list, fn($a, $b) => $b['time'] <=> $a['time']);
    return $list;
}

/** Number of rows "Start fresh" would delete, per table (only tables that have rows). */
function fresh_preview(PDO $pdo, int $keepUserId, bool $deleteUsers, bool $deleteCategories): array
{
    $counts = [];
    foreach (db_tables($pdo) as $t) {
        if (in_array($t, FRESH_KEEP_TABLES, true)) {
            continue;
        }
        $n = (int)$pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $t) . '`')->fetchColumn();
        if ($t === 'customers') {
            $n = (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE NOT (id = 1 AND name = 'Walk-in Customer')")->fetchColumn();
        }
        if ($n > 0) {
            $counts[$t] = $n;
        }
    }
    if ($deleteUsers) {
        $n = (int)q_val('SELECT COUNT(*) FROM users WHERE id <> ?', [$keepUserId]);
        if ($n > 0) {
            $counts['users'] = $n;
        }
    }
    if ($deleteCategories) {
        $n = (int)q_val('SELECT COUNT(*) FROM categories');
        if ($n > 0) {
            $counts['categories'] = $n;
        }
    }
    return $counts;
}

/**
 * Empty all business data. Returns the rows deleted per table.
 * Every table except settings / users / categories is emptied, including old
 * tables left over from earlier versions (e.g. repairs).
 */
function start_fresh(PDO $pdo, int $keepUserId, bool $deleteUsers, bool $deleteCategories): array
{
    $before = fresh_preview($pdo, $keepUserId, $deleteUsers, $deleteCategories);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (db_tables($pdo) as $t) {
            if (in_array($t, FRESH_KEEP_TABLES, true)) {
                continue;
            }
            // TRUNCATE also resets the numbering, so the first real sale is INV-000001
            $pdo->exec('TRUNCATE TABLE `' . str_replace('`', '``', $t) . '`');
        }
        if ($deleteUsers) {
            q('DELETE FROM users WHERE id <> ?', [$keepUserId]);
            $next = (int)q_val('SELECT COALESCE(MAX(id), 0) + 1 FROM users');
            $pdo->exec('ALTER TABLE users AUTO_INCREMENT = ' . $next);
        }
        if ($deleteCategories) {
            $pdo->exec('TRUNCATE TABLE categories');
        }
        // The default customer used for quick sales at the POS
        $pdo->exec("INSERT INTO customers (id, name, phone, notes) VALUES (1, 'Walk-in Customer', NULL, 'Default customer for quick sales')");
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
    return $before;
}

/** Friendly table names for the screen. */
function fresh_table_label(string $t): string
{
    return [
        'products' => 'Products & stock',
        'customers' => 'Customers',
        'suppliers' => 'Suppliers',
        'sales' => 'Sales (invoices)',
        'sale_items' => 'Items on sales',
        'payments' => 'Payments received / paid',
        'purchases' => 'Stock purchases',
        'purchase_items' => 'Items on purchases',
        'expenses' => 'Expenses',
        'loans' => 'Loans (deyn)',
        'loan_payments' => 'Loan repayments',
        'daily_sheets' => 'Daily sheets (closings)',
        'daily_sheet_items' => 'Daily sheet lines',
        'activity_log' => 'Activity log entries',
        'login_attempts' => 'Sign-in attempts',
        'service_sales' => 'Service tickets (copy, print …)',
        'service_sale_items' => 'Lines on service tickets',
        'users' => 'Other user accounts',
        'categories' => 'Categories',
    ][$t] ?? ucfirst(str_replace('_', ' ', $t)) . ' (old data)';
}
