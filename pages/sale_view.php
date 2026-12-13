<?php
declare(strict_types=1);

$id = get_int('id');
$sale = q_row(
    'SELECT s.*, c.name AS customer, c.phone, c.address, u.name AS seller
     FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ?',
    [$id]
);
if (!$sale) {
    set_flash('error', 'Sale not found.');
    redirect('index.php?page=sales');
}
$items = q_all("SELECT si.*, p.name, p.sku, p.unit, COALESCE(c.kind, 'other') AS kind FROM sale_items si JOIN products p ON p.id = si.product_id LEFT JOIN categories c ON c.id = p.category_id WHERE si.sale_id = ? ORDER BY si.id", [$id]);
$payments = q_all("SELECT pm.*, u.name AS user FROM payments pm LEFT JOIN users u ON u.id = pm.user_id WHERE ref_type = 'sale' AND ref_id = ? ORDER BY pm.id", [$id]);
$balance = round((float)$sale['total'] - (float)$sale['paid'], 2);
$profit = 0.0;
foreach ($items as $it) {
    $profit += $it['qty'] * ($it['unit_price'] - $it['unit_cost']);
}
$profit -= (float)$sale['discount'];

$daysLate = credit_sale_days_late($sale);
$remind = credit_sale_reminder_link($sale);

