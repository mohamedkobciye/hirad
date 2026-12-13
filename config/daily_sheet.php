<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | Daily Sheet — the paper "Daily Sheet" inside the system
 |--------------------------------------------------------------------------
 | One sheet per day. Everything already entered in the system (POS sales,
 | expenses, stock and devices bought, loans) appears on it automatically.
 | Staff only type in by hand what was NOT entered anywhere else (a pen sold
 | without the POS, photocopies, a commission), then count the money in the
 | boxes ZD · ZK · ED · EK · D:H · K:H and close the day.
 | Services recorded in "Copy, Print & Services" fill the services section
 | automatically (one line per service, e.g. Photocopy A4 — 340 pages).
 */

/** Sections of the sheet: one per department, then services and commissions. */
function ds_sections(): array
{
    return [
        'device' => ['label' => 'Electronic devices', 'hint' => 'Phones, laptops, tablets, printers sold', 'icon' => 'phone', 'qty' => true, 'cost' => true],
        'accessory' => ['label' => 'Electronic accessories', 'hint' => 'Chargers, cables, covers, earphones, flash disks', 'icon' => 'tag', 'qty' => true, 'cost' => true],
        'book' => ['label' => 'Books', 'hint' => 'Textbooks, story and religious books', 'icon' => 'book', 'qty' => true, 'cost' => true],
        'stationery' => ['label' => 'Stationery', 'hint' => 'Pens, pencils, exercise books, files, school & office supplies', 'icon' => 'pen', 'qty' => true, 'cost' => true],
        'printing' => ['label' => 'Printing supplies', 'hint' => 'Paper reams, ink, toner, cartridges', 'icon' => 'printer', 'qty' => true, 'cost' => true],
        'service' => ['label' => 'Printing & other services', 'hint' => 'Filled from Copy, Print & Services — write here only what was not recorded there', 'icon' => 'printer', 'qty' => true, 'cost' => false],
        'commission' => ['label' => 'Commissions', 'hint' => 'Agent, referral or transfer commissions received', 'icon' => 'handshake', 'qty' => false, 'cost' => false],
    ];
}

/**
 * Money boxes at the bottom of the paper form.
 * cur: usd = dollars, sls = Somaliland shillings. channel: which payment method it counts.
 */
function ds_boxes(): array
{
    return [
        'zd' => ['code' => 'ZD', 'label' => 'Zaad $', 'cur' => 'usd', 'channel' => 'Zaad'],
        'zk' => ['code' => 'ZK', 'label' => 'Zaad Shilling', 'cur' => 'sls', 'channel' => 'Zaad'],
        'ed' => ['code' => 'ED', 'label' => 'eDahab $', 'cur' => 'usd', 'channel' => 'eDahab'],
        'ek' => ['code' => 'EK', 'label' => 'eDahab Shilling', 'cur' => 'sls', 'channel' => 'eDahab'],
        'dh' => ['code' => 'D:H', 'label' => 'Dollar cash in hand', 'cur' => 'usd', 'channel' => 'Cash'],
        'kh' => ['code' => 'K:H', 'label' => 'Shilling cash in hand', 'cur' => 'sls', 'channel' => 'Cash'],
    ];
}

/** Payment method → money box channel. */
function ds_channel(string $method): string
{
    $m = strtolower($method);
    if (str_contains($m, 'zaad')) {
        return 'Zaad';
    }
    if (str_contains($m, 'dahab')) {
        return 'eDahab';
    }
    if ($m === '' || str_contains($m, 'cash') || str_contains($m, 'lacag')) {
        return 'Cash';
    }
    return 'Other';
}

/** Which sheet section a product sold in the POS belongs to (its department). */
function ds_product_section(?string $kind, ?string $category = null, string $name = ''): string
{
    $kind = (string)$kind;
    return in_array($kind, ['device', 'accessory', 'book', 'stationery', 'printing'], true) ? $kind : 'accessory';
}

