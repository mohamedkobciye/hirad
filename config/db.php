<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Shared PDO connection.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Emulated prepares allow re-using the same :name placeholder in one query (used by search filters)
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);
    $pdo->exec("SET time_zone = '+03:00'");
    db_migrate($pdo);

    return $pdo;
}

/**
 * Upgrades an existing database to the latest structure automatically
 * (so you never have to re-import database.sql after an update).
 */
function db_migrate(PDO $pdo): void
{
    try {
        $version = (int)$pdo->query("SELECT svalue FROM settings WHERE skey = 'schema_version'")->fetchColumn();
    } catch (Throwable $e) {
        return; // not installed yet
    }
    if ($version >= 10) {
        return;
    }
    if ($version < 2) {
        db_migrate_v2($pdo);
    }
    if ($version < 3) {
        // v3: Apple ID / Google account on repair jobs
        if ($pdo->query("SHOW TABLES LIKE 'repairs'")->fetch() && !$pdo->query("SHOW COLUMNS FROM repairs LIKE 'device_account'")->fetch()) {
            $pdo->exec("ALTER TABLE repairs ADD COLUMN device_account VARCHAR(150) NULL AFTER passcode");
        }
        $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '3') ON DUPLICATE KEY UPDATE svalue = '3'");
    }
    if ($version < 4) {
        db_migrate_v4($pdo);
    }
    if ($version < 5) {
        db_migrate_v5($pdo);
    }
    if ($version < 6) {
        db_migrate_v6($pdo);
    }
    if ($version < 7) {
        db_migrate_v7($pdo);
    }
    if ($version < 8) {
        db_migrate_v8($pdo);
    }
    if ($version < 9) {
        db_migrate_v9($pdo);
    }
    db_migrate_v10($pdo);
}

/**
 * v10: items bought in boxes / dozens / packs. Stock stays in pieces (the "Sold per" unit);
 * pack_unit + pack_size say how many pieces are in one box, so Buy Stock can be entered per box.
 */
function db_migrate_v10(PDO $pdo): void
{
    if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'pack_unit'")->fetch()) {
        $pdo->exec("ALTER TABLE products ADD COLUMN pack_unit VARCHAR(20) NULL COMMENT 'Bought in: box, dozen, pack, carton… (NULL = one by one)' AFTER unit");
    }
    if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'pack_size'")->fetch()) {
        $pdo->exec("ALTER TABLE products ADD COLUMN pack_size INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Pieces (sold units) in one pack' AFTER pack_unit");
    }
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '10') ON DUPLICATE KEY UPDATE svalue = '10'");
}

/**
 * v9: exact unit costs (4 decimals, e.g. a pencil at $0.0417) so purchase totals match
 * the supplier's receipt, and the HIRAD service groups (Graphic Design, Networking …).
 */
function db_migrate_v9(PDO $pdo): void
{
    require_once __DIR__ . '/services.php';
    $pdo->exec("ALTER TABLE products MODIFY cost_price DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
    $pdo->exec("ALTER TABLE purchase_items MODIFY unit_cost DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
    $pdo->exec("ALTER TABLE sale_items MODIFY unit_cost DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
    services_install($pdo);
    $pdo->exec("ALTER TABLE service_sale_items MODIFY unit_cost DECIMAL(12,4) NOT NULL DEFAULT 0.0000");
    $pdo->exec("ALTER TABLE services MODIFY grp ENUM('print','copy','photo','design','idcard','lamination','typing','ict','network','scan','binding','other') NOT NULL DEFAULT 'other'");
    services_add_defaults($pdo);
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '9') ON DUPLICATE KEY UPDATE svalue = '9'");
}

/** v8: Services (photocopy, printing, scanning, typing, lamination, photos, ID cards, ICT) — price list + service tickets. */
function db_migrate_v8(PDO $pdo): void
{
    require_once __DIR__ . '/services.php';
    services_install($pdo);
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '8') ON DUPLICATE KEY UPDATE svalue = '8'");
}

/**
 * v7: rebrand to HIRAD Printing And Technology.
 * Only values that still have the old default wording are changed,
 * so anything you typed yourself in Shop Settings is kept.
 */
function db_migrate_v7(PDO $pdo): void
{
    $pdo->exec("UPDATE settings SET svalue = 'HIRAD Printing And Technology' WHERE skey = 'shop_name' AND (svalue IN ('Orbit Tech', '') OR svalue LIKE 'Gaadhsiiye%')");
    $pdo->exec("UPDATE settings SET svalue = 'Printing • Stationery • ICT Services' WHERE skey = 'shop_tagline' AND svalue IN ('Electronics • Books • Stationery & Printing', '')");
    $pdo->exec("UPDATE settings SET svalue = 'Thank you for choosing HIRAD Printing And Technology — Good ideas start here!' WHERE skey = 'receipt_footer' AND (svalue LIKE '%Orbit Tech%' OR svalue LIKE '%Gaadhsiiye%' OR svalue = '')");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '7') ON DUPLICATE KEY UPDATE svalue = '7'");
}

