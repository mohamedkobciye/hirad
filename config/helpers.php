<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/daily_sheet.php';
require_once __DIR__ . '/loans.php';
require_once __DIR__ . '/services.php';

/* =========================================================================
 |  Session, flash messages, redirects
 * ========================================================================= */

function ensure_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('ORBITTECH_SID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,      // cookie only over HTTPS on the live site
            'httponly' => true,      // JavaScript cannot read the session cookie
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function h(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

/** Redirect back to the page the form came from (falls back to $fallback). */
function redirect_back(string $fallback = 'index.php'): never
{
    $back = (string)($_POST['_back'] ?? '');
    if ($back !== '' && preg_match('#^index\.php(\?[A-Za-z0-9_=&%\-\.]*)?$#', $back)) {
        redirect('../' . $back);
    }
    // Fall back to the referring page when it is a page of this app
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '') {
        $parts = parse_url($ref);
        $sameHost = ($parts['host'] ?? '') === explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0];
        if ($sameHost && str_ends_with((string)($parts['path'] ?? ''), '/index.php')) {
            $qs = (string)($parts['query'] ?? '');
            $qs = preg_replace('/(^|&)(new|add)=1/', '', $qs);
            redirect('../index.php' . ($qs !== '' ? '?' . ltrim($qs, '&') : ''));
        }
    }
    redirect($fallback);
}

