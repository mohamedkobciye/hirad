<?php
declare(strict_types=1);

$term = get_string('q');
$params = [];
$where = '1=1';
if ($term !== '') {
    $where = '(s.name LIKE :t OR s.phone LIKE :t OR s.email LIKE :t)';
    $params[':t'] = '%' . $term . '%';
}
$rows = q_all(
    "SELECT s.*,
            (SELECT COUNT(*) FROM products p WHERE p.supplier_id = s.id AND p.active = 1) AS products,
            (SELECT COALESCE(SUM(total),0) FROM purchases pu WHERE pu.supplier_id = s.id) AS bought,
            (SELECT COALESCE(SUM(total - paid),0) FROM purchases pu WHERE pu.supplier_id = s.id) AS owed
     FROM suppliers s WHERE $where ORDER BY s.name",
    $params
);

render_layout('Suppliers', 'suppliers', function () use ($rows, $term) {
    ?>
    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="suppliers">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Search suppliers"></div>
        </form>
        <div class="spacer"></div>
        <button class="btn btn-primary" data-modal-open="sup-add"><?= icon('plus') ?> Add supplier</button>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <?php empty_state('truck', 'No suppliers yet', 'Add the companies and wholesalers you buy stock from.', '<button class="btn btn-primary btn-sm" data-modal-open="sup-add">' . icon('plus') . ' Add supplier</button>'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Supplier</th><th>Contact</th><th>Address</th><th class="num">Products</th><th class="num">Total bought</th><th class="num">We owe</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $s): ?>
                        <tr>
                            <td><strong><?= h($s['name']) ?></strong><?php if ($s['notes']): ?><div class="muted small"><?= h($s['notes']) ?></div><?php endif; ?></td>
                            <td><?= $s['phone'] ? '<a class="link" href="tel:' . h($s['phone']) . '">' . h($s['phone']) . '</a>' : '—' ?><div class="muted small"><?= h($s['email'] ?? '') ?></div></td>
                            <td class="muted"><?= h($s['address'] ?? '—') ?></td>
                            <td class="num"><?= (int)$s['products'] ?></td>
                            <td class="num"><?= money($s['bought']) ?></td>
                            <td class="num <?= (float)$s['owed'] > 0 ? 'text-red strong' : 'muted' ?>"><?= money($s['owed']) ?></td>
                            <td class="actions">
                                <button class="icon-btn" data-modal-open="sup-edit" data-fill='<?= h(json_encode(['id' => $s['id'], 'name' => $s['name'], 'phone' => $s['phone'], 'email' => $s['email'], 'address' => $s['address'], 'notes' => $s['notes']])) ?>'><?= icon('edit') ?></button>
                                <?php if (has_role('admin')): ?>
                                    <form method="post" action="actions/supplier.php" data-confirm="Delete supplier “<?= h($s['name']) ?>”? Past purchases are kept.">
                                        <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <button class="icon-btn danger"><?= icon('trash') ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php foreach (['add' => 'Add supplier', 'edit' => 'Edit supplier'] as $mode => $title): ?>
        <?php modal_start('sup-' . $mode, $title); ?>
        <form method="post" action="actions/supplier.php" class="modal-body">
            <?= csrf_field() ?><input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>"><input type="hidden" name="id">
            <div class="form-grid cols-2">
                <label class="field span-2"><span>Name *</span><input name="name" required maxlength="150"></label>
                <label class="field"><span>Phone</span><input name="phone" maxlength="50"></label>
                <label class="field"><span>Email</span><input type="email" name="email" maxlength="150"></label>
                <label class="field span-2"><span>Address</span><input name="address" maxlength="255"></label>
                <label class="field span-2"><span>Notes</span><input name="notes" maxlength="255" placeholder="What they supply, payment terms…"></label>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php
});
