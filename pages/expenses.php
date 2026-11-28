<?php
declare(strict_types=1);

$from = valid_date(get_string('from')) ?: date('Y-m-01');
$to = valid_date(get_string('to')) ?: date('Y-m-d');
$cat = get_string('cat');

$params = [':from' => $from, ':to' => $to];
$where = 'e.spent_at BETWEEN :from AND :to';
if ($cat !== '') {
    $where .= ' AND e.category = :cat';
    $params[':cat'] = $cat;
}
$rows = q_all("SELECT e.*, u.name AS user FROM expenses e LEFT JOIN users u ON u.id = e.user_id WHERE $where ORDER BY e.spent_at DESC, e.id DESC LIMIT 500", $params);
$byCat = q_all("SELECT category, SUM(amount) t FROM expenses e WHERE $where GROUP BY category ORDER BY t DESC", $params);
$total = array_sum(array_column($rows, 'amount'));

render_layout('Expenses', 'expenses', function () use ($rows, $byCat, $total, $from, $to, $cat) {
    ?>
    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="expenses">
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
            <select name="cat"><option value="">All categories</option><?php foreach (expense_categories() as $c): ?><option <?= $cat === $c ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select>
            <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
        </form>
        <div class="spacer"></div>
        <button class="btn btn-primary" data-modal-open="exp-add"><?= icon('plus') ?> Add expense</button>
    </div>

    <div class="grid grid-3-1">
        <div class="card">
            <?php if (!$rows): ?>
                <?php empty_state('wallet', 'No expenses in this period', 'Record rent, electricity, salaries and other shop costs to see your real profit.'); ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Method</th><th class="num">Amount</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $e): ?>
                            <tr>
                                <td><?= h(fmt_date($e['spent_at'])) ?></td>
                                <td><?= badge($e['category'], 'slate') ?></td>
                                <td><?= h($e['description'] ?? '') ?><div class="muted small"><?= h($e['user'] ?? '') ?></div></td>
                                <td class="muted"><?= h($e['method']) ?></td>
                                <td class="num strong"><?= money($e['amount']) ?></td>
                                <td class="actions">
                                    <button class="icon-btn" data-modal-open="exp-edit" data-fill='<?= h(json_encode(['id' => $e['id'], 'category' => $e['category'], 'description' => $e['description'], 'amount' => $e['amount'], 'method' => $e['method'], 'spent_at' => $e['spent_at']])) ?>'><?= icon('edit') ?></button>
                                    <?php if (has_role('admin')): ?>
                                        <form method="post" action="actions/expense.php" data-confirm="Delete this expense?">
                                            <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                                            <button class="icon-btn danger"><?= icon('trash') ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr class="grand"><td colspan="4" class="num">Total</td><td class="num"><?= money($total) ?></td><td></td></tr></tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="card">
            <div class="card-head"><h3>By category</h3></div>
            <div class="card-body bars">
                <?php if (!$byCat): ?><p class="muted">Nothing yet.</p><?php endif; ?>
                <?php $max = $byCat ? max(array_map(fn($b) => (float)$b['t'], $byCat)) : 1; ?>
                <?php foreach ($byCat as $b): ?>
                    <div class="bar-row">
                        <div class="bar-label"><span><?= h($b['category']) ?></span><strong><?= money($b['t']) ?></strong></div>
                        <div class="bar"><span style="width: <?= max(4, (int)round($b['t'] / max(1, $max) * 100)) ?>%"></span></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php foreach (['add' => 'Add expense', 'edit' => 'Edit expense'] as $mode => $title): ?>
        <?php modal_start('exp-' . $mode, $title, 'modal-sm'); ?>
        <form method="post" action="actions/expense.php" class="modal-body">
            <?= csrf_field() ?><?= back_field() ?><input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>"><input type="hidden" name="id">
            <label class="field"><span>Category</span><select name="category"><?php foreach (expense_categories() as $c): ?><option><?= h($c) ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Description</span><input name="description" maxlength="255" placeholder="e.g. September rent"></label>
            <div class="form-grid cols-2">
                <label class="field"><span>Amount</span><input type="number" step="0.01" min="0.01" name="amount" required></label>
                <label class="field"><span>Date</span><input type="date" name="spent_at" value="<?= h(date('Y-m-d')) ?>" required></label>
            </div>
            <label class="field"><span>Paid with</span><select name="method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php
});
