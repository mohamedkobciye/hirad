<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/loan_form.php';

$id = get_int('id');
$loan = q_row(
    'SELECT l.*, u.name AS user, c.name AS customer_name, c.id_number, lp.name AS account, lp.ptype, lb.name AS branch, lc.name AS category
     FROM loans l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN customers c ON c.id = l.customer_id
     LEFT JOIN loan_parties lp ON lp.id = l.party_id LEFT JOIN loan_branches lb ON lb.id = l.branch_id LEFT JOIN loan_categories lc ON lc.id = l.category_id
     WHERE l.id = ?',
    [$id]
);
if (!$loan) {
    set_flash('error', 'Loan not found.');
    redirect('index.php?page=loans');
}
$payments = q_all('SELECT lp.*, u.name AS user FROM loan_payments lp LEFT JOIN users u ON u.id = lp.user_id WHERE lp.loan_id = ? ORDER BY lp.paid_at, lp.id', [$id]);

$items = loan_items_of($id);

// Other loans of the same account + branch, or of the same person (same customer, or same phone number)
$others = [];
if ($loan['party_id']) {
    $others = q_all(
        'SELECT * FROM loans WHERE id <> ? AND party_id = ? AND ' . ($loan['branch_id'] ? 'branch_id = ?' : 'branch_id IS NULL') . " ORDER BY (status = 'open') DESC, loan_date DESC LIMIT 15",
        array_values(array_filter([$id, (int)$loan['party_id'], $loan['branch_id'] ? (int)$loan['branch_id'] : null], fn($v) => $v !== null))
    );
} elseif ($loan['customer_id'] || $loan['party_phone']) {
    $others = q_all(
        'SELECT * FROM loans WHERE id <> :id AND ((:cid IS NOT NULL AND customer_id = :cid) OR (:phone IS NOT NULL AND party_phone = :phone))
         ORDER BY (status = \'open\') DESC, loan_date DESC LIMIT 15',
        [':id' => $id, ':cid' => $loan['customer_id'], ':phone' => $loan['party_phone']]
    );
}
$personOwes = ['given' => 0.0, 'taken' => 0.0];
foreach (array_merge([$loan], $others) as $o) {
    if ($o['status'] === 'open') {
        $personOwes[$o['direction']] += loan_balance($o);
    }
}
$customers = loan_customer_options();
$reminder = loan_reminder_link($loan);

render_layout('Loan ' . $loan['loan_no'], 'loans', function () use ($loan, $payments, $items, $others, $personOwes, $customers, $reminder) {
    $dirs = loan_directions();
    $d = $dirs[$loan['direction']];
    $bal = loan_balance($loan);
    $late = loan_days_late($loan);
    $isOpen = $loan['status'] === 'open' && $bal > 0;
    ?>
    <?php if (isset($_GET['new'])): ?>
        <div class="banner banner-success">
            <?= icon('check') ?>
            <div><strong>Loan saved.</strong> Print the statement and let the <?= h(strtolower($d['party'])) ?> sign it.</div>
            <a class="btn btn-primary" target="_blank" href="print.php?type=loan&id=<?= (int)$loan['id'] ?>&auto=1"><?= icon('printer') ?> Print statement</a>
            <a class="btn btn-light" href="index.php?page=loans&add=1"><?= icon('plus') ?> Another loan</a>
        </div>
    <?php endif; ?>

    <div class="page-actions">
        <a href="index.php?page=loans" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> All loans</a>
        <div class="spacer"></div>
        <?php if ($reminder): ?>
            <a class="btn btn-light" target="_blank" rel="noopener" href="<?= h($reminder) ?>"><?= icon('phone') ?> WhatsApp reminder</a>
        <?php endif; ?>
        <?php if ($isOpen): ?>
            <button class="btn btn-primary" data-modal-open="loan-pay"><?= icon('money') ?> <?= h($d['pay']) ?></button>
        <?php endif; ?>
        <button class="btn btn-light" data-modal-open="loan-edit"><?= icon('edit') ?> Edit</button>
        <a class="btn btn-light" target="_blank" href="print.php?type=loan&id=<?= (int)$loan['id'] ?>"><?= icon('printer') ?> Print</a>
        <?php if (has_role('admin')): ?>
            <?php if ($isOpen): ?>
                <button class="btn btn-light" data-modal-open="loan-writeoff"><?= icon('x') ?> Write off</button>
            <?php elseif ($loan['status'] === 'written_off'): ?>
                <form method="post" action="actions/loan.php" data-confirm="Reopen <?= h($loan['loan_no']) ?> so the balance can be collected again?">
                    <?= csrf_field() ?><input type="hidden" name="op" value="reopen"><input type="hidden" name="id" value="<?= (int)$loan['id'] ?>">
                    <button class="btn btn-light"><?= icon('refresh') ?> Reopen</button>
                </form>
            <?php endif; ?>
            <form method="post" action="actions/loan.php" data-confirm="Delete <?= h($loan['loan_no']) ?> and all its payments? Use this only for a loan entered by mistake.">
                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$loan['id'] ?>">
                <button class="btn btn-danger-ghost" title="Delete loan"><?= icon('trash') ?></button>
            </form>
        <?php endif; ?>
    </div>

    <div class="profile-card card loan-head <?= h($loan['direction']) ?>">
        <span class="avatar xl"><?= h(initials($loan['party_name'])) ?></span>
        <div class="grow">
            <div class="muted small"><?= h($loan['loan_no']) ?> · <?= h($d['party']) ?></div>
            <h2><?= h($loan['party_name']) ?> <?= loan_direction_badge($loan['direction']) ?> <?= loan_status_badge($loan) ?></h2>
            <?php if ($loan['party_id']): ?>
                <div class="loan-acct">
                    <?= loan_party_type_badge((string)$loan['ptype']) ?>
                    <a class="link strong" href="index.php?page=loan_register&party=<?= (int)$loan['party_id'] ?><?= $loan['branch_id'] ? '&branch=' . (int)$loan['branch_id'] : '' ?>&status=all"><?= icon('store') ?> <?= h($loan['account']) ?><?= $loan['branch'] ? ' — ' . h($loan['branch']) . ' branch' : '' ?> · register</a>
                    <?php if ($loan['category']): ?><span class="badge badge-slate"><?= h($loan['category']) ?></span><?php endif; ?>
                </div>
            <?php elseif ($loan['category']): ?>
                <div class="loan-acct"><span class="badge badge-slate"><?= h($loan['category']) ?></span></div>
            <?php endif; ?>
            <div class="muted">
                <?= $loan['party_phone'] ? '<a class="link" href="tel:' . h($loan['party_phone']) . '">' . h($loan['party_phone']) . '</a>' : 'No phone' ?>
                <?php if ($loan['customer_id']): ?> · <a class="link" href="index.php?page=customer_view&id=<?= (int)$loan['customer_id'] ?>"><?= icon('user') ?> Customer page</a><?php endif; ?>
                <?php if ($loan['id_number']): ?> · ID <?= h(mask_id($loan['id_number'])) ?><?php endif; ?>
            </div>
            <?php if ($loan['description']): ?><p class="loan-desc"><?= h($loan['description']) ?></p><?php endif; ?>
        </div>
        <div class="mini-stats">
            <div><span>Amount</span><strong><?= money($loan['amount']) ?></strong></div>
            <div><span><?= h($d['paid_word']) ?></span><strong class="text-green"><?= money($loan['paid']) ?></strong></div>
            <div><span><?= $loan['status'] === 'written_off' ? 'Written off' : h($d['balance_word']) ?></span><strong class="<?= $isOpen && $loan['direction'] === 'given' ? 'text-red' : '' ?>"><?= money($bal) ?></strong></div>
        </div>
    </div>

    <?php if ($late > 0): ?>
        <div class="banner banner-warn slim"><?= icon('alert') ?> <div>This loan was due on <strong><?= h(fmt_date($loan['due_date'])) ?></strong> — <strong><?= $late ?> day<?= $late === 1 ? '' : 's' ?> late</strong>.</div></div>
    <?php endif; ?>

    <?php $pct = (float)$loan['amount'] > 0 ? min(100, (int)round((float)$loan['paid'] / (float)$loan['amount'] * 100)) : 0; ?>
    <div class="loan-progress" title="<?= $pct ?>% paid"><span style="width: <?= $pct ?>%"></span><em><?= $pct ?>% paid</em></div>

    <div class="grid grid-3-1">
        <div class="stack">
        <?php if ($items): ?>
            <?php
            $byCat = [];
            foreach ($items as $it) {
                $byCat[$it['category'] ?? 'Other'][] = $it;
            }
            $qtyAll = array_sum(array_map(fn($i) => (float)$i['qty'], $items));
            ?>
            <div class="card">
                <div class="card-head"><h3><?= icon('layers') ?> Items</h3><span class="muted small"><?= count($items) ?> line(s)</span></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>#</th><th>Item</th><th>User / debtor</th><th>Details / pages</th><th class="num">Qty</th><th class="num">Unit price</th><th class="num">Total</th></tr></thead>
                        <?php foreach ($byCat as $cat => $lines): ?>
                            <tbody>
                            <tr class="li-cat-row"><td colspan="7"><?= h($cat) ?></td></tr>
                            <?php foreach ($lines as $n => $it): ?>
                                <tr>
                                    <td class="muted"><?= $n + 1 ?></td>
                                    <td class="strong"><?= h($it['item']) ?></td>
                                    <td><?= h($it['debtor'] ?? '') ?: '<span class="muted">—</span>' ?></td>
                                    <td class="muted"><?= h($it['details'] ?? '') ?></td>
                                    <td class="num"><?= h(rtrim(rtrim(number_format((float)$it['qty'], 2), '0'), '.')) ?></td>
                                    <td class="num"><?= money_cost($it['unit_price']) ?></td>
                                    <td class="num strong"><?= money($it['total']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        <?php endforeach; ?>
                        <tfoot><tr class="grand"><td colspan="4" class="num">Total</td><td class="num"><?= h(rtrim(rtrim(number_format($qtyAll, 2), '0'), '.')) ?></td><td></td><td class="num"><?= money(array_sum(array_column($items, 'total'))) ?></td></tr></tfoot>
                    </table>
                </div>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="card-head"><h3><?= icon('money') ?> Payments</h3><span class="muted small"><?= count($payments) ?> payment(s)</span></div>
            <?php if (!$payments): ?>
                <?php empty_state('money', 'No payments yet', $isOpen ? 'Record each repayment here. The balance updates by itself.' : ''); ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Method</th><th>Note</th><th>By</th><th class="num">Amount</th><?php if (has_role('admin')): ?><th></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php $running = (float)$loan['amount']; ?>
                        <?php foreach ($payments as $pm): ?>
                            <?php $running -= (float)$pm['amount']; ?>
                            <tr>
                                <td><?= h(fmt_datetime($pm['paid_at'])) ?></td>
                                <td><?= h($pm['method']) ?></td>
                                <td class="muted"><?= h($pm['note'] ?? '') ?></td>
                                <td class="muted"><?= h($pm['user'] ?? '—') ?></td>
                                <td class="num strong text-green"><?= money($pm['amount']) ?><div class="muted small">left <?= money(max(0, $running)) ?></div></td>
                                <?php if (has_role('admin')): ?>
                                    <td class="actions">
                                        <form method="post" action="actions/loan.php" data-confirm="Remove this payment of <?= h(money($pm['amount'])) ?>? The balance goes back up.">
                                            <?= csrf_field() ?><input type="hidden" name="op" value="delete_payment"><input type="hidden" name="payment_id" value="<?= (int)$pm['id'] ?>">
                                            <button class="icon-btn danger" title="Remove payment"><?= icon('trash') ?></button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr><td colspan="4" class="num">Amount</td><td class="num"><?= money($loan['amount']) ?></td><?php if (has_role('admin')): ?><td></td><?php endif; ?></tr>
                            <tr><td colspan="4" class="num"><?= h($d['paid_word']) ?></td><td class="num text-green"><?= money($loan['paid']) ?></td><?php if (has_role('admin')): ?><td></td><?php endif; ?></tr>
                            <tr class="grand"><td colspan="4" class="num"><?= $loan['status'] === 'written_off' ? 'Written off' : 'Balance' ?></td><td class="num"><?= money($bal) ?></td><?php if (has_role('admin')): ?><td></td><?php endif; ?></tr>
                        </tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        </div>

        <div class="stack">
            <div class="card">
                <div class="card-head"><h3>Details</h3></div>
                <dl class="dl">
                    <dt>Loan no.</dt><dd class="mono"><?= h($loan['loan_no']) ?></dd>
                    <dt>Type</dt><dd><?= h($d['long']) ?></dd>
                    <?php if ($loan['category']): ?><dt>Category</dt><dd><?= h($loan['category']) ?></dd><?php endif; ?>
                    <dt>What</dt><dd><?= $loan['kind'] === 'goods' ? 'Goods / service on credit' : 'Money · ' . h($loan['method'] ?? '') ?></dd>
                    <dt>Loan date</dt><dd><?= h(fmt_date($loan['loan_date'])) ?></dd>
                    <dt>Due date</dt><dd class="<?= $late > 0 ? 'text-red' : '' ?>"><?= h(fmt_date($loan['due_date'])) ?></dd>
                    <?php if ($loan['closed_at']): ?><dt><?= $loan['status'] === 'paid' ? 'Paid off' : 'Closed' ?></dt><dd><?= h(fmt_date($loan['closed_at'])) ?></dd><?php endif; ?>
                    <dt>Recorded by</dt><dd><?= h($loan['user'] ?? '—') ?><div class="muted small"><?= h(fmt_datetime($loan['created_at'])) ?></div></dd>
                </dl>
                <?php if ($loan['notes']): ?><div class="card-body loan-notes"><strong class="small">Notes</strong><p><?= nl2br(h($loan['notes'])) ?></p></div><?php endif; ?>
            </div>

            <div class="card">
                <div class="card-head"><h3><?= icon($loan['party_id'] ? 'store' : 'user') ?> <?= $loan['party_id'] ? 'This ' . ($loan['branch'] ? 'branch' : 'account') : 'This person' ?></h3></div>
                <div class="card-body sum-lines">
                    <div><span>Owes us (all loans)</span><span class="<?= $personOwes['given'] > 0 ? 'text-red strong' : '' ?>"><?= money($personOwes['given']) ?></span></div>
                    <div><span>We owe them</span><span class="strong"><?= money($personOwes['taken']) ?></span></div>
                </div>
                <?php if ($others): ?>
                    <ul class="list compact">
                        <?php foreach ($others as $o): ?>
                            <li><a class="list-row" href="index.php?page=loan_view&id=<?= (int)$o['id'] ?>">
                                <span class="list-main"><strong><?= h($o['loan_no']) ?> <?= loan_direction_badge($o['direction']) ?></strong><small><?= h(fmt_date($o['loan_date'])) ?> · <?= money($o['amount']) ?><?= $o['description'] ? ' · ' . h($o['description']) : '' ?></small></span>
                                <span class="list-side"><?= loan_status_badge($o) ?><small><?= money(loan_balance($o)) ?></small></span>
                            </a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="card-body muted small" style="padding-top:0">No other loans for this <?= $loan['party_id'] ? ($loan['branch'] ? 'branch' : 'account') : 'person' ?>.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($isOpen): ?><?php loan_pay_modal($loan); ?><?php endif; ?>

    <?php modal_start('loan-edit', 'Edit ' . $loan['loan_no'], 'modal-xl'); ?>
    <form method="post" action="actions/loan.php" class="modal-body" data-loan-form autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="op" value="update"><input type="hidden" name="id" value="<?= (int)$loan['id'] ?>">
        <?php loan_form_fields($loan, $customers, true, $items); ?>
        <?php if ((float)$loan['paid'] > 0): ?><p class="hint"><?= icon('info') ?> <?= money($loan['paid']) ?> is already paid, so the amount cannot go below that.</p><?php endif; ?>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save changes</button></div>
    </form>
    <?php modal_end(); ?>

    <?php if (has_role('admin') && $isOpen): ?>
        <?php modal_start('loan-writeoff', 'Write off ' . $loan['loan_no'], 'modal-sm'); ?>
        <form method="post" action="actions/loan.php" class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="op" value="write_off"><input type="hidden" name="id" value="<?= (int)$loan['id'] ?>">
            <p>The balance of <strong><?= money($bal) ?></strong> will be closed and no longer counted as <?= $loan['direction'] === 'given' ? 'money owed to the shop' : 'money the shop owes' ?>. Payments already made are kept.</p>
            <label class="field"><span>Reason</span><input name="reason" maxlength="255" placeholder="e.g. Customer left the country · forgiven"></label>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-danger">Write off</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endif; ?>
    <?php loan_form_script(); ?>
    <?php
});
