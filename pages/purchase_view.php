<?php
declare(strict_types=1);

$id = get_int('id');
$pu = q_row(
    'SELECT pu.*, s.name AS supplier, s.phone AS supplier_phone, c.name AS seller, c.phone AS seller_phone, c.id_number, u.name AS user
     FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id LEFT JOIN customers c ON c.id = pu.customer_id LEFT JOIN users u ON u.id = pu.user_id
     WHERE pu.id = ?',
    [$id]
);
if (!$pu) {
    set_flash('error', 'Purchase not found.');
    redirect('index.php?page=purchases');
}
$items = q_all("SELECT pi.*, p.name, p.sku, p.unit, p.pack_unit, p.pack_size, COALESCE(c.kind, 'other') kind FROM purchase_items pi JOIN products p ON p.id = pi.product_id LEFT JOIN categories c ON c.id = p.category_id WHERE pi.purchase_id = ?", [$id]);
$payments = q_all("SELECT * FROM payments WHERE ref_type = 'purchase' AND ref_id = ? ORDER BY id", [$id]);
$balance = round((float)$pu['total'] - (float)$pu['paid'], 2);

render_layout('Purchase ' . $pu['ref_no'], 'purchases', function () use ($pu, $items, $payments, $balance) {
    ?>
    <div class="page-actions">
        <a href="index.php?page=purchases" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> All purchases</a>
        <div class="spacer"></div>
        <?php if ($balance > 0): ?><button class="btn btn-primary" data-modal-open="pay"><?= icon('money') ?> Record payment</button><?php endif; ?>
        <a class="btn btn-light" target="_blank" href="print.php?type=purchase&id=<?= (int)$pu['id'] ?>"><?= icon('printer') ?> Print</a>
        <?php if (has_role('admin')): ?>
            <form method="post" action="actions/purchase.php" data-confirm="Delete this purchase? The items will be removed from stock.">
                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$pu['id'] ?>">
                <button class="btn btn-danger-ghost"><?= icon('trash') ?> Delete</button>
            </form>
        <?php endif; ?>
    </div>
    <div class="grid grid-3-1">
        <div class="card">
            <div class="card-head"><h3><?= h($pu['ref_no']) ?></h3><?= payment_badge((float)$pu['total'], (float)$pu['paid']) ?></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Product</th><th>IMEI / Serial</th><th class="num">Qty</th><th class="num">Unit cost</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr>
                            <td><strong><?= h($it['name']) ?></strong><div class="muted small"><?= h($it['sku']) ?> <?= department_badge($it['kind']) ?></div></td>
                            <td class="mono"><?= h($it['imei'] ?? '—') ?></td>
                            <?php $pk = product_pack($it); $q = (int)$it['qty']; ?>
                            <td class="num"><?= $q ?> <span class="muted small"><?= h(unit_label($it['unit'], $q)) ?></span><?php if ($pk && $q >= $pk[1] && $q % $pk[1] === 0): ?><div class="muted small">= <?= intdiv($q, $pk[1]) . ' ' . h($pk[0]) ?></div><?php endif; ?></td>
                            <td class="num"><?= money_cost($it['unit_cost']) ?><?php if ($pk): ?><div class="muted small"><?= money((float)$it['unit_cost'] * $pk[1]) ?> / <?= h($pk[0]) ?></div><?php endif; ?></td>
                            <td class="num strong"><?= money($it['qty'] * $it['unit_cost']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                    <tr class="grand"><td colspan="4" class="num">Total</td><td class="num"><?= money($pu['total']) ?></td></tr>
                    <tr><td colspan="4" class="num">Paid</td><td class="num text-green"><?= money($pu['paid']) ?></td></tr>
                    <?php if ($balance > 0): ?><tr><td colspan="4" class="num">Still owed</td><td class="num text-red strong"><?= money($balance) ?></td></tr><?php endif; ?>
                    </tfoot>
                </table>
            </div>
        </div>
        <div class="stack">
            <div class="card">
                <div class="card-head"><h3>Details</h3></div>
                <dl class="dl">
                    <dt>Date</dt><dd><?= h(fmt_date($pu['purchased_at'])) ?></dd>
                    <?php if ($pu['source'] === 'customer'): ?>
                        <dt>Bought from</dt><dd><?= $pu['customer_id'] ? '<a class="link" href="index.php?page=customer_view&id=' . (int)$pu['customer_id'] . '">' . h($pu['seller']) . '</a>' : '—' ?><div class="muted small"><?= h($pu['seller_phone'] ?? '') ?></div></dd>
                        <dt>Seller ID</dt><dd class="mono"><?= h(mask_id($pu['id_number']) ?: '—') ?></dd>
                    <?php else: ?>
                        <dt>Supplier</dt><dd><?= h($pu['supplier'] ?? '—') ?><div class="muted small"><?= h($pu['supplier_phone'] ?? '') ?></div></dd>
                    <?php endif; ?>
                    <dt>Method</dt><dd><?= h($pu['payment_method']) ?></dd>
                    <dt>Recorded by</dt><dd><?= h($pu['user'] ?? '—') ?></dd>
                    <?php if ($pu['notes']): ?><dt>Notes</dt><dd><?= h($pu['notes']) ?></dd><?php endif; ?>
                </dl>
            </div>
            <?php if ($payments): ?>
                <div class="card">
                    <div class="card-head"><h3>Payments</h3></div>
                    <ul class="list compact">
                        <?php foreach ($payments as $pm): ?>
                            <li class="list-row"><span class="list-main"><strong><?= money($pm['amount']) ?></strong><small><?= h($pm['method']) ?> · <?= h(fmt_datetime($pm['paid_at'])) ?></small></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php modal_start('pay', 'Record payment to seller', 'modal-sm'); ?>
    <form method="post" action="actions/purchase.php" class="modal-body">
        <?= csrf_field() ?><input type="hidden" name="op" value="pay"><input type="hidden" name="id" value="<?= (int)$pu['id'] ?>">
        <label class="field"><span>Amount (owed <?= money($balance) ?>)</span><input type="number" step="0.01" min="0.01" name="amount" value="<?= h((string)$balance) ?>" required></label>
        <label class="field"><span>Method</span><select name="method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form>
    <?php modal_end(); ?>
    <?php
});
