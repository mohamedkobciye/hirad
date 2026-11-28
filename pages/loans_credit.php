<?php
declare(strict_types=1);

/*
 | Loans & Credit → Credit sales
 | POS invoices the customer has not finished paying. The debt lives on the
 | sale itself (sales.total − sales.paid); payments taken here are ordinary
 | sale payments, so the Daily Sheet and every report count them once.
 | Included from pages/loans.php when ?tab=credit.
 */

$term = get_string('q');
$show = get_string('show');
if (!in_array($show, ['open', 'overdue', 'nodate', 'paid'], true)) {
    $show = 'open';
}
$page = max(1, get_int('p', 1));
$per = 30;

$where = [];
$params = [];
if ($show === 'paid') {
    $where[] = 's.paid >= s.total AND s.due_date IS NOT NULL';
} else {
    $where[] = 's.paid < s.total';
    if ($show === 'overdue') {
        $where[] = 's.due_date IS NOT NULL AND s.due_date < CURDATE()';
    } elseif ($show === 'nodate') {
        $where[] = 's.due_date IS NULL';
    }
}
if ($term !== '') {
    $where[] = '(s.invoice_no LIKE :t OR c.name LIKE :t OR c.phone LIKE :t)';
    $params[':t'] = '%' . $term . '%';
}
$w = implode(' AND ', $where);
$from = 'FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.user_id';

$sum = q_row("SELECT COUNT(*) n, COALESCE(SUM(s.total),0) total, COALESCE(SUM(s.paid),0) paid $from WHERE $w", $params);
$rows = q_all(
    "SELECT s.id, s.invoice_no, s.total, s.paid, s.due_date, s.sold_at, s.customer_id, c.name AS customer, c.phone, u.name AS seller,
            (SELECT MAX(p.paid_at) FROM payments p WHERE p.ref_type = 'sale' AND p.ref_id = s.id) AS last_paid
     $from WHERE $w
     ORDER BY (s.due_date IS NOT NULL AND s.due_date < CURDATE() AND s.paid < s.total) DESC, s.due_date IS NULL, s.due_date, s.id DESC
     LIMIT $per OFFSET " . (($page - 1) * $per),
    $params
);

$book = q_row(
    "SELECT COALESCE(SUM(total - paid),0) owed, COUNT(*) n,
            COALESCE(SUM(CASE WHEN due_date < CURDATE() THEN total - paid END),0) late, COUNT(CASE WHEN due_date < CURDATE() THEN 1 END) late_n,
            COALESCE(SUM(CASE WHEN due_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY THEN total - paid END),0) week,
            COUNT(DISTINCT customer_id) people
     FROM sales WHERE paid < total"
);
$collectedMonth = (float)q_val(
    "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN sales s ON s.id = p.ref_id
     WHERE p.ref_type = 'sale' AND p.paid_at >= ? AND DATE(p.paid_at) > DATE(s.sold_at)", [date('Y-m-01')]
);
$loanCount = (int)q_val("SELECT COUNT(*) FROM loans WHERE status = 'open'");

// Who owes the most (all open credit sales)
$byCustomer = q_all(
    "SELECT c.id, c.name, c.phone, COUNT(*) n, SUM(s.total - s.paid) owed, MIN(s.due_date) first_due
     FROM sales s JOIN customers c ON c.id = s.customer_id WHERE s.paid < s.total
     GROUP BY c.id, c.name, c.phone ORDER BY owed DESC LIMIT 8"
);
$filters = ['page' => 'loans', 'tab' => 'credit', 'q' => $term];