function set_flash(string $type, string $message): void
{
    ensure_session();
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    ensure_session();
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

/* =========================================================================
 |  CSRF protection
 * ========================================================================= */

function csrf_token(): string
{
    ensure_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

/** Hidden field that tells the action where to return to. */
function back_field(): string
{
    $uri = 'index.php' . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    return '<input type="hidden" name="_back" value="' . h($uri) . '">';
}

function csrf_check(): bool
{
    ensure_session();
    $sent = (string)($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    return $sent !== '' && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

/* =========================================================================
 |  Input helpers
 * ========================================================================= */

function post_string(string $key, int $maxLen = 255): string
{
    $val = trim((string)($_POST[$key] ?? ''));
    if (mb_strlen($val) > $maxLen) {
        $val = mb_substr($val, 0, $maxLen);
    }
    return $val;
}

/** Same as post_string but returns null for empty strings (for nullable DB columns). */
function post_nullable(string $key, int $maxLen = 255): ?string
{
    $v = post_string($key, $maxLen);
    return $v === '' ? null : $v;
}

function post_int(string $key, int $default = 0): int
{
    $raw = $_POST[$key] ?? null;
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $default;
    }
    return (int)$raw;
}

function post_id_or_null(string $key): ?int
{
    $v = post_int($key, 0);
    return $v > 0 ? $v : null;
}

/** A number with more decimals (unit costs such as $0.0417). */
function post_decimal(string $key, int $decimals = 4, float $default = 0.0): float
{
    $raw = $_POST[$key] ?? null;
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $default;
    }
    return round((float)$raw, $decimals);
}

function post_float(string $key, float $default = 0.0): float
{
    $raw = $_POST[$key] ?? null;
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $default;
    }
    return round((float)$raw, 2);
}

function valid_date(string $val, string $format = 'Y-m-d'): string
{
    $val = trim($val);
    if ($val === '') {
        return '';
    }
    $dt = DateTime::createFromFormat($format, $val);
    return ($dt && $dt->format($format) === $val) ? $val : '';
}

function post_date(string $key): string
{
    return valid_date((string)($_POST[$key] ?? ''));
}

function get_string(string $key, int $maxLen = 120): string
{
    $v = trim((string)($_GET[$key] ?? ''));
    return mb_substr($v, 0, $maxLen);
}

function get_int(string $key, int $default = 0): int
{
    $raw = $_GET[$key] ?? null;
    return ($raw !== null && is_numeric($raw)) ? (int)$raw : $default;
}

/* =========================================================================
 |  Authentication & permissions
 * ========================================================================= */

function current_user(): ?array
{
    ensure_session();
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $id = (int)($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return $user = null;
    }
    // 1) Log out after inactivity (Settings → session timeout)
    $timeout = max(5, (int)setting('session_timeout', '60')) * 60;
    $last = (int)($_SESSION['last_activity'] ?? 0);
    if ($last > 0 && time() - $last > $timeout) {
        end_user_session('You were signed out after ' . (int)($timeout / 60) . ' minutes without activity.');
        return $user = null;
    }
    // 2) Account must still be active, and not "logged out everywhere" by an admin / password change
    $row = q_row('SELECT id, name, username, role, phone, session_version FROM users WHERE id = ? AND active = 1', [$id]);
    if (!$row || (int)$row['session_version'] !== (int)($_SESSION['session_version'] ?? -1)) {
        end_user_session('Your session has ended. Please sign in again.');
        return $user = null;
    }
    $_SESSION['last_activity'] = time();
    return $user = $row;
}

/** Start a logged-in session after a correct password. */
function start_user_session(array $userRow): void
{
    ensure_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$userRow['id'];
    $_SESSION['session_version'] = (int)$userRow['session_version'];
    $_SESSION['last_activity'] = time();
}

/** End the login (keeps the session so a message can be shown on the login page). */
function end_user_session(string $message = ''): void
{
    ensure_session();
    unset($_SESSION['user_id'], $_SESSION['session_version'], $_SESSION['last_activity']);
    session_regenerate_id(true);
    if ($message !== '') {
        $_SESSION['flash'] = ['type' => 'info', 'message' => $message];
    }
}

/** Sign a user out on every device (after password change, disabling, or on request). */
function bump_session_version(int $userId): void
{
    q('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$userId]);
    if ($userId === (int)($_SESSION['user_id'] ?? 0)) {
        $_SESSION['session_version'] = (int)q_val('SELECT session_version FROM users WHERE id = ?', [$userId]);
    }
}

/* =========================================================================
 |  Security: client IP, headers, activity log, rate limits
 * ========================================================================= */

function client_ip(): string
{
    // REMOTE_ADDR only: X-Forwarded-For can be faked by anyone
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** Security headers. $private = page shows business data (never cache it). */
function security_headers(bool $private = true): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Robots-Tag: noindex, nofollow');
    if ($private) {
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
        header('Pragma: no-cache');
    }
}

/** Record who did what (Administration → Activity Log). Never breaks the page. */
function log_activity(string $action, string $details = '', ?int $userId = null, ?string $username = null): void
{
    try {
        $u = $userId === null ? current_user() : null;
        q('INSERT INTO activity_log (user_id, username, action, details, ip) VALUES (?, ?, ?, ?, ?)', [
            $userId ?? ($u ? (int)$u['id'] : null),
            $username ?? ($u['username'] ?? null),
            mb_substr($action, 0, 60),
            $details !== '' ? mb_substr($details, 0, 500) : null,
            client_ip(),
        ]);
    } catch (Throwable $e) {
        error_log('activity_log failed: ' . $e->getMessage());
    }
}

/** How many failed attempts of this kind from this IP (or for this username) in the last N minutes. */
function recent_failures(string $kind, int $minutes, ?string $username = null): int
{
    try {
        $byIp = (int)q_val("SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND ip = ? AND success = 0 AND created_at > NOW() - INTERVAL $minutes MINUTE", [$kind, client_ip()]);
        $byUser = $username !== null && $username !== ''
            ? (int)q_val("SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND username = ? AND success = 0 AND created_at > NOW() - INTERVAL $minutes MINUTE", [$kind, $username])
            : 0;
        return max($byIp, $byUser);
    } catch (Throwable $e) {
        return 0;
    }
}

function record_attempt(string $kind, ?string $username, bool $success): void
{
    try {
        q('INSERT INTO login_attempts (kind, ip, username, success) VALUES (?, ?, ?, ?)', [$kind, client_ip(), $username !== null ? mb_substr($username, 0, 60) : null, $success ? 1 : 0]);
        if (random_int(1, 50) === 1) {
            q('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 30 DAY');
        }
    } catch (Throwable $e) {
        // ignore
    }
}

/** Minimum password length for all accounts. */
const MIN_PASSWORD_LENGTH = 8;

function user_id(): ?int
{
    $u = current_user();
    return $u ? (int)$u['id'] : null;
}

function user_role(): string
{
    return (string)(current_user()['role'] ?? '');
}

function has_role(string ...$roles): bool
{
    return in_array(user_role(), $roles, true);
}

/** Which roles may open which page. */
function page_roles(): array
{
    $all = ['admin', 'staff'];
    return [
        'dashboard' => $all,
        'search' => $all,
        'profile' => $all,
        'pos' => $all,
        'services' => $all,
        'sales' => $all,
        'sale_view' => $all,
        // Stock (products, buying, purchases, categories, suppliers): administrators only
        'products' => ['admin'],
        'categories' => ['admin'],
        'purchases' => ['admin'],
        'purchase_new' => ['admin'],
        'purchase_view' => ['admin'],
        'suppliers' => ['admin'],
        'import_stock' => ['admin'],
        'customers' => $all,
        'customer_view' => $all,
        'expenses' => $all,
        'daily_sheet' => $all,
        'loans' => $all,
        'loan_view' => $all,
        'loan_report' => ['admin'],
        'loan_accounts' => $all,
        'loan_register' => $all,
        'reports' => ['admin'],
        'stock_report' => ['admin'],
        'users' => ['admin'],
        'settings' => ['admin'],
        'start_fresh' => ['admin'],
        'activity' => ['admin'],
    ];
}

function can_view(string $page): bool
{
    $roles = page_roles()[$page] ?? [];
    return in_array(user_role(), $roles, true);
}

function role_label(string $role): string
{
    return role_list()[$role] ?? ucfirst($role);
}

/** All roles with their display names. */
function role_list(): array
{
    return [
        'admin' => 'Administrator',
        'staff' => 'Sales Staff',
    ];
}

/* =========================================================================
 |  Settings (stored in the `settings` table)
 * ========================================================================= */

function settings_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        try {
            foreach (q_all('SELECT skey, svalue FROM settings') as $r) {
                $cache[$r['skey']] = (string)$r['svalue'];
            }
        } catch (Throwable $e) {
            $cache = [];
        }
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    return isset($all[$key]) && $all[$key] !== '' ? $all[$key] : $default;
}

function shop_name(): string
{
    return setting('shop_name', APP_NAME);
}

function payment_methods(): array
{
    $list = array_values(array_filter(array_map('trim', explode(',', setting('payment_methods', 'Cash,Zaad,eDahab')))));
    return $list ?: ['Cash'];
}

function low_stock_count(): int
{
    return (int)q_val('SELECT COUNT(*) FROM products WHERE active = 1 AND quantity <= reorder_level');
}

/* =========================================================================
 |  Formatting
 * ========================================================================= */

function money(float|int|string|null $amount): string
{
    $amount = (float)($amount ?? 0);
    $sym = setting('currency', '$');
    $neg = $amount < 0 ? '-' : '';
    return $neg . $sym . number_format(abs($amount), 2);
}

/** Unit cost: 2 decimals, or up to 4 when needed ($0.0417 for one pencil). */
function money_cost(float|int|string|null $amount): string
{
    $amount = (float)($amount ?? 0);
    if (abs(round($amount, 2) - $amount) < 0.00005) {
        return money($amount);
    }
    $sym = setting('currency', '$');
    $s = rtrim(number_format(abs($amount), 4), '0');
    return ($amount < 0 ? '-' : '') . $sym . $s;
}

/* =========================================================================
 |  Somaliland Shilling (prices are kept in US dollars; shillings are shown
 |  using the latest rate the admin entered in Shop Settings)
 * ========================================================================= */

/** Current rate: shillings for $1 (0 = not set yet). */
function sls_rate(): float
{
    return max(0.0, (float)setting('sls_rate', '0'));
}

/** Show shilling prices? (a rate is set and the option is on) */
function sls_on(): bool
{
    return sls_rate() > 0 && setting('sls_show', '1') === '1';
}

function sls_symbol(): string
{
    return setting('sls_symbol', 'SlSh');
}

/** Dollar amount → shillings, rounded to the shop's rounding step (e.g. nearest 100). */
function sls_amount(float|int|string|null $usd, ?float $rate = null): float
{
    $rate = $rate !== null && $rate > 0 ? $rate : sls_rate();
    $step = max(1, (int)setting('sls_round', '100'));
    return round(((float)$usd * $rate) / $step) * $step;
}

/** "SlSh 85,000" — empty string when no rate is set. Pass a sale's own rate to show its old value. */
function money_sls(float|int|string|null $usd, ?float $rate = null): string
{
    $rate = $rate !== null && $rate > 0 ? $rate : sls_rate();
    if ($rate <= 0) {
        return '';
    }
    $v = sls_amount($usd, $rate);
    return ($v < 0 ? '-' : '') . sls_symbol() . ' ' . number_format(abs($v));
}

/** Small grey shilling line under a dollar price (HTML), or '' when shillings are off. */
function sls_sub(float|int|string|null $usd, ?float $rate = null, string $class = 'sls-sub'): string
{
    if (setting('sls_show', '1') !== '1') {
        return '';
    }
    $t = money_sls($usd, $rate);
    return $t === '' ? '' : '<div class="' . h($class) . '">' . h($t) . '</div>';
}

/** Save a new rate (Settings or Daily Sheet). Does nothing when the rate did not change. */
function sls_set_rate(float $rate, string $source = 'settings'): bool
{
    $rate = round($rate, 2);
    if ($rate <= 0 || abs($rate - sls_rate()) < 0.005) {
        return false;
    }
    $u = current_user();
    $who = (string)($u['name'] ?? $u['username'] ?? '');
    $st = db()->prepare('INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)');
    $st->execute(['sls_rate', (string)$rate]);
    $st->execute(['sls_rate_at', date('Y-m-d H:i:s')]);
    $st->execute(['sls_rate_by', $who]);
    q('INSERT INTO exchange_rates (rate, source, user_id, username) VALUES (?, ?, ?, ?)', [$rate, $source, $u ? (int)$u['id'] : null, $who ?: null]);
    log_activity('rate_change', 'Shilling rate set to ' . number_format($rate) . ' for $1 (' . $source . ')');
    settings_all(true);
    return true;
}

function fmt_date(?string $value, string $format = 'd M Y'): string
{
    if (!$value) {
        return '—';
    }
    $ts = strtotime($value);
    return $ts ? date($format, $ts) : '—';
}

function fmt_datetime(?string $value): string
{
    return fmt_date($value, 'd M Y, g:i A');
}

function time_ago(?string $value): string
{
    if (!$value) {
        return '—';
    }
    $diff = time() - (int)strtotime($value);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' h ago';
    if ($diff < 86400 * 7) return floor($diff / 86400) . ' d ago';
    return fmt_date($value);
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $out .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $out ?: '?';
}

/* =========================================================================
 |  Business helpers
 * ========================================================================= */

/*
 | Departments: every category belongs to one, and every report, the POS and
 | the Daily Sheet are organised by them. The keys are stored in categories.kind.
 */
function departments(): array
{
    return [
        'device' => ['label' => 'Electronic devices', 'short' => 'Devices', 'icon' => 'phone', 'tone' => 'blue', 'hint' => 'Phones, laptops, tablets, printers'],
        'accessory' => ['label' => 'Electronic accessories', 'short' => 'Accessories', 'icon' => 'tag', 'tone' => 'teal', 'hint' => 'Chargers, cables, covers, earphones, flash disks'],
        'book' => ['label' => 'Books', 'short' => 'Books', 'icon' => 'book', 'tone' => 'violet', 'hint' => 'Textbooks, story, religious and reference books'],
        'stationery' => ['label' => 'Stationery', 'short' => 'Stationery', 'icon' => 'pen', 'tone' => 'amber', 'hint' => 'Pens, pencils, exercise books, files, school & office supplies'],
        'printing' => ['label' => 'Printing supplies', 'short' => 'Printing', 'icon' => 'printer', 'tone' => 'orange', 'hint' => 'Paper reams, ink, toner, cartridges'],
        'other' => ['label' => 'Other', 'short' => 'Other', 'icon' => 'box', 'tone' => 'slate', 'hint' => 'Anything else'],
    ];
}

function department_label(?string $kind): string
{
    return departments()[(string)$kind]['label'] ?? departments()['other']['label'];
}

function department_badge(?string $kind): string
{
    $d = departments()[(string)$kind] ?? departments()['other'];
    return badge($d['short'], $d['tone']);
}

/** Departments where each item has its own IMEI / serial number. */
function serial_departments(): array
{
    return ['device'];
}

/** Units a product can be sold in: single units first, then containers (box, dozen, roll…). */
function product_units(): array
{
    return simple_units() + pack_units();
}

/** Single units — nothing smaller inside. */
function simple_units(): array
{
    return ['pcs' => 'Piece', 'metre' => 'Metre', 'sheet' => 'Sheet', 'copy' => 'Copy', 'bottle' => 'Bottle'];
}

/**
 * Containers with smaller items inside (box of 20 pens, dozen pencils, ream of 500 sheets,
 * roll / box of 305 metres of network cable). The shop can sell the whole container,
 * or open it and sell what is inside one by one — then stock is kept in those inside units.
 */
function pack_units(): array
{
    return ['box' => 'Box', 'dozen' => 'Dozen', 'pack' => 'Pack', 'packet' => 'Packet', 'ream' => 'Ream', 'roll' => 'Roll', 'carton' => 'Carton', 'set' => 'Set', 'bundle' => 'Bundle'];
}

/** What can be inside a container (the unit it is sold in when opened). */
function inner_units(): array
{
    return ['pcs' => 'pieces', 'metre' => 'metres', 'sheet' => 'sheets'];
}

function unit_label(?string $unit, int $qty = 1): string
{
    $unit = (string)($unit ?: 'pcs');
    if ($unit === 'pcs') {
        return $qty === 1 ? 'pc' : 'pcs';
    }
    if ($unit === 'metre') {
        return 'm';
    }
    if ($unit === 'sheet') {
        return $qty === 1 ? 'sheet' : 'sheets';
    }
    return $unit;
}

/** Usual number inside a container (dozen = 12, ream = 500 sheets); 0 when it varies. */
function pack_default_size(?string $pack): int
{
    return ['dozen' => 12, 'ream' => 500][(string)$pack] ?? 0;
}

/** Usual inside unit of a container: ream → sheets, roll → metres, others → pieces. */
function pack_default_inner(?string $pack): string
{
    return ['ream' => 'sheet', 'roll' => 'metre'][(string)$pack] ?? 'pcs';
}

/** [pack unit, pieces per pack] of a product, or null when it is bought one by one. */
function product_pack(array $p): ?array
{
    $u = (string)($p['pack_unit'] ?? '');
    $n = (int)($p['pack_size'] ?? 1);
    return ($u !== '' && $n > 1) ? [$u, $n] : null;
}

/** Stock in pieces with the full packs it makes: "245 pcs · 12 box + 5". */
function stock_text(int $qty, array $p, bool $withPacks = true): string
{
    $t = $qty . ' ' . unit_label($p['unit'] ?? 'pcs', $qty);
    $pk = product_pack($p);
    if ($withPacks && $pk && $qty >= $pk[1]) {
        $full = intdiv($qty, $pk[1]);
        $loose = $qty % $pk[1];
        $t .= ' · ' . $full . ' ' . $pk[0] . ($loose ? ' + ' . $loose : '');
    }
    return $t;
}

/** "Box of 20 pcs" */
function pack_text(array $p): string
{
    $pk = product_pack($p);
    return $pk ? ucfirst($pk[0]) . ' of ' . $pk[1] . ' ' . unit_label($p['unit'] ?? 'pcs', $pk[1]) : '';
}

function badge(string $text, string $tone = 'slate'): string
{
    return '<span class="badge badge-' . h($tone) . '">' . h($text) . '</span>';
}

function condition_badge(string $c): string
{
    $map = ['new' => ['New', 'green'], 'used' => ['Used', 'amber'], 'refurbished' => ['Refurbished', 'blue']];
    [$t, $tone] = $map[$c] ?? [ucfirst($c), 'slate'];
    return badge($t, $tone);
}

function payment_badge(float $total, float $paid): string
{
    if ($total <= 0 && $paid <= 0) {
        return badge('No charge', 'slate');
    }
    if ($paid + 0.001 >= $total) {
        return badge('Paid', 'green');
    }
    if ($paid > 0) {
        return badge('Partial', 'amber');
    }
    return badge('Unpaid', 'red');
}

function expense_categories(): array
{
    return ['Rent', 'Electricity', 'Internet', 'Salaries', 'Transport', 'Printer maintenance', 'Shop equipment', 'Marketing', 'Food & Tea', 'Other'];
}

/** Find or create a customer from inline "new customer" fields; returns id or null. */
function resolve_customer(?int $customerId, string $newName, string $newPhone, ?string $idNumber = null): ?int
{
    if ($customerId) {
        return $customerId;
    }
    $newName = trim($newName);
    $newPhone = trim($newPhone);
    if ($newName === '' && $newPhone === '') {
        return null;
    }
    if ($newPhone !== '') {
        $existing = q_val('SELECT id FROM customers WHERE phone = ? LIMIT 1', [$newPhone]);
        if ($existing) {
            if ($idNumber) {
                q('UPDATE customers SET id_number = COALESCE(id_number, ?) WHERE id = ?', [$idNumber, $existing]);
            }
            return (int)$existing;
        }
    }
    q('INSERT INTO customers (name, phone, id_number) VALUES (?, ?, ?)', [
        $newName !== '' ? $newName : 'Customer ' . $newPhone,
        $newPhone !== '' ? $newPhone : null,
        $idNumber ?: null,
    ]);
    return (int)db()->lastInsertId();
}

/** WhatsApp link for a local phone number (063… → 25263…). */
function wa_link(?string $phone, string $message): string
{
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    } elseif (str_starts_with($digits, '0')) {
        $digits = '252' . substr($digits, 1);
    } elseif (strlen($digits) <= 9) {
        $digits = '252' . $digits;
    }
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
}

/** Base URL of the app, e.g. http://localhost/hirad/ */
function app_url(string $path = ''): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host =$_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (str_ends_with($dir, '/actions')) {
        $dir = substr($dir, 0, -8);
    }
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/' . ltrim($path, '/');
}

/** Show only the last 4 characters of an ID/passport number to non-admins (data minimisation). */
function mask_id(?string $idNumber): string
{
    $idNumber = (string)$idNumber;
    if ($idNumber === '' || has_role('admin')) {
        return $idNumber;
    }
    $len = mb_strlen($idNumber);
    return $len <= 4 ? str_repeat('•', $len) : str_repeat('•', $len - 4) . mb_substr($idNumber, -4);
}
