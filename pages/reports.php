<?php
declare(strict_types=1);

/*
 | Profit & Sales Report (admin)
 | Everything here is worked out from the sales lines (price and cost at the
 | time of sale), the lines written on the Daily Sheet and the expenses — so
 | the figures always match the Sales History and the Daily Sheet.
 | Services recorded in "Copy, Print & Services" are counted together with
 | the services written on the Daily Sheet.
 */

$preset = get_string('range') ?: 'month';
$ranges = [
    'today' => ['Today', date('Y-m-d'), date('Y-m-d')],
    'week' => ['This week', date('Y-m-d', strtotime('monday this week')), date('Y-m-d')],
    'month' => ['This month', date('Y-m-01'), date('Y-m-d')],
    'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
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
$depts = departments();
$sheetSections = ds_sections();

// Same-length period just before, for comparison
$days = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
$prevTo = date('Y-m-d', strtotime($from . ' -1 day'));
$prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($days - 1) . ' days'));

// ---- Sales ----
$sales = q_row('SELECT COUNT(*) n, COALESCE(SUM(total),0) revenue, COALESCE(SUM(discount),0) discount, COALESCE(SUM(paid),0) paid FROM sales WHERE DATE(sold_at) BETWEEN :from AND :to', $p);
$lines = q_row('SELECT COALESCE(SUM(si.qty),0) qty, COALESCE(SUM(si.qty * si.unit_cost),0) cost FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) BETWEEN :from AND :to', $p);
$salesRevenue = (float)$sales['revenue'];
$cogs = (float)$lines['cost'];
$grossProfit = $salesRevenue - $cogs;
$prevRevenue = (float)q_val('SELECT COALESCE(SUM(total),0) FROM sales WHERE DATE(sold_at) BETWEEN ? AND ?', [$prevFrom, $prevTo]);
$prevCost = (float)q_val('SELECT COALESCE(SUM(si.qty * si.unit_cost),0) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) BETWEEN ? AND ?', [$prevFrom, $prevTo]);
$creditGiven = (float)q_val(
    "SELECT COALESCE(SUM(GREATEST(s.total - COALESCE((SELECT SUM(pm.amount) FROM payments pm WHERE pm.ref_type = 'sale' AND pm.ref_id = s.id AND DATE(pm.paid_at) = DATE(s.sold_at)),0), 0)),0)
     FROM sales s WHERE DATE(s.sold_at) BETWEEN :from AND :to", $p
);

// ---- Lines written by hand on the Daily Sheet ----
$hand = [];
foreach (q_all('SELECT section, COUNT(*) n, SUM(qty) qty, SUM(qty * price) revenue, SUM(qty * cost) cost FROM daily_sheet_items WHERE sheet_date BETWEEN :from AND :to GROUP BY section', $p) as $r) {
    $hand[$r['section']] = ['n' => (int)$r['n'], 'qty' => (int)$r['qty'], 'revenue' => (float)$r['revenue'], 'cost' => (float)$r['cost']];
}
// Service tickets (Copy, Print & Services) count as services, after their discounts
$svcTotals = services_totals($from, $to);
if ($svcTotals['n'] > 0) {
    $hand['service'] = [
        'n' => ($hand['service']['n'] ?? 0) + $svcTotals['n'],
        'qty' => ($hand['service']['qty'] ?? 0) + $svcTotals['qty'],
        'revenue' => ($hand['service']['revenue'] ?? 0.0) + $svcTotals['revenue'],
        'cost' => ($hand['service']['cost'] ?? 0.0) + $svcTotals['cost'],
    ];
}
$topServices = services_ready() ? q_all(
    "SELECT i.name, i.grp, i.unit, SUM(i.qty) qty, SUM(i.qty * i.unit_price) revenue, SUM(i.qty * (i.unit_price - i.unit_cost)) profit, COUNT(DISTINCT t.id) tickets
     FROM service_sale_items i JOIN service_sales t ON t.id = i.service_sale_id WHERE DATE(t.done_at) BETWEEN :from AND :to
     GROUP BY i.name, i.grp, i.unit ORDER BY revenue DESC LIMIT 12", $p
) : [];
$handRevenue = array_sum(array_column($hand, 'revenue'));
$handCost = array_sum(array_column($hand, 'cost'));
$services = $hand['service']['revenue'] ?? 0.0;
$commissions = $hand['commission']['revenue'] ?? 0.0;

