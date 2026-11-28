<?php
declare(strict_types=1);

$term = get_string('q');
$isShop = has_role('admin', 'staff');
$results = ['customers' => [], 'sales' => [], 'products' => [], 'imei' => [], 'loans' => [], 'services' => []];

if ($term !== '') {
    // Exact invoice / purchase / loan number → jump straight there
    if (has_role('admin') && ($id = q_val('SELECT id FROM purchases WHERE ref_no = ?', [$term]))) {
        redirect('index.php?page=purchase_view&id=' . (int)$id);
    }
    if ($isShop && ($id = q_val('SELECT id FROM sales WHERE invoice_no = ?', [$term]))) {
        redirect('index.php?page=sale_view&id=' . (int)$id);
    }
    if ($isShop && ($id = q_val('SELECT id FROM loans WHERE loan_no = ?', [strtoupper($term)]))) {
        redirect('index.php?page=loan_view&id=' . (int)$id);
    }
    if ($isShop && services_ready() && ($svc = q_row('SELECT done_at FROM service_sales WHERE ref_no = ?', [strtoupper($term)]))) {
        $d = substr((string)$svc['done_at'], 0, 10);
        redirect('index.php?' . http_build_query(['page' => 'services', 'tab' => 'history', 'from' => $d, 'to' => $d, 'q' => strtoupper($term)]));
    }

    $t = ['t' => '%' . $term . '%'];
    if ($isShop) {
        $results['customers'] = q_all('SELECT id, name, phone, id_number FROM customers WHERE name LIKE :t OR phone LIKE :t' . (has_role('admin') ? ' OR id_number LIKE :t' : '') . ' ORDER BY name LIMIT 15', $t);
        $results['sales'] = q_all('SELECT s.id, s.invoice_no, s.total, s.sold_at, c.name AS customer FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.invoice_no LIKE :t OR c.name LIKE :t OR c.phone LIKE :t ORDER BY s.id DESC LIMIT 10', $t);
        $results['loans'] = q_all(
            "SELECT id, loan_no, direction, party_name, party_phone, description, amount, paid, status, due_date
             FROM loans WHERE loan_no LIKE :t OR party_name LIKE :t OR party_phone LIKE :t OR description LIKE :t
             ORDER BY (status = 'open') DESC, loan_date DESC LIMIT 15", $t
        );
        $results['products'] = q_all(
            "SELECT p.id, p.sku, p.name, p.quantity, p.sell_price, p.unit, COALESCE(c.kind, 'other') kind
             FROM products p LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.name LIKE :t OR p.sku LIKE :t OR p.brand LIKE :t OR p.model LIKE :t OR c.name LIKE :t ORDER BY p.active DESC, p.name LIMIT 15", $t
        );
        if (services_ready()) {
            $results['services'] = q_all(
                "SELECT t.id, t.ref_no, t.customer_name, t.customer_phone, t.total, t.done_at,
                        (SELECT GROUP_CONCAT(CONCAT(x.name, ' ×', x.qty) SEPARATOR ', ') FROM service_sale_items x WHERE x.service_sale_id = t.id) AS lines_text
                 FROM service_sales t WHERE t.ref_no LIKE :t OR t.customer_name LIKE :t OR t.customer_phone LIKE :t OR t.notes LIKE :t
                 ORDER BY t.id DESC LIMIT 15", $t
            );
        }
        // IMEI history: bought + sold
        $results['imei'] = q_all(
            "SELECT 'Bought' AS kind, pi.imei, p.name, pu.purchased_at AS dt, pu.id AS ref_id, 'purchase_view' AS pg, pu.ref_no AS ref
               FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id JOIN products p ON p.id = pi.product_id WHERE pi.imei LIKE :t
             UNION ALL
             SELECT 'Sold', si.imei, p.name, s.sold_at, s.id, 'sale_view', s.invoice_no
               FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id WHERE si.imei LIKE :t
             ORDER BY dt DESC LIMIT 20", $t
        );

    }
}
$count = array_sum(array_map('count', $results));

