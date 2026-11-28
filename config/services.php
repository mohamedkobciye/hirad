<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | Services — photocopy, printing, scanning, typing, lamination,
 | passport photos, ID cards, binding and ICT services
 |--------------------------------------------------------------------------
 | Services are not stock items: they have a price list (services table) and
 | every job done for a customer is saved as a service ticket (SRV-000001)
 | with its lines. Tickets appear automatically on the Daily Sheet
 | ("Printing & other services"), the Dashboard and the Profit report.
 */

/** Service groups: label, icon and colour of the tiles. */
function service_groups(): array
{
    // Same order as the HIRAD service list
    return [
        'print' => ['label' => 'Printing', 'icon' => 'printer', 'tone' => 'blue'],
        'copy' => ['label' => 'Photocopy', 'icon' => 'printer', 'tone' => 'brand'],
        'photo' => ['label' => 'Passport Photo', 'icon' => 'user', 'tone' => 'orange'],
        'design' => ['label' => 'Graphic Design', 'icon' => 'edit', 'tone' => 'red'],
        'idcard' => ['label' => 'ID Card Services', 'icon' => 'credit', 'tone' => 'red'],
        'lamination' => ['label' => 'Lamination', 'icon' => 'shield', 'tone' => 'amber'],
        'typing' => ['label' => 'Typing & Documents', 'icon' => 'edit', 'tone' => 'violet'],
        'ict' => ['label' => 'Computer Services', 'icon' => 'cpu', 'tone' => 'navy'],
        'network' => ['label' => 'Networking', 'icon' => 'link', 'tone' => 'teal'],
        'scan' => ['label' => 'Scanning', 'icon' => 'layers', 'tone' => 'teal'],
        'binding' => ['label' => 'Binding', 'icon' => 'book', 'tone' => 'slate'],
        'other' => ['label' => 'Other services', 'icon' => 'box', 'tone' => 'slate'],
    ];
}

function service_group_label(?string $g): string
{
    return service_groups()[(string)$g]['label'] ?? service_groups()['other']['label'];
}

/** Units a service can be counted in. */
function service_units(): array
{
    return ['page' => 'page', 'copy' => 'copy', 'side' => 'side', 'photo' => 'photo', 'set' => 'set', 'card' => 'card', 'sheet' => 'sheet', 'document' => 'document', 'book' => 'book', 'job' => 'job', 'hour' => 'hour'];
}

function service_unit_label(?string $unit, int $qty = 1): string
{
    $u = (string)($unit ?: 'job');
    if ($qty === 1) {
        return $u;
    }
    return $u === 'copy' ? 'copies' : $u . 's';
}

/** Starter price list (prices are 0: the administrator sets the shop's own prices). */
function service_defaults(): array
{
    return [
        ['Photocopy A4 — black & white', 'copy', 'page'],
        ['Photocopy A4 — colour', 'copy', 'page'],
        ['Photocopy A3 — black & white', 'copy', 'page'],
        ['Photocopy ID / passport (both sides)', 'copy', 'copy'],
        ['Print A4 — black & white', 'print', 'page'],
        ['Print A4 — colour', 'print', 'page'],
        ['Print A3 — colour', 'print', 'page'],
        ['Photo print 4×6', 'print', 'photo'],
        ['Scanning (PDF / e-mail / flash disk)', 'scan', 'page'],
        ['Typing', 'typing', 'page'],
        ['CV / letter writing', 'typing', 'document'],
        ['Lamination A4', 'lamination', 'sheet'],
        ['Lamination ID size', 'lamination', 'card'],
        ['Passport photos', 'photo', 'set'],
        ['ID card printing', 'idcard', 'card'],
        ['Spiral binding', 'binding', 'book'],
        ['Online application / registration', 'ict', 'job'],
        ['E-mail & internet service', 'ict', 'job'],
        ['Software / Windows installation', 'ict', 'job'],
        ['Logo design', 'design', 'job'],
        ['Poster / flyer design', 'design', 'job'],
        ['Business card design', 'design', 'job'],
        ['ID card design & printing', 'idcard', 'card'],
        ['Lamination A5', 'lamination', 'sheet'],
        ['Network setup & configuration', 'network', 'job'],
    ];
}

