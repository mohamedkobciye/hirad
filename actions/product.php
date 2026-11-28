<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin'); // stock is for administrators only

$back = '../index.php?page=products';

function product_fields(): array
{
    $cond = (string)($_POST['item_condition'] ?? 'new');
    if (!in_array($cond, ['new', 'used', 'refurbished'], true)) {
        $cond = 'new';
    }
    // "Sold per": a single unit (piece, metre…) or a container (box, dozen, ream, roll…)
    $unit = (string)($_POST['unit'] ?? 'pcs');
    if (!array_key_exists($unit, product_units())) {
        $unit = 'pcs';
    }
    // A container sold OPEN — what is inside is sold one by one (20 pens, 305 metres of cable):
    // stock and selling price are kept per inside unit, the cost is typed for the whole box.
    $packUnit = '';
    $packSize = 1;
    // HIRAD sells single pieces / metres only: a box is always opened and sold one by one
    if (array_key_exists($unit, pack_units())) {
        $packSize = post_int('pack_size', 0);
        if ($packSize < 2) {
            fail('Type how many ' . (inner_units()[$_POST['inner_unit'] ?? 'pcs'] ?? 'pieces') . ' are inside one ' . $unit . ' (2 or more).', '../index.php?page=products');
        }
        $inner = (string)($_POST['inner_unit'] ?? 'pcs');
        $packUnit = $unit;
        $unit = array_key_exists($inner, inner_units()) ? $inner : 'pcs';
    }
    $cost = post_decimal('cost_price', 4);
    $catId = post_id_or_null('category_id');
    // Only electronic devices are new / used / refurbished; everything else is simply "new"
    if (!$catId || q_val('SELECT kind FROM categories WHERE id = ?', [$catId]) !== 'device') {
        $cond = 'new';
    }
    return [
        'sku' => post_string('sku', 64),
        'name' => post_string('name', 150),
        'category_id' => $catId,
        'brand' => post_nullable('brand', 80),
        'model' => post_nullable('model', 80),
        'item_condition' => $cond,
        'unit' => $unit,
        'pack_unit' => $packUnit !== '' ? $packUnit : null,
        'pack_size' => $packSize,
        // With a pack the cost is typed for one whole box → keep the cost of one piece
        'cost_price' => round($cost / $packSize, 4),
        'sell_price' => post_float('sell_price'),
        'reorder_level' => max(0, post_int('reorder_level', 3)),
        'supplier_id' => post_id_or_null('supplier_id'),
        'description' => post_nullable('description', 255),
    ];
}

function next_sku(): string
{
    $next = (int)q_val('SELECT COALESCE(MAX(id), 0) + 1 FROM products');
    do {
        $sku = 'HR-' . str_pad((string)$next, 5, '0', STR_PAD_LEFT);
        $next++;
    } while (q_val('SELECT id FROM products WHERE sku = ?', [$sku]));
    return $sku;
}