render_layout('Search', 'dashboard', function () use ($term, $results, $count) {
    ?>
    <form class="big-search" method="get">
        <input type="hidden" name="page" value="search">
        <?= icon('search') ?>
        <input type="search" name="q" value="<?= h($term) ?>" placeholder="Customer, phone, invoice, product, book title, IMEI / serial, loan…" autofocus>
        <button class="btn btn-primary">Search</button>
    </form>

    <?php if ($term === ''): ?>
        <?php empty_state('search', 'Search everything', 'Find customers, invoices, purchases, loans, products and books, or check the history of an IMEI / serial number.'); ?>
    <?php elseif ($count === 0): ?>
        <?php empty_state('search', 'Nothing found for “' . $term . '”', 'Check the spelling or try part of the phone number / IMEI.'); ?>
    <?php else: ?>
        <p class="muted"><?= $count ?> result(s) for “<?= h($term) ?>”</p>
        <div class="grid grid-2">
            <?php if ($results['customers']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('users') ?> Customers</h3></div><ul class="list">
                    <?php foreach ($results['customers'] as $c): ?>
                        <li><a class="list-row" href="index.php?page=customer_view&id=<?= (int)$c['id'] ?>">
                            <span class="avatar"><?= h(initials($c['name'])) ?></span>
                            <span class="list-main"><strong><?= h($c['name']) ?></strong><small><?= h($c['phone'] ?? '') ?><?= $c['id_number'] ? ' · ID ' . h(mask_id($c['id_number'])) : '' ?></small></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($results['loans']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('money') ?> Loans</h3><a class="link small" href="index.php?<?= h(http_build_query(['page' => 'loans', 'q' => $term])) ?>">All in Loans →</a></div><ul class="list">
                    <?php foreach ($results['loans'] as $l): ?>
                        <li><a class="list-row" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>">
                            <span class="list-main"><strong><?= h($l['loan_no']) ?> · <?= h($l['party_name']) ?> <?= loan_direction_badge($l['direction']) ?></strong><small><?= h($l['party_phone'] ?? '') ?><?= $l['description'] ? ' · ' . h($l['description']) : '' ?></small></span>
                            <span class="list-side"><?= loan_status_badge($l) ?><small><?= $l['status'] === 'open' ? 'balance ' . money(loan_balance($l)) : money($l['amount']) ?></small></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($results['imei']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('shield') ?> IMEI / serial history</h3></div><ul class="list">
                    <?php foreach ($results['imei'] as $i): ?>
                        <li><a class="list-row" href="<?= can_view($i['pg']) ? 'index.php?page=' . h($i['pg']) . '&id=' . (int)$i['ref_id'] : '#' ?>">
                            <span class="list-main"><strong class="mono"><?= h($i['imei']) ?></strong><small><?= h($i['name']) ?> · <?= h($i['ref']) ?> · <?= h(fmt_date($i['dt'])) ?></small></span>
                            <span class="list-side"><?= badge($i['kind'], $i['kind'] === 'Sold' ? 'green' : 'violet') ?></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($results['products']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('box') ?> Products</h3></div><ul class="list">
                    <?php foreach ($results['products'] as $p): ?>
                        <li><a class="list-row" href="<?= has_role('admin') ? 'index.php?page=products&q=' . h(urlencode($p['sku'])) : 'index.php?page=pos' ?>">
                            <span class="list-main"><strong><?= h($p['name']) ?> <?= department_badge($p['kind']) ?></strong><small><?= h($p['sku']) ?> · <?= money($p['sell_price']) ?> / <?= h(unit_label($p['unit'], 1)) ?></small></span>
                            <span class="list-side"><?= badge($p['quantity'] . ' in stock', (int)$p['quantity'] > 0 ? 'green' : 'red') ?></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($results['sales']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('receipt') ?> Sales</h3></div><ul class="list">
                    <?php foreach ($results['sales'] as $s): ?>
                        <li><a class="list-row" href="index.php?page=sale_view&id=<?= (int)$s['id'] ?>">
                            <span class="list-main"><strong><?= h($s['invoice_no']) ?></strong><small><?= h($s['customer'] ?? 'Walk-in') ?> · <?= h(fmt_date($s['sold_at'])) ?></small></span>
                            <span class="list-side"><strong><?= money($s['total']) ?></strong></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($results['services']): ?>
                <div class="card"><div class="card-head"><h3><?= icon('printer') ?> Services</h3></div><ul class="list">
                    <?php foreach ($results['services'] as $s): $d = substr((string)$s['done_at'], 0, 10); ?>
                        <li><a class="list-row" href="index.php?<?= h(http_build_query(['page' => 'services', 'tab' => 'history', 'from' => $d, 'to' => $d, 'q' => $s['ref_no']])) ?>">
                            <span class="list-main"><strong><?= h($s['ref_no']) ?></strong><small><?= h(($s['customer_name'] ?: 'Walk-in') . ($s['customer_phone'] ? ' · ' . $s['customer_phone'] : '')) ?> · <?= h(fmt_date($s['done_at'])) ?> · <?= h(mb_strimwidth((string)$s['lines_text'], 0, 60, '…')) ?></small></span>
                            <span class="list-side"><strong><?= money($s['total']) ?></strong></span></a></li>
                    <?php endforeach; ?></ul></div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
});
