<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

switch ($op) {
    case 'create':
        $productIds = (array)($_POST['product_id'] ?? []);
        $qtys = (array)($_POST['qty'] ?? []);
        $prices = (array)($_POST['price'] ?? []);
        $imeis = (array)($_POST['imei'] ?? []);

        // Merge the cart lines
        $lines = [];
        foreach ($productIds as $i => $pid) {
            $pid = (int)$pid;
            $qty = (int)($qtys[$i] ?? 0);
            $price = round((float)($prices[$i] ?? 0), 2);
            if ($pid <= 0 || $qty <= 0) {
                continue;
            }
            if ($price < 0) {
                fail('Prices cannot be negative.', '../index.php?page=pos');
            }
            $lines[] = ['product_id' => $pid, 'qty' => $qty, 'price' => $price, 'imei' => mb_substr(trim((string)($imeis[$i] ?? '')), 0, 120)];
        }
        if (!$lines) {
            fail('The cart is empty. Add at least one product.', '../index.php?page=pos');
        }

        $discount = max(0, post_float('discount'));
        $method = post_string('payment_method', 30) ?: 'Cash';
        $notes = post_nullable('notes', 255);

        try {
            $pdo->beginTransaction();

            $customerId = resolve_customer(post_id_or_null('customer_id'), post_string('new_customer_name', 150), post_string('new_customer_phone', 50));

            // Lock and check stock (sum per product in case the same product is on 2 lines)
            $need = [];
            foreach ($lines as $l) {
                $need[$l['product_id']] = ($need[$l['product_id']] ?? 0) + $l['qty'];
            }
            $costs = [];
            foreach ($need as $pid => $qty) {
                $p = q_row('SELECT id, name, quantity, cost_price FROM products WHERE id = ? FOR UPDATE', [$pid]);
                if (!$p) {
                    throw new RuntimeException('A product in the cart no longer exists.');
                }
                if ((int)$p['quantity'] < $qty) {
                    throw new RuntimeException('Not enough stock for "' . $p['name'] . '" (available: ' . (int)$p['quantity'] . ').');
                }
                $costs[$pid] = (float)$p['cost_price'];
            }

            $subtotal = 0.0;
            foreach ($lines as $l) {
                $subtotal += $l['qty'] * $l['price'];
            }
            $subtotal = round($subtotal, 2);
            $discount = min($discount, $subtotal);
            $total = round($subtotal - $discount, 2);
            $paidRaw = $_POST['paid'] ?? '';
            $paid = ($paidRaw === '' || !is_numeric($paidRaw)) ? $total : max(0, round((float)$paidRaw, 2));
            $paid = min($paid, $total); // change is given back, not stored

            // A sale on credit must name the person who owes the balance.
            $dueDate = null;
            if ($paid + 0.001 < $total) {
                if (!$customerId || $customerId === 1) {
                    throw new RuntimeException('This sale is on credit (balance ' . money($total - $paid) . '). Choose or add the customer who owes it — not the walk-in customer.');
                }
                $dueDate = post_date('due_date') ?: null;
                if ($dueDate !== null && $dueDate < date('Y-m-d')) {
                    throw new RuntimeException('The date the customer will pay by cannot be in the past.');
                }
            }

            q('INSERT INTO sales (customer_id, subtotal, discount, total, sls_rate, paid, payment_method, due_date, sold_at, notes, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?)',
                [$customerId, $subtotal, $discount, $total, sls_rate() > 0 ? sls_rate() : null, $paid, $method, $dueDate, $notes, user_id()]);
            $saleId = (int)$pdo->lastInsertId();
            q('UPDATE sales SET invoice_no = ? WHERE id = ?', ['INV-' . str_pad((string)$saleId, 6, '0', STR_PAD_LEFT), $saleId]);

            foreach ($lines as $l) {
                q('INSERT INTO sale_items (sale_id, product_id, qty, unit_price, unit_cost, imei) VALUES (?, ?, ?, ?, ?, ?)',
                    [$saleId, $l['product_id'], $l['qty'], $l['price'], $costs[$l['product_id']], $l['imei'] !== '' ? $l['imei'] : null]);
                q('UPDATE products SET quantity = quantity - ? WHERE id = ?', [$l['qty'], $l['product_id']]);
            }
            if ($paid > 0) {
                q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('sale', ?, ?, ?, 'Payment at sale', NOW(), ?)",
                    [$saleId, $paid, $method, user_id()]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not save the sale: ' . $e->getMessage(), '../index.php?page=pos');
        }
        ok('Sale completed — ' . money($total) . ($paid < $total ? ' (on credit: balance ' . money($total - $paid) . ($dueDate ? ', to be paid by ' . fmt_date($dueDate) : '') . ')' : '') . '.', '../index.php?page=sale_view&id=' . $saleId . '&new=1');

    case 'due_date':
        // Change the date a credit customer promised to pay by
        $id = post_int('id');
        $sale = q_row('SELECT id, total, paid FROM sales WHERE id = ?', [$id]);
        if (!$sale) {
            fail('Sale not found.', '../index.php?page=sales');
        }
        if ((float)$sale['paid'] + 0.001 >= (float)$sale['total']) {
            fail('This sale is fully paid.');
        }
        $due = post_date('due_date') ?: null;
        q('UPDATE sales SET due_date = ? WHERE id = ?', [$due, $id]);
        ok($due ? 'The customer will pay by ' . fmt_date($due) . '.' : 'Due date removed.');

    case 'pay':
        $id = post_int('id');
        $amount = post_float('amount');
        $method = post_string('method', 30) ?: 'Cash';
        $sale = q_row('SELECT id, total, paid FROM sales WHERE id = ?', [$id]);
        if (!$sale) {
            fail('Sale not found.', '../index.php?page=sales');
        }
        $balance = round((float)$sale['total'] - (float)$sale['paid'], 2);
        if ($amount <= 0 || $amount > $balance + 0.001) {
            fail('Enter an amount between 0 and the balance (' . money($balance) . ').');
        }
        $pdo->beginTransaction();
        q('UPDATE sales SET paid = paid + ? WHERE id = ?', [$amount, $id]);
        q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('sale', ?, ?, ?, ?, NOW(), ?)",
            [$id, $amount, $method, post_nullable('note', 255), user_id()]);
        $pdo->commit();
        ok('Payment of ' . money($amount) . ' received.');

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        try {
            $pdo->beginTransaction();
            $items = q_all('SELECT product_id, qty FROM sale_items WHERE sale_id = ?', [$id]);
            foreach ($items as $it) {
                q('UPDATE products SET quantity = quantity + ? WHERE id = ?', [$it['qty'], $it['product_id']]);
            }
            q("DELETE FROM payments WHERE ref_type = 'sale' AND ref_id = ?", [$id]);
            q('DELETE FROM sales WHERE id = ?', [$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail('Could not void the sale: ' . $e->getMessage(), '../index.php?page=sales');
        }
        ok('Sale voided and the items were returned to stock.', '../index.php?page=sales');

    default:
        fail('Unknown action.', '../index.php?page=sales');
}
