<?php
declare(strict_types=1);

$id = get_int('id');
$c = q_row('SELECT * FROM customers WHERE id = ?', [$id]);
if (!$c) {
    set_flash('error', 'Customer not found.');
    redirect('index.php?page=customers');
}
$sales = q_all('SELECT id, invoice_no, total, paid, due_date, sold_at FROM sales WHERE customer_id = ? ORDER BY id DESC LIMIT 50', [$id]);
$totals = q_row('SELECT COUNT(*) n, COALESCE(SUM(total),0) spent, COALESCE(SUM(GREATEST(total - paid, 0)),0) owes, MAX(sold_at) last_visit FROM sales WHERE customer_id = ?', [$id]);
// What this customer usually buys
$favDepts = q_all(
    "SELECT COALESCE(cat.kind, 'other') kind, SUM(si.qty) qty, SUM(si.qty * si.unit_price) revenue
     FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id LEFT JOIN categories cat ON cat.id = pr.category_id
     WHERE s.customer_id = ? GROUP BY COALESCE(cat.kind, 'other') ORDER BY revenue DESC", [$id]
);
$favProducts = q_all(
    'SELECT pr.name, pr.unit, SUM(si.qty) qty FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products pr ON pr.id = si.product_id
     WHERE s.customer_id = ? GROUP BY pr.id, pr.name, pr.unit ORDER BY qty DESC LIMIT 6', [$id]
);
$bought = q_all('SELECT id, ref_no, total, purchased_at FROM purchases WHERE customer_id = ? ORDER BY id DESC LIMIT 50', [$id]);
$loans = q_all("SELECT * FROM loans WHERE customer_id = ? ORDER BY (status = 'open') DESC, loan_date DESC LIMIT 50", [$id]);
$loanOwes = 0.0;
foreach ($loans as $l) {
    if ($l['status'] === 'open' && $l['direction'] === 'given') {
        $loanOwes += loan_balance($l);
    }
}
$spent = (float)$totals['spent'];
$owes = (float)$totals['owes'];

