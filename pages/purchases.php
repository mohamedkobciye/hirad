<?php
declare(strict_types=1);

$from = valid_date(get_string('from')) ?: date('Y-m-01', strtotime('-2 months'));
$to = valid_date(get_string('to')) ?: date('Y-m-d');
$term = get_string('q');
$src = get_string('source');

$where = ['pu.purchased_at BETWEEN :from AND :to'];
$params = [':from' => $from, ':to' => $to];
if (in_array($src, ['supplier', 'customer'], true)) {
    $where[] = 'pu.source = :src';
    $params[':src'] = $src;
}
if ($term !== '') {
    $where[] = '(pu.ref_no LIKE :t OR s.name LIKE :t OR c.name LIKE :t OR c.phone LIKE :t OR EXISTS (SELECT 1 FROM purchase_items pi WHERE pi.purchase_id = pu.id AND pi.imei LIKE :t))';
    $params[':t'] = '%' . $term . '%';
}
$w = implode(' AND ', $where);

$rows = q_all(
    "SELECT pu.*, s.name AS supplier, c.name AS seller, c.phone AS seller_phone,
            (SELECT GROUP_CONCAT(p.name SEPARATOR ', ') FROM purchase_items pi JOIN products p ON p.id = pi.product_id WHERE pi.purchase_id = pu.id) AS items
     FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id LEFT JOIN customers c ON c.id = pu.customer_id
     WHERE $w ORDER BY pu.id DESC LIMIT 300",
    $params
);
$sum = ['n' => count($rows), 'total' => array_sum(array_column($rows, 'total')), 'paid' => array_sum(array_column($rows, 'paid'))];

render_layout('Purchase History', 'purchases', function () use ($rows, $sum, $from, $to, $term, $src) {
    ?>
    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="purchases">
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
            <select name="source">
                <option value="">All sources</option>
                <option value="supplier" <?= $src === 'supplier' ? 'selected' : '' ?>>Suppliers</option>
                <option value="customer" <?= $src === 'customer' ? 'selected' : '' ?>>Used devices from people</option>
            </select>
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Ref, supplier, seller, IMEI"></div>
            <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
        </form>
        <div class="spacer"></div>
        <a href="index.php?page=purchase_new&source=customer" class="btn btn-light"><?= icon('handshake') ?> Buy used device</a>
        <a href="index.php?page=purchase_new" class="btn btn-primary"><?= icon('plus') ?> New purchase</a>
    </div>

    <div class="stat-strip">
        <div><span>Purchases</span><strong><?= (int)$sum['n'] ?></strong></div>
        <div><span>Total cost</span><strong><?= money($sum['total']) ?></strong></div>
        <div><span>Paid</span><strong class="text-green"><?= money($sum['paid']) ?></strong></div>
        <div><span>We still owe</span><strong class="text-red"><?= money($sum['total'] - $sum['paid']) ?></strong></div>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <?php empty_state('cash-in', 'No purchases in this period', 'Record stock you buy from suppliers or used devices you buy from people.', '<a class="btn btn-primary btn-sm" href="index.php?page=purchase_new">' . icon('plus') . ' New purchase</a>'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Ref</th><th>Date</th><th>From</th><th>Items</th><th class="num">Total</th><th>Payment</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><a class="link strong" href="index.php?page=purchase_view&id=<?= (int)$r['id'] ?>"><?= h($r['ref_no']) ?></a></td>
                            <td><?= h(fmt_date($r['purchased_at'])) ?></td>
                            <td>
                                <?php if ($r['source'] === 'customer'): ?>
                                    <?= badge('Person', 'violet') ?> <?= h($r['seller'] ?? '—') ?><div class="muted small"><?= h($r['seller_phone'] ?? '') ?></div>
                                <?php else: ?>
                                    <?= badge('Supplier', 'blue') ?> <?= h($r['supplier'] ?? '—') ?>
                                <?php endif; ?>
                            </td>
                            <td class="clip" title="<?= h($r['items']) ?>"><?= h(mb_strimwidth((string)$r['items'], 0, 60, '…')) ?></td>
                            <td class="num strong"><?= money($r['total']) ?></td>
                            <td><?= payment_badge((float)$r['total'], (float)$r['paid']) ?></td>
                            <td class="actions">
                                <a class="icon-btn" href="index.php?page=purchase_view&id=<?= (int)$r['id'] ?>" title="View"><?= icon('eye') ?></a>
                                <a class="icon-btn" href="print.php?type=purchase&id=<?= (int)$r['id'] ?>" target="_blank" title="Print"><?= icon('printer') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php
});