/** Saved sheet row for a date (or an unsaved blank one). */
function ds_sheet_row(string $date): array
{
    $row = q_row('SELECT ds.*, u.name AS closed_by_name FROM daily_sheets ds LEFT JOIN users u ON u.id = ds.closed_by WHERE ds.sheet_date = ?', [$date]);
    if ($row) {
        return $row + ['exists' => true];
    }
    // A new sheet for today starts with the shop rate from Settings; an old day uses the rate saved nearest to it
    $lastRate = q_val('SELECT sls_rate FROM daily_sheets WHERE sls_rate > 0 AND sheet_date <= ? ORDER BY sheet_date DESC LIMIT 1', [$date]);
    $rate = ($date >= date('Y-m-d') && sls_rate() > 0) ? sls_rate() : ($lastRate ?: (sls_rate() > 0 ? sls_rate() : null));
    return [
        'id' => null, 'sheet_date' => $date, 'zd' => 0, 'zk' => 0, 'ed' => 0, 'ek' => 0, 'dh' => 0, 'kh' => 0,
        'sls_rate' => $rate, 'notes' => '', 'status' => 'open', 'income_total' => null, 'out_total' => null,
        'net_total' => null, 'counted_total' => null, 'closed_by' => null, 'closed_at' => null, 'closed_by_name' => null,
        'exists' => false,
    ];
}

/**
 * Everything on the sheet for one day, with all totals worked out.
 */
