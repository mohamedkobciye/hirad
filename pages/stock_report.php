<?php
declare(strict_types=1);

/*
 | Stock Report (admin)
 | What the shop is holding today: value at cost and at selling price per
 | department, what is running out, what is not selling, and what was bought
 | in the chosen period.
 */

$preset = get_string('range') ?: 'month';
$ranges = [
    'month' => ['This month', date('Y-m-01'), date('Y-m-d')],
    'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    '90' => ['Last 90 days', date('Y-m-d', strtotime('-89 days')), date('Y-m-d')],
    'year' => ['This year', date('Y-01-01'), date('Y-m-d')],
];
if ($preset === 'custom') {
    $from = valid_date(get_string('from')) ?: date('Y-m-01');
    $to = valid_date(get_string('to')) ?: date('Y-m-d');
} else {
    $preset = isset($ranges[$preset]) ? $preset : 'month';
    [, $from, $to] = $ranges[$preset];
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$p = [':from' => $from, ':to' => $to];
$slowDays = 60;
$depts = departments();

// ---- Value of stock on hand, per department ----
$byDept = [];
foreach ($depts as $k => $d) {
    $byDept[$k] = ['label' => $d['label'], 'icon' => $d['icon'], 'tone' => $d['tone'], 'products' => 0, 'qty' => 0, 'cost' => 0.0, 'retail' => 0.0, 'low' => 0, 'out' => 0];
}
foreach (q_all(
    "SELECT COALESCE(c.kind, 'other') kind, COUNT(*) products, SUM(GREATEST(p.quantity,0)) qty,
            SUM(GREATEST(p.quantity,0) * p.cost_price) cost, SUM(GREATEST(p.quantity,0) * p.sell_price) retail,
            SUM(p.quantity > 0 AND p.quantity <= p.reorder_level) low, SUM(p.quantity <= 0) out_n
     FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.active = 1 GROUP BY COALESCE(c.kind, 'other')") as $r) {
    $k = isset($byDept[$r['kind']]) ? $r['kind'] : 'other';
    $byDept[$k]['products'] += (int)$r['products'];
    $byDept[$k]['qty'] += (int)$r['qty'];
    $byDept[$k]['cost'] += (float)$r['cost'];
    $byDept[$k]['retail'] += (float)$r['retail'];
    $byDept[$k]['low'] += (int)$r['low'];
    $byDept[$k]['out'] += (int)$r['out_n'];
}
$tot = ['products' => 0, 'qty' => 0, 'cost' => 0.0, 'retail' => 0.0, 'low' => 0, 'out' => 0];
foreach ($byDept as $d) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $d[$k];
    }
}

// ---- Value by category ----
$byCategory = q_all(
    "SELECT COALESCE(c.name, 'Uncategorised') name, COALESCE(c.kind, 'other') kind, COUNT(*) products, SUM(GREATEST(p.quantity,0)) qty,
            SUM(GREATEST(p.quantity,0) * p.cost_price) cost, SUM(GREATEST(p.quantity,0) * p.sell_price) retail
     FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.active = 1
     GROUP BY c.id, c.name, c.kind HAVING qty > 0 ORDER BY cost DESC"
);

// ---- Running out ----
$lowStock = q_all(
    "SELECT p.id, p.name, p.sku, p.unit, p.quantity, p.reorder_level, p.cost_price, COALESCE(c.kind, 'other') kind, s.name supplier,
            (SELECT COALESCE(SUM(si.qty),0) FROM sale_items si JOIN sales sa ON sa.id = si.sale_id WHERE si.product_id = p.id AND sa.sold_at >= CURDATE() - INTERVAL 30 DAY) sold30
     FROM products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN suppliers s ON s.id = p.supplier_id
     WHERE p.active = 1 AND p.quantity <= p.reorder_level
     ORDER BY p.quantity <= 0 DESC, sold30 DESC, p.quantity LIMIT 40"
);

// ---- Not selling: in stock, nothing sold for $slowDays days ----
$slow = q_all(
    "SELECT p.id, p.name, p.unit, p.quantity, p.cost_price, COALESCE(c.kind, 'other') kind,
            (SELECT MAX(sa.sold_at) FROM sale_items si JOIN sales sa ON sa.id = si.sale_id WHERE si.product_id = p.id) last_sold,
            p.created_at
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.active = 1 AND p.quantity > 0
     HAVING COALESCE(last_sold, created_at) < NOW() - INTERVAL $slowDays DAY
     ORDER BY p.quantity * p.cost_price DESC LIMIT 25"
);
$slowValue = array_sum(array_map(fn($r) => (int)$r['quantity'] * (float)$r['cost_price'], $slow));