/**
 * v6: an electronics, books, stationery & printing-supplies shop.
 *  - repairs are no longer part of the system (old repair tables are left
 *    untouched so nothing is lost, they are simply not used)
 *  - technician roles become Sales Staff
 *  - product departments: devices, accessories, books, stationery, printing
 *  - products get a selling unit (pcs, box, ream, dozen ...)
 *  - credit sales get a due date
 *  - Daily Sheet sections follow the new departments
 */
function db_migrate_v6(PDO $pdo): void
{
    $hasColumn = fn(string $table, string $col): bool => (bool)$pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col))->fetch();

    // Roles: Admin and Sales Staff only
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','staff','staff_tech','technician') NOT NULL DEFAULT 'staff'");
    $pdo->exec("UPDATE users SET role = 'staff' WHERE role IN ('staff_tech','technician')");
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','staff') NOT NULL DEFAULT 'staff'");

    // Departments (category kind)
    $pdo->exec("ALTER TABLE categories MODIFY kind ENUM('device','accessory','part','book','stationery','printing','other') NOT NULL DEFAULT 'device'");
    $pdo->exec("UPDATE categories SET kind = 'accessory' WHERE kind = 'part'");
    $pdo->exec("ALTER TABLE categories MODIFY kind ENUM('device','accessory','book','stationery','printing','other') NOT NULL DEFAULT 'device'");
    $pdo->exec("INSERT IGNORE INTO categories (name, kind) VALUES
        ('Computer Accessories','accessory'),
        ('Textbooks','book'), ('Story & Religious Books','book'), ('Exercise Books & Notebooks','stationery'),
        ('Pens & Pencils','stationery'), ('Office & School Supplies','stationery'),
        ('Paper (A4 / A3)','printing'), ('Printer Ink & Toner','printing'), ('Printers & Photocopiers','device')");

    // Selling unit
    if (!$hasColumn('products', 'unit')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN unit VARCHAR(20) NOT NULL DEFAULT 'pcs' AFTER item_condition");
    }

    // Credit sales: when the customer promised to pay the balance
    if (!$hasColumn('sales', 'due_date')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN due_date DATE NULL AFTER payment_method");
    }

    // Daily Sheet sections
    $pdo->exec("ALTER TABLE daily_sheet_items MODIFY section ENUM('software','hardware','display','accessory','device','commission','book','stationery','printing','service') NOT NULL");
    $pdo->exec("UPDATE daily_sheet_items SET section = 'service' WHERE section IN ('software','hardware')");
    $pdo->exec("UPDATE daily_sheet_items SET section = 'accessory' WHERE section = 'display'");
    $pdo->exec("ALTER TABLE daily_sheet_items MODIFY section ENUM('device','accessory','book','stationery','printing','service','commission') NOT NULL");

    // Shop name and wording
        $pdo->exec("UPDATE settings SET svalue = 'Electronics • Books • Stationery & Printing' WHERE skey = 'shop_tagline' AND svalue LIKE '%Repair%'");

    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '6') ON DUPLICATE KEY UPDATE svalue = '6'");
}