function daily_sheet_data(string $date): array
{
    $d = [':d' => $date];
    $sections = [];
    foreach (ds_sections() as $key => $meta) {
        $sections[$key] = $meta + ['lines' => [], 'total' => 0.0, 'cost' => 0.0];
    }
    $expected = ['Cash' => 0.0, 'Zaad' => 0.0, 'eDahab' => 0.0, 'Other' => 0.0];

    // 1) POS sales today → the department of each item
    $saleItems = q_all(
        "SELECT si.qty, si.unit_price, si.unit_cost, si.imei, s.id AS sid, s.invoice_no, s.payment_method, p.name, c.name AS category, c.kind
         FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id LEFT JOIN categories c ON c.id = p.category_id
         WHERE DATE(s.sold_at) = :d ORDER BY s.sold_at, si.id", $d
    );
    foreach ($saleItems as $s) {
        $sec = ds_product_section($s['kind'], $s['category'], (string)$s['name']);
        $sections[$sec]['lines'][] = [
            'id' => null, 'source' => 'pos', 'ref' => $s['invoice_no'], 'link' => 'index.php?page=sale_view&id=' . (int)$s['sid'],
            'item' => $s['name'] . ($s['imei'] ? ' · ' . $s['imei'] : ''), 'note' => null,
            'qty' => (int)$s['qty'], 'price' => (float)$s['unit_price'], 'total' => (int)$s['qty'] * (float)$s['unit_price'],
            'cost' => (int)$s['qty'] * (float)$s['unit_cost'], 'method' => $s['payment_method'],
        ];
    }
    // Money actually received for sales today (by method)
    foreach (q_all("SELECT method, SUM(amount) t FROM payments WHERE ref_type = 'sale' AND DATE(paid_at) = :d GROUP BY method", $d) as $p) {
        $expected[ds_channel($p['method'])] += (float)$p['t'];
    }
    $discounts = (float)q_val('SELECT COALESCE(SUM(discount),0) FROM sales WHERE DATE(sold_at) = :d', $d);
    $salesToday = (float)q_val('SELECT COALESCE(SUM(total),0) FROM sales WHERE DATE(sold_at) = :d', $d);
    $paidSameDay = (float)q_val(
        "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN sales s ON s.id = p.ref_id
         WHERE p.ref_type = 'sale' AND DATE(p.paid_at) = :d AND DATE(s.sold_at) = :d", $d
    );
    $credit = max(0, $salesToday - $paidSameDay);
    $oldBalances = (float)q_val(
        "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN sales s ON s.id = p.ref_id
         WHERE p.ref_type = 'sale' AND DATE(p.paid_at) = :d AND DATE(s.sold_at) <> :d", $d
    );

    // 1b) Services (Copy, Print & Services) → one line per service and price, always paid in full
    $serviceTickets = 0;
    if (services_ready()) {
        foreach (q_all(
            "SELECT i.name, i.unit, i.unit_price, SUM(i.qty) qty, SUM(i.qty * i.unit_cost) cost, COUNT(DISTINCT t.id) n,
                    GROUP_CONCAT(DISTINCT t.payment_method ORDER BY t.payment_method SEPARATOR ', ') methods
             FROM service_sale_items i JOIN service_sales t ON t.id = i.service_sale_id
             WHERE DATE(t.done_at) = :d GROUP BY i.name, i.unit, i.unit_price ORDER BY MIN(t.done_at), i.name", $d
        ) as $r) {
            $q = (int)$r['qty'];
            $sections['service']['lines'][] = [
                'id' => null, 'source' => 'service', 'ref' => (int)$r['n'] . ' ticket' . ((int)$r['n'] === 1 ? '' : 's'),
                'link' => 'index.php?page=services&tab=history&from=' . $date . '&to=' . $date,
                'item' => $r['name'] . ' (per ' . $r['unit'] . ')', 'note' => null,
                'qty' => $q, 'price' => (float)$r['unit_price'], 'total' => $q * (float)$r['unit_price'],
                'cost' => (float)$r['cost'], 'method' => (string)$r['methods'],
            ];
        }
        foreach (q_all('SELECT payment_method, SUM(total) t, COUNT(*) n FROM service_sales WHERE DATE(done_at) = :d GROUP BY payment_method', $d) as $p) {
            $expected[ds_channel($p['payment_method'])] += (float)$p['t'];
            $serviceTickets += (int)$p['n'];
        }
        $discounts += (float)q_val('SELECT COALESCE(SUM(discount),0) FROM service_sales WHERE DATE(done_at) = :d', $d);
    }

    // 2) Lines typed on the sheet by hand
    foreach (q_all('SELECT i.*, u.name AS user FROM daily_sheet_items i LEFT JOIN users u ON u.id = i.user_id WHERE i.sheet_date = :d ORDER BY i.id', $d) as $m) {
        if (!isset($sections[$m['section']])) {
            continue;
        }
        $total = (int)$m['qty'] * (float)$m['price'];
        $sections[$m['section']]['lines'][] = [
            'id' => (int)$m['id'], 'user_id' => (int)$m['user_id'], 'source' => 'manual', 'ref' => null, 'link' => null, 'item' => $m['item'], 'note' => $m['user'],
            'qty' => (int)$m['qty'], 'price' => (float)$m['price'], 'total' => $total, 'cost' => (int)$m['qty'] * (float)$m['cost'], 'method' => $m['method'],
        ];
        $expected[ds_channel($m['method'])] += $total;
    }

    $incomeTotal = 0.0;
    $goodsCost = 0.0;
    foreach ($sections as $k => &$sec) {
        $sec['total'] = array_sum(array_column($sec['lines'], 'total'));
        $sec['cost'] = array_sum(array_column($sec['lines'], 'cost'));
        $incomeTotal += $sec['total'];
        if (in_array($k, ['device', 'accessory', 'book', 'stationery', 'printing'], true)) {
            $goodsCost += $sec['cost'];
        }
    }
    unset($sec);

    // 3) Kharashaad (expenses) and devices / stock bought
    $expenses = q_all('SELECT e.id, e.category, e.description, e.amount, e.method, u.name AS user FROM expenses e LEFT JOIN users u ON u.id = e.user_id WHERE e.spent_at = :d ORDER BY e.id', $d);
    foreach ($expenses as $e) {
        $expected[ds_channel($e['method'])] -= (float)$e['amount'];
    }
    $expensesTotal = array_sum(array_map(fn($e) => (float)$e['amount'], $expenses));

    $bought = q_all(
        "SELECT p.amount, p.method, pu.id, pu.ref_no, pu.source, COALESCE(s.name, c.name) AS party
         FROM payments p JOIN purchases pu ON pu.id = p.ref_id LEFT JOIN suppliers s ON s.id = pu.supplier_id LEFT JOIN customers c ON c.id = pu.customer_id
         WHERE p.ref_type = 'purchase' AND DATE(p.paid_at) = :d ORDER BY p.id", $d
    );
    foreach ($bought as $b) {
        $expected[ds_channel($b['method'])] -= (float)$b['amount'];
    }
    $boughtTotal = array_sum(array_map(fn($b) => (float)$b['amount'], $bought));

    // 4) Loans (deyn): money lent / borrowed today and repayments made today.
    //    Not income or expenses — but the money really left or entered the drawer / accounts.
    $loanLines = [];
    $loansIn = 0.0;
    $loansOut = 0.0;
    try {
        foreach (q_all("SELECT l.id, l.loan_no, l.direction, l.party_name, l.description, l.amount, l.method FROM loans l WHERE l.kind = 'money' AND l.loan_date = :d ORDER BY l.id", $d) as $l) {
            $in = $l['direction'] === 'taken';
            $loanLines[] = [
                'loan_id' => (int)$l['id'], 'ref' => $l['loan_no'], 'in' => $in,
                'item' => ($in ? 'Borrowed from ' : 'Lent to ') . $l['party_name'], 'note' => $l['description'],
                'amount' => (float)$l['amount'], 'method' => $l['method'] ?: 'Cash',
            ];
        }
        foreach (q_all("SELECT lp.amount, lp.method, lp.note, l.id, l.loan_no, l.direction, l.party_name
                        FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id WHERE DATE(lp.paid_at) = :d ORDER BY lp.paid_at, lp.id", $d) as $l) {
            $in = $l['direction'] === 'given';
            $loanLines[] = [
                'loan_id' => (int)$l['id'], 'ref' => $l['loan_no'], 'in' => $in,
                'item' => ($in ? 'Repayment from ' : 'Paid back to ') . $l['party_name'], 'note' => $l['note'],
                'amount' => (float)$l['amount'], 'method' => $l['method'],
            ];
        }
    } catch (Throwable $e) {
        $loanLines = []; // loans tables not created yet
    }
    foreach ($loanLines as $l) {
        if ($l['in']) {
            $loansIn += $l['amount'];
            $expected[ds_channel($l['method'])] += $l['amount'];
        } else {
            $loansOut += $l['amount'];
            $expected[ds_channel($l['method'])] -= $l['amount'];
        }
    }

    // 5) Totals
    $received = $incomeTotal - $discounts - $credit + $oldBalances;
    $outTotal = $expensesTotal + $boughtTotal;
    $net = $received - $outTotal + $loansIn - $loansOut;

    // 6) Money count (boxes)
    $sheet = ds_sheet_row($date);
    $rate = (float)($sheet['sls_rate'] ?? 0);
    $boxes = [];
    $counted = ['Cash' => 0.0, 'Zaad' => 0.0, 'eDahab' => 0.0];
    $needRate = false;
    $anyCount = false;
    foreach (ds_boxes() as $key => $b) {
        $val = (float)$sheet[$key];
        $boxes[$key] = $b + ['value' => $val];
        if ($val != 0.0) {
            $anyCount = true;
        }
        if ($b['cur'] === 'sls') {
            if ($val != 0.0 && $rate <= 0) {
                $needRate = true;
            }
            $counted[$b['channel']] += $rate > 0 ? $val / $rate : 0;
        } else {
            $counted[$b['channel']] += $val;
        }
    }
    $countedTotal = array_sum($counted);
    $channels = [];
    foreach ($expected as $ch => $exp) {
        $channels[$ch] = ['expected' => round($exp, 2), 'counted' => $counted[$ch] ?? null];
    }

    return [
        'date' => $date,
        'sheet' => $sheet,
        'sections' => $sections,
        'expenses' => $expenses,
        'expenses_total' => $expensesTotal,
        'bought' => $bought,
        'bought_total' => $boughtTotal,
        'loans' => $loanLines,
        'loans_in' => round($loansIn, 2),
        'loans_out' => round($loansOut, 2),
        'discounts' => $discounts,
        'credit' => $credit,
        'old_balances' => $oldBalances,
        'income_total' => round($incomeTotal, 2),
        'goods_cost' => round($goodsCost, 2),
        'service_tickets' => $serviceTickets,
        'received' => round($received, 2),
        'out_total' => round($outTotal, 2),
        'net' => round($net, 2),
        'boxes' => $boxes,
        'rate' => $rate,
        'need_rate' => $needRate,
        'counted_any' => $anyCount,
        'counted_total' => round($countedTotal, 2),
        'difference' => round($countedTotal - $net, 2),
        'channels' => $channels,
        'closed' => ($sheet['status'] ?? 'open') === 'closed',
        'changed_since_close' => ($sheet['status'] ?? '') === 'closed' && $sheet['net_total'] !== null && abs((float)$sheet['net_total'] - $net) > 0.009,
    ];
}

/** Format a shilling amount (no decimals, thousands separators). */
function sls(float|int|string|null $amount): string
{
    return number_format((float)$amount, 0) . ' Sh';
}

/** Can the current user change this day's sheet? */
function ds_can_edit(array $data): bool
{
    return has_role('admin', 'staff') && !$data['closed'];
}
