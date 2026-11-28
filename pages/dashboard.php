<?php
declare(strict_types=1);

$isAdmin = has_role('admin');
$monthStart = date('Y-m-01');

$today = q_row("SELECT COUNT(*) c, COALESCE(SUM(total),0) t FROM sales WHERE DATE(sold_at) = CURDATE()");
$todayCost = (float)q_val("SELECT COALESCE(SUM(si.qty * si.unit_cost),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) = CURDATE()");
$todayItems = (int)q_val("SELECT COALESCE(SUM(si.qty),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) = CURDATE()");
$cashToday = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE ref_type = 'sale' AND DATE(paid_at) = CURDATE()");
$month = q_row("SELECT COUNT(*) c, COALESCE(SUM(total),0) t FROM sales WHERE sold_at >= ?", [$monthStart]);
$monthCost = (float)q_val("SELECT COALESCE(SUM(si.qty * si.unit_cost),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.sold_at >= ?", [$monthStart]);
$monthExpenses = (float)q_val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_at >= ?', [$monthStart]);
$lowStockCount = low_stock_count();
$outOfStock = (int)q_val('SELECT COUNT(*) FROM products WHERE active = 1 AND quantity <= 0');
$stockValue = (float)q_val('SELECT COALESCE(SUM(cost_price * quantity),0) FROM products WHERE active = 1');
$creditOwed = credit_sales_owed();
$loansOwed = (float)q_val("SELECT COALESCE(SUM(amount - paid),0) FROM loans WHERE direction = 'given' AND status = 'open'");
$lateCount = credit_sales_overdue_count() + loans_overdue_count();

$lowStock = q_all('SELECT id, sku, name, quantity, reorder_level, unit FROM products WHERE active = 1 AND quantity <= reorder_level ORDER BY quantity ASC, name LIMIT 6');
$recentSales = q_all('SELECT s.id, s.invoice_no, s.total, s.paid, s.sold_at, c.name AS customer FROM sales s LEFT JOIN customers c ON c.id = s.customer_id ORDER BY s.id DESC LIMIT 6');
$topProducts = q_all(
    "SELECT p.name, p.unit, COALESCE(cat.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) amount
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id LEFT JOIN categories cat ON cat.id = p.category_id
     WHERE s.sold_at >= ? GROUP BY p.id, p.name, p.unit, cat.kind ORDER BY qty DESC LIMIT 6", [$monthStart]
);
$byDept = q_all(
    "SELECT COALESCE(cat.kind, 'other') kind, SUM(si.qty * si.unit_price) amount, SUM(si.qty * (si.unit_price - si.unit_cost)) profit
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id LEFT JOIN categories cat ON cat.id = p.category_id
     WHERE s.sold_at >= ? GROUP BY COALESCE(cat.kind, 'other') ORDER BY amount DESC", [$monthStart]
);

// Copy, Print & Services
$svcToday = services_totals(date('Y-m-d'), date('Y-m-d'));
$svcMonth = services_totals($monthStart, date('Y-m-d'));
$cashToday += $svcToday['revenue'];
if ($svcMonth['revenue'] > 0) {
    $byDept[] = ['kind' => 'service', 'amount' => $svcMonth['revenue'], 'profit' => $svcMonth['revenue'] - $svcMonth['cost']];
    usort($byDept, fn($a, $b) => (float)$b['amount'] <=> (float)$a['amount']);
}
$deptMeta = function (string $kind): array {
    if ($kind === 'service') {
        return ['short' => 'Services', 'tone' => 'svc'];
    }
    return departments()[$kind] ?? departments()['other'];
};

// Who should pay us soon / is late: credit sales and loans together
$dueSoon = q_all(
    "SELECT * FROM (
        SELECT 'sale' AS src, s.id, s.invoice_no AS ref, c.name AS who, (s.total - s.paid) AS bal, s.due_date
        FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
        WHERE s.paid < s.total AND s.due_date IS NOT NULL AND s.due_date <= CURDATE() + INTERVAL 3 DAY
        UNION ALL
        SELECT 'loan', l.id, l.loan_no, l.party_name, (l.amount - l.paid), l.due_date
        FROM loans l WHERE l.direction = 'given' AND l.status = 'open' AND l.paid < l.amount AND l.due_date IS NOT NULL AND l.due_date <= CURDATE() + INTERVAL 3 DAY
     ) x ORDER BY due_date ASC LIMIT 7"
);

