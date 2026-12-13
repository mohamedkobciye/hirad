<?php
declare(strict_types=1);

$term = get_string('q');
$cat = get_int('cat');
$dept = get_string('dept');
if (!array_key_exists($dept, departments())) {
    $dept = '';
}
$cond = get_string('cond');
$stock = get_string('stock');
$showInactive = isset($_GET['inactive']);

$where = [$showInactive ? 'p.active = 0' : 'p.active = 1'];
$params = [];
if ($term !== '') {
    $where[] = '(p.name LIKE :t OR p.sku LIKE :t OR p.brand LIKE :t OR p.model LIKE :t OR p.description LIKE :t)';
    $params[':t'] = '%' . $term . '%';
}
if ($cat > 0) {
    $where[] = 'p.category_id = :cat';
    $params[':cat'] = $cat;
}
if ($dept !== '') {
    $where[] = "COALESCE(c.kind, 'other') = :dept";
    $params[':dept'] = $dept;
}
if (in_array($cond, ['new', 'used', 'refurbished'], true)) {
    $where[] = 'p.item_condition = :cond';
    $params[':cond'] = $cond;
}
if ($stock === 'low') {
    $where[] = 'p.quantity <= p.reorder_level';
} elseif ($stock === 'out') {
    $where[] = 'p.quantity = 0';
} elseif ($stock === 'in') {
    $where[] = 'p.quantity > 0';
} elseif ($stock === 'boxes') {
    // Old products still counted in whole boxes / reams / packs (HIRAD sells single pieces or metres)
    $where[] = "p.pack_unit IS NULL AND p.unit IN ('" . implode("','", array_keys(pack_units())) . "')";
}
$boxCount = (int)q_val("SELECT COUNT(*) FROM products WHERE active = 1 AND pack_unit IS NULL AND unit IN ('" . implode("','", array_keys(pack_units())) . "')");
$w = implode(' AND ', $where);

$products = q_all(
    "SELECT p.*, c.name AS category, COALESCE(c.kind, 'other') AS kind, s.name AS supplier
     FROM products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN suppliers s ON s.id = p.supplier_id
     WHERE $w ORDER BY p.name LIMIT 1000",
    $params
);

// CSV export of the current list
if (isset($_GET['export'])) {
    // Only administrators may download data; every download is recorded
    if (!has_role('admin')) {
        log_activity('access_denied', 'Tried to export the product/stock list as ' . role_label(user_role()));
        set_flash('error', 'Only an administrator can export data.');
        redirect('index.php?page=products');
    }
    log_activity('export', 'Exported product/stock list (' . count($products) . ' rows)');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows symbols correctly
    fputcsv($out, ['SKU', 'Name', 'Department', 'Category', 'Brand / author', 'Model / edition', 'Condition', 'Unit', 'Cost', 'Price', 'Qty', 'Stock value (cost)'], ',', '"', '\\');
    foreach ($products as $p) {
        fputcsv($out, [$p['sku'], $p['name'], department_label($p['kind']), $p['category'], $p['brand'], $p['model'], $p['kind'] === 'device' ? $p['item_condition'] : '', $p['unit'], $p['cost_price'], $p['sell_price'], $p['quantity'], round($p['cost_price'] * $p['quantity'], 2)], ',', '"', '\\');
    }
    exit;
}

$categories = q_all('SELECT id, name, kind FROM categories ORDER BY name');
$deptCounts = [];
foreach (q_all("SELECT COALESCE(c.kind, 'other') kind, COUNT(*) n FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.active = 1 GROUP BY COALESCE(c.kind, 'other')") as $r) {
    $deptCounts[$r['kind']] = (int)$r['n'];
}
$suppliers = q_all('SELECT id, name FROM suppliers ORDER BY name');
$totals = q_row('SELECT COUNT(*) n, COALESCE(SUM(quantity),0) units, COALESCE(SUM(cost_price*quantity),0) cost, COALESCE(SUM(sell_price*quantity),0) retail FROM products WHERE active = 1');