/** v5: Loans (Deyn) — money / goods lent out or borrowed, with repayments. */
function db_migrate_v5(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS loans (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        loan_no VARCHAR(30) NULL,
        direction ENUM('given','taken') NOT NULL DEFAULT 'given' COMMENT 'given = lent out, they owe us · taken = borrowed, we owe them',
        kind ENUM('money','goods') NOT NULL DEFAULT 'money' COMMENT 'money = cash / mobile money changed hands · goods = item or service on credit',
        customer_id INT UNSIGNED NULL,
        party_name VARCHAR(150) NOT NULL,
        party_phone VARCHAR(50) NULL,
        description VARCHAR(255) NULL,
        amount DECIMAL(12,2) NOT NULL,
        paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        method VARCHAR(30) NULL COMMENT 'How the money was handed over (money loans only)',
        loan_date DATE NOT NULL,
        due_date DATE NULL,
        status ENUM('open','paid','written_off') NOT NULL DEFAULT 'open',
        notes TEXT NULL,
        closed_at DATETIME NULL,
        user_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_loans_no (loan_no),
        KEY idx_loans_party (party_name),
        KEY idx_loans_phone (party_phone),
        KEY idx_loans_date (loan_date),
        KEY idx_loans_status (direction, status),
        CONSTRAINT fk_loans_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL ON UPDATE CASCADE,
        CONSTRAINT fk_loans_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS loan_payments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        loan_id INT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        method VARCHAR(30) NOT NULL DEFAULT 'Cash',
        note VARCHAR(255) NULL,
        paid_at DATETIME NOT NULL,
        user_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_lp_loan (loan_id),
        KEY idx_lp_date (paid_at),
        CONSTRAINT fk_lp_loan FOREIGN KEY (loan_id) REFERENCES loans(id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_lp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '5') ON DUPLICATE KEY UPDATE svalue = '5'");
}

/** v4: Daily Sheet (software/hardware repairs, display, accessories, commissions, money count). */
function db_migrate_v4(PDO $pdo): void
{
    if ($pdo->query("SHOW TABLES LIKE 'repairs'")->fetch() && !$pdo->query("SHOW COLUMNS FROM repairs LIKE 'job_type'")->fetch()) {
        $pdo->exec("ALTER TABLE repairs ADD COLUMN job_type ENUM('hardware','software') NOT NULL DEFAULT 'hardware' AFTER device_type");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS daily_sheets (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        sheet_date DATE NOT NULL,
        zd DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Zaad dollar',
        zk DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Zaad shilling',
        ed DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'eDahab dollar',
        ek DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'eDahab shilling',
        dh DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Dollar cash in hand',
        kh DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Shilling cash in hand',
        sls_rate DECIMAL(12,2) NULL COMMENT 'Shillings per 1 dollar on that day',
        notes TEXT NULL,
        status ENUM('open','closed') NOT NULL DEFAULT 'open',
        income_total DECIMAL(12,2) NULL,
        out_total DECIMAL(12,2) NULL,
        net_total DECIMAL(12,2) NULL,
        counted_total DECIMAL(12,2) NULL,
        closed_by INT UNSIGNED NULL,
        closed_at DATETIME NULL,
        user_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_daily_sheets_date (sheet_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS daily_sheet_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        sheet_date DATE NOT NULL,
        section ENUM('software','hardware','display','accessory','device','commission') NOT NULL,
        item VARCHAR(150) NOT NULL,
        qty INT NOT NULL DEFAULT 1,
        price DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Unit price',
        cost DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Unit cost (optional)',
        method VARCHAR(30) NOT NULL DEFAULT 'Cash',
        user_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_dsi_date (sheet_date, section)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('sls_rate', '') ON DUPLICATE KEY UPDATE svalue = svalue");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '4') ON DUPLICATE KEY UPDATE svalue = '4'");
}

function db_migrate_v2(PDO $pdo): void
{
    // v2: security (audit log, login rate limits, log-out-everywhere) + "Sales & Technician" role
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'session_version'")->fetch()) {
        $pdo->exec("ALTER TABLE users ADD COLUMN session_version INT NOT NULL DEFAULT 1 AFTER last_login");
    }
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','staff','staff_tech','technician') NOT NULL DEFAULT 'staff'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, user_id INT UNSIGNED NULL, username VARCHAR(60) NULL,
        action VARCHAR(60) NOT NULL, details VARCHAR(500) NULL, ip VARCHAR(45) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_activity_user (user_id), KEY idx_activity_action (action), KEY idx_activity_date (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT, kind VARCHAR(20) NOT NULL DEFAULT 'login', ip VARCHAR(45) NOT NULL,
        username VARCHAR(60) NULL, success TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_la_ip (kind, ip, created_at), KEY idx_la_user (kind, username, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('session_timeout', '60') ON DUPLICATE KEY UPDATE svalue = svalue");
    $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('schema_version', '2') ON DUPLICATE KEY UPDATE svalue = '2'");
}

/** Run a query with params and return the statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Fetch one row (or null). */
function q_row(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** Fetch all rows. */
function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

/** Fetch a single value. */
function q_val(string $sql, array $params = []): mixed
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}
