<?php
declare(strict_types=1);

$presets = [
    'today' => ['Today', date('Y-m-d'), date('Y-m-d')],
    'yesterday' => ['Yesterday', date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
    'week' => ['This week', date('Y-m-d', strtotime('monday this week')), date('Y-m-d')],
    'month' => ['This month', date('Y-m-01'), date('Y-m-d')],
    'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
];
$range = get_string('range');
if (isset($presets[$range])) {
    [, $from, $to] = $presets[$range];
} else {
    $from = valid_date(get_string('from')) ?: date('Y-m-01');
    $to = valid_date(get_string('to')) ?: date('Y-m-d');
    $range = '';
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$term = get_string('q');
$pay = get_string('pay');
$method = get_string('method', 30);
$seller = get_int('seller');
$dept = get_string('dept', 20);
if (!isset(departments()[$dept])) {
    $dept = '';
}
$page = max(1, get_int('p', 1));
$per = 25;
$isAdmin = has_role('admin');

$where = ['DATE(s.sold_at) BETWEEN :from AND :to'];
$params = [':from' => $from, ':to' => $to];
if ($term !== '') {
    $where[] = '(s.invoice_no LIKE :t OR c.name LIKE :t OR c.phone LIKE :t
                 OR EXISTS (SELECT 1 FROM sale_items si JOIN products pp ON pp.id = si.product_id WHERE si.sale_id = s.id AND (si.imei LIKE :t OR pp.name LIKE :t OR pp.sku LIKE :t)))';
    $params[':t'] = '%' . $term . '%';
}
if ($pay === 'paid') {
    $where[] = 's.paid >= s.total';
} elseif ($pay === 'credit') {
    $where[] = 's.paid < s.total';
} elseif ($pay === 'overdue') {
    $where[] = 's.paid < s.total AND s.due_date IS NOT NULL AND s.due_date < CURDATE()';
}
if ($method !== '') {
    $where[] = 's.payment_method = :m';
    $params[':m'] = $method;
}
if ($seller > 0) {
    $where[] = 's.user_id = :u';
    $params[':u'] = $seller;
}
if ($dept !== '') {
    $where[] = "EXISTS (SELECT 1 FROM sale_items sd JOIN products pd ON pd.id = sd.product_id LEFT JOIN categories cd ON cd.id = pd.category_id
                        WHERE sd.sale_id = s.id AND COALESCE(cd.kind, 'other') = :dept)";
    $params[':dept'] = $dept;
}
$w = implode(' AND ', $where);

$sum = q_row(
    "SELECT COUNT(*) n, COALESCE(SUM(s.total),0) total, COALESCE(SUM(s.paid),0) paid, COALESCE(SUM(s.discount),0) discount
     FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE $w", $params
);
$itemSum = q_row(
    "SELECT COALESCE(SUM(si.qty),0) qty, COALESCE(SUM(si.qty * si.unit_cost),0) cost
     FROM sale_items si JOIN sales s ON s.id = si.sale_id LEFT JOIN customers c ON c.id = s.customer_id WHERE $w", $params
);
$profit = (float)$sum['total'] - (float)$itemSum['cost'];
$avg = (int)$sum['n'] > 0 ? (float)$sum['total'] / (int)$sum['n'] : 0;

// Sales in the same filter, split by department (what was actually sold)
$byDept = q_all(
    "SELECT COALESCE(cat.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) amount
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id
     LEFT JOIN categories cat ON cat.id = pr.category_id LEFT JOIN customers c ON c.id = s.customer_id
     WHERE $w GROUP BY COALESCE(cat.kind, 'other') ORDER BY amount DESC", $params
);

$select = "SELECT s.*, c.name AS customer, c.phone, u.name AS seller,
            (SELECT COALESCE(SUM(qty),0) FROM sale_items WHERE sale_id = s.id) AS items,
            (SELECT COALESCE(SUM(qty * unit_cost),0) FROM sale_items WHERE sale_id = s.id) AS cost
     FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.user_id
     WHERE $w ORDER BY s.id DESC";