/** Add starter services that are missing (by name). Never changes prices or services you edited. */
function services_add_defaults(PDO $pdo): void
{
    $st = $pdo->prepare('INSERT IGNORE INTO services (name, grp, unit, price, cost, sort_order) VALUES (?, ?, ?, 0, 0, ?)');
    $order = array_keys(service_groups());
    foreach (service_defaults() as $i => [$name, $grp, $unit]) {
        $st->execute([$name, $grp, $unit, (array_search($grp, $order, true) + 1) * 100 + $i]);
    }
}

/** Create the services tables and the starter price list (used by the database upgrade). */
function services_install(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS services (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(120) NOT NULL,
        grp ENUM('print','copy','photo','design','idcard','lamination','typing','ict','network','scan','binding','other') NOT NULL DEFAULT 'other',
        unit VARCHAR(20) NOT NULL DEFAULT 'job',
        price DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Selling price per unit',
        cost DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Optional cost per unit (paper, toner, ...) for profit',
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_services_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS service_sales (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        ref_no VARCHAR(30) NULL,
        customer_name VARCHAR(150) NULL,
        customer_phone VARCHAR(50) NULL,
        subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash',
        notes VARCHAR(255) NULL,
        user_id INT UNSIGNED NULL,
        done_at DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_service_sales_ref (ref_no),
        KEY idx_service_sales_date (done_at),
        KEY idx_service_sales_phone (customer_phone),
        CONSTRAINT fk_service_sales_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS service_sale_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        service_sale_id INT UNSIGNED NOT NULL,
        service_id INT UNSIGNED NULL,
        name VARCHAR(120) NOT NULL COMMENT 'Service name at the time (kept if the service is renamed or deleted)',
        grp VARCHAR(20) NOT NULL DEFAULT 'other',
        unit VARCHAR(20) NOT NULL DEFAULT 'job',
        qty INT NOT NULL DEFAULT 1,
        unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        unit_cost DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
        PRIMARY KEY (id),
        KEY idx_ssi_sale (service_sale_id),
        KEY idx_ssi_service (service_id),
        CONSTRAINT fk_ssi_sale FOREIGN KEY (service_sale_id) REFERENCES service_sales(id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_ssi_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if ((int)$pdo->query('SELECT COUNT(*) FROM services')->fetchColumn() === 0) {
        services_add_defaults($pdo);
    }
}

/** Is the services module installed (tables exist)? */
function services_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            db()->query('SELECT 1 FROM service_sales LIMIT 1');
            $ok = true;
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** Totals of service tickets between two dates: n, revenue (after discount), cost, discount, lines revenue. */
function services_totals(string $from, string $to): array
{
    $z = ['n' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'discount' => 0.0, 'qty' => 0];
    if (!services_ready()) {
        return $z;
    }
    $h = q_row('SELECT COUNT(*) n, COALESCE(SUM(total),0) revenue, COALESCE(SUM(discount),0) discount FROM service_sales WHERE DATE(done_at) BETWEEN ? AND ?', [$from, $to]);
    $l = q_row('SELECT COALESCE(SUM(i.qty * i.unit_cost),0) cost, COALESCE(SUM(i.qty),0) qty FROM service_sale_items i JOIN service_sales s ON s.id = i.service_sale_id WHERE DATE(s.done_at) BETWEEN ? AND ?', [$from, $to]);
    return ['n' => (int)$h['n'], 'revenue' => (float)$h['revenue'], 'cost' => (float)$l['cost'], 'discount' => (float)$h['discount'], 'qty' => (int)$l['qty']];
}