render_layout('Invoice ' . $sale['invoice_no'], 'sales', function () use ($sale, $items, $payments, $balance, $profit, $daysLate, $remind) {
    ?>
    <?php if (isset($_GET['new'])): ?>
        <div class="banner banner-success">
            <?= icon('check') ?>
            <div><strong>Sale completed!</strong> Print the receipt for the customer.</div>
            <a class="btn btn-primary" target="_blank" href="print.php?type=sale&id=<?= (int)$sale['id'] ?>&auto=1"><?= icon('printer') ?> Print receipt</a>
            <a class="btn btn-light" href="index.php?page=pos"><?= icon('plus') ?> New sale</a>
        </div>
    <?php endif; ?>

    <div class="page-actions">
        <a href="index.php?page=sales" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> All sales</a>
        <div class="spacer"></div>
        <?php if ($balance > 0): ?>
            <?php if ($remind): ?><a class="btn btn-light" target="_blank" rel="noopener" href="<?= h($remind) ?>"><?= icon('link') ?> WhatsApp reminder</a><?php endif; ?>
            <button class="btn btn-light" data-modal-open="due"><?= icon('calendar') ?> Due date</button>
            <button class="btn btn-primary" data-modal-open="pay"><?= icon('money') ?> Receive payment</button>
        <?php endif; ?>
        <a class="btn btn-light" target="_blank" href="print.php?type=sale&id=<?= (int)$sale['id'] ?>"><?= icon('printer') ?> Print</a>
        <?php if (has_role('admin')): ?>
            <form method="post" action="actions/sale.php" data-confirm="Void this sale? The items will be returned to stock and its payments removed.">
                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$sale['id'] ?>">
                <button class="btn btn-danger-ghost"><?= icon('trash') ?> Void sale</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($balance > 0): ?>
        <div class="banner <?= $daysLate > 0 ? 'banner-danger' : 'banner-warn' ?>">
            <?= icon('credit') ?>
            <div>
                <strong>Sale on credit — <?= money($balance) ?> still owed.</strong>
                <?php if (!empty($sale['due_date'])): ?>
                    <?= $daysLate > 0 ? 'The customer was due to pay on ' . h(fmt_date($sale['due_date'])) . ' (' . $daysLate . ' day' . ($daysLate === 1 ? '' : 's') . ' late).' : 'To be paid by ' . h(fmt_date($sale['due_date'])) . '.' ?>
                <?php else: ?>
                    No payment date was agreed.
                <?php endif; ?>
                It is listed under <a class="link" href="index.php?page=loans&tab=credit">Loans &amp; Credit</a>.
            </div>
        </div>
    <?php endif; ?>

    <div class="grid grid-3-1">
        <div class="card">
            <div class="card-head">
                <h3><?= h($sale['invoice_no']) ?></h3>
                <?= payment_badge((float)$sale['total'], (float)$sale['paid']) ?>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Item</th><th>IMEI / Serial</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr>
                            <td><strong><?= h($it['name']) ?></strong><div class="muted small"><?= h($it['sku']) ?> · <?= department_badge($it['kind']) ?></div></td>
                            <td class="mono"><?= h($it['imei'] ?? '—') ?></td>
                            <td class="num"><?= (int)$it['qty'] ?> <span class="muted small"><?= h(unit_label($it['unit'], (int)$it['qty'])) ?></span></td>
                            <td class="num"><?= money($it['unit_price']) ?></td>
                            <td class="num strong"><?= money($it['qty'] * $it['unit_price']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                    <tr><td colspan="4" class="num">Subtotal</td><td class="num"><?= money($sale['subtotal']) ?></td></tr>
                    <?php if ((float)$sale['discount'] > 0): ?>
                        <tr><td colspan="4" class="num">Discount</td><td class="num">− <?= money($sale['discount']) ?></td></tr>
                    <?php endif; ?>
                    <tr class="grand"><td colspan="4" class="num">Total</td><td class="num"><?= money($sale['total']) ?></td></tr>
                    <?php $saleRate = (float)($sale['sls_rate'] ?? 0); ?>
                    <?php if (($saleRate > 0 || sls_on()) && setting('sls_show', '1') === '1'): ?>
                        <tr><td colspan="4" class="num muted">In shillings <small>($1 = <?= h(number_format($saleRate ?: sls_rate())) ?><?= $saleRate > 0 ? '' : ', today' ?>)</small></td><td class="num strong"><?= h(money_sls($sale['total'], $saleRate ?: null)) ?></td></tr>
                    <?php endif; ?>
                    <tr><td colspan="4" class="num">Paid</td><td class="num text-green"><?= money($sale['paid']) ?></td></tr>
                    <?php if ($balance > 0): ?>
                        <tr><td colspan="4" class="num">Balance due</td><td class="num text-red strong"><?= money($balance) ?><?= sls_on() ? sls_sub($balance) : '' ?></td></tr>
                    <?php endif; ?>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <div class="card-head"><h3>Details</h3></div>
                <dl class="dl">
                    <dt>Date</dt><dd><?= h(fmt_datetime($sale['sold_at'])) ?></dd>
                    <dt>Customer</dt><dd>
                        <?php if ($sale['customer_id']): ?>
                            <a class="link" href="index.php?page=customer_view&id=<?= (int)$sale['customer_id'] ?>"><?= h($sale['customer']) ?></a>
                        <?php else: ?>Walk-in<?php endif; ?>
                        <div class="muted small"><?= h($sale['phone'] ?? '') ?></div></dd>
                    <dt>Payment</dt><dd><?= h($sale['payment_method']) ?></dd>
                    <?php if ($balance > 0 || !empty($sale['due_date'])): ?><dt>Pay by</dt><dd class="<?= $daysLate > 0 ? 'text-red strong' : '' ?>"><?= h(fmt_date($sale['due_date'])) ?></dd><?php endif; ?>
                    <dt>Sold by</dt><dd><?= h($sale['seller'] ?? '—') ?></dd>
                    <?php if (has_role('admin')): ?><dt>Profit</dt><dd class="<?= $profit >= 0 ? 'text-green' : 'text-red' ?> strong"><?= money($profit) ?></dd><?php endif; ?>
                    <?php if ($sale['notes']): ?><dt>Note</dt><dd><?= h($sale['notes']) ?></dd><?php endif; ?>
                </dl>
            </div>
            <div class="card">
                <div class="card-head"><h3>Payments</h3></div>
                <?php if (!$payments): ?>
                    <p class="card-body muted">No payments yet.</p>
                <?php else: ?>
                    <ul class="list compact">
                        <?php foreach ($payments as $pm): ?>
                            <li class="list-row">
                                <span class="list-main"><strong><?= money($pm['amount']) ?></strong><small><?= h($pm['method']) ?> · <?= h(fmt_datetime($pm['paid_at'])) ?> · <?= h($pm['user'] ?? '') ?></small></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php modal_start('pay', 'Receive payment', 'modal-sm'); ?>
    <form method="post" action="actions/sale.php" class="modal-body">
        <?= csrf_field() ?><?= back_field() ?>
        <input type="hidden" name="op" value="pay"><input type="hidden" name="id" value="<?= (int)$sale['id'] ?>">
        <p class="muted">Balance due: <strong><?= money($balance) ?></strong></p>
        <label class="field"><span>Amount</span><input type="number" step="0.01" min="0.01" max="<?= h((string)$balance) ?>" name="amount" value="<?= h((string)$balance) ?>" required></label>
        <label class="field"><span>Method</span><select name="method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Note</span><input name="note" maxlength="255"></label>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save payment</button></div>
    </form>
    <?php modal_end(); ?>

    <?php modal_start('due', 'Date the customer will pay by', 'modal-sm'); ?>
    <form method="post" action="actions/sale.php" class="modal-body">
        <?= csrf_field() ?><?= back_field() ?>
        <input type="hidden" name="op" value="due_date"><input type="hidden" name="id" value="<?= (int)$sale['id'] ?>">
        <label class="field"><span>Pay by</span><input type="date" name="due_date" value="<?= h($sale['due_date'] ?? '') ?>"></label>
        <p class="muted small">Leave empty if no date was agreed. Overdue credit sales are shown in red under Loans &amp; Credit.</p>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form>
    <?php modal_end(); ?>
    <?php
});
