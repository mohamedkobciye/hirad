<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin'); // stock is for administrators only

switch ($op) {
    case 'create':
        $source = ($_POST['source'] ?? 'supplier') === 'customer' ? 'customer' : 'supplier';
        $productIds = (array)($_POST['product_id'] ?? []);
        $qtys = (array)($_POST['qty'] ?? []);
        $costs = (array)($_POST['cost'] ?? []);
        $sells = (array)($_POST['sell'] ?? []);
        $imeis = (array)($_POST['imei'] ?? []);
        $pers = (array)($_POST['per'] ?? []);
        $date = post_date('purchased_at') ?: date('Y-m-d');

        $lines = [];
        foreach ($productIds as $i => $pid) {
            $pid = (int)$pid;
            $qty = (int)($qtys[$i] ?? 0);
            $cost = round((float)($costs[$i] ?? 0), 4);
            if ($pid <= 0 || $qty <= 0) {
                continue;
            }
            if ($cost < 0) {
                fail('Cost cannot be negative.');
            }
            // Bought by the box / dozen: quantity and cost were typed per box → keep pieces
            $amount = $qty * $cost;
            if (($pers[$i] ?? '') === 'pack') {
                $pk = product_pack(q_row('SELECT pack_unit, pack_size FROM products WHERE id = ?', [$pid]) ?: []);
                if ($pk) {
                    $qty *= $pk[1];
                    $cost = round($cost / $pk[1], 4);
                }
            }
            $sell = trim((string)($sells[$i] ?? ''));
            $lines[] = [
                'product_id' => $pid, 'qty' => $qty, 'cost' => $cost, 'amount' => $amount,
                'sell' => ($sell !== '' && is_numeric($sell) && (float)$sell >= 0) ? round((float)$sell, 2) : null,
                'imei' => mb_substr(trim((string)($imeis[$i] ?? '')), 0, 120),
            ];
        }
        if (!$lines) {
            fail('Add at least one item with a quantity.');
        }

        $supplierId = null;
        $customerId = null;
        try {
            $pdo->beginTransaction();
            if ($source === 'supplier') {
                $supplierId = post_id_or_null('supplier_id');
            } else {
                $customerId = resolve_customer(
                    post_id_or_null('customer_id'),
                    post_string('seller_name', 150),
                    post_string('seller_phone', 50),
                    post_nullable('seller_id_number', 80)
                );
                if (!$customerId) {
                    throw new RuntimeException('When buying from a person, choose the customer or enter the seller\'s name and phone.');
                }
            }

            $total = 0.0;
            foreach ($lines as $l) {
                $total += $l['amount']; // as on the supplier's receipt (e.g. 5 box × $6.50)
            }
            $total = round($total, 2);
            $paidRaw = $_POST['paid'] ?? '';
            $paid = ($paidRaw === '' || !is_numeric($paidRaw)) ? $total : min(max(0, round((float)$paidRaw, 2)), $total);
            $method = post_string('payment_method', 30) ?: 'Cash';

            q('INSERT INTO purchases (source, supplier_id, customer_id, total, paid, payment_method, purchased_at, notes, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$source, $supplierId, $customerId, $total, $paid, $method, $date, post_nullable('notes', 255), user_id()]);
            $purchaseId = (int)$pdo->lastInsertId();
            q('UPDATE purchases SET ref_no = ? WHERE id = ?', ['PUR-' . str_pad((string)$purchaseId, 6, '0', STR_PAD_LEFT), $purchaseId]);

            foreach ($lines as $l) {
                $p = q_row('SELECT id, quantity, cost_price FROM products WHERE id = ? FOR UPDATE', [$l['product_id']]);
                if (!$p) {
                    throw new RuntimeException('A selected product no longer exists.');
                }
                q('INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, imei) VALUES (?, ?, ?, ?, ?)',
                    [$purchaseId, $l['product_id'], $l['qty'], $l['cost'], $l['imei'] !== '' ? $l['imei'] : null]);

                // Weighted-average cost keeps profit reports accurate
                $oldQty = max(0, (int)$p['quantity']);
                $newQty = $oldQty + $l['qty'];
                $avgCost = $newQty > 0 ? round(($oldQty * (float)$p['cost_price'] + $l['qty'] * $l['cost']) / $newQty, 4) : $l['cost'];

                if ($l['sell'] !== null) {
                    q('UPDATE products SET quantity = quantity + ?, cost_price = ?, sell_price = ?, active = 1 WHERE id = ?', [$l['qty'], $avgCost, $l['sell'], $l['product_id']]);
                } else {
                    q('UPDATE products SET quantity = quantity + ?, cost_price = ?, active = 1 WHERE id = ?', [$l['qty'], $avgCost, $l['product_id']]);
                }
            }
            if ($paid > 0) {
                q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('purchase', ?, ?, ?, 'Paid at purchase', NOW(), ?)",
                    [$purchaseId, $paid, $method, user_id()]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not save the purchase: ' . $e->getMessage());
        }
        ok('Purchase saved — stock increased. Total ' . money($total) . '.', '../index.php?page=purchase_view&id=' . $purchaseId);

    case 'pay':
        $id = post_int('id');
        $amount = post_float('amount');
        $method = post_string('method', 30) ?: 'Cash';
        $pu = q_row('SELECT id, total, paid FROM purchases WHERE id = ?', [$id]);
        if (!$pu) {
            fail('Purchase not found.', '../index.php?page=purchases');
        }
        $balance = round((float)$pu['total'] - (float)$pu['paid'], 2);
        if ($amount <= 0 || $amount > $balance + 0.001) {
            fail('Enter an amount between 0 and the balance (' . money($balance) . ').');
        }
        $pdo->beginTransaction();
        q('UPDATE purchases SET paid = paid + ? WHERE id = ?', [$amount, $id]);
        q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('purchase', ?, ?, ?, ?, NOW(), ?)",
            [$id, $amount, $method, post_nullable('note', 255), user_id()]);
        $pdo->commit();
        ok('Payment of ' . money($amount) . ' recorded.');

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        try {
            $pdo->beginTransaction();
            $items = q_all('SELECT pi.product_id, pi.qty, p.name, p.quantity FROM purchase_items pi JOIN products p ON p.id = pi.product_id WHERE pi.purchase_id = ? FOR UPDATE', [$id]);
            foreach ($items as $it) {
                if ((int)$it['quantity'] < (int)$it['qty']) {
                    throw new RuntimeException('Cannot delete: some of "' . $it['name'] . '" has already been sold.');
                }
            }
            foreach ($items as $it) {
                q('UPDATE products SET quantity = quantity - ? WHERE id = ?', [$it['qty'], $it['product_id']]);
            }
            q("DELETE FROM payments WHERE ref_type = 'purchase' AND ref_id = ?", [$id]);
            q('DELETE FROM purchases WHERE id = ?', [$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not delete: ' . $e->getMessage());
        }
        ok('Purchase deleted and stock reduced.', '../index.php?page=purchases');

    default:
        fail('Unknown action.', '../index.php?page=purchases');
}
