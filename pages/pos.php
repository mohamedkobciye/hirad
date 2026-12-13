<?php
declare(strict_types=1);

$products = q_all(
    "SELECT p.id, p.sku, p.name, p.brand, p.model, p.item_condition AS cond, p.unit, IF(p.pack_unit IS NOT NULL AND p.pack_size > 1, p.pack_unit, NULL) AS pack, IF(p.pack_unit IS NOT NULL AND p.pack_size > 1, p.pack_size, 1) AS pack_n, p.sell_price AS price, p.quantity AS qty, p.category_id AS cat,
            COALESCE(c.kind, 'other') AS kind, c.name AS cat_name
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.active = 1 AND p.quantity > 0 ORDER BY p.name"
);
$categories = q_all('SELECT DISTINCT c.id, c.name, c.kind FROM categories c JOIN products p ON p.category_id = c.id AND p.active = 1 AND p.quantity > 0 ORDER BY c.name');
$deptCounts = [];
foreach ($products as $pr) {
    $deptCounts[$pr['kind']] = ($deptCounts[$pr['kind']] ?? 0) + 1;
}
$customers = q_all('SELECT id, name, phone FROM customers ORDER BY id = 1 DESC, name LIMIT 2000');
$preCustomer = get_int('customer_id', 1);

render_layout('New Sale', 'pos', function () use ($products, $categories, $customers, $deptCounts, $preCustomer) {
    ?>
    <form method="post" action="actions/sale.php" id="posForm" class="pos" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="op" value="create">

        <section class="pos-products card">
            <div class="pos-search">
                <div class="input-icon">
                    <?= icon('search') ?>
                    <input type="search" id="posSearch" placeholder="Search product, brand, author or scan SKU / barcode…" autofocus>
                </div>
            </div>
            <div class="chips" id="posDepts">
                <button type="button" class="chip active" data-dept="">All <span class="chip-n"><?= array_sum($deptCounts) ?></span></button>
                <?php foreach (departments() as $k => $d): ?>
                    <?php if (empty($deptCounts[$k])) continue; ?>
                    <button type="button" class="chip" data-dept="<?= h($k) ?>"><?= icon($d['icon']) ?> <?= h($d['short']) ?> <span class="chip-n"><?= (int)$deptCounts[$k] ?></span></button>
                <?php endforeach; ?>
            </div>
            <div class="chips chips-sm" id="posCats">
                <button type="button" class="chip active" data-cat="">All categories</button>
                <?php foreach ($categories as $c): ?>
                    <button type="button" class="chip" data-cat="<?= (int)$c['id'] ?>" data-cat-dept="<?= h($c['kind']) ?>"><?= h($c['name']) ?></button>
                <?php endforeach; ?>
            </div>
            <div class="pos-grid" id="posGrid"></div>
            <div class="empty hidden" id="posEmpty">
                <div class="empty-icon"><?= icon('box') ?></div>
                <h4>No products found</h4>
                <p>Only items that are in stock are shown. <a class="link" href="index.php?page=purchase_new">Add stock</a></p>
            </div>
        </section>

        <section class="pos-cart card">
            <div class="card-head"><h3><?= icon('cart') ?> Cart</h3><button type="button" class="btn btn-ghost btn-sm" id="cartClear">Clear</button></div>
            <div class="cart-lines" id="cartLines">
                <div class="cart-empty" id="cartEmpty"><?= icon('cart') ?><p>Tap a product to add it to the sale.</p></div>
            </div>

            <div class="cart-section">
                <label class="field">
                    <span>Customer</span>
                    <select name="customer_id" id="customerSelect" data-searchable>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $preCustomer ? ' selected' : '' ?>><?= h($c['name'] . ($c['phone'] ? ' — ' . $c['phone'] : '')) ?></option>
                        <?php endforeach; ?>
                        <option value="">+ New customer…</option>
                    </select>
                </label>
                <div class="form-grid cols-2 hidden" id="newCustomer">
                    <label class="field"><span>Name</span><input name="new_customer_name" placeholder="Customer name"></label>
                    <label class="field"><span>Phone</span><input name="new_customer_phone" placeholder="063…"></label>
                </div>
            </div>

            <div class="cart-totals">
                <div><span>Subtotal</span><strong id="tSubtotal">0.00</strong></div>
                <div class="total-input"><span>Discount</span><input type="number" step="0.01" min="0" name="discount" id="tDiscount" value="0"></div>
                <div class="grand"><span>Total</span><strong id="tTotal">0.00</strong></div>
            </div>

            <div class="cart-section">
                <div class="form-grid cols-2">
                    <label class="field">
                        <span>Payment method</span>
                        <select name="payment_method">
                            <?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="field">
                        <span>Amount received ($)</span>
                        <input type="number" step="0.01" min="0" name="paid" id="tPaid" placeholder="Full amount">
                    </label>
                </div>
                <?php if (sls_on()): ?>
                    <label class="field sls-pay"><span>…or customer pays in shillings (<?= h(sls_symbol()) ?>) — rate <?= h(number_format(sls_rate())) ?></span>
                        <input type="number" step="any" min="0" id="tPaidSls" placeholder="Type shillings received, e.g. 50000">
                    </label>
                <?php endif; ?>
                <div class="change-line" id="changeLine"></div>
                <div class="credit-box hidden" id="creditBox">
                    <div class="credit-head"><?= icon('credit') ?> <strong>Sale on credit</strong></div>
                    <p class="small muted">The balance stays on this invoice and appears under <em>Loans &amp; Credit</em> until it is paid. Choose the customer who owes it.</p>
                    <label class="field"><span>Customer promises to pay by</span><input type="date" name="due_date" id="tDue" min="<?= h(date('Y-m-d')) ?>" value="<?= h(date('Y-m-d', strtotime('+' . max(1, (int)setting('credit_days', '7')) . ' days'))) ?>"></label>
                </div>
                <label class="field"><span>Note (optional)</span><input name="notes" maxlength="255" placeholder="e.g. 3 months warranty · school order"></label>
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block" id="posSubmit" disabled><?= icon('check') ?> Complete sale</button>
        </section>
    </form>

    <template id="cartLineTpl">
        <div class="cart-line">
            <input type="hidden" name="product_id[]">
            <div class="cl-top">
                <div class="cl-name"><strong></strong><small></small><button type="button" class="btn btn-light btn-xs cl-pack hidden" data-add-pack title="Add a whole box (sold at the piece price)"></button></div>
                <button type="button" class="icon-btn sm" data-remove aria-label="Remove"><?= icon('trash') ?></button>
            </div>
            <div class="cl-bottom">
                <div class="qty">
                    <button type="button" data-dec><?= icon('minus') ?></button>
                    <input type="number" name="qty[]" min="1" value="1">
                    <button type="button" data-inc><?= icon('plus') ?></button>
                </div>
                <label class="cl-price"><span>Price</span><input type="number" name="price[]" step="0.01" min="0"></label>
                <strong class="cl-total"></strong>
            </div>
            <input type="text" name="imei[]" class="cl-imei" placeholder="IMEI / serial number (optional)" maxlength="120">
        </div>
    </template>

    <script>
    (function () {
        const products = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const cur = APP.currency;
        const fmt = n => cur + (Math.round(n * 100) / 100).toFixed(2);
        const sls = n => APP.slsFmt(n);
        const both = n => esc(fmt(n)) + (sls(n) ? '<span class="sls-sub">' + esc(sls(n)) + '</span>' : '');
        const bothTxt = n => fmt(n) + (sls(n) ? ' (' + sls(n) + ')' : '');
        const grid = document.getElementById('posGrid');
        const search = document.getElementById('posSearch');
        const lines = document.getElementById('cartLines');
        const empty = document.getElementById('cartEmpty');
        const tpl = document.getElementById('cartLineTpl');
        let cat = '';
        let dept = '';
        let curTotal = 0;
        const deptIcons = <?= json_encode(array_map(fn($d) => icon($d['icon']), departments()), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const unitWord = (u, q) => (!u || u === 'pcs') ? (q === 1 ? 'pc' : 'pcs') : u === 'metre' ? 'm' : u === 'sheet' ? (q === 1 ? 'sheet' : 'sheets') : u;

        function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

        function render() {
            const term = search.value.trim().toLowerCase();
            const list = products.filter(p => (!dept || p.kind === dept) && (!cat || String(p.cat) === cat) &&
                (!term || [p.name, p.sku, p.brand, p.model, p.cat_name].join(' ').toLowerCase().includes(term)));
            grid.innerHTML = list.slice(0, 150).map(p => `
                <button type="button" class="pos-item dept-${esc(p.kind)}" data-id="${p.id}">
                    <span class="pos-item-top"><span class="pi-icon">${deptIcons[p.kind] || deptIcons.other}</span>
                    <span class="pi-stock ${p.qty <= 2 ? 'low' : ''}">${p.qty} ${esc(unitWord(p.unit, +p.qty))}</span></span>
                    <strong>${esc(p.name)}</strong>
                    <small>${esc([p.brand, p.model].filter(Boolean).join(' · ') || p.cat_name || p.sku)}${p.kind === 'device' && p.cond !== 'new' ? ' · ' + esc(p.cond) : ''}</small>
                    <span class="pi-price">${fmt(+p.price)}<em>/${esc(unitWord(p.unit, 1))}</em>${sls(+p.price) ? `<em class="pi-sls">${esc(sls(+p.price))}</em>` : ''}${p.pack ? `<em class="pi-pack">${esc(p.pack)} of ${+p.pack_n} ${esc(unitWord(p.unit, +p.pack_n))}</em>` : ''}</span>
                </button>`).join('');
            document.getElementById('posEmpty').classList.toggle('hidden', list.length > 0);
        }

        function findLine(id) { return lines.querySelector(`.cart-line[data-id="${id}"]`); }

        function add(id) {
            const p = products.find(x => String(x.id) === String(id));
            if (!p) return;
            const existing = findLine(id);
            const existingImei = existing ? existing.querySelector('.cl-imei') : null;
            if (existing && (!existingImei || !existingImei.value)) {
                const q = existing.querySelector('input[name="qty[]"]');
                if (+q.value < +p.qty) q.value = +q.value + 1; else showToast('Only ' + p.qty + ' in stock', 'warning');
                totals();
                return;
            }
            const node = tpl.content.firstElementChild.cloneNode(true);
            node.dataset.id = p.id;
            node.dataset.max = p.qty;
            node.querySelector('input[name="product_id[]"]').value = p.id;
            node.querySelector('.cl-name strong').textContent = p.name;
            node.querySelector('.cl-name small').textContent = p.sku + ' · ' + p.qty + ' ' + unitWord(p.unit, +p.qty) + ' in stock' + (p.pack ? ' · ' + p.pack + ' of ' + p.pack_n + ' ' + unitWord(p.unit, +p.pack_n) : '');
            // Sold per piece; a whole box is just N pieces at the piece price
            if (p.pack && +p.pack_n > 1) { const b = node.querySelector('[data-add-pack]'); b.classList.remove('hidden'); b.dataset.n = p.pack_n; b.textContent = '+1 ' + p.pack + ' (' + p.pack_n + ')'; }
            node.querySelector('input[name="price[]"]').value = (+p.price).toFixed(2);
            // Keep an (empty, hidden) IMEI field on every line so imei[] stays in step with product_id[]
            if (p.kind !== 'device') { const im = node.querySelector('.cl-imei'); im.type = 'hidden'; im.value = ''; }
            lines.appendChild(node);
            totals();
        }

        function totals() {
            let sub = 0;
            lines.querySelectorAll('.cart-line').forEach(l => {
                const q = Math.max(1, Math.min(+l.dataset.max, parseInt(l.querySelector('input[name="qty[]"]').value || '1', 10)));
                l.querySelector('input[name="qty[]"]').value = q;
                const pr = Math.max(0, parseFloat(l.querySelector('input[name="price[]"]').value || '0'));
                l.querySelector('.cl-total').innerHTML = both(q * pr);
                sub += q * pr;
            });
            const disc = Math.min(sub, Math.max(0, parseFloat(document.getElementById('tDiscount').value || '0')));
            const total = sub - disc;
            curTotal = total;
            document.getElementById('tSubtotal').innerHTML = both(sub);
            document.getElementById('tTotal').innerHTML = both(total);
            const paidEl = document.getElementById('tPaid');
            const paid = paidEl.value === '' ? total : parseFloat(paidEl.value || '0');
            const cl = document.getElementById('changeLine');
            if (paidEl.value === '' || !lines.querySelector('.cart-line')) { cl.textContent = ''; cl.className = 'change-line'; }
            else if (paid >= total) { cl.textContent = 'Change to give back: ' + bothTxt(paid - total); cl.className = 'change-line ok'; }
            else { cl.textContent = 'Balance owed by customer: ' + bothTxt(total - paid); cl.className = 'change-line warn'; }
            const onCredit = paidEl.value !== '' && paid < total - 0.004 && !!lines.querySelector('.cart-line');
            document.getElementById('creditBox').classList.toggle('hidden', !onCredit);
            const has = !!lines.querySelector('.cart-line');
            empty.classList.toggle('hidden', has);
            document.getElementById('posSubmit').disabled = !has;
        }

        grid.addEventListener('click', e => { const b = e.target.closest('.pos-item'); if (b) add(b.dataset.id); });
        search.addEventListener('input', render);
        search.addEventListener('keydown', e => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            const t = search.value.trim().toLowerCase();
            const exact = products.find(p => p.sku.toLowerCase() === t);
            const first = exact || grid.querySelector('.pos-item');
            if (exact) add(exact.id); else if (first) add(first.dataset.id);
            search.value = ''; render();
        });
        document.getElementById('posCats').addEventListener('click', e => {
            const b = e.target.closest('.chip'); if (!b) return;
            document.querySelectorAll('#posCats .chip').forEach(c => c.classList.remove('active'));
            b.classList.add('active'); cat = b.dataset.cat; render();
        });
        document.getElementById('posDepts').addEventListener('click', e => {
            const b = e.target.closest('.chip'); if (!b) return;
            document.querySelectorAll('#posDepts .chip').forEach(c => c.classList.remove('active'));
            b.classList.add('active'); dept = b.dataset.dept; cat = '';
            document.querySelectorAll('#posCats .chip').forEach(c => {
                c.classList.toggle('active', c.dataset.cat === '');
                c.classList.toggle('hidden', !!dept && c.dataset.cat !== '' && c.dataset.catDept !== dept);
            });
            render();
        });
        lines.addEventListener('click', e => {
            const l = e.target.closest('.cart-line'); if (!l) return;
            const q = l.querySelector('input[name="qty[]"]');
            if (e.target.closest('[data-inc]')) { if (+q.value < +l.dataset.max) q.value = +q.value + 1; else showToast('Only ' + l.dataset.max + ' in stock', 'warning'); }
            if (e.target.closest('[data-dec]')) q.value = Math.max(1, +q.value - 1);
            const pb = e.target.closest('[data-add-pack]');
            if (pb) {
                // first click on a new line (qty 1) means "one box", later clicks add another box
                const n = +pb.dataset.n, want = (+q.value === 1 && !pb.dataset.used) ? n : +q.value + n;
                pb.dataset.used = '1';
                if (want <= +l.dataset.max) q.value = want; else showToast('Only ' + l.dataset.max + ' in stock', 'warning');
            }
            if (e.target.closest('[data-remove]')) l.remove();
            totals();
        });
        lines.addEventListener('input', totals);
        document.getElementById('tDiscount').addEventListener('input', totals);
        document.getElementById('tPaid').addEventListener('input', () => { const ps = document.getElementById('tPaidSls'); if (ps) ps.value = ''; totals(); });
        // Paid in shillings → the dollar amount is filled in for you (sales are saved in dollars)
        const paidSls = document.getElementById('tPaidSls');
        if (paidSls) paidSls.addEventListener('input', () => {
            const sh = parseFloat(paidSls.value || '0');
            let usd = Math.round(sh / APP.sls.rate * 100) / 100;
            // Paying the full shilling total (already rounded) counts as fully paid — no tiny credit balance
            const totalSh = Math.round(curTotal * APP.sls.rate / APP.sls.step) * APP.sls.step;
            if (sh > 0 && sh >= totalSh && usd < curTotal) usd = curTotal;
            document.getElementById('tPaid').value = sh > 0 ? usd.toFixed(2) : '';
            totals();
        });
        document.getElementById('cartClear').addEventListener('click', () => { lines.querySelectorAll('.cart-line').forEach(l => l.remove()); totals(); });
        const cs = document.getElementById('customerSelect');
        cs.addEventListener('change', () => document.getElementById('newCustomer').classList.toggle('hidden', cs.value !== ''));
        document.getElementById('posForm').addEventListener('submit', e => {
            const creditOn = !document.getElementById('creditBox').classList.contains('hidden');
            const isWalkIn = cs.value === '1';
            const newName = document.querySelector('[name="new_customer_name"]').value.trim();
            const newPhone = document.querySelector('[name="new_customer_phone"]').value.trim();
            if (creditOn && (isWalkIn || (cs.value === '' && !newName && !newPhone))) {
                e.preventDefault();
                showToast('A sale on credit needs the name of the customer who owes the balance.', 'warning');
                return;
            }
            document.getElementById('posSubmit').disabled = true;
        });
        render(); totals();
    })();
    </script>
    <?php
});