render_layout($c['name'], 'customers', function () use ($c, $sales, $totals, $favDepts, $favProducts, $bought, $spent, $owes, $loans, $loanOwes) {
    ?>
    <div class="page-actions">
        <a href="index.php?page=customers" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> Customers</a>
        <div class="spacer"></div>
        <a class="btn btn-primary" href="index.php?page=pos&customer_id=<?= (int)$c['id'] ?>"><?= icon('cart') ?> New sale</a>
        <?php if ((int)$c['id'] !== 1): ?><a class="btn btn-light" href="index.php?page=loans&add=1&customer_id=<?= (int)$c['id'] ?>"><?= icon('money') ?> New loan</a><?php endif; ?>
        <button class="btn btn-light" data-modal-open="cust-edit"><?= icon('edit') ?> Edit</button>
        <?php if (has_role('admin') && (int)$c['id'] !== 1): ?>
            <form method="post" action="actions/customer.php" data-confirm="Delete this customer? Their sales are kept without a name.">
                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button class="btn btn-danger-ghost"><?= icon('trash') ?></button>
            </form>
        <?php endif; ?>
    </div>

    <div class="profile-card card">
        <span class="avatar xl"><?= h(initials($c['name'])) ?></span>
        <div class="grow">
            <h2><?= h($c['name']) ?></h2>
            <div class="muted">
                <?= $c['phone'] ? '<a class="link" href="tel:' . h($c['phone']) . '">' . h($c['phone']) . '</a>' : 'No phone' ?>
                <?= $c['email'] ? ' · ' . h($c['email']) : '' ?>
                <?= $c['id_number'] ? ' · ID ' . h(mask_id($c['id_number'])) : '' ?>
                <?= $c['address'] ? ' · ' . h($c['address']) : '' ?>
            </div>
            <?php if ($c['notes']): ?><p class="small"><?= h($c['notes']) ?></p><?php endif; ?>
        </div>
        <div class="mini-stats">
            <div><span>Total business</span><strong><?= money($spent) ?></strong></div>
            <div><span>Owes on sales</span><strong class="<?= $owes > 0 ? 'text-red' : '' ?>"><?= money($owes) ?></strong></div>
            <?php if ($loans): ?><div><span>Loan balance</span><strong class="<?= $loanOwes > 0 ? 'text-red' : '' ?>"><?= money($loanOwes) ?></strong></div><?php endif; ?>
            <div><span>Invoices</span><strong><?= (int)$totals['n'] ?></strong><?php if ($totals['last_visit']): ?><small class="muted">last <?= h(time_ago($totals['last_visit'])) ?></small><?php endif; ?></div>
        </div>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h3><?= icon('layers') ?> What they buy</h3></div>
            <?php if (!$favDepts): ?><p class="card-body muted">Nothing bought yet.</p><?php else: ?>
                <div class="card-body sum-lines">
                    <?php foreach ($favDepts as $d): ?>
                        <div><span><?= department_badge($d['kind']) ?> <span class="muted small"><?= (int)$d['qty'] ?> item(s)</span></span><span><?= money($d['revenue']) ?></span></div>
                    <?php endforeach; ?>
                </div>
                <ul class="list compact">
                    <?php foreach ($favProducts as $f): ?>
                        <li><div class="list-row"><span class="list-main"><strong><?= h($f['name']) ?></strong></span><span class="list-side"><small><?= (int)$f['qty'] ?> <?= h(unit_label($f['unit'], (int)$f['qty'])) ?></small></span></div></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3>Purchases from us</h3></div>
            <?php if (!$sales): ?><p class="card-body muted">No sales.</p><?php else: ?>
                <ul class="list">
                    <?php foreach ($sales as $s): ?>
                        <li><a class="list-row" href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>">
                            <span class="list-icon tone-brand"><?= icon('receipt') ?></span>
                            <span class="list-main"><strong><?= h($s['invoice_no']) ?></strong><small><?= h(fmt_datetime($s['sold_at'])) ?><?php if ((float)$s['paid'] < (float)$s['total'] && $s['due_date']): ?> · <span class="<?= $s['due_date'] < date('Y-m-d') ? 'text-red' : '' ?>">pay by <?= h(fmt_date($s['due_date'])) ?></span><?php endif; ?></small></span>
                            <span class="list-side"><strong><?= money($s['total']) ?></strong><?= payment_badge((float)$s['total'], (float)$s['paid']) ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($loans): ?>
        <div class="card">
            <div class="card-head"><h3><?= icon('money') ?> Loans (deyn)</h3><a class="link small" href="index.php?page=loans&add=1&customer_id=<?= (int)$c['id'] ?>"><?= icon('plus') ?> New loan</a></div>
            <ul class="list">
                <?php foreach ($loans as $l): ?>
                    <li><a class="list-row" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>">
                        <span class="list-icon <?= $l['direction'] === 'given' ? 'tone-brand' : 'tone-violet' ?>"><?= icon('money') ?></span>
                        <span class="list-main"><strong><?= h($l['loan_no']) ?> <?= loan_direction_badge($l['direction']) ?></strong><small><?= h(fmt_date($l['loan_date'])) ?> · <?= money($l['amount']) ?><?= $l['description'] ? ' · ' . h($l['description']) : '' ?><?= $l['due_date'] ? ' · due ' . h(fmt_date($l['due_date'])) : '' ?></small></span>
                        <span class="list-side"><?= loan_status_badge($l) ?><small><?= $l['status'] === 'open' ? 'balance ' . money(loan_balance($l)) : '' ?></small></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($bought): ?>
        <div class="card">
            <div class="card-head"><h3>Items we bought from this person</h3></div>
            <ul class="list">
                <?php foreach ($bought as $b): ?>
                    <li><a class="list-row" href="<?= has_role('admin') ? 'index.php?page=purchase_view&id=' . (int)$b['id'] : '#' ?>">
                        <span class="list-icon tone-violet"><?= icon('handshake') ?></span>
                        <span class="list-main"><strong><?= h($b['ref_no']) ?></strong><small><?= h(fmt_date($b['purchased_at'])) ?></small></span>
                        <span class="list-side"><strong><?= money($b['total']) ?></strong></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php modal_start('cust-edit', 'Edit customer'); ?>
    <form method="post" action="actions/customer.php" class="modal-body">
        <?= csrf_field() ?><?= back_field() ?><input type="hidden" name="op" value="update"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <div class="form-grid cols-2">
            <label class="field"><span>Full name *</span><input name="name" required value="<?= h($c['name']) ?>"></label>
            <label class="field"><span>Phone</span><input name="phone" value="<?= h($c['phone']) ?>"></label>
            <label class="field"><span>Email</span><input type="email" name="email" value="<?= h($c['email']) ?>"></label>
            <label class="field"><span>ID / passport no.</span><input name="id_number" value="<?= h(mask_id($c['id_number'])) ?>"<?= has_role('admin') ? '' : ' placeholder="Only admin can see the full number"' ?>></label>
            <label class="field span-2"><span>Address</span><input name="address" value="<?= h($c['address']) ?>"></label>
            <label class="field span-2"><span>Notes</span><input name="notes" value="<?= h($c['notes']) ?>"></label>
        </div>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form>
    <?php modal_end(); ?>
    <?php
});
