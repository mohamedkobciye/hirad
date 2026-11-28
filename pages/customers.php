<?php
declare(strict_types=1);

$term = get_string('q');
$page = max(1, get_int('p', 1));
$per = 30;
$params = [];
$where = '1=1';
if ($term !== '') {
    $where = '(c.name LIKE :t OR c.phone LIKE :t OR c.email LIKE :t' . (has_role('admin') ? ' OR c.id_number LIKE :t' : '') . ')';
    $params[':t'] = '%' . $term . '%';
}
$total = (int)q_val("SELECT COUNT(*) FROM customers c WHERE $where", $params);
$rows = q_all(
    "SELECT c.*,
        (SELECT COALESCE(SUM(total),0) FROM sales s WHERE s.customer_id = c.id) AS spent,
        (SELECT COUNT(*) FROM sales s WHERE s.customer_id = c.id) AS invoices,
        (SELECT MAX(sold_at) FROM sales s WHERE s.customer_id = c.id) AS last_visit,
        (SELECT COALESCE(SUM(total - paid),0) FROM sales s WHERE s.customer_id = c.id AND s.paid < s.total) AS owes,
        (SELECT COALESCE(SUM(amount - paid),0) FROM loans l WHERE l.customer_id = c.id AND l.direction = 'given' AND l.status = 'open') AS loan_owes
     FROM customers c WHERE $where ORDER BY c.id = 1, c.name LIMIT $per OFFSET " . (($page - 1) * $per),
    $params
);

render_layout('Customers', 'customers', function () use ($rows, $term, $total, $page, $per) {
    ?>
    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="customers">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Name, phone, email, ID number"></div>
        </form>
        <div class="spacer"></div>
        <button class="btn btn-primary" data-modal-open="cust-add"><?= icon('plus') ?> Add customer</button>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <?php empty_state('users', 'No customers found', 'Customers are also added automatically when you make a sale or buy a used device from someone.'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Customer</th><th>Phone</th><th class="num">Invoices</th><th class="num">Bought from us</th><th class="num">Owes on sales</th><th class="num">Loan balance</th><th>Last visit</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $c): ?>
                        <tr>
                            <td>
                                <a class="person" href="index.php?page=customer_view&id=<?= (int)$c['id'] ?>">
                                    <span class="avatar"><?= h(initials($c['name'])) ?></span>
                                    <span><strong><?= h($c['name']) ?></strong><?php if ($c['id_number']): ?><small class="muted">ID <?= h(mask_id($c['id_number'])) ?></small><?php endif; ?></span>
                                </a>
                            </td>
                            <td><?= $c['phone'] ? '<a class="link" href="tel:' . h($c['phone']) . '">' . h($c['phone']) . '</a>' : '—' ?></td>
                            <td class="num"><?= (int)$c['invoices'] ?></td>
                            <td class="num"><?= money($c['spent']) ?></td>
                            <td class="num <?= (float)$c['owes'] > 0 ? 'text-red strong' : 'muted' ?>"><?= money($c['owes']) ?></td>
                            <td class="num <?= (float)$c['loan_owes'] > 0 ? 'text-red strong' : 'muted' ?>"><?= money($c['loan_owes']) ?></td>
                            <td class="muted"><?= $c['last_visit'] ? h(fmt_date($c['last_visit'])) : '—' ?></td>
                            <td class="actions">
                                <a class="icon-btn" href="index.php?page=customer_view&id=<?= (int)$c['id'] ?>" title="Open"><?= icon('eye') ?></a>
                                <button class="icon-btn" data-modal-open="cust-edit" data-fill='<?= h(json_encode(['id' => $c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'email' => $c['email'], 'address' => $c['address'], 'id_number' => mask_id($c['id_number']), 'notes' => $c['notes']])) ?>'><?= icon('edit') ?></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php pager($total, $per, $page, ['page' => 'customers', 'q' => $term]); ?>
        <?php endif; ?>
    </div>

    <?php foreach (['add' => 'Add customer', 'edit' => 'Edit customer'] as $mode => $title): ?>
        <?php modal_start('cust-' . $mode, $title); ?>
        <form method="post" action="actions/customer.php" class="modal-body">
            <?= csrf_field() ?><?= back_field() ?><input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>"><input type="hidden" name="id">
            <div class="form-grid cols-2">
                <label class="field"><span>Full name *</span><input name="name" required maxlength="150"></label>
                <label class="field"><span>Phone</span><input name="phone" maxlength="50"></label>
                <label class="field"><span>Email</span><input type="email" name="email" maxlength="150"></label>
                <label class="field"><span>ID / passport no.</span><input name="id_number" maxlength="80"></label>
                <label class="field span-2"><span>Address</span><input name="address" maxlength="255"></label>
                <label class="field span-2"><span>Notes</span><input name="notes" maxlength="255"></label>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php if (isset($_GET['add'])): ?><script>document.addEventListener('DOMContentLoaded', () => openModal('cust-add'));</script><?php endif; ?>
    <?php
});
