<?php
declare(strict_types=1);

$source = get_string('source') === 'customer' ? 'customer' : 'supplier';
$products = q_all("SELECT p.id, p.sku, p.name, p.cost_price, p.sell_price, p.quantity, p.unit, p.pack_unit, p.pack_size, COALESCE(c.kind, 'other') kind FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.active = 1 ORDER BY p.name");
$suppliers = q_all('SELECT id, name FROM suppliers ORDER BY name');
$customers = q_all('SELECT id, name, phone, id_number FROM customers WHERE id <> 1 ORDER BY name LIMIT 3000');
$categories = q_all('SELECT id, name, kind FROM categories ORDER BY name');
$preProduct = get_int('product_id');

render_layout('Buy Stock / Devices', 'purchase_new', function () use ($source, $products, $suppliers, $customers, $categories, $preProduct) {
    $depts = departments();
    $serialDepts = serial_departments();
    ?>
    <?php if ($source !== 'customer'): ?>
        <p class="hint"><?= icon('info') ?> Have the supplier invoice in Excel? <a class="link" href="index.php?page=import_stock">Import from Excel</a> — all lines at once.</p>
    <?php endif; ?>
    <form method="post" action="actions/purchase.php" id="purchaseForm" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="op" value="create">

        <div class="source-pick">
            <label class="source-card">
                <input type="radio" name="source" value="supplier" <?= $source === 'supplier' ? 'checked' : '' ?>>
                <span class="sc-body"><?= icon('truck') ?><strong>From a supplier</strong><small>New electronics, books, stationery or printing supplies from a wholesaler</small></span>
            </label>
            <label class="source-card">
                <input type="radio" name="source" value="customer" <?= $source === 'customer' ? 'checked' : '' ?>>
                <span class="sc-body"><?= icon('handshake') ?><strong>From a person (used device)</strong><small>Buy a used phone, laptop or printer from a customer</small></span>
            </label>
        </div>

        <div class="form-layout">
            <div class="stack">
                <div class="card" data-source-panel="supplier">
                    <div class="card-head"><h3>Supplier</h3><a class="link small" href="index.php?page=suppliers">Manage suppliers</a></div>
                    <div class="card-body">
                        <label class="field"><span>Supplier (optional)</span>
                            <select name="supplier_id" data-searchable><?= options($suppliers, 'id', 'name', null, '— No supplier —') ?></select>
                        </label>
                    </div>
                </div>

                <div class="card" data-source-panel="customer">
                    <div class="card-head"><h3>Seller details</h3></div>
                    <div class="card-body">
                        <div class="banner banner-warn slim"><?= icon('shield') ?><div>Always record the seller's <strong>ID number</strong> and the device <strong>IMEI</strong>. This protects the shop if a device turns out to be stolen.</div></div>
                        <label class="field"><span>Existing customer</span>
                            <select name="customer_id" id="sellerSelect" data-searchable>
                                <option value="">— New seller (fill below) —</option>
                                <?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name'] . ($c['phone'] ? ' — ' . $c['phone'] : '') . ($c['id_number'] ? ' · ID ' . mask_id($c['id_number']) : '')) ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <div class="form-grid cols-3" id="newSeller">
                            <label class="field"><span>Seller name *</span><input name="seller_name" maxlength="150"></label>
                            <label class="field"><span>Phone *</span><input name="seller_phone" maxlength="50"></label>
                            <label class="field"><span>ID / passport no.</span><input name="seller_id_number" maxlength="80"></label>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-head">
                        <h3>Items</h3>
                        <button type="button" class="btn btn-light btn-sm" data-modal-open="quick-product"><?= icon('plus') ?> New product</button>
                    </div>
                    <div class="table-wrap">
                        <table class="table lines" id="lines">
                            <thead><tr><th style="min-width:200px">Product</th><th class="num" style="min-width:118px">Qty</th><th class="num" style="min-width:105px">Cost (each / per box)</th><th class="num" style="min-width:105px">Sell price</th><th style="min-width:150px">IMEI / serial</th><th class="num">Amount</th><th></th></tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                    <div class="card-body">
                        <button type="button" class="btn btn-ghost" id="addLine"><?= icon('plus') ?> Add another item</button>
                        <p class="hint"><?= icon('info') ?><span>Items bought by the box or dozen: choose <strong>box</strong> under the quantity and type the cost of one box — the stock is added in pieces and sold per piece (set “Bought in” on the product). Buying several phones? Add one line per phone so each IMEI / serial is kept. Leave “sell price” empty to keep the current price.</span></p>
                    </div>
                </div>
            </div>

            <aside class="stack sticky">
                <div class="card">
                    <div class="card-head"><h3>Payment</h3></div>
                    <div class="card-body">
                        <div class="big-total"><span>Total cost</span><strong id="pTotal">0.00</strong></div>
                        <label class="field"><span>Date</span><input type="date" name="purchased_at" value="<?= h(date('Y-m-d')) ?>" required></label>
                        <div class="form-grid cols-2">
                            <label class="field"><span>Amount paid</span><input type="number" step="0.01" min="0" name="paid" placeholder="Full amount"></label>
                            <label class="field"><span>Method</span><select name="payment_method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
                        </div>
                        <label class="field"><span>Notes</span><textarea name="notes" rows="2" maxlength="255" placeholder="Condition, box, receipt number…"></textarea></label>
                        <button class="btn btn-primary btn-lg btn-block"><?= icon('check') ?> Save & add to stock</button>
                    </div>
                </div>
            </aside>
        </div>
    </form>

    <template id="lineTpl">
        <tr>
            <td><select name="product_id[]" class="w-full" required><option value="">— Choose product —</option>
                <?php foreach ($depts as $dk => $d): ?>
                    <?php $group = array_filter($products, fn($p) => $p['kind'] === $dk); if (!$group) continue; ?>
                    <optgroup label="<?= h($d['label']) ?>">
                        <?php foreach ($group as $p): ?><?php $pk = product_pack($p); ?><option value="<?= (int)$p['id'] ?>" data-cost="<?= h($p['cost_price']) ?>" data-unit="<?= h($p['unit']) ?>" data-pack="<?= h($pk[0] ?? '') ?>" data-pack-size="<?= (int)($pk[1] ?? 1) ?>" data-serial="<?= in_array($dk, $serialDepts, true) ? 1 : 0 ?>"><?= h($p['name'] . ' · ' . $p['sku'] . ' (' . $p['quantity'] . ' ' . unit_label($p['unit'], (int)$p['quantity']) . ')') ?></option><?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select><small class="muted" data-unit-hint></small></td>
            <td><input type="number" name="qty[]" min="1" value="1" class="num">
                <span class="line-per hidden" data-per-wrap><select name="per[]" title="Quantity and cost are per…"><option value="pack">box</option><option value="unit">pcs</option></select></span>
                <small class="line-conv" data-conv></small></td>
            <td><input type="number" name="cost[]" step="any" min="0" value="0" class="num"><small class="line-conv" data-cost-each></small></td>
            <td><input type="number" name="sell[]" step="0.01" min="0" class="num" placeholder="keep"></td>
            <td><input type="text" name="imei[]" maxlength="120" placeholder="devices only" readonly tabindex="-1"></td>
            <td class="num strong" data-amount>0.00</td>
            <td><button type="button" class="icon-btn danger" data-remove title="Remove"><?= icon('trash') ?></button></td>
        </tr>
    </template>

    <?php modal_start('quick-product', 'Quick add product', 'modal-lg'); ?>
    <form class="modal-body" id="quickProduct">
        <?= csrf_field() ?><input type="hidden" name="op" value="create"><input type="hidden" name="ajax" value="1">
        <div class="form-grid cols-3">
            <label class="field span-2"><span>Product name *</span><input name="name" required placeholder="e.g. iPhone 11 64GB (used) · Bic pen blue · A4 paper 80g"></label>
            <label class="field"><span>Category</span><select name="category_id" id="qpCat">
                <option value="">— None —</option>
                <?php foreach ($depts as $dk => $d): ?>
                    <?php $group = array_filter($categories, fn($c) => ($c['kind'] ?: 'other') === $dk); if (!$group) continue; ?>
                    <optgroup label="<?= h($d['label']) ?>"><?php foreach ($group as $c): ?><option value="<?= (int)$c['id'] ?>" data-kind="<?= h($dk) ?>"><?= h($c['name']) ?></option><?php endforeach; ?></optgroup>
                <?php endforeach; ?>
            </select></label>
            <label class="field" id="qpCond"><span>Condition</span><select name="item_condition"><option value="new">New</option><option value="used" <?= $source === 'customer' ? 'selected' : '' ?>>Used</option><option value="refurbished">Refurbished</option></select></label>
            <label class="field"><span>Sold per</span><select name="unit" id="qpUnit">
                <optgroup label="Single item"><?php foreach (simple_units() as $uk => $ul): ?><option value="<?= h($uk) ?>"><?= h($ul) ?></option><?php endforeach; ?></optgroup>
                <optgroup label="Has items inside (box, roll…)"><?php foreach (pack_units() as $uk => $ul): ?><option value="<?= h($uk) ?>" data-size="<?= pack_default_size($uk) ?>" data-inner="<?= pack_default_inner($uk) ?>"><?= h($ul) ?></option><?php endforeach; ?></optgroup>
            </select></label>
            <input type="hidden" name="sell_by" value="inside">
            <div class="field hidden" id="qpInside"><span>Inside one box *</span>
                <div class="pack-qty"><input type="number" step="1" name="pack_size" value="" placeholder="e.g. 20" disabled>
                    <select name="inner_unit" disabled><?php foreach (inner_units() as $ik => $il): ?><option value="<?= h($ik) ?>"><?= h($il) ?></option><?php endforeach; ?></select></div>
            </div>
            <label class="field"><span id="qpSellLabel">Selling price (one piece)</span><input type="number" step="any" min="0" name="sell_price" value="0"></label>
            <label class="field"><span>Alert when stock ≤</span><input type="number" min="0" name="reorder_level" value="<?= $source === 'customer' ? 0 : 3 ?>"></label>
        </div>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Create & add to list</button></div>
    </form>
    <?php modal_end(); ?>

    <script>
    (function () {
        const cur = APP.currency, fmt = n => cur + (Math.round(n * 100) / 100).toFixed(2);
        const tbody = document.querySelector('#lines tbody'), tpl = document.getElementById('lineTpl');
        const addLine = (pid) => {
            const tr = tpl.content.firstElementChild.cloneNode(true);
            tbody.appendChild(tr);
            if (pid) { const s = tr.querySelector('select'); s.value = pid; s.dispatchEvent(new Event('change', {bubbles: true})); }
            calc();
            return tr;
        };
        const unitWord = (u, n) => { u = u || 'pcs'; return u === 'pcs' ? (n === 1 ? 'pc' : 'pcs') : u === 'metre' ? 'm' : u === 'sheet' ? (n === 1 ? 'sheet' : 'sheets') : u; };
        const cost4 = n => cur + (Math.abs(n - Math.round(n * 100) / 100) < 0.00005 ? n.toFixed(2) : (Math.round(n * 10000) / 10000).toString());
        const calc = () => {
            let t = 0;
            tbody.querySelectorAll('tr').forEach(tr => {
                const q = +tr.querySelector('[name="qty[]"]').value || 0, c = +tr.querySelector('[name="cost[]"]').value || 0;
                const a = q * c;
                tr.querySelector('[data-amount]').textContent = fmt(a); t += a;
                // Box → pieces preview
                const o = tr.querySelector('select[name="product_id[]"]').selectedOptions[0];
                const n = o ? +(o.dataset.packSize || 1) : 1, u = o ? o.dataset.unit : 'pcs';
                const byPack = n > 1 && tr.querySelector('[name="per[]"]').value === 'pack';
                tr.querySelector('[data-conv]').textContent = byPack && q > 0 ? '= ' + (q * n) + ' ' + unitWord(u, q * n) : '';
                tr.querySelector('[data-cost-each]').textContent = byPack && c > 0 ? cost4(c / n) + ' per ' + unitWord(u, 1) : '';
            });
            document.getElementById('pTotal').textContent = fmt(t);
        };
        tbody.addEventListener('input', calc);
        tbody.addEventListener('change', e => {
            if (e.target.matches('select[name="product_id[]"]')) {
                const o = e.target.selectedOptions[0];
                const tr = e.target.closest('tr');
                const c = tr.querySelector('[name="cost[]"]');
                // Bought in boxes: buy per box by default (cost of one box)
                const n = o ? +(o.dataset.packSize || 1) : 1;
                const wrap = tr.querySelector('[data-per-wrap]'), per = tr.querySelector('[name="per[]"]');
                wrap.classList.toggle('hidden', n < 2);
                per.options[0].textContent = n > 1 ? o.dataset.pack + ' (' + n + ')' : 'box';
                per.options[1].textContent = unitWord(o ? o.dataset.unit : 'pcs', 2);
                per.value = n > 1 ? 'pack' : 'unit';
                per.dataset.last = per.value;
                if (o && o.dataset.cost && (+c.value === 0)) { const v = +o.dataset.cost * (n > 1 ? n : 1); c.value = Math.abs(v - Math.round(v * 100) / 100) < 0.00005 ? v.toFixed(2) : Math.round(v * 10000) / 10000; }
                // IMEI / serial numbers are only kept for electronic devices
                const im = tr.querySelector('[name="imei[]"]');
                const serial = !!(o && o.dataset.serial === '1');
                im.readOnly = !serial; im.tabIndex = serial ? 0 : -1;
                im.placeholder = serial ? 'IMEI / serial' : 'devices only';
                if (!serial) im.value = '';
                calc();
            }
            // Switching box ↔ pieces: convert the typed cost too
            if (e.target.matches('select[name="per[]"]')) {
                const tr = e.target.closest('tr'), o = tr.querySelector('select[name="product_id[]"]').selectedOptions[0];
                const n = o ? +(o.dataset.packSize || 1) : 1, c = tr.querySelector('[name="cost[]"]');
                if (n > 1 && e.target.dataset.last !== e.target.value && +c.value > 0) {
                    const v = e.target.value === 'pack' ? +c.value * n : +c.value / n;
                    c.value = Math.round(v * 10000) / 10000;
                }
                e.target.dataset.last = e.target.value;
                calc();
            }
        });
        tbody.addEventListener('click', e => { if (e.target.closest('[data-remove]') && tbody.children.length > 1) { e.target.closest('tr').remove(); calc(); } });
        document.getElementById('addLine').addEventListener('click', () => addLine());
        addLine(<?= $preProduct > 0 ? (int)$preProduct : '' ?>);

        // Quick add: condition only for electronic devices
        const qpCat = document.getElementById('qpCat'), qpCond = document.getElementById('qpCond');
        const syncCond = () => { const o = qpCat.selectedOptions[0]; qpCond.classList.toggle('hidden', !(o && o.dataset.kind === 'device')); };
        qpCat.addEventListener('change', syncCond); syncCond();
        // Sold per a box / roll / ream → what is inside (sold one by one) or the whole box
        const qpUnit = document.getElementById('qpUnit'), qpInside = document.getElementById('qpInside');
        const qpWords = { pcs: 'piece', metre: 'metre', sheet: 'sheet' };
        let qpLast = qpUnit.value;
        const syncPack = (e) => {
            const o = qpUnit.selectedOptions[0], isBox = o.dataset.inner !== undefined, name = o.textContent.toLowerCase();
            const size = qpInside.querySelector('input'), inner = qpInside.querySelector('select');
            if (isBox && e && qpUnit.value !== qpLast) { inner.value = o.dataset.inner || 'pcs'; size.value = +o.dataset.size ? o.dataset.size : ''; }
            qpLast = qpUnit.value;
            // HIRAD sells single pieces / metres: a box is always opened and sold one by one
            qpInside.classList.toggle('hidden', !isBox); size.disabled = inner.disabled = !isBox; size.required = isBox; size.min = isBox ? 2 : '';
            qpInside.querySelector('span').textContent = 'Inside one ' + name + ' *';
            document.getElementById('qpSellLabel').textContent = 'Selling price (one ' + (isBox ? qpWords[inner.value] : (qpWords[qpUnit.value] || qpUnit.value)) + ')';
        };
        qpUnit.addEventListener('change', syncPack);
        qpInside.addEventListener('change', syncPack);
        syncPack();

        // Supplier vs person
        const panels = document.querySelectorAll('[data-source-panel]');
        const syncSource = () => {
            const v = document.querySelector('input[name="source"]:checked').value;
            panels.forEach(p => {
                const on = p.dataset.sourcePanel === v;
                p.classList.toggle('hidden', !on);
                p.querySelectorAll('input,select').forEach(i => i.disabled = !on);
            });
            syncSeller();
        };
        const sellerSel = document.getElementById('sellerSelect');
        const syncSeller = () => {
            const box = document.getElementById('newSeller');
            const on = !sellerSel.disabled && sellerSel.value === '';
            box.classList.toggle('hidden', !on);
            box.querySelectorAll('input').forEach(i => i.disabled = !on);
        };
        document.querySelectorAll('input[name="source"]').forEach(r => r.addEventListener('change', syncSource));
        sellerSel.addEventListener('change', syncSeller);
        syncSource();

        // Quick add product via AJAX
        document.getElementById('quickProduct').addEventListener('submit', async e => {
            e.preventDefault();
            const fd = new FormData(e.target);
            try {
                const res = await fetch('actions/product.php', {method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'}});
                const data = await res.json();
                if (!data.ok) { showToast(data.error || 'Could not create product', 'error'); return; }
                const p = data.product;
                const esc = v => String(v).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
                const ps = Number(p.pack_size) > 1 && p.pack_unit ? Number(p.pack_size) : 1;
                const opt = `<option value="${Number(p.id)}" data-cost="0" data-unit="${esc(p.unit)}" data-pack="${ps > 1 ? esc(p.pack_unit) : ''}" data-pack-size="${ps}" data-serial="${p.kind === 'device' ? 1 : 0}">${esc(p.name)} · ${esc(p.sku)} (0)</option>`;
                tpl.content.querySelector('select').insertAdjacentHTML('beforeend', opt);
                tbody.querySelectorAll('select[name="product_id[]"]').forEach(s => s.insertAdjacentHTML('beforeend', opt));
                const empty = [...tbody.querySelectorAll('select[name="product_id[]"]')].find(s => !s.value);
                if (empty) { empty.value = p.id; empty.dispatchEvent(new Event('change', {bubbles: true})); } else { addLine(p.id); }
                e.target.reset(); syncCond(); syncPack(); closeModal('quick-product');
                showToast('Product “' + p.name + '” created — now enter the cost.', 'success');
            } catch (err) { showToast('Network error, please try again.', 'error'); }
        });
    })();
    </script>
    <?php
});
