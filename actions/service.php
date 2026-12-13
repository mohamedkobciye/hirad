<?php
declare(strict_types=1);

/*
 | Services: record a service ticket (photocopy, printing, typing ...), void it,
 | and manage the service price list.
 |   create        → admin + staff
 |   delete        → admin (void a ticket)
 |   price_save    → admin (add / edit a service)
 |   price_delete  → admin
 */

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

$back = '../index.php?page=services';
$priceBack = '../index.php?page=services&tab=prices';

switch ($op) {
    case 'create':
        $serviceIds = (array)($_POST['service_id'] ?? []);
        $qtys = (array)($_POST['qty'] ?? []);
        $prices = (array)($_POST['price'] ?? []);

        $lines = [];
        foreach ($serviceIds as $i => $sid) {
            $sid = (int)$sid;
            $qty = (int)($qtys[$i] ?? 0);
            if ($sid <= 0 || $qty <= 0) {
                continue;
            }
            if ($qty > 100000) {
                fail('The quantity is too large.', $back);
            }
            $lines[] = ['service_id' => $sid, 'qty' => $qty, 'price' => round((float)($prices[$i] ?? 0), 2)];
        }
        if (!$lines) {
            fail('Add at least one service to the ticket.', $back);
        }

        $discount = max(0, post_float('discount'));
        $method = post_string('payment_method', 30) ?: 'Cash';
        if (!in_array($method, payment_methods(), true)) {
            $method = payment_methods()[0];
        }
        $custName = post_nullable('customer_name', 150);
        $custPhone = post_nullable('customer_phone', 50);
        $notes = post_nullable('notes', 255);

        try {
            $pdo->beginTransaction();
            $subtotal = 0.0;
            foreach ($lines as &$l) {
                $s = q_row('SELECT id, name, grp, unit, price, cost, active FROM services WHERE id = ?', [$l['service_id']]);
                if (!$s || !(int)$s['active']) {
                    throw new RuntimeException('A service on the ticket is no longer in the price list.');
                }
                if ($l['price'] <= 0) {
                    throw new RuntimeException('Enter a price for "' . $s['name'] . '" (or set it in the Price list).');
                }
                $l += ['name' => $s['name'], 'grp' => $s['grp'], 'unit' => $s['unit'], 'cost' => (float)$s['cost']];
                $subtotal += $l['qty'] * $l['price'];
            }
            unset($l);
            $subtotal = round($subtotal, 2);
            $discount = min($discount, $subtotal);
            $total = round($subtotal - $discount, 2);

            q('INSERT INTO service_sales (customer_name, customer_phone, subtotal, discount, total, sls_rate, payment_method, notes, user_id, done_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [$custName, $custPhone, $subtotal, $discount, $total, sls_rate() > 0 ? sls_rate() : null, $method, $notes, user_id()]);
            $ticketId = (int)$pdo->lastInsertId();
            $ref = 'SRV-' . str_pad((string)$ticketId, 6, '0', STR_PAD_LEFT);
            q('UPDATE service_sales SET ref_no = ? WHERE id = ?', [$ref, $ticketId]);
            foreach ($lines as $l) {
                q('INSERT INTO service_sale_items (service_sale_id, service_id, name, grp, unit, qty, unit_price, unit_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$ticketId, $l['service_id'], $l['name'], $l['grp'], $l['unit'], $l['qty'], $l['price'], $l['cost']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not save the service: ' . $e->getMessage(), $back);
        }
        $_POST['id'] = $ticketId;
        ok($ref . ' saved — ' . money($total) . ' (' . $method . ').', '../index.php?page=services&last=' . $ticketId);

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        $t = q_row('SELECT ref_no, total FROM service_sales WHERE id = ?', [$id]);
        if (!$t) {
            fail('That service ticket was not found.', $back . '&tab=history');
        }
        q('DELETE FROM service_sales WHERE id = ?', [$id]);
        ok($t['ref_no'] . ' (' . money($t['total']) . ') was voided.', '../index.php?page=services&tab=history');

    case 'price_save':
        require_roles('admin');
        $id = post_int('id');
        $name = post_string('name', 120);
        $grp = post_string('grp', 20);
        $unit = post_string('unit', 20);
        if ($name === '') {
            fail('Give the service a name.', $priceBack);
        }
        if (!isset(service_groups()[$grp])) {
            $grp = 'other';
        }
        if (!isset(service_units()[$unit])) {
            $unit = 'job';
        }
        $price = max(0, round(post_float('price'), 2));
        $cost = max(0, round(post_float('cost'), 2));
        $active = isset($_POST['active']) || $id === 0 ? 1 : 0;
        $sort = post_int('sort_order', 0);
        $dupe = q_val('SELECT id FROM services WHERE name = ? AND id <> ?', [$name, $id]);
        if ($dupe) {
            fail('A service called "' . $name . '" already exists.', $priceBack);
        }
        if ($id > 0) {
            q('UPDATE services SET name = ?, grp = ?, unit = ?, price = ?, cost = ?, active = ?, sort_order = ? WHERE id = ?', [$name, $grp, $unit, $price, $cost, $active, $sort, $id]);
            ok('"' . $name . '" saved — ' . money($price) . ' per ' . $unit . '.', $priceBack);
        }
        if ($sort === 0) {
            $sort = (int)q_val('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM services');
        }
        q('INSERT INTO services (name, grp, unit, price, cost, active, sort_order) VALUES (?, ?, ?, ?, ?, 1, ?)', [$name, $grp, $unit, $price, $cost, $sort]);
        $_POST['id'] = (int)$pdo->lastInsertId();
        ok('Service "' . $name . '" added — ' . money($price) . ' per ' . $unit . '.', $priceBack);

    case 'price_delete':
        require_roles('admin');
        $id = post_int('id');
        $s = q_row('SELECT name FROM services WHERE id = ?', [$id]);
        if (!$s) {
            fail('That service was not found.', $priceBack);
        }
        // Past tickets keep the service name, so deleting is safe
        q('DELETE FROM services WHERE id = ?', [$id]);
        ok('Service "' . $s['name'] . '" deleted. Past tickets are kept.', $priceBack);

    default:
        fail('Unknown action.', $back);
}