// ---- Fast movers in the period (how many days the stock will last) ----
$fast = q_all(
    "SELECT p.id, p.name, p.unit, p.quantity, COALESCE(c.kind, 'other') kind, SUM(si.qty) sold
     FROM sale_items si JOIN sales sa ON sa.id = si.sale_id JOIN products p ON p.id = si.product_id LEFT JOIN categories c ON c.id = p.category_id
     WHERE DATE(sa.sold_at) BETWEEN :from AND :to GROUP BY p.id, p.name, p.unit, p.quantity, c.kind ORDER BY sold DESC LIMIT 12", $p
);
$periodDays = max(1, (int)((min(strtotime($to), time()) - strtotime($from)) / 86400) + 1);

// ---- Bought in the period ----
$bought = q_row(
    "SELECT COUNT(*) n, COALESCE(SUM(total),0) total, COALESCE(SUM(paid),0) paid,
            COALESCE(SUM(CASE WHEN source = 'customer' THEN total END),0) used_total, COUNT(CASE WHEN source = 'customer' THEN 1 END) used_n
     FROM purchases WHERE purchased_at BETWEEN :from AND :to", $p
);
$boughtByDept = q_all(
    "SELECT COALESCE(c.kind, 'other') kind, SUM(pi.qty) qty, SUM(pi.qty * pi.unit_cost) total
     FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id JOIN products p ON p.id = pi.product_id LEFT JOIN categories c ON c.id = p.category_id
     WHERE pu.purchased_at BETWEEN :from AND :to GROUP BY COALESCE(c.kind, 'other') ORDER BY total DESC", $p
);
$bySupplier = q_all(
    "SELECT COALESCE(s.name, cu.name, '—') name, pu.source, COUNT(*) n, SUM(pu.total) total, SUM(pu.total - pu.paid) owed
     FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id LEFT JOIN customers cu ON cu.id = pu.customer_id
     WHERE pu.purchased_at BETWEEN :from AND :to GROUP BY pu.source, s.id, s.name, cu.id, cu.name ORDER BY total DESC LIMIT 10", $p
);
$soldCost = (float)q_val('SELECT COALESCE(SUM(si.qty * si.unit_cost),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) BETWEEN :from AND :to', $p);

if (get_string('export') === 'csv') {
    log_activity('export', 'Exported stock report CSV');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['SKU', 'Product', 'Department', 'Category', 'Unit', 'Qty', 'Reorder at', 'Cost price', 'Sell price', 'Value at cost', 'Value at price'], ',', '"', '\\');
    $all = q_all("SELECT p.sku, p.name, COALESCE(c.kind,'other') kind, c.name cat, p.unit, p.quantity, p.reorder_level, p.cost_price, p.sell_price FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.active = 1 ORDER BY kind, cat, p.name");
    foreach ($all as $r) {
        $q = max(0, (int)$r['quantity']);
        fputcsv($out, [$r['sku'], $r['name'], department_label($r['kind']), $r['cat'] ?? '', $r['unit'], (int)$r['quantity'], (int)$r['reorder_level'], $r['cost_price'], $r['sell_price'], round($q * (float)$r['cost_price'], 2), round($q * (float)$r['sell_price'], 2)], ',', '"', '\\');
    }
    exit;
}