switch ($op) {
    case 'create':
        $f = product_fields();
        // Opening stock: full boxes + loose pieces, kept in pieces
        $qty = max(0, post_int('quantity', 0)) + ($f['pack_unit'] ? max(0, post_int('quantity_packs', 0)) * $f['pack_size'] : 0);
        if ($f['name'] === '') {
            fail('Product name is required.', $back);
        }
        if ($f['cost_price'] < 0 || $f['sell_price'] < 0) {
            fail('Prices cannot be negative.', $back);
        }
        if ($f['sku'] === '') {
            $f['sku'] = next_sku();
        }
        if (q_val('SELECT id FROM products WHERE sku = ?', [$f['sku']])) {
            fail('Another product already uses the SKU/code "' . $f['sku'] . '".', $back);
        }
        q('INSERT INTO products (sku, name, category_id, brand, model, item_condition, unit, pack_unit, pack_size, cost_price, sell_price, quantity, reorder_level, supplier_id, description)
           VALUES (:sku, :name, :category_id, :brand, :model, :item_condition, :unit, :pack_unit, :pack_size, :cost_price, :sell_price, :quantity, :reorder_level, :supplier_id, :description)',
            $f + ['quantity' => $qty]);
        $id = (int)$pdo->lastInsertId();
        if (is_ajax()) {
            log_activity('product.create', 'Quick-added product "' . $f['name'] . '"');
            json_out(['ok' => true, 'product' => q_row("SELECT p.id, p.sku, p.name, p.unit, p.pack_unit, p.pack_size, p.sell_price, p.cost_price, p.quantity, COALESCE(c.kind, 'other') kind FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?", [$id])]);
        }
        ok('Product "' . $f['name'] . '" added.', $back);

    case 'update':
        $id = post_int('id');
        $f = product_fields();
        if ($id <= 0 || $f['name'] === '' || $f['sku'] === '') {
            fail('Product name and SKU are required.', $back);
        }
        if (q_val('SELECT id FROM products WHERE sku = ? AND id <> ?', [$f['sku'], $id])) {
            fail('Another product already uses the SKU/code "' . $f['sku'] . '".', $back);
        }
        $f['active'] = isset($_POST['active']) ? 1 : 0;
        // Brand / model are no longer on the form: keep what was saved before
        $old = q_row('SELECT name, brand, model, unit, pack_unit, pack_size, cost_price, quantity, reorder_level FROM products WHERE id = ?', [$id]);
        if (!$old) {
            fail('Product not found.', $back);
        }
        foreach (['brand', 'model'] as $k) {
            if (!array_key_exists($k, $_POST)) {
                $f[$k] = $old[$k] ?? null;
            }
        }
        // The form shows the cost of one box (4 decimals): unchanged box & cost → keep the exact piece cost
        $oldSize = max(1, (int)$old['pack_size']);
        if ($f['pack_size'] === $oldSize && $f['unit'] === $old['unit']
            && abs(post_decimal('cost_price', 4) - round((float)$old['cost_price'] * $oldSize, 4)) < 0.00005) {
            $f['cost_price'] = (float)$old['cost_price'];
        }
        // Was sold per box, now sold per piece (box of N): turn the stock into pieces
        $convert = '';
        $quantity = (int)$old['quantity'];
        $reorder = $f['reorder_level'];
        if (($_POST['convert_stock'] ?? '') === '1' && $f['pack_unit'] && $old['unit'] === $f['pack_unit'] && $f['unit'] !== $old['unit']) {
            $quantity *= $f['pack_size'];
            if ($reorder === (int)$old['reorder_level']) {
                $reorder *= $f['pack_size'];
            }
            $convert = ' Stock changed from ' . (int)$old['quantity'] . ' ' . $old['unit'] . ' to ' . $quantity . ' ' . unit_label($f['unit'], $quantity) . '.';
        }
        $f['reorder_level'] = $reorder;
        $pdo->beginTransaction();
        q('UPDATE products SET sku=:sku, name=:name, category_id=:category_id, brand=:brand, model=:model, item_condition=:item_condition, unit=:unit,
           pack_unit=:pack_unit, pack_size=:pack_size, cost_price=:cost_price, sell_price=:sell_price, quantity=:quantity, reorder_level=:reorder_level,
           supplier_id=:supplier_id, description=:description, active=:active
           WHERE id=:id', $f + ['id' => $id, 'quantity' => $quantity]);
        $pdo->commit();
        ok('Product updated.' . $convert);

    case 'adjust':
        // Manual stock correction (damaged, lost, counted, etc.)
        $id = post_int('id');
        $change = post_int('change', 0);
        $reason = post_string('reason', 120);
        if ($id <= 0 || $change === 0) {
            fail('Enter a quantity to add (+) or remove (−).', $back);
        }
        $pdo->beginTransaction();
        $p = q_row('SELECT id, name, quantity FROM products WHERE id = ? FOR UPDATE', [$id]);
        if (!$p) {
            $pdo->rollBack();
            fail('Product not found.', $back);
        }
        if ((int)$p['quantity'] + $change < 0) {
            $pdo->rollBack();
            fail('Stock cannot go below zero (current stock: ' . (int)$p['quantity'] . ').', $back);
        }
        q('UPDATE products SET quantity = quantity + ? WHERE id = ?', [$change, $id]);
        $pdo->commit();
        ok('Stock for "' . $p['name'] . '" adjusted by ' . ($change > 0 ? '+' : '') . $change . ($reason !== '' ? ' (' . $reason . ')' : '') . '.');

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        try {
            q('DELETE FROM products WHERE id = ?', [$id]);
            ok('Product deleted.', $back);
        } catch (Throwable $e) {
            // Used in sales/purchases: hide it instead of deleting history.
            q('UPDATE products SET active = 0 WHERE id = ?', [$id]);
            ok('This product has sales/purchase history, so it was hidden (deactivated) instead of deleted.', $back);
        }

    case 'delete_all':
        // Clear the whole product list (demo / practice stock) so the shop can enter its own.
        require_roles('admin');
        require_once __DIR__ . '/../config/backup.php';
        if (strtoupper(post_string('confirm_word', 20)) !== 'DELETE') {
            fail('Type the word DELETE in the box to confirm. Nothing was deleted.', $back);
        }
        $hash = (string)q_val('SELECT password_hash FROM users WHERE id = ?', [user_id()]);
        if (!password_verify((string)($_POST['password'] ?? ''), $hash)) {
            log_activity('products_delete_all_failed', 'Wrong password when trying to delete all products');
            fail('Your password is not correct. Nothing was deleted.', $back);
        }
        $withHistory = ($_POST['mode'] ?? 'keep') === 'all';
        @set_time_limit(300);

        try {
            $file = backup_to_file($pdo, 'before-delete-all-products');
        } catch (Throwable $e) {
            fail('Nothing was deleted: the safety backup could not be saved (' . $e->getMessage() . ').', $back);
        }

        $before = q_row('SELECT COUNT(*) n, COALESCE(SUM(quantity),0) units FROM products');
        $salesN = $purchN = $hidden = 0;
        try {
            $pdo->beginTransaction();
            if ($withHistory) {
                // Sales and purchases that contain products go too (their lines, payments and credit balances)
                $salesN = (int)q_val('SELECT COUNT(DISTINCT sale_id) FROM sale_items');
                $purchN = (int)q_val('SELECT COUNT(DISTINCT purchase_id) FROM purchase_items');
                q("DELETE FROM payments WHERE ref_type = 'sale' AND ref_id IN (SELECT sale_id FROM sale_items)");
                q('DELETE FROM sales WHERE id IN (SELECT sale_id FROM sale_items)');
                q("DELETE FROM payments WHERE ref_type = 'purchase' AND ref_id IN (SELECT purchase_id FROM purchase_items)");
                q('DELETE FROM purchases WHERE id IN (SELECT purchase_id FROM purchase_items)');
                q('DELETE FROM products');
            } else {
                // Products used in sales / purchases stay in the history: hidden, stock 0, SKU freed for re-use
                $used = 'SELECT product_id FROM sale_items UNION SELECT product_id FROM purchase_items';
                q("UPDATE products SET quantity = 0, active = 0,
                                    sku = CONCAT(LEFT(sku, 48), '-old', id)
                                  WHERE id IN ($used) AND sku NOT LIKE CONCAT('%-old', id)");
                q("UPDATE products SET quantity = 0, active = 0 WHERE id IN ($used)");
                q("DELETE FROM products WHERE id NOT IN ($used)");
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail('Nothing was deleted: ' . $e->getMessage() . '. (Backup saved as ' . $file . '.)', $back);
        }
        // Start numbering again when a table is now empty (outside the transaction: ALTER TABLE commits)
        foreach (['products', 'sales', 'purchases'] as $t) {
            if ((int)q_val("SELECT COUNT(*) FROM $t") === 0) {
                $pdo->exec("ALTER TABLE $t AUTO_INCREMENT = 1");
            }
        }
        $left = (int)q_val('SELECT COUNT(*) FROM products');
        $deleted = (int)$before['n'] - $left;
        $hidden = $withHistory ? 0 : $left;
        $msg = $deleted . ' product(s) deleted and ' . number_format((int)$before['units']) . ' unit(s) of stock cleared'
            . ($withHistory ? ', with ' . $salesN . ' sale(s) and ' . $purchN . ' purchase(s)' : '')
            . ($hidden > 0 ? '. ' . $hidden . ' product(s) used in past sales or purchases were hidden with stock 0 so that history stays correct' : '')
            . '. Backup: ' . $file . '. You can now add your own products.';
        ok($msg, $back);

    default:
        fail('Unknown action.', $back);
}