// "Delete all products" (admin): what would be affected
$wipe = null;
if (has_role('admin')) {
    $wipe = q_row(
        "SELECT (SELECT COUNT(*) FROM products) n,
                (SELECT COALESCE(SUM(quantity),0) FROM products) units,
                (SELECT COALESCE(SUM(cost_price * quantity),0) FROM products) cost,
                (SELECT COUNT(DISTINCT sale_id) FROM sale_items) sales,
                (SELECT COUNT(DISTINCT purchase_id) FROM purchase_items) purchases,
                (SELECT COUNT(*) FROM products WHERE id IN (SELECT product_id FROM sale_items UNION SELECT product_id FROM purchase_items)) used"
    );
}

render_layout('Products & Stock', 'products', function () use ($wipe, $products, $categories, $suppliers, $totals, $term, $cat, $dept, $deptCounts, $cond, $stock, $showInactive, $boxCount) {
    $depts = departments();
    $catOptions = function (?int $selected = null) use ($categories, $depts): string {
        $html = '<option value="">— None —</option>';
        foreach ($depts as $k => $d) {
            $group = array_filter($categories, fn($c) => ($c['kind'] ?: 'other') === $k);
            if (!$group) continue;
            $html .= '<optgroup label="' . h($d['label']) . '">';
            foreach ($group as $c) {
                $html .= '<option value="' . (int)$c['id'] . '" data-kind="' . h($k) . '"' . ($selected === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
            }
            $html .= '</optgroup>';
        }
        return $html;
    };
    ?>
    <div class="stat-strip">
        <div><span>Active products</span><strong><?= (int)$totals['n'] ?></strong></div>
        <div><span>Units in stock</span><strong><?= (int)$totals['units'] ?></strong></div>
        <div><span>Stock value (cost)</span><strong><?= money($totals['cost']) ?></strong></div>
        <div><span>Stock value (selling)</span><strong class="text-green"><?= money($totals['retail']) ?></strong><?= sls_on() ? sls_sub($totals['retail']) : '' ?></div>
    </div>

    <?php if ($boxCount && has_role('admin')): ?>
        <div class="alert alert-warning box-alert"><?= icon('alert') ?><span><strong><?= $boxCount ?> product<?= $boxCount === 1 ? ' is' : 's are' ?> still counted in whole boxes / reams / packs.</strong> HIRAD sells single pieces and metres — open each one with <em>Edit</em>, type what is inside one box, and tick “Change the stock now”.</span>
            <?php if ($stock !== 'boxes'): ?><a class="btn btn-light btn-sm" href="index.php?page=products&stock=boxes">Show them</a><?php endif; ?></div>
    <?php endif; ?>

    <div class="dept-strip">
        <a class="dept-pill<?= $dept === '' ? ' active' : '' ?>" href="index.php?page=products"><span>All</span><strong><?= array_sum($deptCounts) ?></strong></a>
        <?php foreach ($depts as $k => $d): ?>
            <?php if (empty($deptCounts[$k]) && $dept !== $k) continue; ?>
            <a class="dept-pill tone-<?= h($d['tone']) ?><?= $dept === $k ? ' active' : '' ?>" href="index.php?page=products&dept=<?= h($k) ?>"><?= icon($d['icon']) ?><span><?= h($d['short']) ?></span><strong><?= (int)($deptCounts[$k] ?? 0) ?></strong></a>
        <?php endforeach; ?>
    </div>

    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="products"><?php if ($dept !== ''): ?><input type="hidden" name="dept" value="<?= h($dept) ?>"><?php endif; ?>
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Name, SKU, brand, author, model"></div>
            <select name="cat"><option value="0">All categories</option><?= options($dept === '' ? $categories : array_filter($categories, fn($c) => ($c['kind'] ?: 'other') === $dept), 'id', 'name', $cat) ?></select>
            <select name="cond">
                <option value="">New &amp; used</option>
                <?php foreach (['new' => 'New', 'used' => 'Used', 'refurbished' => 'Refurbished'] as $k => $v): ?><option value="<?= $k ?>" <?= $cond === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
            </select>
            <select name="stock">
                <option value="">All stock</option>
                <option value="in" <?= $stock === 'in' ? 'selected' : '' ?>>In stock</option>
                <option value="low" <?= $stock === 'low' ? 'selected' : '' ?>>Low stock</option>
                <option value="out" <?= $stock === 'out' ? 'selected' : '' ?>>Out of stock</option>
                <?php if ($boxCount || $stock === 'boxes'): ?><option value="boxes" <?= $stock === 'boxes' ? 'selected' : '' ?>>Still counted in boxes</option><?php endif; ?>
            </select>
            <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-ghost" href="index.php?<?= h(http_build_query(array_filter(['page' => 'products', 'inactive' => $showInactive ? null : 1]))) ?>"><?= $showInactive ? 'Show active' : 'Show hidden' ?></a>
        <?php if (has_role('admin')): ?>
            <a class="btn btn-light" href="index.php?<?= h(http_build_query(['page' => 'products', 'q' => $term, 'dept' => $dept, 'cat' => $cat, 'cond' => $cond, 'stock' => $stock, 'export' => 1])) ?>"><?= icon('download') ?> Export</a>
        <?php endif; ?>
        <a class="btn btn-light" href="index.php?page=import_stock"><?= icon('layers') ?> Import from Excel</a>
        <?php if ($wipe && (int)$wipe['n'] > 0): ?>
            <button class="btn btn-danger-ghost" data-modal-open="product-wipe"><?= icon('trash') ?> Delete all</button>
        <?php endif; ?>
        <button class="btn btn-primary" data-modal-open="product-add"><?= icon('plus') ?> Add product</button>
    </div>

    <div class="card">
        <?php if (!$products): ?>
            <?php empty_state('box', 'No products found', 'Add the phones, laptops, accessories, books, stationery and printing supplies you sell.', '<button class="btn btn-primary btn-sm" data-modal-open="product-add">' . icon('plus') . ' Add product</button>'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table" data-sortable>
                    <thead><tr><th>Product</th><th>Category</th><th class="num">Cost</th><th class="num">Price</th><th class="num">Margin</th><th class="num">Stock</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($products as $p): ?>
                        <?php
                        $qty = (int)$p['quantity'];
                        $tone = $qty === 0 ? 'red' : ($qty <= (int)$p['reorder_level'] ? 'amber' : 'green');
                        $margin = (float)$p['sell_price'] - (float)$p['cost_price'];
                        $pk = product_pack($p);
                        ?>
                        <tr>
                            <td>
                                <strong><?= h($p['name']) ?></strong>
                                <div class="muted small"><?= h($p['sku']) ?><?= $p['brand'] ? ' · ' . h($p['brand']) : '' ?><?= $p['model'] ? ' ' . h($p['model']) : '' ?></div>
                            </td>
                            <td><?= h($p['category'] ?? 'Uncategorised') ?><div><?= department_badge($p['kind']) ?><?= $p['kind'] === 'device' && $p['item_condition'] !== 'new' ? ' ' . condition_badge($p['item_condition']) : '' ?></div></td>
                            <td class="num"><?= money_cost($p['cost_price']) ?><?php if ($pk): ?><div class="muted small"><?= money((float)$p['cost_price'] * $pk[1]) ?> / <?= h($pk[0]) ?></div><?php endif; ?></td>
                            <td class="num strong"><?= money($p['sell_price']) ?><?= sls_on() ? sls_sub($p['sell_price']) : '' ?><div class="muted small">per <?= h(unit_label($p['unit'], 1)) ?></div></td>
                            <td class="num <?= $margin < 0 ? 'text-red' : 'text-green' ?>"><?= money($margin) ?><?php if ((float)$p['sell_price'] > 0): ?><div class="muted small"><?= round($margin / (float)$p['sell_price'] * 100) ?>%</div><?php endif; ?></td>
                            <td class="num"><?= badge($qty . ' ' . unit_label($p['unit'], $qty), $tone) ?><?php if ($pk): ?><div class="muted small"><?= h($qty >= $pk[1] ? intdiv($qty, $pk[1]) . ' ' . $pk[0] . ($qty % $pk[1] ? ' + ' . ($qty % $pk[1]) : '') . ' · ' : '') ?><?= h(pack_text($p)) ?></div><?php endif; ?></td>
                            <td class="actions">
                                <button class="icon-btn" title="Adjust stock" data-modal-open="product-adjust" data-fill='<?= h(json_encode(['id' => $p['id'], 'adj_name' => $p['name'] . ' (now ' . $qty . ')'])) ?>'><?= icon('layers') ?></button>
                                <button class="icon-btn" title="Edit" data-modal-open="product-edit" data-fill='<?= h(json_encode([
                                    'id' => $p['id'], 'sku' => $p['sku'], 'name' => $p['name'], 'category_id' => $p['category_id'], 'brand' => $p['brand'], 'model' => $p['model'],
                                    'item_condition' => $p['item_condition'], 'sell_price' => $p['sell_price'], 'reorder_level' => $p['reorder_level'],
                                    // Sold per = the box when it is opened and sold one by one
                                    'unit' => $pk ? $pk[0] : $p['unit'], 'inner_unit' => $pk ? $p['unit'] : pack_default_inner($p['unit']),
                                    'pack_size' => $pk ? $pk[1] : (pack_default_size($p['unit']) ?: ''), 'sell_by' => 'inside',
                                    'old_unit' => $p['unit'], 'old_qty' => $qty,
                                    // with a box the form asks for the cost of one box
                                    'cost_price' => rtrim(rtrim(number_format((float)$p['cost_price'] * ($pk ? $pk[1] : 1), 4, '.', ''), '0'), '.'),
                                    'supplier_id' => $p['supplier_id'], 'description' => $p['description'], 'active' => (int)$p['active'],
                                ])) ?>'><?= icon('edit') ?></button>
                                <?php if (has_role('admin')): ?>
                                    <form method="post" action="actions/product.php" data-confirm="Delete “<?= h($p['name']) ?>”? If it has sales history it will be hidden instead.">
                                        <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button class="icon-btn danger" title="Delete"><?= icon('trash') ?></button>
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

    <?php foreach (['add' => 'Add product', 'edit' => 'Edit product'] as $mode => $title): ?>
        <?php modal_start('product-' . $mode, $title, 'modal-lg'); ?>
        <form method="post" action="actions/product.php" class="modal-body">
            <?= csrf_field() ?><?= back_field() ?>
            <input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>">
            <input type="hidden" name="id" value="">
            <div class="form-grid cols-3">
                <label class="field span-2"><span>Product name *</span><input name="name" required maxlength="150" placeholder="e.g. Samsung Galaxy A15 · Exercise book 96 pages · A4 paper"></label>
                <label class="field"><span>SKU / barcode <?= $mode === 'add' ? '(auto if empty)' : '*' ?></span><input name="sku" maxlength="64" <?= $mode === 'edit' ? 'required' : '' ?>></label>
                <label class="field"><span>Category</span><select name="category_id" data-cat-kind><?= $catOptions($mode === 'add' && $cat > 0 ? $cat : null) ?></select></label>
                <label class="field" data-device-only><span>Condition</span><select name="item_condition"><option value="new">New</option><option value="used">Used</option><option value="refurbished">Refurbished</option></select></label>
                <label class="field"><span>Sold per</span><select name="unit">
                    <optgroup label="Single item"><?php foreach (simple_units() as $uk => $ul): ?><option value="<?= h($uk) ?>"><?= h($ul) ?></option><?php endforeach; ?></optgroup>
                    <optgroup label="Has items inside (box, roll…)"><?php foreach (pack_units() as $uk => $ul): ?><option value="<?= h($uk) ?>" data-size="<?= pack_default_size($uk) ?>" data-inner="<?= pack_default_inner($uk) ?>"><?= h($ul) ?></option><?php endforeach; ?></optgroup>
                </select></label>
                <div class="pack-box span-3" data-pack>
                    <div class="form-grid cols-3" data-pack-only>
                        <div class="field"><span data-inside-label>Inside one box *</span>
                            <div class="pack-qty">
                                <input type="number" step="1" name="pack_size" value="" placeholder="e.g. 20" data-need>
                                <select name="inner_unit"><?php foreach (inner_units() as $ik => $il): ?><option value="<?= h($ik) ?>"><?= h($il) ?></option><?php endforeach; ?></select>
                            </div>
                        </div>
                        <input type="hidden" name="sell_by" value="inside">
                        <div class="pack-note span-2"><?= icon('info') ?><span data-pack-note></span></div>
                    </div>
                    <div class="form-grid cols-3">
                        <label class="field"><span data-cost-label>Cost price</span><input type="number" step="any" min="0" name="cost_price" value="0"></label>
                        <label class="field"><span data-sell-label>Selling price</span><input type="number" step="any" min="0" name="sell_price" value="0"></label>
                        <?php if ($mode === 'add'): ?>
                            <div class="field"><span data-qty-label>Quantity in stock now</span>
                                <div class="pack-qty">
                                    <input type="number" min="0" name="quantity_packs" value="0" data-packs-in title="Full boxes">
                                    <em data-packs-in data-pack-word>box +</em>
                                    <input type="number" min="0" name="quantity" value="0" data-loose title="Loose pieces">
                                    <em data-piece-word></em>
                                </div>
                            </div>
                        <?php else: ?>
                            <input type="hidden" name="old_unit" value=""><input type="hidden" name="old_qty" value="">
                            <label class="check pack-convert hidden" data-convert><input type="checkbox" name="convert_stock" value="1" checked><span data-convert-text></span></label>
                        <?php endif; ?>
                    </div>
                    <p class="pack-summary hidden" data-pack-summary></p>
                </div>
                <label class="field"><span>Alert when stock ≤</span><input type="number" min="0" name="reorder_level" value="3"></label>
                <label class="field"><span>Supplier</span><select name="supplier_id"><?= options($suppliers, 'id', 'name', null, '— None —') ?></select></label>
                <label class="field span-3"><span>Description</span><input name="description" maxlength="255" placeholder="Optional: brand, model, storage / RAM / colour, author, pack size…"></label>
                <?php if ($mode === 'edit'): ?>
                    <label class="check span-3"><input type="checkbox" name="active" value="1" checked><span>Active (shown in POS and lists)</span></label>
                <?php endif; ?>
            </div>
            <?php if ($mode === 'edit'): ?><p class="hint"><?= icon('info') ?> To change the quantity use “Adjust stock”, “Buy Stock / Devices” or a sale — so every change is recorded.</p><?php endif; ?>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save product</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>

    <?php if ($wipe && (int)$wipe['n'] > 0): ?>
        <?php modal_start('product-wipe', 'Delete all products & stock'); ?>
        <form method="post" action="actions/product.php" class="modal-body" autocomplete="off">
            <?= csrf_field() ?><input type="hidden" name="op" value="delete_all">
            <div class="banner banner-warn"><?= icon('alert') ?><div>
                This removes <strong>all <?= (int)$wipe['n'] ?> products</strong> (also hidden ones) and
                <strong><?= number_format((int)$wipe['units']) ?> units</strong> of stock worth <strong><?= money($wipe['cost']) ?></strong> at cost,
                so you can enter your own. Categories and suppliers are kept. A backup is saved first.
            </div></div>
            <?php if ((int)$wipe['used'] > 0): ?>
                <p class="muted"><?= (int)$wipe['used'] ?> of these products appear in <strong><?= (int)$wipe['sales'] ?> sale(s)</strong> and <strong><?= (int)$wipe['purchases'] ?> purchase(s)</strong>. What should happen to that history?</p>
                <label class="check"><input type="radio" name="mode" value="keep" checked>
                    <span><strong>Keep the sales &amp; purchase history.</strong> Those <?= (int)$wipe['used'] ?> products are hidden with stock 0 (their SKU codes become free to use again); all other products are deleted.</span></label>
                <label class="check"><input type="radio" name="mode" value="all">
                    <span><strong>Delete the history too</strong> — the <?= (int)$wipe['sales'] ?> sale(s) with their payments and credit balances, and the <?= (int)$wipe['purchases'] ?> purchase(s). Choose this when it was all demo / practice data.</span></label>
            <?php else: ?>
                <input type="hidden" name="mode" value="all">
            <?php endif; ?>
            <div class="form-grid cols-2">
                <label class="field"><span>Type <strong>DELETE</strong> to confirm</span><input name="confirm_word" required pattern="[Dd][Ee][Ll][Ee][Tt][Ee]" placeholder="DELETE" autocomplete="off"></label>
                <label class="field"><span>Your password</span><input type="password" name="password" required autocomplete="current-password"></label>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-danger"><?= icon('trash') ?> Delete all products</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endif; ?>

    <?php modal_start('product-adjust', 'Adjust stock', 'modal-sm'); ?>
    <form method="post" action="actions/product.php" class="modal-body">
        <?= csrf_field() ?><?= back_field() ?>
        <input type="hidden" name="op" value="adjust"><input type="hidden" name="id">
        <label class="field"><span>Product</span><input name="adj_name" readonly></label>
        <label class="field"><span>Add (+) or remove (−) quantity</span><input type="number" name="change" required placeholder="e.g. 5 or -1"></label>
        <label class="field"><span>Reason</span>
            <select name="reason"><option>Stock count correction</option><option>Damaged</option><option>Lost / stolen</option><option>Returned by customer</option><option>Used in shop</option><option>Used for printing service</option></select>
        </label>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
    </form>
    <?php modal_end(); ?>
    <script>
        // Condition (new / used / refurbished) only matters for electronic devices
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('select[data-cat-kind]').forEach(function (sel) {
                const form = sel.closest('form');
                const field = form.querySelector('[data-device-only]');
                function sync() {
                    const opt = sel.options[sel.selectedIndex];
                    const isDevice = opt && opt.dataset.kind === 'device';
                    field.classList.toggle('hidden', !isDevice);
                    if (!isDevice) form.querySelector('[name=item_condition]').value = 'new';
                }
                sel.addEventListener('change', sync);
                // data-fill sets the value without a change event; re-check when the modal opens
                document.addEventListener('click', function (e) { if (e.target.closest('[data-modal-open]')) setTimeout(sync, 0); });
                sync();
            });

            // Sold per a box / roll / ream: what is inside, sold one by one (or the whole box)
            const cur = APP.currency;
            // 2 decimals, or up to 4 when needed ($0.0417)
            const m = n => { const a = Math.abs(n), s = Math.abs(a - Math.round(a * 100) / 100) < 0.00005 ? a.toFixed(2) : String(Math.round(a * 10000) / 10000); return (n < 0 ? '-' : '') + cur + s; };
            const words = { pcs: ['piece', 'pieces'], metre: ['metre', 'metres'], sheet: ['sheet', 'sheets'] };
            const unitWord = (u, n) => words[u] ? words[u][n === 1 ? 0 : 1] : (n === 1 ? u : u + (u.endsWith('s') ? '' : 's'));
            document.querySelectorAll('[data-pack]').forEach(function (box) {
                const form = box.closest('form');
                const f = n => form.querySelector('[name="' + n + '"]');
                const unitSel = f('unit'), size = f('pack_size'), inner = f('inner_unit');
                let lastUnit = unitSel.value;
                function sync(e) {
                    const opt = unitSel.selectedOptions[0];
                    const isBox = !!(opt && opt.dataset.inner !== undefined);
                    const boxName = isBox ? opt.textContent.toLowerCase() : '';
                    // New container chosen: suggest what is inside (dozen = 12 pieces, ream = 500 sheets, roll = metres)
                    if (isBox && e && e.target === unitSel && unitSel.value !== lastUnit) {
                        inner.value = opt.dataset.inner || 'pcs';
                        size.value = +opt.dataset.size ? opt.dataset.size : '';
                    }
                    lastUnit = unitSel.value;
                    const open = isBox; // HIRAD sells single pieces / metres: a box is always opened
                    // Hidden parts are switched off so the browser does not check or send them
                    box.querySelectorAll('[data-pack-only]').forEach(el => { el.classList.toggle('hidden', !isBox); el.querySelectorAll('input,select').forEach(i => i.disabled = !isBox); });
                    size.disabled = !open; inner.disabled = !open;
                    size.required = open;
                    size.min = open ? 2 : '';
                    box.querySelectorAll('[data-packs-in]').forEach(el => { el.classList.toggle('hidden', !open); if (el.tagName === 'INPUT') el.disabled = !open; });
                    const n = Math.max(0, Math.floor(+size.value || 0));
                    const iu = open ? inner.value : unitSel.value;           // the unit stock is counted in
                    const one = unitWord(iu, 1), many = unitWord(iu, 2);
                    box.querySelector('[data-inside-label]').textContent = 'Inside one ' + (boxName || 'box') + ' *';
                    box.querySelector('[data-pack-note]').innerHTML = 'Stock is counted in <strong>' + many + '</strong> and the POS sells one <strong>' + one + '</strong> at a time. Buy Stock can still be entered by the ' + boxName + '.';
                    box.querySelector('[data-cost-label]').textContent = isBox ? 'Cost of one ' + boxName : 'Cost price (one ' + one + ')';
                    box.querySelector('[data-sell-label]').textContent = 'Selling price (one ' + (open ? one : (isBox ? boxName : one)) + ')';
                    const ql = box.querySelector('[data-qty-label]');
                    if (ql) {
                        ql.textContent = open ? 'Quantity in stock now' : 'Quantity in stock now (' + (isBox ? boxName : many) + ')';
                        box.querySelector('[data-pack-word]').textContent = boxName + ' +';
                        box.querySelector('[data-piece-word]').textContent = open ? many : '';
                    }
                    // Summary line
                    const sum = box.querySelector('[data-pack-summary]');
                    const cost = +f('cost_price').value || 0, sell = +f('sell_price').value || 0;
                    const unitCost = open && n > 1 ? cost / n : cost;
                    const t = [];
                    if (open && n > 1) {
                        t.push('1 ' + boxName + ' = <strong>' + n + ' ' + many + '</strong>');
                        if (cost > 0) t.push('cost of one ' + one + ' <strong>' + m(unitCost) + '</strong>');
                        const qp = f('quantity_packs');
                        if (qp) {
                            const total = (+qp.value || 0) * n + (+f('quantity').value || 0);
                            if (total > 0) t.push('in stock <strong>' + total + ' ' + unitWord(iu, total) + '</strong>');
                        }
                    }
                    if (sell > 0 && unitCost > 0) {
                        const p = sell - unitCost;
                        t.push('profit per ' + (open ? one : (isBox ? boxName : one)) + ' <strong class="' + (p < 0 ? 'text-red' : 'text-green') + '">' + m(p) + '</strong> (' + Math.round(p / sell * 100) + '%)');
                        if (open && n > 1) t.push('a full ' + boxName + ' sells for <strong>' + m(sell * n) + '</strong>');
                    }
                    sum.innerHTML = t.join(' · ');
                    sum.classList.toggle('hidden', t.length === 0);
                    // Edit: was sold per box → now opened and sold one by one: offer to turn the stock into pieces / metres
                    const cv = box.querySelector('[data-convert]');
                    if (cv) {
                        const oldUnit = f('old_unit').value, oldQty = +f('old_qty').value || 0;
                        const show = open && n > 1 && oldUnit === unitSel.value && oldQty > 0;
                        cv.classList.toggle('hidden', !show);
                        cv.querySelector('input').disabled = !show;
                        if (show) cv.querySelector('[data-convert-text]').innerHTML = 'Change the stock now: <strong>' + oldQty + ' ' + oldUnit + '</strong> → <strong>' + (oldQty * n) + ' ' + unitWord(iu, oldQty * n) + '</strong>';
                    }
                }
                form.addEventListener('input', sync);
                form.addEventListener('change', sync);
                document.addEventListener('click', function (e) {
                    const o = e.target.closest('[data-modal-open]');
                    if (o && form.closest('.modal') && o.dataset.modalOpen === form.closest('.modal').dataset.modal) setTimeout(function () { lastUnit = unitSel.value; sync(); }, 0);
                });
                sync();
            });
        });
    </script>
    <?php if (isset($_GET['add'])): ?><script>document.addEventListener('DOMContentLoaded', () => openModal('product-add'));</script><?php endif; ?>
    <?php
});
