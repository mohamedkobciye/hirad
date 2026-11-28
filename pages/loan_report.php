<?php
declare(strict_types=1);

/*
 | Loan Report (admin) — kept separate from the profit report:
 | loans are not income or expenses, they are money that must come back / go back.
 */

$firstLoan = (string)(q_val('SELECT MIN(loan_date) FROM loans') ?: date('Y-m-d'));
$preset = get_string('range') ?: 'month';
$ranges = [
    'today' => ['Today', date('Y-m-d'), date('Y-m-d')],
    'week' => ['This week', date('Y-m-d', strtotime('monday this week')), date('Y-m-d')],
    'month' => ['This month', date('Y-m-01'), date('Y-m-d')],
    'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'year' => ['This year', date('Y-01-01'), date('Y-m-d')],
    'all' => ['All time', min($firstLoan, date('Y-m-d')), date('Y-m-d')],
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
$term = get_string('q');

// Person / loan filter (works on every part of the report)
$pf = '';
$pt = [];
if ($term !== '') {
    $pf = ' AND (l.loan_no LIKE :t OR l.party_name LIKE :t OR l.party_phone LIKE :t OR l.description LIKE :t)';
    $pt = [':t' => '%' . $term . '%'];
}
$p = [':from' => $from, ':to' => $to] + $pt;
$dirs = loan_directions();
$blank = fn() => ['given' => 0.0, 'taken' => 0.0];

// ---- Activity in the period ----
$issued = ['given' => ['n' => 0, 'amount' => 0.0, 'money' => 0.0, 'goods' => 0.0], 'taken' => ['n' => 0, 'amount' => 0.0, 'money' => 0.0, 'goods' => 0.0]];
foreach (q_all("SELECT l.direction, l.kind, COUNT(*) n, SUM(l.amount) amount FROM loans l WHERE l.loan_date BETWEEN :from AND :to $pf GROUP BY l.direction, l.kind", $p) as $r) {
    $issued[$r['direction']]['n'] += (int)$r['n'];
    $issued[$r['direction']]['amount'] += (float)$r['amount'];
    $issued[$r['direction']][$r['kind']] += (float)$r['amount'];
}
$repaid = $blank();
$repaidN = ['given' => 0, 'taken' => 0];
$byMethod = [];
foreach (q_all("SELECT l.direction, lp.method, COUNT(*) n, SUM(lp.amount) t FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id
                WHERE DATE(lp.paid_at) BETWEEN :from AND :to $pf GROUP BY l.direction, lp.method", $p) as $r) {
    $repaid[$r['direction']] += (float)$r['t'];
    $repaidN[$r['direction']] += (int)$r['n'];
    $byMethod[$r['method']] = ($byMethod[$r['method']] ?? $blank());
    $byMethod[$r['method']][$r['direction']] += (float)$r['t'];
}
foreach (q_all("SELECT l.method, l.direction, SUM(l.amount) t FROM loans l WHERE l.kind = 'money' AND l.loan_date BETWEEN :from AND :to $pf GROUP BY l.method, l.direction", $p) as $r) {
    $m = (string)($r['method'] ?: 'Cash');
    $byMethod[$m] = ($byMethod[$m] ?? $blank());
    $byMethod[$m]['out_' . $r['direction']] = (float)$r['t'];
}
ksort($byMethod);
$writtenOff = $blank();
foreach (q_all("SELECT l.direction, SUM(l.amount - l.paid) t FROM loans l WHERE l.status = 'written_off' AND DATE(l.closed_at) BETWEEN :from AND :to $pf GROUP BY l.direction", $p) as $r) {
    $writtenOff[$r['direction']] = (float)$r['t'];
}
// Money that physically came in / went out because of loans (same as the Daily Sheet)
$cashIn = $repaid['given'] + $issued['taken']['money'];
$cashOut = $repaid['taken'] + $issued['given']['money'];

// ---- Position today (all open loans) ----
$open = ['given' => ['n' => 0, 'bal' => 0.0, 'overdue' => 0.0, 'overdue_n' => 0], 'taken' => ['n' => 0, 'bal' => 0.0, 'overdue' => 0.0, 'overdue_n' => 0]];
foreach (q_all("SELECT l.direction, COUNT(*) n, SUM(l.amount - l.paid) bal,
                       SUM(CASE WHEN l.due_date < CURDATE() THEN l.amount - l.paid ELSE 0 END) overdue,
                       COUNT(CASE WHEN l.due_date < CURDATE() THEN 1 END) overdue_n
                FROM loans l WHERE l.status = 'open' $pf GROUP BY l.direction", $pt) as $r) {
    $open[$r['direction']] = ['n' => (int)$r['n'], 'bal' => (float)$r['bal'], 'overdue' => (float)$r['overdue'], 'overdue_n' => (int)$r['overdue_n']];
}
$agingLabels = ['a' => '0 – 30 days', 'b' => '31 – 60 days', 'c' => '61 – 90 days', 'd' => 'Over 90 days'];
$aging = [];
foreach ($agingLabels as $k => $label) {
    $aging[$k] = ['label' => $label, 'given' => 0.0, 'taken' => 0.0, 'given_n' => 0, 'taken_n' => 0];
}
foreach (q_all("SELECT l.direction,
                       CASE WHEN DATEDIFF(CURDATE(), l.loan_date) <= 30 THEN 'a' WHEN DATEDIFF(CURDATE(), l.loan_date) <= 60 THEN 'b'
                            WHEN DATEDIFF(CURDATE(), l.loan_date) <= 90 THEN 'c' ELSE 'd' END AS bucket,
                       COUNT(*) n, SUM(l.amount - l.paid) bal
                FROM loans l WHERE l.status = 'open' $pf GROUP BY l.direction, bucket", $pt) as $r) {
    $aging[$r['bucket']][$r['direction']] = (float)$r['bal'];
    $aging[$r['bucket']][$r['direction'] . '_n'] = (int)$r['n'];
}
$people = q_all(
    "SELECT MAX(l.party_name) AS name, MAX(l.party_phone) AS phone, MAX(l.customer_id) AS customer_id, COUNT(*) AS n,
            SUM(CASE WHEN l.direction = 'given' THEN l.amount - l.paid ELSE 0 END) AS owes_us,
            SUM(CASE WHEN l.direction = 'taken' THEN l.amount - l.paid ELSE 0 END) AS we_owe,
            MIN(l.loan_date) AS oldest,
            MAX(CASE WHEN l.due_date < CURDATE() THEN DATEDIFF(CURDATE(), l.due_date) ELSE 0 END) AS max_late
     FROM loans l WHERE l.status = 'open' $pf
     GROUP BY COALESCE(CONCAT('c', l.customer_id), CONCAT('p', LOWER(l.party_name), '|', COALESCE(l.party_phone, '')))
     ORDER BY owes_us DESC, we_owe DESC, oldest LIMIT 100",
    $pt
);

// ---- Lists for the period ----
$loansIn = q_all("SELECT l.*, u.name AS user FROM loans l LEFT JOIN users u ON u.id = l.user_id WHERE l.loan_date BETWEEN :from AND :to $pf ORDER BY l.loan_date DESC, l.id DESC LIMIT 300", $p);
$paysIn = q_all(
    "SELECT lp.*, l.id AS loan_id, l.loan_no, l.party_name, l.direction, u.name AS user
     FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id LEFT JOIN users u ON u.id = lp.user_id
     WHERE DATE(lp.paid_at) BETWEEN :from AND :to $pf ORDER BY lp.paid_at DESC, lp.id DESC LIMIT 300", $p
);

// ---- Chart (per day, or per month for long periods) ----
$byMonth = (strtotime($to) - strtotime($from)) / 86400 > 62;
$fmt = $byMonth ? '%Y-%m' : '%Y-%m-%d';
$chart = [];
foreach (q_all("SELECT DATE_FORMAT(l.loan_date, '$fmt') k, l.direction, SUM(l.amount) t FROM loans l WHERE l.loan_date BETWEEN :from AND :to $pf GROUP BY k, l.direction", $p) as $r) {
    $chart[$r['k']][$r['direction'] === 'given' ? 'lent' : 'borrowed'] = (float)$r['t'];
}
foreach (q_all("SELECT DATE_FORMAT(lp.paid_at, '$fmt') k, l.direction, SUM(lp.amount) t FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id WHERE DATE(lp.paid_at) BETWEEN :from AND :to $pf GROUP BY k, l.direction", $p) as $r) {
    $chart[$r['k']][$r['direction'] === 'given' ? 'collected' : 'paidback'] = (float)$r['t'];
}
ksort($chart);
$chartRows = [];
foreach ($chart as $k => $v) {
    $chartRows[] = [
        'label' => $byMonth ? date('M Y', strtotime($k . '-01')) : date('d M', strtotime($k)),
        'lent' => round($v['lent'] ?? 0, 2), 'collected' => round($v['collected'] ?? 0, 2),
        'borrowed' => round($v['borrowed'] ?? 0, 2), 'paidback' => round($v['paidback'] ?? 0, 2),
    ];
}
$hasTaken = $issued['taken']['n'] > 0 || $repaid['taken'] > 0;

// ---- CSV export ----
if (get_string('export') === 'csv') {
    log_activity('export', 'Exported loan report CSV ' . $from . ' to ' . $to . ($term !== '' ? ' (filter "' . $term . '")' : ''));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="loan-report-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $row = fn(array $r) => fputcsv($out, $r, ',', '"', '\\');
    $row(['Loan report', $from . ' to ' . $to, $term !== '' ? 'Filter: ' . $term : '']);
    $row([]);
    $row(['Summary', 'Lent out (they owe us)', 'Borrowed (we owe)']);
    $row(['New loans in period (count)', $issued['given']['n'], $issued['taken']['n']]);
    $row(['New loans in period (amount)', $issued['given']['amount'], $issued['taken']['amount']]);
    $row(['Repayments in period', $repaid['given'], $repaid['taken']]);
    $row(['Written off in period', $writtenOff['given'], $writtenOff['taken']]);
    $row(['Outstanding today', $open['given']['bal'], $open['taken']['bal']]);
    $row(['Overdue today', $open['given']['overdue'], $open['taken']['overdue']]);
    $row([]);
    $row(['Loans given / taken in the period']);
    $row(['Loan no', 'Date', 'Type', 'Kind', 'Person', 'Phone', 'Description', 'Amount', 'Paid', 'Balance', 'Due date', 'Status', 'Recorded by']);
    foreach ($loansIn as $l) {
        $row([$l['loan_no'], $l['loan_date'], $dirs[$l['direction']]['label'], $l['kind'], $l['party_name'], $l['party_phone'], $l['description'],
            $l['amount'], $l['paid'], $l['status'] === 'open' ? loan_balance($l) : 0, $l['due_date'], $l['status'], $l['user']]);
    }
    $row([]);
    $row(['Repayments in the period']);
    $row(['Date', 'Loan no', 'Type', 'Person', 'Method', 'Amount', 'Note', 'By']);
    foreach ($paysIn as $pm) {
        $row([$pm['paid_at'], $pm['loan_no'], $dirs[$pm['direction']]['label'], $pm['party_name'], $pm['method'], $pm['amount'], $pm['note'], $pm['user']]);
    }
    $row([]);
    $row(['Open balances by person (today)']);
    $row(['Person', 'Phone', 'Open loans', 'Owes us', 'We owe', 'Oldest loan', 'Days late']);
    foreach ($people as $pp) {
        $row([$pp['name'], $pp['phone'], $pp['n'], $pp['owes_us'], $pp['we_owe'], $pp['oldest'], $pp['max_late']]);
    }
    exit;
}

// ---- Credit sales (POS invoices not fully paid) — shown beside the loans ----
$cf = '';
$ct = [];
if ($term !== '') {
    $cf = ' AND (s.invoice_no LIKE :ct OR c.name LIKE :ct OR c.phone LIKE :ct)';
    $ct = [':ct' => '%' . $term . '%'];
}
$creditNow = q_row(
    "SELECT COUNT(*) n, COALESCE(SUM(s.total - s.paid),0) owed,
            COALESCE(SUM(CASE WHEN s.due_date < CURDATE() THEN s.total - s.paid END),0) late, COUNT(CASE WHEN s.due_date < CURDATE() THEN 1 END) late_n
     FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.paid < s.total$cf", $ct
);
$creditGiven = (float)q_val(
    "SELECT COALESCE(SUM(GREATEST(s.total - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.ref_type = 'sale' AND p.ref_id = s.id AND DATE(p.paid_at) = DATE(s.sold_at)),0), 0)),0)
     FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE DATE(s.sold_at) BETWEEN :from AND :to$cf", [':from' => $from, ':to' => $to] + $ct
);
$creditCollected = (float)q_val(
    "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN sales s ON s.id = p.ref_id LEFT JOIN customers c ON c.id = s.customer_id
     WHERE p.ref_type = 'sale' AND DATE(p.paid_at) BETWEEN :from AND :to AND DATE(p.paid_at) > DATE(s.sold_at)$cf", [':from' => $from, ':to' => $to] + $ct
);
$creditPeople = q_all(
    "SELECT c.id, c.name, c.phone, COUNT(*) n, SUM(s.total - s.paid) owed, MIN(s.due_date) first_due,
            MAX(CASE WHEN s.due_date < CURDATE() THEN DATEDIFF(CURDATE(), s.due_date) END) days_late
     FROM sales s JOIN customers c ON c.id = s.customer_id WHERE s.paid < s.total$cf
     GROUP BY c.id, c.name, c.phone ORDER BY owed DESC LIMIT 15", $ct
);

render_layout('Loan Report', 'loan_report', function () use ($creditNow, $creditGiven, $creditCollected, $creditPeople, $ranges, $preset, $from, $to, $term, $dirs, $issued, $repaid, $repaidN, $byMethod, $writtenOff, $cashIn, $cashOut, $open, $aging, $people, $loansIn, $paysIn, $chartRows, $byMonth, $hasTaken) {
    $exportQs = ['page' => 'loan_report', 'range' => 'custom', 'from' => $from, 'to' => $to, 'q' => $term, 'export' => 'csv'];
    ?>
    <div class="page-actions">
        <div class="chips">
            <?php foreach ($ranges as $k => [$label]): ?>
                <a class="chip<?= $preset === $k ? ' active' : '' ?>" href="index.php?<?= h(http_build_query(['page' => 'loan_report', 'range' => $k, 'q' => $term])) ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </div>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="loan_report"><input type="hidden" name="range" value="custom">
            <input type="date" name="from" value="<?= h($from) ?>"><span class="muted">to</span><input type="date" name="to" value="<?= h($to) ?>">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Person or loan no."></div>
            <button class="btn btn-light">Apply</button>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-light" href="index.php?page=loans"><?= icon('money') ?> Loans</a>
        <a class="btn btn-light" href="index.php?<?= h(http_build_query($exportQs)) ?>"><?= icon('download') ?> Export CSV</a>
        <button class="btn btn-light" onclick="window.print()"><?= icon('printer') ?> Print</button>
    </div>
    <p class="muted report-period">Loan report · <strong><?= h(fmt_date($from)) ?></strong> — <strong><?= h(fmt_date($to)) ?></strong><?= $term !== '' ? ' · only loans matching “<strong>' . h($term) . '</strong>”' : '' ?></p>

    <div class="kpis rp-kpis">
        <div class="kpi"><div class="kpi-icon tone-orange"><?= icon('arrow-right') ?></div><div><span class="kpi-label">Lent out</span><strong class="kpi-value"><?= money($issued['given']['amount']) ?></strong><small><?= $issued['given']['n'] ?> new loan(s) in period</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-green"><?= icon('cash-in') ?></div><div><span class="kpi-label">Collected</span><strong class="kpi-value"><?= money($repaid['given']) ?></strong><small><?= $repaidN['given'] ?> repayment(s) in period</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-red"><?= icon('alert') ?></div><div><span class="kpi-label">They owe us now</span><strong class="kpi-value"><?= money($open['given']['bal']) ?></strong><small><?= money($open['given']['overdue']) ?> overdue · <?= $open['given']['overdue_n'] ?> loan(s)</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-violet"><?= icon('handshake') ?></div><div><span class="kpi-label">Borrowed</span><strong class="kpi-value"><?= money($issued['taken']['amount']) ?></strong><small>Paid back <?= money($repaid['taken']) ?> in period</small></div></div>
        <div class="kpi"><div class="kpi-icon tone-slate"><?= icon('wallet') ?></div><div><span class="kpi-label">We owe now</span><strong class="kpi-value"><?= money($open['taken']['bal']) ?></strong><small><?= $open['taken']['n'] ?> open · <?= $open['taken']['overdue_n'] ?> late</small></div></div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('credit') ?> Credit sales</h3><a class="link small" href="index.php?page=loans&tab=credit">Open credit sales →</a></div>
        <div class="grid grid-3-1 inner-grid">
            <div class="card-body sum-lines">
                <div><span>Sold on credit in the period</span><span><?= money($creditGiven) ?></span></div>
                <div><span>Credit balances collected in the period</span><span class="text-green"><?= money($creditCollected) ?></span></div>
                <div class="grand"><span>Customers owe on sales now</span><span class="text-red"><?= money($creditNow['owed']) ?></span></div>
                <div><span>· of which overdue</span><span class="<?= (float)$creditNow['late'] > 0 ? 'text-red' : '' ?>"><?= money($creditNow['late']) ?> (<?= (int)$creditNow['late_n'] ?> invoice(s))</span></div>
                <div class="grand"><span>Total owed to us (loans + credit sales)</span><span class="text-red"><?= money($open['given']['bal'] + (float)$creditNow['owed']) ?></span></div>
            </div>
            <div class="card-body">
                <?php if (!$creditPeople): ?><p class="muted">No customer owes money on a sale.</p><?php else: ?>
                    <table class="table compact">
                        <thead><tr><th>Customer</th><th class="num">Invoices</th><th class="num">Owes</th></tr></thead>
                        <tbody><?php foreach ($creditPeople as $cp): ?>
                            <tr><td><a class="link" href="index.php?page=customer_view&id=<?= (int)$cp['id'] ?>"><?= h($cp['name']) ?></a><?php if ((int)$cp['days_late'] > 0): ?> <?= badge((int)$cp['days_late'] . 'd late', 'red') ?><?php endif; ?></td><td class="num"><?= (int)$cp['n'] ?></td><td class="num strong text-red"><?= money($cp['owed']) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('chart') ?> Loans <?= $byMonth ? 'per month' : 'per day' ?></h3><span class="muted small">New loans vs repayments in the period</span></div>
        <div class="card-body"><?php if (!$chartRows): ?><p class="muted">No loan activity in this period.</p><?php else: ?><div class="chart-box"><canvas id="loanChart"></canvas></div><?php endif; ?></div>
    </div>

    <div class="grid grid-3">
        <div class="card">
            <div class="card-head"><h3><?= icon('arrow-right') ?> Lent out (they owe us)</h3></div>
            <div class="card-body sum-lines">
                <div><span>New loans</span><span><?= $issued['given']['n'] ?></span></div>
                <div><span>· Money lent</span><span><?= money($issued['given']['money']) ?></span></div>
                <div><span>· Goods / service on credit</span><span><?= money($issued['given']['goods']) ?></span></div>
                <div class="grand"><span>Total lent in period</span><span><?= money($issued['given']['amount']) ?></span></div>
                <div><span>Collected in period</span><span class="text-green"><?= money($repaid['given']) ?></span></div>
                <div><span>Written off in period</span><span class="text-red"><?= money($writtenOff['given']) ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('handshake') ?> Borrowed (we owe)</h3></div>
            <div class="card-body sum-lines">
                <div><span>New loans</span><span><?= $issued['taken']['n'] ?></span></div>
                <div><span>· Money borrowed</span><span><?= money($issued['taken']['money']) ?></span></div>
                <div><span>· Goods on credit</span><span><?= money($issued['taken']['goods']) ?></span></div>
                <div class="grand"><span>Total borrowed in period</span><span><?= money($issued['taken']['amount']) ?></span></div>
                <div><span>Paid back in period</span><span><?= money($repaid['taken']) ?></span></div>
                <div><span>Written off in period</span><span><?= money($writtenOff['taken']) ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('wallet') ?> Cash effect</h3><span class="muted small">Same as Daily Sheets</span></div>
            <div class="card-body sum-lines">
                <div><span>Repayments received</span><span class="text-green">+ <?= money($repaid['given']) ?></span></div>
                <div><span>Money borrowed</span><span class="text-green">+ <?= money($issued['taken']['money']) ?></span></div>
                <div><span>Money lent out</span><span class="text-red">− <?= money($issued['given']['money']) ?></span></div>
                <div><span>Paid back to lenders</span><span class="text-red">− <?= money($repaid['taken']) ?></span></div>
                <div class="grand"><span>Net loan cash</span><span class="<?= $cashIn - $cashOut >= 0 ? 'text-green' : 'text-red' ?>"><?= ($cashIn - $cashOut > 0 ? '+' : '') . money($cashIn - $cashOut) ?></span></div>
            </div>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('clock') ?> Age of unpaid balances</h3><span class="muted small">Today · days since the loan was given</span></div>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Age</th><th class="num">They owe us</th><th class="num">We owe</th></tr></thead>
                <tbody>
                <?php foreach ($aging as $k => $a): ?>
                    <tr class="<?= $k === 'd' && $a['given'] > 0 ? 'loan-late' : '' ?>">
                        <td class="strong"><?= h($a['label']) ?></td>
                        <td class="num <?= $k >= 'c' && $a['given'] > 0 ? 'text-red strong' : '' ?>"><?= money($a['given']) ?> <span class="muted small">(<?= $a['given_n'] ?>)</span></td>
                        <td class="num"><?= money($a['taken']) ?> <span class="muted small">(<?= $a['taken_n'] ?>)</span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="grand"><td>Total open</td><td class="num"><?= money($open['given']['bal']) ?></td><td class="num"><?= money($open['taken']['bal']) ?></td></tr></tfoot>
            </table></div>
        </div>
        <div class="card">
            <div class="card-head"><h3><?= icon('money') ?> By payment method</h3><span class="muted small">Money loans and repayments in the period</span></div>
            <?php if (!$byMethod): ?><p class="card-body muted">No money moved for loans in this period.</p><?php else: ?>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Method</th><th class="num">Lent out</th><th class="num">Collected</th><th class="num">Borrowed</th><th class="num">Paid back</th></tr></thead>
                    <tbody><?php foreach ($byMethod as $m => $v): ?>
                        <tr><td class="strong"><?= h($m) ?></td><td class="num"><?= money($v['out_given'] ?? 0) ?></td><td class="num text-green"><?= money($v['given'] ?? 0) ?></td><td class="num"><?= money($v['out_taken'] ?? 0) ?></td><td class="num"><?= money($v['taken'] ?? 0) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('users') ?> Open balances by person</h3><span class="muted small">Today · biggest first</span></div>
        <?php if (!$people): ?><p class="card-body muted">No open loans<?= $term !== '' ? ' for this search' : '' ?>.</p><?php else: ?>
            <div class="table-wrap"><table class="table" data-sortable>
                <thead><tr><th>Person</th><th>Phone</th><th class="num">Open loans</th><th class="num">Owes us</th><th class="num">We owe</th><th>Oldest loan</th><th class="num">Days late</th></tr></thead>
                <tbody><?php foreach ($people as $pp): ?>
                    <tr>
                        <td><a class="link strong" href="index.php?<?= h(http_build_query(['page' => 'loans', 'q' => $pp['phone'] ?: $pp['name']])) ?>"><?= h($pp['name']) ?></a></td>
                        <td class="muted"><?= h($pp['phone'] ?? '') ?: '—' ?></td>
                        <td class="num"><?= (int)$pp['n'] ?></td>
                        <td class="num <?= (float)$pp['owes_us'] > 0 ? 'text-red strong' : 'muted' ?>"><?= money($pp['owes_us']) ?></td>
                        <td class="num <?= (float)$pp['we_owe'] > 0 ? 'strong' : 'muted' ?>"><?= money($pp['we_owe']) ?></td>
                        <td class="nowrap"><?= h(fmt_date($pp['oldest'])) ?></td>
                        <td class="num <?= (int)$pp['max_late'] > 0 ? 'text-red strong' : 'muted' ?>"><?= (int)$pp['max_late'] > 0 ? (int)$pp['max_late'] : '—' ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
                <tfoot><tr class="grand"><td colspan="3">Total</td><td class="num"><?= money(array_sum(array_column($people, 'owes_us'))) ?></td><td class="num"><?= money(array_sum(array_column($people, 'we_owe'))) ?></td><td colspan="2"></td></tr></tfoot>
            </table></div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('layers') ?> Loans given &amp; taken in the period</h3><span class="muted small"><?= count($loansIn) ?> loan(s)</span></div>
        <?php if (!$loansIn): ?><p class="card-body muted">No new loans in this period.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Loan</th><th>Date</th><th>Person</th><th>Type</th><th>Description</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Balance</th><th>Status</th></tr></thead>
                <tbody><?php foreach ($loansIn as $l): ?>
                    <tr>
                        <td class="nowrap"><a class="link strong" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>"><?= h($l['loan_no']) ?></a></td>
                        <td class="nowrap"><?= h(fmt_date($l['loan_date'])) ?></td>
                        <td><?= h($l['party_name']) ?><div class="muted small"><?= h($l['party_phone'] ?? '') ?></div></td>
                        <td class="nowrap"><?= loan_direction_badge($l['direction']) ?><div class="muted small"><?= $l['kind'] === 'goods' ? 'Goods' : 'Money · ' . h($l['method'] ?? '') ?></div></td>
                        <td class="clip"><?= h($l['description'] ?? '') ?></td>
                        <td class="num"><?= money($l['amount']) ?></td>
                        <td class="num text-green"><?= money($l['paid']) ?></td>
                        <td class="num strong"><?= money($l['status'] === 'open' ? loan_balance($l) : 0) ?></td>
                        <td><?= loan_status_badge($l) ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
                <tfoot>
                    <?php foreach ($dirs as $k => $d): ?>
                        <?php $sub = array_filter($loansIn, fn($l) => $l['direction'] === $k); ?>
                        <?php if (!$sub) continue; ?>
                        <tr><td colspan="5" class="num strong"><?= h($d['long']) ?></td>
                            <td class="num strong"><?= money(array_sum(array_column($sub, 'amount'))) ?></td>
                            <td class="num strong text-green"><?= money(array_sum(array_column($sub, 'paid'))) ?></td>
                            <td class="num strong"><?= money(array_sum(array_map(fn($l) => $l['status'] === 'open' ? loan_balance($l) : 0, $sub))) ?></td><td></td></tr>
                    <?php endforeach; ?>
                </tfoot>
            </table></div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('receipt') ?> Repayments in the period</h3><span class="muted small"><?= count($paysIn) ?> payment(s)</span></div>
        <?php if (!$paysIn): ?><p class="card-body muted">No repayments in this period.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Date</th><th>Loan</th><th>Person</th><th>Type</th><th>Method</th><th>Note</th><th>By</th><th class="num">Amount</th></tr></thead>
                <tbody><?php foreach ($paysIn as $pm): ?>
                    <tr>
                        <td class="nowrap"><?= h(fmt_datetime($pm['paid_at'])) ?></td>
                        <td class="nowrap"><a class="link" href="index.php?page=loan_view&id=<?= (int)$pm['loan_id'] ?>"><?= h($pm['loan_no']) ?></a></td>
                        <td><?= h($pm['party_name']) ?></td>
                        <td><?= $pm['direction'] === 'given' ? badge('Received', 'green') : badge('Paid back', 'violet') ?></td>
                        <td class="muted"><?= h($pm['method']) ?></td>
                        <td class="muted"><?= h($pm['note'] ?? '') ?></td>
                        <td class="muted"><?= h($pm['user'] ?? '—') ?></td>
                        <td class="num strong"><?= money($pm['amount']) ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
                <tfoot>
                    <tr><td colspan="7" class="num strong">Received from borrowers</td><td class="num strong text-green"><?= money($repaid['given']) ?></td></tr>
                    <?php if ($repaid['taken'] > 0): ?><tr><td colspan="7" class="num strong">Paid back to lenders</td><td class="num strong"><?= money($repaid['taken']) ?></td></tr><?php endif; ?>
                </tfoot>
            </table></div>
        <?php endif; ?>
    </div>

    <?php if ($chartRows): ?>
        <script src="assets/js/chart.umd.min.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                if (!window.Chart) return;
                Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
                Chart.defaults.color = '#64748b';
                const rows = <?= json_encode($chartRows) ?>;
                const sets = [
                    {label: 'Lent out', data: rows.map(r => r.lent), backgroundColor: getComputedStyle(document.documentElement).getPropertyValue('--brand').trim() || '#0a8a4f', borderRadius: 6, maxBarThickness: 24},
                    {label: 'Collected', data: rows.map(r => r.collected), backgroundColor: '#1e9be0', borderRadius: 6, maxBarThickness: 24}
                ];
                <?php if ($hasTaken): ?>
                sets.push({label: 'Borrowed', data: rows.map(r => r.borrowed), backgroundColor: '#141b5e', borderRadius: 6, maxBarThickness: 24});
                sets.push({label: 'Paid back', data: rows.map(r => r.paidback), backgroundColor: '#94a3b8', borderRadius: 6, maxBarThickness: 24});
                <?php endif; ?>
                new Chart(document.getElementById('loanChart'), {
                    type: 'bar',
                    data: {labels: rows.map(r => r.label), datasets: sets},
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
