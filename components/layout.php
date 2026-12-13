<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/icons.php';

/**
 * Main app layout (sidebar + top bar).
 *
 * @param string   $title     Page title shown in the top bar
 * @param string   $active    Active nav key
 * @param callable $contentFn Prints the page content
 * @param array    $opts      ['subtitle' => '...', 'actions' => fn() => ...]
 */
function render_layout(string $title, string $active, callable $contentFn, array $opts = []): void
{
    $flash = get_flash();
    $user = current_user();
    $shop = shop_name();
    $lowStock = has_role('admin') ? low_stock_count() : 0;
    $loansLate = can_view('loans') ? loans_overdue_count() + credit_sales_overdue_count() : 0;

    $groups = [
        'Overview' => [
            'dashboard' => ['Dashboard', 'dashboard', null],
            'daily_sheet' => ['Daily Sheet', 'calendar', null],
        ],
        'Sales' => [
            'pos' => ['New Sale (POS)', 'cart', null],
            'sales' => ['Sales History', 'receipt', null],
        ],
        'Services' => [
            'services' => ['Copy, Print & Services', 'printer', null],
        ],
        'Credit & Loans (Deyn)' => [
            'loans' => ['Loans & Credit', 'credit', $loansLate > 0 ? $loansLate : null],
            'loan_report' => ['Loan Report', 'trend', null],
        ],
        'Stock' => [
            'products' => ['Products & Stock', 'box', $lowStock > 0 ? $lowStock : null],
            'purchase_new' => ['Buy Stock / Devices', 'cash-in', null],
            'purchases' => ['Purchase History', 'layers', null],
            'categories' => ['Categories', 'tag', null],
            'suppliers' => ['Suppliers', 'truck', null],
        ],
        'People & Money' => [
            'customers' => ['Customers', 'users', null],
            'expenses' => ['Expenses', 'wallet', null],
        ],
        'Reports' => [
            'reports' => ['Profit & Sales Report', 'chart', null],
            'stock_report' => ['Stock Report', 'box', null],
        ],
        'Administration' => [
            'users' => ['Users & Roles', 'shield', null],
            'settings' => ['Shop Settings', 'settings', null],
            'activity' => ['Activity Log', 'clock', null],
        ],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($title) ?> · <?= h($shop) ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= h(APP_VERSION) ?>">
    <script>window.APP = {csrf: <?= json_encode(csrf_token()) ?>, currency: <?= json_encode(setting('currency', '$')) ?>,
        sls: {rate: <?= json_encode(sls_on() ? sls_rate() : 0) ?>, sym: <?= json_encode(sls_symbol()) ?>, step: <?= max(1, (int)setting('sls_round', '100')) ?>}};
        /* Dollars → "SlSh 85,000" ('' when no rate is set) */
        APP.slsFmt = function (usd, rate) {
            const r = rate || APP.sls.rate; if (!(r > 0)) return '';
            const v = Math.round((+usd || 0) * r / APP.sls.step) * APP.sls.step;
            return (v < 0 ? '-' : '') + APP.sls.sym + ' ' + Math.abs(v).toLocaleString('en-US');
        };</script>
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="index.php">
            <img src="assets/images/logo-mark.png" alt="" class="brand-logo">
            <span>
                <span class="brand-name"><?= h($shop) ?></span>
                <span class="brand-sub"><?= h(setting('shop_tagline', 'Printing • Stationery • ICT Services')) ?></span>
            </span>
        </a>
        <nav class="nav">
            <?php foreach ($groups as $gLabel => $items): ?>
                <?php $visible = array_filter($items, fn($k) => can_view($k), ARRAY_FILTER_USE_KEY); ?>
                <?php if (!$visible) continue; ?>
                <div class="nav-group"><?= h($gLabel) ?></div>
                <?php foreach ($visible as $key => [$label, $ico, $count]): ?>
                    <a href="index.php?page=<?= h($key) ?>" class="nav-link<?= $key === $active ? ' active' : '' ?>">
                        <?= icon($ico) ?><span><?= h($label) ?></span>
                        <?php if ($count): ?><span class="nav-count"><?= (int)$count ?></span><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
    </aside>
    <div class="sidebar-backdrop" data-sidebar-close></div>

    <div class="main">
        <header class="topbar">
            <button class="icon-btn only-mobile" data-sidebar-open aria-label="Open menu"><?= icon('menu') ?></button>
            <div class="topbar-title">
                <h1><?= h($title) ?></h1>
                <?php if (!empty($opts['subtitle'])): ?><p><?= h($opts['subtitle']) ?></p><?php endif; ?>
            </div>
            <form class="topbar-search" action="index.php" method="get" role="search">
                <input type="hidden" name="page" value="search">
                <?= icon('search') ?>
                <input type="search" name="q" placeholder="Search customer, phone, product, IMEI, invoice, loan…" value="<?= h($_GET['page'] ?? '') === 'search' ? h($_GET['q'] ?? '') : '' ?>">
            </form>
            <div class="topbar-actions">
                <?php if (can_view('pos')): ?>
                    <a href="index.php?page=pos" class="btn btn-primary btn-sm hide-sm"><?= icon('cart') ?> Sell</a>
                <?php endif; ?>
                <?php if (can_view('purchase_new')): ?>
                    <a href="index.php?page=purchase_new" class="btn btn-dark btn-sm hide-sm"><?= icon('cash-in') ?> Buy stock</a>
                <?php endif; ?>
                <?php $slsRate = sls_rate(); ?>
                <?php if ($slsRate > 0 || has_role('admin')): ?>
                <div class="dropdown">
                    <button class="rate-chip<?= $slsRate > 0 ? '' : ' warn' ?>" data-dropdown title="Dollar → Shilling rate">
                        <?= $slsRate > 0 ? '$1 = <strong>' . h(number_format($slsRate)) . '</strong> <span class="hide-sm">' . h(sls_symbol()) . '</span>' : icon('alert') . ' <span>Set rate</span>' ?>
                    </button>
                    <div class="dropdown-menu rate-menu">
                        <div class="rate-menu-body">
                            <strong>Dollar → Shilling</strong>
                            <?php if ($slsRate > 0): ?><small class="muted">$1 = <?= h(number_format($slsRate)) ?> <?= h(sls_symbol()) ?><?= setting('sls_rate_at') ? ' · since ' . h(fmt_datetime(setting('sls_rate_at'))) : '' ?></small><?php endif; ?>
                            <?php if (has_role('admin')): ?>
                                <form method="post" action="actions/rate.php" class="rate-form">
                                    <?= csrf_field() ?>
                                    <input type="number" name="sls_rate" min="1" step="any" required placeholder="e.g. 8500" value="<?= $slsRate > 0 ? h((string)(float)$slsRate) : '' ?>">
                                    <button class="btn btn-primary btn-sm">Save</button>
                                </form>
                                <a href="index.php?page=settings#rate" class="small link">Rate settings &amp; history</a>
                            <?php else: ?>
                                <small class="muted">Only the admin can change the rate.</small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <div class="dropdown">
                    <button class="user-chip" data-dropdown>
                        <span class="avatar"><?= h(initials($user['name'] ?? '')) ?></span>
                        <span class="user-meta hide-sm">
                            <strong><?= h($user['name'] ?? '') ?></strong>
                            <small><?= h(role_label($user['role'] ?? '')) ?></small>
                        </span>
                    </button>
                    <div class="dropdown-menu">
                        <a href="index.php?page=profile"><?= icon('key') ?> My profile & password</a>
                        <a href="logout.php" class="danger"><?= icon('logout') ?> Log out</a>
                    </div>
                </div>
            </div>
        </header>

        <main class="content">
            <?php if (!empty($opts['actions']) || !empty($opts['back'])): ?>
                <div class="page-actions">
                    <?php if (!empty($opts['back'])): ?>
                        <a href="<?= h($opts['back']) ?>" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> Back</a>
                    <?php endif; ?>
                    <div class="spacer"></div>
                    <?php if (!empty($opts['actions'])) { ($opts['actions'])(); } ?>
                </div>
            <?php endif; ?>
            <?php $contentFn(); ?>
            <footer class="app-foot">© <?= date('Y') ?> <?= h($shop) ?> · Management System v<?= h(APP_VERSION) ?></footer>
        </main>
    </div>
</div>

<div id="toasts" class="toasts">
    <?php if ($flash): ?>
        <div class="toast toast-<?= h($flash['type'] ?? 'info') ?>" data-autohide>
            <?= icon(($flash['type'] ?? '') === 'success' ? 'check' : (($flash['type'] ?? '') === 'error' ? 'alert' : 'info')) ?>
            <div><?= h($flash['message'] ?? '') ?></div>
            <button class="toast-x" data-toast-close aria-label="Close"><?= icon('x') ?></button>
        </div>
    <?php endif; ?>
</div>

<div class="modal" data-modal="confirm" hidden>
    <div class="modal-card modal-sm">
        <div class="confirm-body">
            <div class="confirm-icon"><?= icon('alert') ?></div>
            <h3>Are you sure?</h3>
            <p data-confirm-text>This action cannot be undone.</p>
        </div>
        <div class="modal-foot">
            <button type="button" class="btn btn-light" data-modal-close>Cancel</button>
            <button type="button" class="btn btn-danger" data-confirm-ok>Yes, continue</button>
        </div>
    </div>
</div>

<script src="assets/js/app.js?v=<?= h(APP_VERSION) ?>"></script>
</body>
</html>
    <?php
}

/** Start a modal dialog. Close it with modal_end(). */
function modal_start(string $id, string $title, string $size = ''): void
{
    ?>
    <div class="modal" data-modal="<?= h($id) ?>" hidden>
        <div class="modal-card <?= h($size) ?>">
            <div class="modal-head">
                <h3><?= h($title) ?></h3>
                <button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button>
            </div>
    <?php
}

function modal_end(): void
{
    echo "</div></div>\n";
}

/** Empty-state block. */
function empty_state(string $icon, string $title, string $text = '', string $actionHtml = ''): void
{
    ?>
    <div class="empty">
        <div class="empty-icon"><?= icon($icon) ?></div>
        <h4><?= h($title) ?></h4>
        <?php if ($text !== ''): ?><p><?= h($text) ?></p><?php endif; ?>
        <?= $actionHtml ?>
    </div>
    <?php
}

/** Build <option> list. */
function options(array $rows, string $valueKey, string $labelKey, mixed $selected = null, string $placeholder = ''): string
{
    $out = $placeholder !== '' ? '<option value="">' . h($placeholder) . '</option>' : '';
    foreach ($rows as $r) {
        $v = (string)$r[$valueKey];
        $sel = ((string)$selected === $v) ? ' selected' : '';
        $out .= '<option value="' . h($v) . '"' . $sel . '>' . h($r[$labelKey]) . '</option>';
    }
    return $out;
}

/** Simple pager. */
function pager(int $total, int $perPage, int $current, array $query): void
{
    $pages = (int)ceil($total / max(1, $perPage));
    if ($pages <= 1) {
        return;
    }
    echo '<div class="pager">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($pages > 10 && $i > 2 && $i < $pages - 1 && abs($i - $current) > 2) {
            if ($i === 3 || $i === $pages - 2) echo '<span class="pager-gap">…</span>';
            continue;
        }
        $query['p'] = $i;
        $cls = $i === $current ? 'active' : '';
        echo '<a class="' . $cls . '" href="index.php?' . h(http_build_query($query)) . '">' . $i . '</a>';
    }
    echo '</div>';
}