render_layout('Stock Report', 'stock_report', function () use ($ranges, $preset, $from, $to, $byDept, $tot, $byCategory, $lowStock, $slow, $slowValue, $slowDays, $fast, $periodDays, $bought, $boughtByDept, $bySupplier, $soldCost) {
    $potential = $tot['retail'] - $tot['cost'];
    ?>
    <div class="page-actions">
        <div class="chips">
            <?php foreach ($ranges as $k => [$label]): ?>
                <a class="chip<?= $preset === $k ? ' active' : '' ?>" href="index.php?page=stock_report&range=<?= $k ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </div>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="stock_report"><input type="hidden" name="range" value="custom">
            <input type="date" name="from" value="<?= h($from) ?>"><span class="muted">to</span><input type="date" name="to" value="<?= h($to) ?>">
            <button class="btn btn-light">Apply</button>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-light" href="index.php?page=reports"><?= icon('chart') ?> Profit &amp; sales</a>
        <a class="btn btn-light" href="index.php?page=stock_report&export=csv"><?= icon('download') ?> Stock list CSV</a>
        <button class="btn btn-light" onclick="window.print()"><?= icon('printer') ?> Print</button>
    </div>

    <div class="kpis">
        <div class="kpi"><div class="kpi-icon tone-brand"><?= icon('box') ?></div><div><span class="kpi-label">Stock value (cost)</span><strong class="kpi-value"><?= money($tot['cost']) ?></strong><small><?= (int)$tot['qty'] ?> item(s) · <?= (int)$tot['products'] ?> product(s)</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-green"><?= icon('tag') ?></div><div><span class="kpi-label">Value at selling price</span><strong class="kpi-value"><?= money($tot['retail']) ?></strong><small>Profit waiting: <?= money($potential) ?></small></div></div>
        <div class="kpi"><div class="kpi-icon tone-amber"><?= icon('alert') ?></div><div><span class="kpi-label">Running low / out</span><strong class="kpi-value"><?= (int)$tot['low'] ?> / <?= (int)$tot['out'] ?></strong><small>At or below the reorder level</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-red"><?= icon('clock') ?></div><div><span class="kpi-label">Not selling (<?= $slowDays ?>+ days)</span><strong class="kpi-value"><?= money($slowValue) ?></strong><small><?= count($slow) ?> product(s) with money tied up</small></div></div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('layers') ?> Stock on hand by department</h3><span class="muted small">Today</span></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Department</th><th class="num">Products</th><th class="num">Items in stock</th><th class="num">Value at cost</th><th class="num">Value at price</th><th class="num">Profit waiting</th><th class="num">Low</th><th class="num">Out</th><th style="width:16%">Share of value</th></tr></thead>
            <tbody>
            <?php foreach ($byDept as $k => $d): ?>
                <?php if ($d['products'] === 0) continue; $share = $tot['cost'] > 0 ? $d['cost'] / $tot['cost'] * 100 : 0; ?>
                <tr>
                    <td class="strong nowrap"><span class="dept-ico tone-<?= h($d['tone']) ?>"><?= icon($d['icon']) ?></span> <a class="link" href="index.php?page=products&dept=<?= h($k) ?>"><?= h($d['label']) ?></a></td>
                    <td class="num"><?= (int)$d['products'] ?></td>
                    <td class="num"><?= (int)$d['qty'] ?></td>
                    <td class="num strong"><?= money($d['cost']) ?></td>
                    <td class="num"><?= money($d['retail']) ?></td>
                    <td class="num text-green"><?= money($d['retail'] - $d['cost']) ?></td>
                    <td class="num"><?= $d['low'] ? badge((string)$d['low'], 'amber') : '0' ?></td>
                    <td class="num"><?= $d['out'] ? badge((string)$d['out'], 'red') : '0' ?></td>
                    <td><div class="bar"><span style="width: <?= max(2, (int)round($share)) ?>%"></span></div><small class="muted"><?= round($share, 1) ?>%</small></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($tot['products'] === 0): ?><tr><td colspan="9" class="muted">No products yet.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($tot['products'] > 0): ?>
                <tfoot><tr class="grand"><td>Total</td><td class="num"><?= (int)$tot['products'] ?></td><td class="num"><?= (int)$tot['qty'] ?></td><td class="num"><?= money($tot['cost']) ?></td><td class="num"><?= money($tot['retail']) ?></td><td class="num"><?= money($potential) ?></td><td class="num"><?= (int)$tot['low'] ?></td><td class="num"><?= (int)$tot['out'] ?></td><td></td></tr></tfoot>
            <?php endif; ?>
        </table></div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('alert') ?> Reorder list</h3><a class="link small" href="index.php?page=purchase_new">Buy stock →</a></div>
            <?php if (!$lowStock): ?><p class="card-body muted">Nothing is running low.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Product</th><th class="num">In stock</th><th class="num">Sold (30 days)</th><th>Supplier</th></tr></thead>
                    <tbody><?php foreach ($lowStock as $r): ?>
                        <tr class="<?= (int)$r['quantity'] <= 0 ? 'row-late' : '' ?>">
                            <td><a class="link" href="index.php?page=products&q=<?= h(urlencode($r['sku'])) ?>"><?= h($r['name']) ?></a> <?= department_badge($r['kind']) ?></td>
                            <td class="num strong <?= (int)$r['quantity'] <= 0 ? 'text-red' : 'text-amber' ?>"><?= (int)$r['quantity'] ?> <span class="muted small">/ <?= (int)$r['reorder_level'] ?></span></td>
                            <td class="num"><?= (int)$r['sold30'] ?> <span class="muted small"><?= h(unit_label($r['unit'], (int)$r['sold30'])) ?></span></td>
                            <td class="muted"><?= h($r['supplier'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('clock') ?> Not selling</h3><span class="muted small">In stock, no sale for <?= $slowDays ?>+ days</span></div>
            <?php if (!$slow): ?><p class="card-body muted">Everything in stock has sold recently.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Product</th><th class="num">Qty</th><th class="num">Money tied up</th><th>Last sold</th></tr></thead>
                    <tbody><?php foreach ($slow as $r): ?>
                        <tr><td><?= h($r['name']) ?> <?= department_badge($r['kind']) ?></td><td class="num"><?= (int)$r['quantity'] ?></td><td class="num strong"><?= money((int)$r['quantity'] * (float)$r['cost_price']) ?></td><td class="muted small"><?= $r['last_sold'] ? h(fmt_date($r['last_sold'])) : 'Never' ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
                <p class="card-body muted small">Tip: put these on offer or sell them as a bundle to free up the money.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('trend') ?> Fast movers</h3><span class="muted small"><?= h(fmt_date($from, 'd M')) ?> – <?= h(fmt_date($to, 'd M Y')) ?></span></div>
            <?php if (!$fast): ?><p class="card-body muted">No sales in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Product</th><th class="num">Sold</th><th class="num">Per day</th><th class="num">In stock</th><th class="num">Lasts</th></tr></thead>
                    <tbody><?php foreach ($fast as $r): ?>
                        <?php $perDay = (int)$r['sold'] / $periodDays; $lasts = $perDay > 0 ? (int)floor(max(0, (int)$r['quantity']) / $perDay) : null; ?>
                        <tr><td><?= h($r['name']) ?> <?= department_badge($r['kind']) ?></td><td class="num strong"><?= (int)$r['sold'] ?></td><td class="num"><?= number_format($perDay, 1) ?></td><td class="num"><?= (int)$r['quantity'] ?></td>
                            <td class="num"><?php if ($lasts === null): ?>—<?php elseif ($lasts <= 7): ?><?= badge($lasts . ' day' . ($lasts === 1 ? '' : 's'), 'red') ?><?php else: ?><?= $lasts ?> days<?php endif; ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('truck') ?> Stock bought</h3><a class="link small" href="index.php?page=purchases&from=<?= h($from) ?>&to=<?= h($to) ?>">All purchases →</a></div>
            <div class="card-body sum-lines">
                <div><span>Purchases · <?= (int)$bought['n'] ?></span><span><?= money($bought['total']) ?></span></div>
                <div class="muted"><span>Used devices bought from customers · <?= (int)$bought['used_n'] ?></span><span><?= money($bought['used_total']) ?></span></div>
                <div><span>Paid</span><span><?= money($bought['paid']) ?></span></div>
                <div class="<?= (float)$bought['total'] - (float)$bought['paid'] > 0 ? 'text-red' : '' ?>"><span>Still owed to suppliers</span><span><?= money((float)$bought['total'] - (float)$bought['paid']) ?></span></div>
                <?php foreach ($boughtByDept as $b): ?>
                    <div class="muted"><span>Bought · <?= department_badge($b['kind']) ?> <?= (int)$b['qty'] ?> item(s)</span><span><?= money($b['total']) ?></span></div>
                <?php endforeach; ?>
                <div class="grand"><span>Cost of goods sold (same period)</span><span><?= money($soldCost) ?></span></div>
            </div>
            <?php if ($bySupplier): ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Bought from</th><th class="num">Purchases</th><th class="num">Total</th><th class="num">Owed</th></tr></thead>
                    <tbody><?php foreach ($bySupplier as $s): ?>
                        <tr><td><?= h($s['name']) ?> <?= $s['source'] === 'customer' ? badge('Customer', 'slate') : '' ?></td><td class="num"><?= (int)$s['n'] ?></td><td class="num"><?= money($s['total']) ?></td><td class="num <?= (float)$s['owed'] > 0 ? 'text-red' : 'muted' ?>"><?= money($s['owed']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('tag') ?> Stock value by category</h3></div>
        <?php if (!$byCategory): ?><p class="card-body muted">No stock on hand.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Category</th><th class="num">Products</th><th class="num">Items</th><th class="num">Value at cost</th><th class="num">Value at price</th><th class="num">Profit waiting</th></tr></thead>
                <tbody><?php foreach ($byCategory as $c): ?>
                    <tr><td><?= h($c['name']) ?> <?= department_badge($c['kind']) ?></td><td class="num"><?= (int)$c['products'] ?></td><td class="num"><?= (int)$c['qty'] ?></td><td class="num strong"><?= money($c['cost']) ?></td><td class="num"><?= money($c['retail']) ?></td><td class="num text-green"><?= money((float)$c['retail'] - (float)$c['cost']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </div>
    <?php
});