if (get_string('export') === 'csv' && $isAdmin) {
    log_activity('export', 'Exported sales CSV ' . $from . ' to ' . $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sales-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Invoice', 'Date', 'Customer', 'Phone', 'Items', 'Subtotal', 'Discount', 'Total', 'Paid', 'Balance', 'Pay by', 'Method', 'Profit', 'Sold by'], ',', '"', '\\');
    foreach (q_all($select, $params) as $s) {
        fputcsv($out, [
            $s['invoice_no'], $s['sold_at'], $s['customer'] ?? 'Walk-in', $s['phone'] ?? '', (int)$s['items'],
            $s['subtotal'], $s['discount'], $s['total'], $s['paid'], round((float)$s['total'] - (float)$s['paid'], 2),
            $s['due_date'] ?? '', $s['payment_method'], round((float)$s['total'] - (float)$s['cost'], 2), $s['seller'] ?? '',
        ], ',', '"', '\\');
    }
    exit;
}

$rows = q_all($select . " LIMIT $per OFFSET " . (($page - 1) * $per), $params);
$sellers = q_all('SELECT id, name FROM users ORDER BY name');
$query = ['page' => 'sales', 'from' => $from, 'to' => $to, 'q' => $term, 'pay' => $pay, 'method' => $method, 'seller' => $seller ?: '', 'dept' => $dept];

render_layout('Sales History', 'sales', function () use ($rows, $sum, $itemSum, $profit, $avg, $byDept, $from, $to, $range, $presets, $term, $pay, $method, $seller, $dept, $page, $per, $isAdmin, $sellers, $query) {
    ?>
    <div class="page-actions">
        <div class="chips">
            <?php foreach ($presets as $k => [$label]): ?>
                <a class="chip<?= $range === $k ? ' active' : '' ?>" href="index.php?<?= h(http_build_query(['range' => $k] + $query)) ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="spacer"></div>
        <?php if ($isAdmin): ?>
            <a class="btn btn-light" href="index.php?<?= h(http_build_query($query + ['export' => 'csv'])) ?>"><?= icon('download') ?> Export CSV</a>
        <?php endif; ?>
        <a href="index.php?page=pos" class="btn btn-primary"><?= icon('plus') ?> New sale</a>
    </div>

    <form class="filters card filter-card" method="get">
        <input type="hidden" name="page" value="sales">
        <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
        <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
        <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Invoice, customer, phone, product, IMEI"></div>
        <select name="dept">
            <option value="">All departments</option>
            <?php foreach (departments() as $k => $d): ?><option value="<?= h($k) ?>" <?= $dept === $k ? 'selected' : '' ?>><?= h($d['label']) ?></option><?php endforeach; ?>
        </select>
        <select name="pay">
            <option value="">All payments</option>
            <option value="paid" <?= $pay === 'paid' ? 'selected' : '' ?>>Fully paid</option>
            <option value="credit" <?= $pay === 'credit' ? 'selected' : '' ?>>On credit (balance due)</option>
            <option value="overdue" <?= $pay === 'overdue' ? 'selected' : '' ?>>Credit — overdue</option>
        </select>
        <select name="method">
            <option value="">All methods</option>
            <?php foreach (payment_methods() as $m): ?><option <?= $method === $m ? 'selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?>
        </select>
        <select name="seller">
            <option value="">All staff</option>
            <?php foreach ($sellers as $u): ?><option value="<?= (int)$u['id'] ?>" <?= $seller === (int)$u['id'] ? 'selected' : '' ?>><?= h($u['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
        <a class="btn btn-ghost" href="index.php?page=sales">Reset</a>
    </form>

    <div class="stat-strip">
        <div><span>Invoices</span><strong><?= (int)$sum['n'] ?></strong></div>
        <div><span>Items sold</span><strong><?= (int)$itemSum['qty'] ?></strong></div>
        <div><span>Total sales</span><strong><?= money($sum['total']) ?></strong></div>
        <div><span>Average sale</span><strong><?= money($avg) ?></strong></div>
        <div><span>Received</span><strong class="text-green"><?= money($sum['paid']) ?></strong></div>
        <div><span>On credit</span><strong class="text-red"><?= money((float)$sum['total'] - (float)$sum['paid']) ?></strong></div>
        <?php if ($isAdmin): ?><div><span>Profit</span><strong class="<?= $profit >= 0 ? 'text-green' : 'text-red' ?>"><?= money($profit) ?></strong></div><?php endif; ?>
    </div>

    <?php if ($byDept): ?>
        <div class="dept-strip">
            <?php $deptTotal = max(0.01, array_sum(array_map(fn($d) => (float)$d['amount'], $byDept))); ?>
            <?php foreach ($byDept as $d): $meta = departments()[$d['kind']] ?? departments()['other']; ?>
                <a class="dept-pill tone-<?= h($meta['tone']) ?><?= $dept === $d['kind'] ? ' active' : '' ?>" href="index.php?<?= h(http_build_query(['dept' => $d['kind']] + $query)) ?>">
                    <?= icon($meta['icon']) ?>
                    <span><strong><?= h($meta['short']) ?></strong><small><?= (int)$d['qty'] ?> sold · <?= round((float)$d['amount'] / $deptTotal * 100) ?>%</small></span>
                    <em><?= money($d['amount']) ?></em>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <?php if (!$rows): ?>
            <?php empty_state('receipt', 'No sales match these filters', 'Try a different date range or filter, or make a new sale.', '<a class="btn btn-primary btn-sm" href="index.php?page=pos">' . icon('cart') . ' New sale</a>'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Invoice</th><th>Date</th><th>Customer</th><th class="num">Items</th><th class="num">Total</th><th>Payment</th><?php if ($isAdmin): ?><th class="num">Profit</th><?php endif; ?><th>By</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $s): ?>
                        <?php $bal = round((float)$s['total'] - (float)$s['paid'], 2); $late = credit_sale_days_late($s); ?>
                        <tr>
                            <td class="nowrap"><a class="link strong" href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>"><?= h($s['invoice_no']) ?></a></td>
                            <td class="nowrap"><?= h(fmt_date($s['sold_at'])) ?><div class="muted small"><?= h(date('H:i', strtotime($s['sold_at']))) ?></div></td>
                            <td><?= h($s['customer'] ?? 'Walk-in') ?><div class="muted small"><?= h($s['phone'] ?? '') ?></div></td>
                            <td class="num"><?= (int)$s['items'] ?></td>
                            <td class="num strong"><?= money($s['total']) ?></td>
                            <td>
                                <?= payment_badge((float)$s['total'], (float)$s['paid']) ?> <span class="muted small"><?= h($s['payment_method']) ?></span>
                                <?php if ($bal > 0): ?>
                                    <div class="small <?= $late > 0 ? 'text-red strong' : 'muted' ?>">owes <?= money($bal) ?><?= $s['due_date'] ? ' · ' . ($late > 0 ? $late . 'd late' : 'by ' . h(fmt_date($s['due_date'], 'd M'))) : '' ?></div>
                                <?php endif; ?>
                            </td>
                            <?php if ($isAdmin): ?><td class="num text-green"><?= money((float)$s['total'] - (float)$s['cost']) ?></td><?php endif; ?>
                            <td class="muted"><?= h($s['seller'] ?? '—') ?></td>
                            <td class="actions">
                                <a class="icon-btn" title="View" href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>"><?= icon('eye') ?></a>
                                <a class="icon-btn" title="Print receipt" target="_blank" href="print.php?type=sale&id=<?= (int)$s['id'] ?>"><?= icon('printer') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php pager((int)$sum['n'], $per, $page, $query); ?>
        <?php endif; ?>
    </div>
    <?php
});