// ---- Expenses & purchases ----
$expenses = (float)q_val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_at BETWEEN :from AND :to', $p);
$expenseByCat = q_all('SELECT category, SUM(amount) t FROM expenses WHERE spent_at BETWEEN :from AND :to GROUP BY category ORDER BY t DESC', $p);
$purchases = (float)q_val('SELECT COALESCE(SUM(total),0) FROM purchases WHERE purchased_at BETWEEN :from AND :to', $p);
$netProfit = $grossProfit + ($handRevenue - $handCost) - $expenses;

// ---- By department (POS lines + lines written on the sheet) ----
$byDept = [];
foreach ($depts as $k => $d) {
    $byDept[$k] = ['label' => $d['label'], 'icon' => $d['icon'], 'tone' => $d['tone'], 'qty' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'hand' => 0.0, 'hand_cost' => 0.0, 'invoices' => 0];
}
foreach (q_all(
    "SELECT COALESCE(c.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) revenue, SUM(si.qty * si.unit_cost) cost, COUNT(DISTINCT s.id) invoices
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id LEFT JOIN categories c ON c.id = pr.category_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY COALESCE(c.kind, 'other')", $p) as $r) {
    $k = isset($byDept[$r['kind']]) ? $r['kind'] : 'other';
    $byDept[$k]['qty'] += (int)$r['qty'];
    $byDept[$k]['revenue'] += (float)$r['revenue'];
    $byDept[$k]['cost'] += (float)$r['cost'];
    $byDept[$k]['invoices'] += (int)$r['invoices'];
}
foreach (['device', 'accessory', 'book', 'stationery', 'printing'] as $k) {
    if (isset($hand[$k])) {
        $byDept[$k]['hand'] = $hand[$k]['revenue'];
        $byDept[$k]['hand_cost'] = $hand[$k]['cost'];
    }
}
$deptRevenueTotal = max(0.01, array_sum(array_map(fn($d) => $d['revenue'] + $d['hand'], $byDept)));
// Line discounts are given on the whole invoice; spread them so department profit adds up to the gross profit
$lineRevenue = array_sum(array_column($byDept, 'revenue'));
$discountTotal = (float)$sales['discount'];

// ---- By category ----
$byCategory = q_all(
    "SELECT COALESCE(c.name, 'Uncategorised') name, COALESCE(c.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) revenue, SUM(si.qty * (si.unit_price - si.unit_cost)) profit
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id LEFT JOIN categories c ON c.id = pr.category_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY c.id, c.name, c.kind ORDER BY revenue DESC LIMIT 15", $p
);

// ---- Products ----
$topProducts = q_all(
    "SELECT pr.id, pr.name, pr.unit, COALESCE(c.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) revenue, SUM(si.qty * (si.unit_price - si.unit_cost)) profit
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id LEFT JOIN categories c ON c.id = pr.category_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY pr.id, pr.name, pr.unit, c.kind ORDER BY revenue DESC LIMIT 15", $p
);
$mostProfitable = q_all(
    "SELECT pr.name, pr.unit, SUM(si.qty) qty, SUM(si.qty * (si.unit_price - si.unit_cost)) profit, SUM(si.qty * si.unit_price) revenue
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY pr.id, pr.name, pr.unit ORDER BY profit DESC LIMIT 8", $p
);

// ---- Staff ----
$byStaff = q_all(
    "SELECT COALESCE(u.name, '—') name, COUNT(*) invoices, SUM(s.total) revenue,
            SUM(s.total - COALESCE((SELECT SUM(si.qty * si.unit_cost) FROM sale_items si WHERE si.sale_id = s.id),0)) profit,
            SUM((SELECT COALESCE(SUM(si.qty),0) FROM sale_items si WHERE si.sale_id = s.id)) items,
            SUM(s.discount) discount
     FROM sales s LEFT JOIN users u ON u.id = s.user_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY u.id, u.name ORDER BY revenue DESC", $p
);

// ---- Customers ----
$topCustomers = q_all(
    "SELECT c.id, c.name, COUNT(*) invoices, SUM(s.total) revenue,
            (SELECT COALESCE(SUM(s2.total - s2.paid),0) FROM sales s2 WHERE s2.customer_id = c.id AND s2.paid < s2.total) owes
     FROM sales s JOIN customers c ON c.id = s.customer_id
     WHERE DATE(s.sold_at) BETWEEN :from AND :to AND c.id <> 1 GROUP BY c.id, c.name ORDER BY revenue DESC LIMIT 10", $p
);
$walkIn = q_row('SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM sales WHERE DATE(sold_at) BETWEEN :from AND :to AND (customer_id = 1 OR customer_id IS NULL)', $p);

// ---- Money received ----
$cashIn = [];
foreach (q_all("SELECT method, SUM(amount) t FROM payments WHERE ref_type = 'sale' AND DATE(paid_at) BETWEEN :from AND :to GROUP BY method", $p) as $r) {
    $cashIn[$r['method']] = (float)$r['t'];
}
foreach (q_all('SELECT method, SUM(qty * price) t FROM daily_sheet_items WHERE sheet_date BETWEEN :from AND :to GROUP BY method', $p) as $r) {
    $cashIn[$r['method']] = ($cashIn[$r['method']] ?? 0) + (float)$r['t'];
}
if (services_ready()) {
    foreach (q_all('SELECT payment_method method, SUM(total) t FROM service_sales WHERE DATE(done_at) BETWEEN :from AND :to GROUP BY payment_method', $p) as $r) {
        $cashIn[$r['method']] = ($cashIn[$r['method']] ?? 0) + (float)$r['t'];
    }
}
arsort($cashIn);
$cashInTotal = array_sum($cashIn);
$cashOutPurch = (float)q_val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE ref_type = 'purchase' AND DATE(paid_at) BETWEEN :from AND :to", $p);

// ---- Balances (today, all time) ----
$receivables = credit_sales_owed();
$loansOwed = (float)q_val("SELECT COALESCE(SUM(amount - paid),0) FROM loans WHERE direction = 'given' AND status = 'open'");
$payables = (float)q_val('SELECT COALESCE(SUM(total - paid),0) FROM purchases WHERE paid < total');
$loansWeOwe = (float)q_val("SELECT COALESCE(SUM(amount - paid),0) FROM loans WHERE direction = 'taken' AND status = 'open'");

// ---- Day by day ----
$daily = [];
foreach (q_all('SELECT DATE(sold_at) d, COUNT(*) n, SUM(total) t FROM sales WHERE DATE(sold_at) BETWEEN :from AND :to GROUP BY DATE(sold_at)', $p) as $r) {
    $daily[$r['d']]['sales'] = (float)$r['t'];
    $daily[$r['d']]['n'] = (int)$r['n'];
}
foreach (q_all('SELECT DATE(s.sold_at) d, SUM(si.qty * si.unit_cost) c FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE DATE(s.sold_at) BETWEEN :from AND :to GROUP BY DATE(s.sold_at)', $p) as $r) {
    $daily[$r['d']]['cost'] = (float)$r['c'];
}
foreach (q_all('SELECT sheet_date d, SUM(qty * price) t, SUM(qty * cost) c FROM daily_sheet_items WHERE sheet_date BETWEEN :from AND :to GROUP BY sheet_date', $p) as $r) {
    $daily[$r['d']]['sheet'] = (float)$r['t'];
    $daily[$r['d']]['sheet_cost'] = (float)$r['c'];
}
if (services_ready()) {
    foreach (q_all('SELECT DATE(t.done_at) d, SUM(t.total) t, (SELECT COALESCE(SUM(i.qty * i.unit_cost),0) FROM service_sale_items i JOIN service_sales t2 ON t2.id = i.service_sale_id WHERE DATE(t2.done_at) = DATE(t.done_at)) c
                    FROM service_sales t WHERE DATE(t.done_at) BETWEEN :from AND :to GROUP BY DATE(t.done_at)', $p) as $r) {
        $daily[$r['d']]['sheet'] = ($daily[$r['d']]['sheet'] ?? 0) + (float)$r['t'];
        $daily[$r['d']]['sheet_cost'] = ($daily[$r['d']]['sheet_cost'] ?? 0) + (float)$r['c'];
    }
}
foreach (q_all('SELECT spent_at d, SUM(amount) t FROM expenses WHERE spent_at BETWEEN :from AND :to GROUP BY spent_at', $p) as $r) {
    $daily[$r['d']]['expenses'] = (float)$r['t'];
}
foreach (q_all('SELECT purchased_at d, SUM(total) t FROM purchases WHERE purchased_at BETWEEN :from AND :to GROUP BY purchased_at', $p) as $r) {
    $daily[$r['d']]['purchases'] = (float)$r['t'];
}
krsort($daily);
$chartDays = [];
foreach (array_reverse($daily, true) as $d => $v) {
    $chartDays[] = [
        'label' => date('d M', strtotime($d)),
        'sales' => round(($v['sales'] ?? 0) + ($v['sheet'] ?? 0), 2),
        'profit' => round(($v['sales'] ?? 0) - ($v['cost'] ?? 0) + ($v['sheet'] ?? 0) - ($v['sheet_cost'] ?? 0) - ($v['expenses'] ?? 0), 2),
    ];
}

// ---- Daily sheets: money over / short ----
$sheetStats = ['closed' => 0, 'open' => 0, 'over' => 0.0, 'short' => 0.0];
foreach (q_all('SELECT status, counted_total, net_total FROM daily_sheets WHERE sheet_date BETWEEN :from AND :to', $p) as $sh) {
    if ($sh['status'] === 'closed') {
        $sheetStats['closed']++;
        if ($sh['counted_total'] !== null && $sh['net_total'] !== null) {
            $dd = (float)$sh['counted_total'] - (float)$sh['net_total'];
            $dd > 0 ? $sheetStats['over'] += $dd : $sheetStats['short'] += -$dd;
        }
    } else {
        $sheetStats['open']++;
    }
}

if (get_string('export') === 'csv') {
    log_activity('export', 'Exported profit & sales report CSV ' . $from . ' to ' . $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="profit-sales-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $row = fn(array $r) => fputcsv($out, $r, ',', '"', '\\');
    $row([shop_name() . ' — Profit & Sales Report', $from . ' to ' . $to]);
    $row([]);
    $row(['Summary', 'Amount']);
    $row(['Sales revenue (POS)', round($salesRevenue, 2)]);
    $row(['Cost of goods sold', round($cogs, 2)]);
    $row(['Gross profit', round($grossProfit, 2)]);
    $row(['Services & daily sheet lines', round($handRevenue, 2)]);
    $row(['  of which services', round($services, 2)]);
    $row(['  of which commissions', round($commissions, 2)]);
    $row(['Expenses', round($expenses, 2)]);
    $row(['Net profit', round($netProfit, 2)]);
    $row(['Stock bought', round($purchases, 2)]);
    $row(['Sold on credit', round($creditGiven, 2)]);
    $row([]);
    $row(['Department', 'Qty (POS)', 'POS revenue', 'Written on sheet', 'Cost', 'Profit']);
    foreach ($byDept as $d) {
        if ($d['revenue'] + $d['hand'] <= 0) continue;
        $row([$d['label'], $d['qty'], round($d['revenue'], 2), round($d['hand'], 2), round($d['cost'] + $d['hand_cost'], 2), round($d['revenue'] + $d['hand'] - $d['cost'] - $d['hand_cost'], 2)]);
    }
    $row([]);
    $row(['Product', 'Department', 'Qty', 'Revenue', 'Profit']);
    foreach ($topProducts as $t) {
        $row([$t['name'], department_label($t['kind']), (int)$t['qty'], round((float)$t['revenue'], 2), round((float)$t['profit'], 2)]);
    }
    $row([]);
    $row(['Date', 'Invoices', 'Sales', 'Cost of goods', 'Written on sheet', 'Expenses', 'Stock bought', 'Profit']);
    foreach ($daily as $d => $v) {
        $row([$d, $v['n'] ?? 0, $v['sales'] ?? 0, $v['cost'] ?? 0, $v['sheet'] ?? 0, $v['expenses'] ?? 0, $v['purchases'] ?? 0,
            round(($v['sales'] ?? 0) - ($v['cost'] ?? 0) + ($v['sheet'] ?? 0) - ($v['sheet_cost'] ?? 0) - ($v['expenses'] ?? 0), 2)]);
    }
    exit;
}

$change = $prevRevenue > 0 ? round(($salesRevenue - $prevRevenue) / $prevRevenue * 100, 1) : null;

render_layout('Profit & Sales Report', 'reports', function () use ($topServices, $svcTotals, $ranges, $preset, $from, $to, $prevFrom, $prevTo, $sales, $lines, $salesRevenue, $cogs, $grossProfit, $prevRevenue, $prevCost, $change, $creditGiven, $hand, $handRevenue, $handCost, $services, $commissions, $expenses, $expenseByCat, $purchases, $netProfit, $byDept, $deptRevenueTotal, $discountTotal, $byCategory, $topProducts, $mostProfitable, $byStaff, $topCustomers, $walkIn, $cashIn, $cashInTotal, $cashOutPurch, $receivables, $loansOwed, $payables, $loansWeOwe, $daily, $chartDays, $sheetStats, $sheetSections) {
    $qs = ['page' => 'reports', 'range' => 'custom', 'from' => $from, 'to' => $to];
    $avg = (int)$sales['n'] > 0 ? $salesRevenue / (int)$sales['n'] : 0;
    $margin = $salesRevenue > 0 ? round($grossProfit / $salesRevenue * 100, 1) : 0;
    ?>
    <div class="page-actions">
        <div class="chips">
            <?php foreach ($ranges as $k => [$label]): ?>
                <a class="chip<?= $preset === $k ? ' active' : '' ?>" href="index.php?page=reports&range=<?= $k ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </div>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="reports"><input type="hidden" name="range" value="custom">
            <input type="date" name="from" value="<?= h($from) ?>"><span class="muted">to</span><input type="date" name="to" value="<?= h($to) ?>">
            <button class="btn btn-light">Apply</button>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-light" href="index.php?<?= h(http_build_query(['page' => 'stock_report'])) ?>"><?= icon('box') ?> Stock report</a>
        <a class="btn btn-light" href="index.php?<?= h(http_build_query(['page' => 'loan_report', 'range' => 'custom', 'from' => $from, 'to' => $to])) ?>"><?= icon('credit') ?> Loan report</a>
        <a class="btn btn-light" href="index.php?<?= h(http_build_query($qs + ['export' => 'csv'])) ?>"><?= icon('download') ?> Export CSV</a>
        <button class="btn btn-light" onclick="window.print()"><?= icon('printer') ?> Print</button>
    </div>
    <p class="muted report-period">Report period: <strong><?= h(fmt_date($from)) ?></strong> — <strong><?= h(fmt_date($to)) ?></strong>
        <span class="small">· compared with <?= h(fmt_date($prevFrom, 'd M')) ?> – <?= h(fmt_date($prevTo, 'd M Y')) ?></span></p>

    <div class="profit-hero card <?= $netProfit >= 0 ? 'positive' : 'negative' ?>">
        <div>
            <span>Net profit</span>
            <strong><?= money($netProfit) ?></strong>
            <small>Sales profit + sheet lines − expenses</small>
        </div>
        <div class="equation">
            <div><span>Sales profit</span><strong><?= money($grossProfit) ?></strong></div>
            <em>+</em>
            <div><span>Services, commissions &amp; sheet</span><strong><?= money($handRevenue - $handCost) ?></strong></div>
            <em>−</em>
            <div><span>Expenses</span><strong><?= money($expenses) ?></strong></div>
        </div>
    </div>

    <div class="kpis rp-kpis">
        <div class="kpi"><div class="kpi-icon tone-brand"><?= icon('cart') ?></div><div><span class="kpi-label">Sales</span><strong class="kpi-value"><?= money($salesRevenue) ?></strong>
            <small><?= (int)$sales['n'] ?> invoice(s)<?php if ($change !== null): ?> · <span class="<?= $change >= 0 ? 'text-green' : 'text-red' ?>"><?= $change >= 0 ? '▲' : '▼' ?> <?= abs($change) ?>%</span> vs before<?php endif; ?></small></div></div>
        <div class="kpi"><div class="kpi-icon tone-green"><?= icon('trend') ?></div><div><span class="kpi-label">Gross profit</span><strong class="kpi-value"><?= money($grossProfit) ?></strong><small><?= $margin ?>% margin · before <?= money($prevRevenue - $prevCost) ?></small></div></div>
        <div class="kpi"><div class="kpi-icon tone-blue"><?= icon('box') ?></div><div><span class="kpi-label">Items sold</span><strong class="kpi-value"><?= (int)$lines['qty'] ?></strong><small>Average sale <?= money($avg) ?></small></div></div>
        <div class="kpi"><div class="kpi-icon tone-teal"><?= icon('printer') ?></div><div><span class="kpi-label">Services &amp; commissions</span><strong class="kpi-value"><?= money($services + $commissions) ?></strong><small><?= (int)$svcTotals['n'] ?> service ticket(s) + daily sheet</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-red"><?= icon('credit') ?></div><div><span class="kpi-label">Sold on credit</span><strong class="kpi-value"><?= money($creditGiven) ?></strong><small>Not paid on the day of sale</small></div></div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('chart') ?> Sales and profit per day</h3><span class="muted small">Profit after cost of goods and expenses</span></div>
        <div class="card-body"><?php if (!$chartDays): ?><p class="muted">No activity in this period.</p><?php else: ?><div class="chart-box"><canvas id="rpChart"></canvas></div><?php endif; ?></div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('layers') ?> Sales by department</h3><span class="muted small">Electronics, books, stationery and printing supplies</span></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Department</th><th class="num">Invoices</th><th class="num">Qty</th><th class="num">POS sales</th><th class="num">Written on sheet</th><th class="num">Cost</th><th class="num">Profit</th><th class="num">Margin</th><th style="width:18%">Share of sales</th></tr></thead>
            <tbody>
            <?php $tq = $tr = $th = $tc = 0.0; ?>
            <?php foreach ($byDept as $k => $d): ?>
                <?php if ($d['revenue'] + $d['hand'] <= 0) continue; ?>
                <?php $rev = $d['revenue'] + $d['hand']; $cost = $d['cost'] + $d['hand_cost']; $pr = $rev - $cost; $share = $rev / $deptRevenueTotal * 100;
                      $tq += $d['qty']; $tr += $d['revenue']; $th += $d['hand']; $tc += $cost; ?>
                <tr>
                    <td class="strong nowrap"><span class="dept-ico tone-<?= h($d['tone']) ?>"><?= icon($d['icon']) ?></span> <?= h($d['label']) ?></td>
                    <td class="num"><?= (int)$d['invoices'] ?></td>
                    <td class="num"><?= (int)$d['qty'] ?></td>
                    <td class="num"><?= money($d['revenue']) ?></td>
                    <td class="num muted"><?= money($d['hand']) ?></td>
                    <td class="num muted"><?= money($cost) ?></td>
                    <td class="num text-green strong"><?= money($pr) ?></td>
                    <td class="num"><?= $rev > 0 ? round($pr / $rev * 100, 1) : 0 ?>%</td>
                    <td><div class="bar"><span style="width: <?= max(2, (int)round($share)) ?>%"></span></div><small class="muted"><?= round($share, 1) ?>%</small></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($tr + $th <= 0): ?><tr><td colspan="9" class="muted">Nothing sold in this period.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($tr + $th > 0): ?>
                <tfoot>
                <?php if ($discountTotal > 0): ?><tr><td colspan="6" class="num muted">Invoice discounts</td><td class="num text-red">− <?= money($discountTotal) ?></td><td colspan="2"></td></tr><?php endif; ?>
                <tr class="grand"><td>Total</td><td></td><td class="num"><?= (int)$tq ?></td><td class="num"><?= money($tr) ?></td><td class="num"><?= money($th) ?></td><td class="num"><?= money($tc) ?></td><td class="num"><?= money($tr + $th - $tc - $discountTotal) ?></td><td colspan="2"></td></tr>
                </tfoot>
            <?php endif; ?>
        </table></div>
    </div>

    <?php if ($topServices): ?>
    <div class="card">
        <div class="card-head"><h3><?= icon('printer') ?> Copy, print &amp; services</h3><span class="muted small"><?= (int)$svcTotals['n'] ?> ticket(s) · <?= number_format($svcTotals['qty']) ?> units · <?= money($svcTotals['revenue']) ?> received<?= $svcTotals['discount'] > 0 ? ' after ' . money($svcTotals['discount']) . ' discount' : '' ?></span></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Service</th><th>Group</th><th class="num">Qty</th><th class="num">Tickets</th><th class="num">Amount</th><th class="num">Profit</th></tr></thead>
            <tbody>
            <?php foreach ($topServices as $s): ?>
                <tr><td class="strong"><?= h($s['name']) ?></td><td class="muted"><?= h(service_group_label($s['grp'])) ?></td>
                    <td class="num"><?= number_format((int)$s['qty']) ?> <span class="muted small"><?= h(service_unit_label($s['unit'], (int)$s['qty'])) ?></span></td>
                    <td class="num"><?= (int)$s['tickets'] ?></td><td class="num strong"><?= money($s['revenue']) ?></td><td class="num text-green"><?= money($s['profit']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <?php endif; ?>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('trend') ?> Best-selling products</h3><span class="muted small">By sales value</span></div>
            <?php if (!$topProducts): ?><p class="card-body muted">No sales in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Product</th><th class="num">Qty</th><th class="num">Sales</th><th class="num">Profit</th></tr></thead>
                    <tbody><?php foreach ($topProducts as $t): ?>
                        <tr><td><?= h($t['name']) ?> <?= department_badge($t['kind']) ?></td><td class="num"><?= (int)$t['qty'] ?> <span class="muted small"><?= h(unit_label($t['unit'], (int)$t['qty'])) ?></span></td><td class="num"><?= money($t['revenue']) ?></td><td class="num text-green strong"><?= money($t['profit']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('tag') ?> Sales by category</h3></div>
            <?php if (!$byCategory): ?><p class="card-body muted">No sales in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Category</th><th class="num">Qty</th><th class="num">Sales</th><th class="num">Profit</th></tr></thead>
                    <tbody><?php foreach ($byCategory as $c): ?>
                        <tr><td><?= h($c['name']) ?> <?= department_badge($c['kind']) ?></td><td class="num"><?= (int)$c['qty'] ?></td><td class="num"><?= money($c['revenue']) ?></td><td class="num text-green strong"><?= money($c['profit']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('users') ?> Sales by staff</h3></div>
            <?php if (!$byStaff): ?><p class="card-body muted">No sales in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Staff</th><th class="num">Invoices</th><th class="num">Items</th><th class="num">Sales</th><th class="num">Profit</th></tr></thead>
                    <tbody><?php foreach ($byStaff as $u): ?>
                        <tr><td class="strong"><?= h($u['name']) ?></td><td class="num"><?= (int)$u['invoices'] ?></td><td class="num"><?= (int)$u['items'] ?></td><td class="num"><?= money($u['revenue']) ?><?php if ((float)$u['discount'] > 0): ?><div class="muted small">discounts <?= money($u['discount']) ?></div><?php endif; ?></td><td class="num text-green strong"><?= money($u['profit']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('trend') ?> Most profitable products</h3></div>
            <?php if (!$mostProfitable): ?><p class="card-body muted">No sales in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Product</th><th class="num">Qty</th><th class="num">Profit</th><th class="num">Margin</th></tr></thead>
                    <tbody><?php foreach ($mostProfitable as $t): ?>
                        <tr><td><?= h($t['name']) ?></td><td class="num"><?= (int)$t['qty'] ?></td><td class="num text-green strong"><?= money($t['profit']) ?></td><td class="num"><?= (float)$t['revenue'] > 0 ? round((float)$t['profit'] / (float)$t['revenue'] * 100, 1) : 0 ?>%</td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-3">
        <div class="card">
            <div class="card-head"><h3><?= icon('users') ?> Top customers</h3></div>
            <div class="card-body sum-lines">
                <?php foreach ($topCustomers as $c): ?>
                    <div><span><a class="link" href="index.php?page=customer_view&id=<?= (int)$c['id'] ?>"><?= h($c['name']) ?></a> <span class="muted small">· <?= (int)$c['invoices'] ?></span><?= (float)$c['owes'] > 0 ? ' <span class="text-red small">owes ' . money($c['owes']) . '</span>' : '' ?></span><span><?= money($c['revenue']) ?></span></div>
                <?php endforeach; ?>
                <div class="muted"><span>Walk-in customers · <?= (int)$walkIn['n'] ?></span><span><?= money($walkIn['t']) ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('wallet') ?> Money in &amp; out</h3></div>
            <div class="card-body sum-lines">
                <?php foreach ($cashIn as $m => $t): ?><div><span>Received · <?= h($m) ?></span><span><?= money($t) ?></span></div><?php endforeach; ?>
                <div class="grand"><span>Total received</span><span><?= money($cashInTotal) ?></span></div>
                <div><span>Paid for stock</span><span>− <?= money($cashOutPurch) ?></span></div>
                <div><span>Expenses</span><span>− <?= money($expenses) ?></span></div>
                <div class="grand"><span>Net cash</span><span><?= money($cashInTotal - $cashOutPurch - $expenses) ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('receipt') ?> Expenses &amp; sheet lines</h3></div>
            <div class="card-body sum-lines">
                <?php foreach ($expenseByCat as $e): ?><div><span><?= h($e['category']) ?></span><span><?= money($e['t']) ?></span></div><?php endforeach; ?>
                <div class="grand"><span>Total expenses</span><span><?= money($expenses) ?></span></div>
                <div><span>Printing &amp; other services</span><span><?= money($services) ?></span></div>
                <div><span>Commissions</span><span><?= money($commissions) ?></span></div>
                <div class="muted"><span>Daily sheets: <?= $sheetStats['closed'] ?> closed · <?= $sheetStats['open'] ?> open</span><span><span class="text-green">+<?= money($sheetStats['over']) ?></span> / <span class="text-red">−<?= money($sheetStats['short']) ?></span></span></div>
            </div>
        </div>
    </div>

    <div class="stat-strip">
        <div><span>Stock bought (period)</span><strong><?= money($purchases) ?></strong></div>
        <div><span>Customers owe on sales (today)</span><strong class="text-red"><?= money($receivables) ?></strong></div>
        <div><span>Loans they owe us (today)</span><strong class="text-red"><?= money($loansOwed) ?></strong></div>
        <div><span>We owe suppliers</span><strong><?= money($payables) ?></strong></div>
        <div><span>Loans we owe</span><strong><?= money($loansWeOwe) ?></strong></div>
    </div>

    <div class="card">
        <div class="card-head"><h3>Day by day</h3></div>
        <?php if (!$daily): ?><p class="card-body muted">No activity in this period.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Date</th><th class="num">Invoices</th><th class="num">Sales</th><th class="num">Cost of goods</th><th class="num">Written on sheet</th><th class="num">Expenses</th><th class="num">Profit</th><th class="num">Stock bought</th><th></th></tr></thead>
                <tbody><?php foreach ($daily as $d => $v): ?>
                    <?php $pr = ($v['sales'] ?? 0) - ($v['cost'] ?? 0) + ($v['sheet'] ?? 0) - ($v['sheet_cost'] ?? 0) - ($v['expenses'] ?? 0); ?>
                    <tr><td><?= h(fmt_date($d, 'D, d M Y')) ?></td><td class="num"><?= (int)($v['n'] ?? 0) ?></td><td class="num"><?= money($v['sales'] ?? 0) ?></td><td class="num muted"><?= money($v['cost'] ?? 0) ?></td><td class="num"><?= money($v['sheet'] ?? 0) ?></td><td class="num text-red"><?= money($v['expenses'] ?? 0) ?></td><td class="num strong <?= $pr >= 0 ? 'text-green' : 'text-red' ?>"><?= money($pr) ?></td><td class="num muted"><?= money($v['purchases'] ?? 0) ?></td><td class="actions"><a class="link small" href="index.php?page=daily_sheet&date=<?= h($d) ?>">Sheet →</a></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </div>

    <?php if ($chartDays): ?>
        <script src="assets/js/chart.umd.min.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                if (!window.Chart) return;
                const brand = getComputedStyle(document.documentElement).getPropertyValue('--brand').trim() || '#0a8a4f';
                Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
                Chart.defaults.color = '#64748b';
                const days = <?= json_encode($chartDays) ?>;
                new Chart(document.getElementById('rpChart'), {
                    type: 'bar',
                    data: {
                        labels: days.map(d => d.label),
                        datasets: [
                            {label: 'Sales', data: days.map(d => d.sales), backgroundColor: brand, borderRadius: 6, maxBarThickness: 26},
                            {label: 'Profit', data: days.map(d => d.profit), backgroundColor: '#1e9be0', borderRadius: 6, maxBarThickness: 26}
                        ]
                    },
                    options: {
                        maintainAspectRatio: false,
                        plugins: {legend: {position: 'bottom', labels: {usePointStyle: true, boxWidth: 8}},
                            tooltip: {callbacks: {label: c => c.dataset.label + ': ' + APP.currency + Number(c.raw).toFixed(2)}}},
                        scales: {x: {grid: {display: false}}, y: {beginAtZero: true, grid: {color: '#eef0f4'}, ticks: {callback: v => APP.currency + v}}}
                    }
                });
            });
        </script>
    <?php endif; ?>
    <?php
});