// Last 14 days: sales and profit
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $days[$d] = ['label' => date('d M', strtotime($d)), 'sales' => 0.0, 'profit' => 0.0];
}
foreach (q_all("SELECT DATE(sold_at) d, SUM(total) t FROM sales WHERE sold_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(sold_at)") as $r) {
    if (isset($days[$r['d']])) $days[$r['d']]['sales'] = (float)$r['t'];
}
foreach (q_all("SELECT DATE(s.sold_at) d, SUM(si.qty * si.unit_cost) c FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.sold_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(s.sold_at)") as $r) {
    if (isset($days[$r['d']])) $days[$r['d']]['profit'] = round($days[$r['d']]['sales'] - (float)$r['c'], 2);
}
// Services are part of the day's takings
if (services_ready()) {
    foreach ($days as $d => &$v) {
        $st = services_totals($d, $d);
        $v['sales'] = round($v['sales'] + $st['revenue'], 2);
        $v['profit'] = round($v['profit'] + $st['revenue'] - $st['cost'], 2);
    }
    unset($v);
}

$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', (string)(current_user()['name'] ?? ''))[0];

render_layout('Dashboard', 'dashboard', function () use ($svcToday, $svcMonth, $deptMeta, $isAdmin, $greet, $firstName, $today, $todayCost, $todayItems, $cashToday, $month, $monthCost, $monthExpenses, $lowStockCount, $outOfStock, $stockValue, $creditOwed, $loansOwed, $lateCount, $lowStock, $recentSales, $topProducts, $byDept, $dueSoon, $days) {
    $depts = departments();
    ?>
    <section class="hero">
        <div>
            <h2><?= h($greet) ?>, <?= h($firstName) ?> 👋</h2>
            <p>Here is what is happening at <?= h(shop_name()) ?> today, <?= h(date('l, d F Y')) ?>.</p>
        </div>
        <div class="hero-actions">
            <a class="quick" href="index.php?page=pos"><?= icon('cart') ?><span>New sale</span></a>
            <a class="quick" href="index.php?page=services"><?= icon('printer') ?><span>Copy &amp; print</span></a>
            <?php if ($isAdmin): ?>
                <a class="quick" href="index.php?page=purchase_new"><?= icon('cash-in') ?><span>Buy stock</span></a>
                <a class="quick" href="index.php?page=purchase_new&source=customer"><?= icon('phone') ?><span>Buy a used device</span></a>
            <?php endif; ?>
            <a class="quick" href="index.php?page=loans&tab=credit"><?= icon('credit') ?><span>Credit &amp; loans</span></a>
            <a class="quick" href="index.php?page=daily_sheet"><?= icon('calendar') ?><span>Daily sheet</span></a>
        </div>
    </section>

    <div class="kpis">
        <div class="kpi">
            <div class="kpi-icon tone-brand"><?= icon('cart') ?></div>
            <div><span class="kpi-label">Sales today</span><strong class="kpi-value"><?= money($today['t']) ?></strong><small><?= (int)$today['c'] ?> invoice(s) · <?= $todayItems ?> item(s)</small></div>
        </div>
        <div class="kpi">
            <div class="kpi-icon tone-green"><?= icon('money') ?></div>
            <div><span class="kpi-label">Money received today</span><strong class="kpi-value"><?= money($cashToday) ?></strong><small>Sales &amp; services, incl. old balances</small></div>
        </div>
        <a class="kpi" href="index.php?page=services&tab=history">
            <div class="kpi-icon tone-blue"><?= icon('printer') ?></div>
            <div><span class="kpi-label">Services today</span><strong class="kpi-value"><?= money($svcToday['revenue']) ?></strong><small><?= (int)$svcToday['n'] ?> ticket(s) · <?= number_format($svcToday['qty']) ?> copies / pages / jobs</small></div>
        </a>
        <?php if ($isAdmin): ?>
            <div class="kpi">
                <div class="kpi-icon tone-teal"><?= icon('trend') ?></div>
                <div><span class="kpi-label">Profit today</span><strong class="kpi-value"><?= money((float)$today['t'] - $todayCost + $svcToday['revenue'] - $svcToday['cost']) ?></strong><small>This month <?= money((float)$month['t'] - $monthCost + $svcMonth['revenue'] - $svcMonth['cost'] - $monthExpenses) ?> after expenses</small></div>
            </div>
        <?php else: ?>
            <div class="kpi">
                <div class="kpi-icon tone-teal"><?= icon('receipt') ?></div>
                <div><span class="kpi-label">Sales this month</span><strong class="kpi-value"><?= money($month['t']) ?></strong><small><?= (int)$month['c'] ?> invoice(s)</small></div>
            </div>
        <?php endif; ?>
        <a class="kpi" href="index.php?page=loans&tab=credit">
            <div class="kpi-icon tone-red"><?= icon('credit') ?></div>
            <div><span class="kpi-label">Owed to us</span><strong class="kpi-value"><?= money($creditOwed + $loansOwed) ?></strong><small><?= money($creditOwed) ?> credit sales · <?= $lateCount ?> late</small></div>
        </a>
        <<?= $isAdmin ? 'a' : 'div' ?> class="kpi"<?= $isAdmin ? ' href="index.php?page=products&stock=low"' : '' ?>>
            <div class="kpi-icon tone-amber"><?= icon('alert') ?></div>
            <div><span class="kpi-label">Low stock</span><strong class="kpi-value"><?= $lowStockCount ?></strong><small><?= $outOfStock ?> out of stock</small></div>
        </<?= $isAdmin ? 'a' : 'div' ?>>
        <div class="kpi">
            <div class="kpi-icon tone-violet"><?= icon('box') ?></div>
            <div><span class="kpi-label">Stock value (cost)</span><strong class="kpi-value"><?= money($stockValue) ?></strong><small>This month sales <?= money($month['t']) ?></small></div>
        </div>
    </div>

    <div class="grid grid-3-1">
        <div class="card">
            <div class="card-head"><h3>Sales — last 14 days</h3><span class="muted small"><?= $isAdmin ? 'Sales and profit per day' : 'Sales per day' ?></span></div>
            <div class="card-body"><div class="chart-box"><canvas id="salesChart"></canvas></div></div>
        </div>
        <div class="card">
            <div class="card-head"><h3>This month by department</h3></div>
            <div class="card-body">
                <?php if (!$byDept): ?>
                    <?php empty_state('chart', 'No sales this month yet'); ?>
                <?php else: ?>
                    <div class="chart-box sm"><canvas id="deptChart"></canvas></div>
                    <div class="dept-legend">
                        <?php foreach ($byDept as $d): $m = $deptMeta($d['kind']); ?>
                            <div><span class="dot tone-<?= h($m['tone']) ?>"></span><?= h($m['short']) ?><strong><?= money($d['amount']) ?></strong></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head">
                <h3>Recent sales</h3>
                <a href="index.php?page=sales" class="link">View all <?= icon('arrow-right') ?></a>
            </div>
            <?php if (!$recentSales): ?>
                <?php empty_state('receipt', 'No sales yet', 'Your latest invoices will show here.', '<a class="btn btn-primary btn-sm" href="index.php?page=pos">' . icon('cart') . ' Make a sale</a>'); ?>
            <?php else: ?>
                <ul class="list">
                    <?php foreach ($recentSales as $s): ?>
                        <li>
                            <a href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>" class="list-row">
                                <span class="list-icon tone-brand"><?= icon('receipt') ?></span>
                                <span class="list-main">
                                    <strong><?= h($s['invoice_no']) ?></strong>
                                    <small><?= h($s['customer'] ?? 'Walk-in') ?> · <?= h(time_ago($s['sold_at'])) ?></small>
                                </span>
                                <span class="list-side">
                                    <strong><?= money($s['total']) ?></strong>
                                    <?= payment_badge((float)$s['total'], (float)$s['paid']) ?>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-head">
                <h3>To collect — due or late</h3>
                <a href="index.php?page=loans&tab=credit&show=overdue" class="link">Credit &amp; loans <?= icon('arrow-right') ?></a>
            </div>
            <?php if (!$dueSoon): ?>
                <?php empty_state('check', 'Nothing due in the next 3 days', 'Credit sales and loans with a due date will show here when it comes close.'); ?>
            <?php else: ?>
                <ul class="list">
                    <?php foreach ($dueSoon as $d): ?>
                        <?php $late = max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime((string)$d['due_date'])) / 86400)); ?>
                        <li>
                            <a href="index.php?page=<?= $d['src'] === 'sale' ? 'sale_view' : 'loan_view' ?>&id=<?= (int)$d['id'] ?>" class="list-row">
                                <span class="list-icon <?= $late > 0 ? 'tone-red' : 'tone-amber' ?>"><?= icon($d['src'] === 'sale' ? 'credit' : 'money') ?></span>
                                <span class="list-main">
                                    <strong><?= h($d['who'] ?? '—') ?></strong>
                                    <small><?= h($d['ref']) ?> · <?= $d['src'] === 'sale' ? 'credit sale' : 'loan' ?></small>
                                </span>
                                <span class="list-side">
                                    <strong class="text-red"><?= money($d['bal']) ?></strong>
                                    <small class="<?= $late > 0 ? 'text-red' : 'muted' ?>"><?= $late > 0 ? $late . ' day(s) late' : 'due ' . h(fmt_date($d['due_date'], 'd M')) ?></small>
                                </span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head">
                <h3>Low stock — reorder soon</h3>
                <?php if ($isAdmin): ?><a href="index.php?page=products&stock=low" class="link">See all <?= icon('arrow-right') ?></a><?php endif; ?>
            </div>
            <?php if (!$lowStock): ?>
                <?php empty_state('check', 'Stock levels look good', 'No product is at or below its reorder level.'); ?>
            <?php else: ?>
                <table class="table">
                    <thead><tr><th>Product</th><th class="num">In stock</th><th class="num">Reorder at</th></tr></thead>
                    <tbody>
                    <?php foreach ($lowStock as $p): ?>
                        <tr>
                            <td><strong><?= h($p['name']) ?></strong><div class="muted small"><?= h($p['sku']) ?></div></td>
                            <td class="num"><?= badge((int)$p['quantity'] . ' ' . unit_label($p['unit'], (int)$p['quantity']), (int)$p['quantity'] <= 0 ? 'red' : 'amber') ?></td>
                            <td class="num muted"><?= (int)$p['reorder_level'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3>Best sellers this month</h3></div>
            <?php if (!$topProducts): ?>
                <?php empty_state('trend', 'No sales this month yet'); ?>
            <?php else: ?>
                <?php $max = max(array_map(fn($t) => (int)$t['qty'], $topProducts)); ?>
                <div class="card-body bars">
                    <?php foreach ($topProducts as $t): ?>
                        <div class="bar-row">
                            <div class="bar-label"><span><?= h($t['name']) ?> <?= department_badge($t['kind']) ?></span><strong><?= (int)$t['qty'] ?> <?= h(unit_label($t['unit'], (int)$t['qty'])) ?> · <?= money($t['amount']) ?></strong></div>
                            <div class="bar"><span style="width: <?= max(4, (int)round($t['qty'] / max(1, $max) * 100)) ?>%"></span></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script src="assets/js/chart.umd.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (!window.Chart) return;
            const css = getComputedStyle(document.documentElement);
            const brand = css.getPropertyValue('--brand').trim() || '#0a8a4f';
            Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
            Chart.defaults.color = '#64748b';
            const days = <?= json_encode(array_values($days)) ?>;
            const sets = [{label: 'Sales', data: days.map(d => d.sales), backgroundColor: brand, borderRadius: 6, maxBarThickness: 26}];
            <?php if ($isAdmin): ?>
            sets.push({label: 'Profit', data: days.map(d => d.profit), backgroundColor: '#1e9be0', borderRadius: 6, maxBarThickness: 26});
            <?php endif; ?>
            new Chart(document.getElementById('salesChart'), {
                type: 'bar',
                data: {labels: days.map(d => d.label), datasets: sets},
                options: {
                    maintainAspectRatio: false,
                    plugins: {legend: {position: 'bottom', labels: {usePointStyle: true, boxWidth: 8}},
                        tooltip: {callbacks: {label: c => c.dataset.label + ': ' + APP.currency + Number(c.raw).toFixed(2)}}},
                    scales: {x: {grid: {display: false}}, y: {beginAtZero: true, grid: {color: '#eef0f4'}, ticks: {callback: v => APP.currency + v}}}
                }
            });
            const dept = <?= json_encode(array_map(fn($d) => ['label' => $deptMeta($d['kind'])['short'], 'v' => round((float)$d['amount'], 2), 'tone' => $deptMeta($d['kind'])['tone']], $byDept)) ?>;
            const tones = {blue: '#1e9be0', teal: '#0a8a4f', violet: '#141b5e', amber: '#f2b705', orange: '#d9261c', slate: '#94a3b8', svc: '#7cc8a0'}; // HIRAD logo colours
            const el = document.getElementById('deptChart');
            if (el) new Chart(el, {
                type: 'doughnut',
                data: {labels: dept.map(d => d.label), datasets: [{data: dept.map(d => d.v), backgroundColor: dept.map(d => tones[d.tone] || '#94a3b8'), borderWidth: 0}]},
                options: {maintainAspectRatio: false, cutout: '66%', plugins: {legend: {display: false},
                    tooltip: {callbacks: {label: c => c.label + ': ' + APP.currency + Number(c.raw).toFixed(2)}}}}
            });
        });
    </script>
    <?php
});