render_layout('Loans & Credit', 'loans', function () use ($rows, $sum, $book, $collectedMonth, $loanCount, $byCustomer, $term, $show, $page, $per, $filters) {
    ?>
    <div class="seg-tabs">
        <a class="seg-tab" href="index.php?page=loans"><?= icon('money') ?> Loans (deyn)<span class="seg-n"><?= $loanCount ?></span></a>
        <a class="seg-tab active" href="index.php?page=loans&tab=credit"><?= icon('credit') ?> Credit sales<span class="seg-n<?= (int)$book['late_n'] > 0 ? ' late' : '' ?>"><?= (int)$book['n'] ?></span></a>
    </div>

    <div class="stat-strip">
        <div><span>Customers owe (credit sales)</span><strong class="text-red"><?= money($book['owed']) ?></strong><small class="muted"><?= (int)$book['n'] ?> invoice(s) · <?= (int)$book['people'] ?> customer(s)</small></div>
        <div><span>Overdue</span><strong class="<?= (float)$book['late'] > 0 ? 'text-red' : '' ?>"><?= money($book['late']) ?></strong><small class="muted"><?= (int)$book['late_n'] ?> invoice(s) past the promised date</small></div>
        <div><span>Due in the next 7 days</span><strong><?= money($book['week']) ?></strong><small class="muted">Remind these customers</small></div>
        <div><span>Collected this month</span><strong class="text-green"><?= money($collectedMonth) ?></strong><small class="muted">Balances paid after the sale day</small></div>
    </div>

    <div class="page-actions">
        <form class="filters" method="get" role="search">
            <input type="hidden" name="page" value="loans"><input type="hidden" name="tab" value="credit">
            <input type="hidden" name="show" value="<?= h($show) ?>">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Customer, phone or invoice"></div>
            <button class="btn btn-light"><?= icon('filter') ?> Search</button>
            <?php if ($term !== ''): ?><a class="btn btn-light" href="index.php?page=loans&tab=credit"><?= icon('x') ?> Clear</a><?php endif; ?>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-primary" href="index.php?page=pos"><?= icon('cart') ?> New sale</a>
    </div>

    <div class="chips wrap loan-tabs">
        <?php foreach (['open' => 'Unpaid', 'overdue' => 'Overdue', 'nodate' => 'No date agreed', 'paid' => 'Paid off'] as $k => $label): ?>
            <a class="chip<?= $show === $k ? ' active' : '' ?>" href="index.php?<?= h(http_build_query($filters + ['show' => $k])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="grid credit-grid">
        <div class="card">
            <?php if (!$rows): ?>
                <?php empty_state('credit', $show === 'paid' ? 'No paid-off credit sales yet' : 'No customer owes money on a sale',
                    'When a customer pays only part of a sale at the POS, the balance is listed here with the date they promised to pay.'); ?>
            <?php else: ?>
                <div class="card-head"><h3><?= (int)$sum['n'] ?> invoice(s)</h3><span class="muted small">Balance <?= money((float)$sum['total'] - (float)$sum['paid']) ?></span></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Invoice</th><th style="min-width:170px">Customer</th><th class="num">Paid</th><th class="num">Balance</th><th class="nowrap">Pay by</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $s): ?>
                            <?php $bal = round((float)$s['total'] - (float)$s['paid'], 2); $late = credit_sale_days_late($s); $wa = credit_sale_reminder_link($s); ?>
                            <tr class="<?= $late > 0 ? 'row-late' : '' ?>">
                                <td class="nowrap"><a class="link strong" href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>"><?= h($s['invoice_no']) ?></a><div class="muted small"><?= h(fmt_date($s['sold_at'])) ?></div><div class="muted small"><?= h($s['seller'] ?? '') ?></div></td>
                                <td>
                                    <?php if ($s['customer_id']): ?><a class="link" href="index.php?page=customer_view&id=<?= (int)$s['customer_id'] ?>"><?= h($s['customer']) ?></a><?php else: ?>Walk-in<?php endif; ?>
                                    <div class="muted small"><?= h($s['phone'] ?? '') ?></div>
                                </td>
                                <td class="num nowrap"><span class="text-green"><?= money($s['paid']) ?></span><div class="muted small">of <?= money($s['total']) ?><?= $s['last_paid'] ? ' · ' . h(time_ago($s['last_paid'])) : '' ?></div></td>
                                <td class="num strong <?= $bal > 0 ? 'text-red' : 'text-green' ?>"><?= money($bal) ?></td>
                                <td>
                                    <?php if ($bal <= 0): ?><?= badge('Paid', 'green') ?>
                                    <?php elseif (!$s['due_date']): ?><span class="muted small">No date</span>
                                    <?php elseif ($late > 0): ?><?= badge($late . ' day' . ($late === 1 ? '' : 's') . ' late', 'red') ?><div class="muted small"><?= h(fmt_date($s['due_date'])) ?></div>
                                    <?php else: ?><?= h(fmt_date($s['due_date'])) ?><?php endif; ?>
                                </td>
                                <td class="actions nowrap">
                                    <?php if ($bal > 0): ?>
                                        <?php if ($wa): ?><a class="icon-btn" title="WhatsApp reminder" target="_blank" rel="noopener" href="<?= h($wa) ?>"><?= icon('link') ?></a><?php endif; ?>
                                        <button class="btn btn-primary btn-sm" data-modal-open="cpay-<?= (int)$s['id'] ?>" title="Receive a payment"><?= icon('money') ?><span class="hide-sm">Receive</span></button>
                                    <?php endif; ?>
                                    <a class="icon-btn" title="Print statement" target="_blank" href="print.php?type=sale&id=<?= (int)$s['id'] ?>"><?= icon('printer') ?></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php pager((int)$sum['n'], $per, $page, $filters + ['show' => $show]); ?>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-head"><h3><?= icon('users') ?> Who owes the most</h3></div>
            <?php if (!$byCustomer): ?><p class="card-body muted">Nobody owes money on a sale.</p><?php else: ?>
                <ul class="list compact">
                    <?php foreach ($byCustomer as $c): ?>
                        <li><a class="list-row" href="index.php?page=customer_view&id=<?= (int)$c['id'] ?>">
                            <span class="list-main"><strong><?= h($c['name']) ?></strong><small><?= (int)$c['n'] ?> invoice(s)<?= $c['first_due'] ? ' · first due ' . h(fmt_date($c['first_due'], 'd M')) : '' ?></small></span>
                            <span class="list-side"><strong class="text-red"><?= money($c['owed']) ?></strong></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <?php foreach ($rows as $s): ?>
        <?php $bal = round((float)$s['total'] - (float)$s['paid'], 2); if ($bal <= 0) continue; ?>
        <?php modal_start('cpay-' . (int)$s['id'], 'Receive payment · ' . $s['invoice_no'], 'modal-sm'); ?>
        <form method="post" action="actions/sale.php" class="modal-body">
            <?= csrf_field() ?><?= back_field() ?>
            <input type="hidden" name="op" value="pay"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <p class="muted"><?= h($s['customer'] ?? 'Walk-in') ?> owes <strong><?= money($bal) ?></strong>.</p>
            <label class="field"><span>Amount</span><input type="number" step="0.01" min="0.01" max="<?= h((string)$bal) ?>" name="amount" value="<?= h((string)$bal) ?>" required></label>
            <label class="field"><span>Method</span><select name="method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Note</span><input name="note" maxlength="255" placeholder="e.g. second instalment"></label>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save payment</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php
});
