<?php
declare(strict_types=1);

/*
 | Copy, Print & Services
 |  tab=record  (default) tap services → ticket → save (SRV-000001) → print receipt
 |  tab=history service tickets by date, with totals per service (e.g. how many copies today)
 |  tab=prices  the price list (administrators can change it)
 */

$tab = get_string('tab', 20);
$tab = in_array($tab, ['record', 'history', 'prices'], true) ? $tab : 'record';
$isAdmin = has_role('admin');
$groups = service_groups();
$today = date('Y-m-d');

$todayTotals = services_totals($today, $today);
$noPrice = (int)q_val('SELECT COUNT(*) FROM services WHERE active = 1 AND price <= 0');

/* ---------------- Record ---------------- */
$services = [];
$last = null;
if ($tab === 'record') {
    $services = q_all('SELECT id, name, grp, unit, price FROM services WHERE active = 1 ORDER BY sort_order, name');
    $lastId = get_int('last');
    if ($lastId > 0) {
        $last = q_row('SELECT id, ref_no, total, payment_method FROM service_sales WHERE id = ?', [$lastId]);
    }
}

/* ---------------- History ---------------- */
$presets = [
    'today' => ['Today', $today, $today],
    'yesterday' => ['Yesterday', date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
    'week' => ['This week', date('Y-m-d', strtotime('monday this week')), $today],
    'month' => ['This month', date('Y-m-01'), $today],
];
$range = get_string('range');
$from = $to = $today;
$term = '';
$grpFilter = '';
$rows = [];
$sum = ['n' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'discount' => 0.0, 'qty' => 0];
$byService = [];
$byMethod = [];
if ($tab === 'history') {
    if (isset($presets[$range])) {
        [, $from, $to] = $presets[$range];
    } else {
        $from = valid_date(get_string('from')) ?: $today;
        $to = valid_date(get_string('to')) ?: $today;
        $range = ($from === $today && $to === $today) ? 'today' : '';
    }
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $term = get_string('q');
    $grpFilter = get_string('grp', 20);
    if (!isset($groups[$grpFilter])) {
        $grpFilter = '';
    }
    $where = ['DATE(t.done_at) BETWEEN :from AND :to'];
    $params = [':from' => $from, ':to' => $to];
    if ($term !== '') {
        $where[] = '(t.ref_no LIKE :t OR t.customer_name LIKE :t OR t.customer_phone LIKE :t OR t.notes LIKE :t
                     OR EXISTS (SELECT 1 FROM service_sale_items x WHERE x.service_sale_id = t.id AND x.name LIKE :t))';
        $params[':t'] = '%' . $term . '%';
    }
    if ($grpFilter !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM service_sale_items g WHERE g.service_sale_id = t.id AND g.grp = :g)';
        $params[':g'] = $grpFilter;
    }
    $w = implode(' AND ', $where);

    $head = q_row("SELECT COUNT(*) n, COALESCE(SUM(t.total),0) revenue, COALESCE(SUM(t.discount),0) discount FROM service_sales t WHERE $w", $params);
    $line = q_row("SELECT COALESCE(SUM(i.qty * i.unit_cost),0) cost, COALESCE(SUM(i.qty),0) qty FROM service_sale_items i JOIN service_sales t ON t.id = i.service_sale_id WHERE $w", $params);
    $sum = ['n' => (int)$head['n'], 'revenue' => (float)$head['revenue'], 'discount' => (float)$head['discount'], 'cost' => (float)$line['cost'], 'qty' => (int)$line['qty']];

    $byService = q_all(
        "SELECT i.name, i.grp, i.unit, SUM(i.qty) qty, SUM(i.qty * i.unit_price) revenue, SUM(i.qty * (i.unit_price - i.unit_cost)) profit
         FROM service_sale_items i JOIN service_sales t ON t.id = i.service_sale_id WHERE $w
         GROUP BY i.name, i.grp, i.unit ORDER BY revenue DESC", $params
    );
    $byMethod = q_all("SELECT t.payment_method m, COUNT(*) n, SUM(t.total) total FROM service_sales t WHERE $w GROUP BY t.payment_method ORDER BY total DESC", $params);
    $rows = q_all(
        "SELECT t.*, u.name AS user,
                (SELECT GROUP_CONCAT(CONCAT(x.name, ' ×', x.qty) ORDER BY x.id SEPARATOR ', ') FROM service_sale_items x WHERE x.service_sale_id = t.id) AS lines_text,
                (SELECT COALESCE(SUM(x.qty * x.unit_cost),0) FROM service_sale_items x WHERE x.service_sale_id = t.id) AS cost
         FROM service_sales t LEFT JOIN users u ON u.id = t.user_id WHERE $w ORDER BY t.id DESC LIMIT 300", $params
    );
}

/* ---------------- Price list ---------------- */
$priceList = [];
if ($tab === 'prices') {
    $priceList = q_all(
        "SELECT s.*, (SELECT COALESCE(SUM(i.qty),0) FROM service_sale_items i JOIN service_sales t ON t.id = i.service_sale_id
                      WHERE i.service_id = s.id AND t.done_at >= :m) AS month_qty
         FROM services s ORDER BY s.active DESC, s.sort_order, s.name", [':m' => date('Y-m-01')]
    );
}

render_layout('Copy, Print & Services', 'services', function () use (
    $tab, $isAdmin, $groups, $todayTotals, $noPrice, $services, $last,
    $presets, $range, $from, $to, $term, $grpFilter, $rows, $sum, $byService, $byMethod, $priceList
) {
    $tabUrl = fn(string $t) => 'index.php?page=services' . ($t === 'record' ? '' : '&tab=' . $t);
    ?>
    <div class="page-actions">
        <div class="seg-tabs">
            <a class="seg-tab<?= $tab === 'record' ? ' active' : '' ?>" href="<?= h($tabUrl('record')) ?>"><?= icon('plus') ?> Record service</a>
            <a class="seg-tab<?= $tab === 'history' ? ' active' : '' ?>" href="<?= h($tabUrl('history')) ?>"><?= icon('receipt') ?> History<span class="seg-n"><?= (int)$todayTotals['n'] ?></span></a>
            <a class="seg-tab<?= $tab === 'prices' ? ' active' : '' ?>" href="<?= h($tabUrl('prices')) ?>"><?= icon('tag') ?> Price list<?php if ($noPrice > 0): ?><span class="seg-n late" title="Services without a price"><?= $noPrice ?></span><?php endif; ?></a>
        </div>
        <div class="spacer"></div>
        <div class="svc-today"><span>Today</span><strong><?= money($todayTotals['revenue']) ?></strong><small><?= (int)$todayTotals['n'] ?> ticket(s) · <?= (int)$todayTotals['qty'] ?> unit(s)</small></div>
    </div>

    <?php if ($noPrice > 0 && $tab !== 'history'): ?>
        <div class="banner banner-warn"><?= icon('alert') ?><div>
            <strong><?= $noPrice ?> service(s) have no price yet.</strong>
            <?= $isAdmin
                ? 'Set your own prices in the <a class="link" href="index.php?page=services&tab=prices">Price list</a> so staff do not have to type them each time.'
                : 'Type the price on the ticket, or ask the administrator to set it in the Price list.' ?>
        </div></div>
    <?php endif; ?>

    <?php if ($tab === 'record'): ?>
        <?php if ($last): ?>
            <div class="banner banner-success"><?= icon('check') ?><div><strong><?= h($last['ref_no']) ?> saved</strong> — <?= money($last['total']) ?> (<?= h($last['payment_method']) ?>).</div>
                <a class="btn btn-primary btn-sm" target="_blank" href="print.php?type=service&id=<?= (int)$last['id'] ?>"><?= icon('printer') ?> Print receipt</a></div>
        <?php endif; ?>

        <form method="post" action="actions/service.php" id="svcForm" class="pos" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="op" value="create">

            <section class="pos-products card">
                <div class="pos-search">
                    <div class="input-icon"><?= icon('search') ?><input type="search" id="svcSearch" placeholder="Search service: photocopy, print, scan, lamination, passport photo, ID card…" autofocus></div>
                </div>
                <div class="chips" id="svcGroups">
                    <button type="button" class="chip active" data-grp="">All <span class="chip-n"><?= count($services) ?></span></button>
                    <?php
                    $counts = array_count_values(array_column($services, 'grp'));
                    foreach ($groups as $k => $g):
                        if (empty($counts[$k])) continue; ?>
                        <button type="button" class="chip" data-grp="<?= h($k) ?>"><?= icon($g['icon']) ?> <?= h($g['label']) ?> <span class="chip-n"><?= (int)$counts[$k] ?></span></button>
                    <?php endforeach; ?>
                </div>
                <div class="pos-grid" id="svcGrid"></div>
                <div class="empty hidden" id="svcEmpty">
                    <div class="empty-icon"><?= icon('printer') ?></div>
                    <h4>No services found</h4>
                    <p><?= $isAdmin ? 'Add services in the <a class="link" href="index.php?page=services&tab=prices">Price list</a>.' : 'Ask the administrator to add services to the Price list.' ?></p>
                </div>
            </section>

            <section class="pos-cart card">
                <div class="card-head"><h3><?= icon('receipt') ?> Service ticket</h3><button type="button" class="btn btn-ghost btn-sm" id="svcClear">Clear</button></div>
                <div class="cart-lines" id="svcLines">
                    <div class="cart-empty" id="svcCartEmpty"><?= icon('printer') ?><p>Tap a service, then set how many pages, copies or photos.</p></div>
                </div>

                <div class="cart-section">
                    <div class="form-grid cols-2">
                        <label class="field"><span>Customer name (optional)</span><input name="customer_name" maxlength="150" placeholder="Walk-in"></label>
                        <label class="field"><span>Phone (optional)</span><input name="customer_phone" maxlength="50" placeholder="063…"></label>
                    </div>
                </div>

                <div class="cart-totals">
                    <div><span>Subtotal</span><strong id="sSubtotal">0.00</strong></div>
                    <div class="total-input"><span>Discount</span><input type="number" step="0.01" min="0" name="discount" id="sDiscount" value="0"></div>
                    <div class="grand"><span>Total</span><strong id="sTotal">0.00</strong></div>
                </div>

                <div class="cart-section">
                    <div class="form-grid cols-2">
                        <label class="field"><span>Payment method</span>
                            <select name="payment_method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select>
                        </label>
                        <label class="field"><span>Money received</span><input type="number" step="0.01" min="0" id="sGiven" placeholder="For change"></label>
                    </div>
                    <div class="change-line" id="sChange"></div>
                    <label class="field"><span>Note (optional)</span><input name="notes" maxlength="255" placeholder="e.g. school exam papers · double-sided"></label>
                </div>

                <button type="submit" class="btn btn-primary btn-lg btn-block" id="svcSubmit" disabled><?= icon('check') ?> Save service</button>
            </section>
        </form>

        <template id="svcLineTpl">
            <div class="cart-line">
                <input type="hidden" name="service_id[]">
                <div class="cl-top">
                    <div class="cl-name"><strong></strong><small></small></div>
                    <button type="button" class="icon-btn sm" data-remove aria-label="Remove"><?= icon('trash') ?></button>
                </div>
                <div class="cl-bottom">
                    <div class="qty">
                        <button type="button" data-dec><?= icon('minus') ?></button>
                        <input type="number" name="qty[]" min="1" value="1">
                        <button type="button" data-inc><?= icon('plus') ?></button>
                    </div>
                    <label class="cl-price"><span>Price</span><input type="number" name="price[]" step="0.01" min="0" required></label>
                    <strong class="cl-total"></strong>
                </div>
                <div class="svc-quick"></div>
            </div>
        </template>

        <script>
        (function () {
            const services = <?= json_encode($services, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
            const groups = <?= json_encode(array_map(fn($g) => ['label' => $g['label'], 'tone' => $g['tone'], 'icon' => icon($g['icon'])], $groups), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
            const cur = APP.currency;
            const fmt = n => cur + (Math.round(n * 100) / 100).toFixed(2);
            const sls = n => APP.slsFmt(n);
            const both = n => esc(fmt(n)) + (sls(n) ? '<span class="sls-sub">' + esc(sls(n)) + '</span>' : '');
            const bothTxt = n => fmt(n) + (sls(n) ? ' (' + sls(n) + ')' : '');
            const grid = document.getElementById('svcGrid');
            const search = document.getElementById('svcSearch');
            const lines = document.getElementById('svcLines');
            const tpl = document.getElementById('svcLineTpl');
            let grp = '';
            const plural = (u, q) => q === 1 ? u : (u === 'copy' ? 'copies' : u + 's');
            function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

            function render() {
                const t = search.value.trim().toLowerCase();
                const list = services.filter(s => (!grp || s.grp === grp) && (!t || (s.name + ' ' + (groups[s.grp] || {}).label).toLowerCase().includes(t)));
                grid.innerHTML = list.map(s => {
                    const g = groups[s.grp] || groups.other;
                    const p = +s.price;
                    return `<button type="button" class="pos-item svc-item svc-${esc(g.tone)}" data-id="${s.id}">
                        <span class="pos-item-top"><span class="pi-icon">${g.icon}</span><span class="pi-stock svc-unit">per ${esc(s.unit)}</span></span>
                        <strong>${esc(s.name)}</strong><small>${esc(g.label)}</small>
                        <span class="pi-price">${p > 0 ? fmt(p) + '<em>/' + esc(s.unit) + '</em>' + (sls(p) ? '<em class="pi-sls">' + esc(sls(p)) + '</em>' : '') : '<em class="svc-noprice">no price — type it</em>'}</span>
                    </button>`;
                }).join('');
                document.getElementById('svcEmpty').classList.toggle('hidden', list.length > 0);
            }

            function add(id) {
                const s = services.find(x => String(x.id) === String(id));
                if (!s) return;
                const existing = lines.querySelector(`.cart-line[data-id="${s.id}"]`);
                if (existing) {
                    const q = existing.querySelector('input[name="qty[]"]');
                    q.value = +q.value + 1; totals(); return;
                }
                const n = tpl.content.firstElementChild.cloneNode(true);
                n.dataset.id = s.id;
                n.dataset.unit = s.unit;
                n.querySelector('input[name="service_id[]"]').value = s.id;
                n.querySelector('.cl-name strong').textContent = s.name;
                const price = n.querySelector('input[name="price[]"]');
                price.value = +s.price > 0 ? (+s.price).toFixed(2) : '';
                // Quick quantity buttons for things counted in pages / copies
                if (['page', 'copy', 'side', 'photo', 'sheet', 'card'].includes(s.unit)) {
                    n.querySelector('.svc-quick').innerHTML = [5, 10, 20, 50, 100].map(v => `<button type="button" class="chip" data-set="${v}">${v}</button>`).join('');
                }
                lines.appendChild(n);
                totals();
                const q = n.querySelector('input[name="qty[]"]');
                (price.value === '' ? price : q).focus();
                q.select && q.select();
            }

            function totals() {
                let sub = 0;
                lines.querySelectorAll('.cart-line').forEach(l => {
                    const qi = l.querySelector('input[name="qty[]"]');
                    const q = Math.max(1, parseInt(qi.value || '1', 10));
                    if (document.activeElement !== qi) qi.value = q;
                    const pr = Math.max(0, parseFloat(l.querySelector('input[name="price[]"]').value || '0'));
                    l.querySelector('.cl-total').innerHTML = both(q * pr);
                    l.querySelector('.cl-name small').textContent = q + ' ' + plural(l.dataset.unit, q) + ' × ' + fmt(pr);
                    sub += q * pr;
                });
                const disc = Math.min(sub, Math.max(0, parseFloat(document.getElementById('sDiscount').value || '0')));
                const total = sub - disc;
                document.getElementById('sSubtotal').innerHTML = both(sub);
                document.getElementById('sTotal').innerHTML = both(total);
                const given = document.getElementById('sGiven');
                const cl = document.getElementById('sChange');
                if (given.value === '' || !sub) { cl.textContent = ''; cl.className = 'change-line'; }
                else if (+given.value >= total) { cl.textContent = 'Change to give back: ' + bothTxt(+given.value - total); cl.className = 'change-line ok'; }
                else { cl.textContent = 'Not enough: ' + bothTxt(total - +given.value) + ' more needed'; cl.className = 'change-line warn'; }
                const has = !!lines.querySelector('.cart-line');
                document.getElementById('svcCartEmpty').classList.toggle('hidden', has);
                document.getElementById('svcSubmit').disabled = !has;
            }

            grid.addEventListener('click', e => { const b = e.target.closest('.svc-item'); if (b) add(b.dataset.id); });
            search.addEventListener('input', render);
            search.addEventListener('keydown', e => {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                const first = grid.querySelector('.svc-item');
                if (first) add(first.dataset.id);
                search.value = ''; render();
            });
            document.getElementById('svcGroups').addEventListener('click', e => {
                const b = e.target.closest('.chip'); if (!b) return;
                document.querySelectorAll('#svcGroups .chip').forEach(c => c.classList.remove('active'));
                b.classList.add('active'); grp = b.dataset.grp; render();
            });
            lines.addEventListener('click', e => {
                const l = e.target.closest('.cart-line'); if (!l) return;
                const q = l.querySelector('input[name="qty[]"]');
                if (e.target.closest('[data-inc]')) q.value = +q.value + 1;
                if (e.target.closest('[data-dec]')) q.value = Math.max(1, +q.value - 1);
                const set = e.target.closest('[data-set]'); if (set) q.value = set.dataset.set;
                if (e.target.closest('[data-remove]')) l.remove();
                totals();
            });
            lines.addEventListener('input', totals);
            lines.addEventListener('focusout', totals);
            document.getElementById('sDiscount').addEventListener('input', totals);
            document.getElementById('sGiven').addEventListener('input', totals);
            document.getElementById('svcClear').addEventListener('click', () => { lines.querySelectorAll('.cart-line').forEach(l => l.remove()); totals(); });
            document.getElementById('svcForm').addEventListener('submit', e => {
                const missing = [...lines.querySelectorAll('.cart-line')].find(l => !(parseFloat(l.querySelector('input[name="price[]"]').value) > 0));
                if (missing) { e.preventDefault(); showToast('Enter a price for ' + missing.querySelector('.cl-name strong').textContent, 'warning'); missing.querySelector('input[name="price[]"]').focus(); return; }
                document.getElementById('svcSubmit').disabled = true;
            });
            render(); totals();
        })();
        </script>

    <?php elseif ($tab === 'history'): ?>
        <?php $query = ['page' => 'services', 'tab' => 'history', 'from' => $from, 'to' => $to, 'q' => $term, 'grp' => $grpFilter]; ?>
        <div class="page-actions">
            <div class="chips">
                <?php foreach ($presets as $k => [$label]): ?>
                    <a class="chip<?= $range === $k ? ' active' : '' ?>" href="index.php?<?= h(http_build_query(['range' => $k] + $query)) ?>"><?= h($label) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <form class="card filter-card svc-filter" method="get">
            <input type="hidden" name="page" value="services"><input type="hidden" name="tab" value="history">
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Ticket no., customer, phone, service"></div>
            <select name="grp">
                <option value="">All services</option>
                <?php foreach ($groups as $k => $g): ?><option value="<?= h($k) ?>" <?= $grpFilter === $k ? 'selected' : '' ?>><?= h($g['label']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
            <a class="btn btn-ghost" href="index.php?page=services&tab=history">Reset</a>
        </form>

        <div class="stat-strip">
            <div><span>Tickets</span><strong><?= (int)$sum['n'] ?></strong></div>
            <div><span>Units (pages, copies…)</span><strong><?= number_format($sum['qty']) ?></strong></div>
            <div><span>Total received</span><strong class="text-green"><?= money($sum['revenue']) ?></strong></div>
            <?php if ($sum['discount'] > 0): ?><div><span>Discounts</span><strong><?= money($sum['discount']) ?></strong></div><?php endif; ?>
            <?php if ($isAdmin): ?><div><span>Profit</span><strong class="text-green"><?= money($sum['revenue'] - $sum['cost']) ?></strong></div><?php endif; ?>
            <?php foreach ($byMethod as $m): ?><div><span><?= h($m['m']) ?></span><strong><?= money($m['total']) ?></strong></div><?php endforeach; ?>
        </div>

        <div class="card">
            <div class="card-head"><h3><?= icon('chart') ?> By service</h3><span class="muted small">How many copies, pages and jobs in this period</span></div>
            <?php if (!$byService): ?>
                <p class="card-body muted">Nothing yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Service</th><th class="num">Qty</th><th class="num">Amount</th></tr></thead>
                        <tbody>
                        <?php foreach ($byService as $s): ?>
                            <tr>
                                <td><?= h($s['name']) ?><div class="muted small"><?= h(service_group_label($s['grp'])) ?><?= $isAdmin ? ' · profit ' . money($s['profit']) : '' ?></div></td>
                                <td class="num"><?= number_format((int)$s['qty']) ?> <span class="muted small"><?= h(service_unit_label($s['unit'], (int)$s['qty'])) ?></span></td>
                                <td class="num strong"><?= money($s['revenue']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <?php if (!$rows): ?>
                <?php empty_state('printer', 'No services in this period', 'Record photocopies, printing and other services in the Record service tab.', '<a class="btn btn-primary btn-sm" href="index.php?page=services">' . icon('plus') . ' Record service</a>'); ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Ticket</th><th>Time</th><th>Customer</th><th>Services</th><th class="num">Total</th><th>Paid by</th><?php if ($isAdmin): ?><th class="num">Profit</th><?php endif; ?><th>By</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $t): ?>
                            <tr>
                                <td class="nowrap strong"><?= h($t['ref_no']) ?></td>
                                <td class="nowrap"><?= h(fmt_date($t['done_at'], 'd M')) ?><div class="muted small"><?= h(date('H:i', strtotime($t['done_at']))) ?></div></td>
                                <td><?= h($t['customer_name'] ?: 'Walk-in') ?><div class="muted small"><?= h($t['customer_phone'] ?? '') ?></div></td>
                                <td class="clip" title="<?= h($t['lines_text']) ?>"><?= h($t['lines_text']) ?><?php if ($t['notes']): ?><div class="muted small"><?= h($t['notes']) ?></div><?php endif; ?></td>
                                <td class="num strong"><?= money($t['total']) ?><?php if ((float)$t['discount'] > 0): ?><div class="muted small">− <?= money($t['discount']) ?></div><?php endif; ?></td>
                                <td class="muted"><?= h($t['payment_method']) ?></td>
                                <?php if ($isAdmin): ?><td class="num text-green"><?= money((float)$t['total'] - (float)$t['cost']) ?></td><?php endif; ?>
                                <td class="muted"><?= h($t['user'] ?? '—') ?></td>
                                <td class="actions">
                                    <a class="icon-btn" title="Print receipt" target="_blank" href="print.php?type=service&id=<?= (int)$t['id'] ?>"><?= icon('printer') ?></a>
                                    <?php if ($isAdmin): ?>
                                        <form method="post" action="actions/service.php" data-confirm="Void <?= h($t['ref_no']) ?> (<?= h(money($t['total'])) ?>)? It will be removed from the Daily Sheet and the reports.">
                                            <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                            <button class="icon-btn danger" title="Void"><?= icon('trash') ?></button>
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

    <?php else: /* prices */ ?>
        <div class="page-actions">
            <p class="muted">Prices are per unit (page, copy, photo, card, job …). <?= $isAdmin ? 'The optional cost per unit (paper, toner, ink) is used to work out profit.' : 'Only the administrator can change the price list.' ?></p>
            <div class="spacer"></div>
            <?php if ($isAdmin): ?><button class="btn btn-primary" data-modal-open="svc-add"><?= icon('plus') ?> Add service</button><?php endif; ?>
        </div>
        <div class="card">
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Service</th><th>Group</th><th>Unit</th><th class="num">Price</th><?php if ($isAdmin): ?><th class="num">Cost</th><th class="num">Profit / unit</th><?php endif; ?><th class="num">This month</th><th>Status</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($priceList as $s): $g = $groups[$s['grp']] ?? $groups['other']; ?>
                        <tr class="<?= (int)$s['active'] ? '' : 'faded' ?>">
                            <td class="strong"><?= h($s['name']) ?></td>
                            <td><span class="svc-dot svc-<?= h($g['tone']) ?>"></span><?= h($g['label']) ?></td>
                            <td class="muted"><?= h($s['unit']) ?></td>
                            <td class="num strong"><?= (float)$s['price'] > 0 ? money($s['price']) : '<span class="text-amber">not set</span>' ?></td>
                            <?php if ($isAdmin): ?>
                                <td class="num muted"><?= (float)$s['cost'] > 0 ? money($s['cost']) : '—' ?></td>
                                <td class="num <?= (float)$s['price'] - (float)$s['cost'] >= 0 ? 'text-green' : 'text-red' ?>"><?= (float)$s['price'] > 0 ? money((float)$s['price'] - (float)$s['cost']) : '—' ?></td>
                            <?php endif; ?>
                            <td class="num"><?= number_format((int)$s['month_qty']) ?></td>
                            <td><?= (int)$s['active'] ? badge('Active', 'green') : badge('Hidden', 'slate') ?></td>
                            <?php if ($isAdmin): ?>
                                <td class="actions">
                                    <button class="icon-btn" title="Edit" data-modal-open="svc-edit" data-fill='<?= h(json_encode(['id' => (int)$s['id'], 'name' => $s['name'], 'grp' => $s['grp'], 'unit' => $s['unit'], 'price' => $s['price'], 'cost' => $s['cost'], 'sort_order' => (int)$s['sort_order'], 'active' => (int)$s['active']])) ?>'><?= icon('edit') ?></button>
                                    <form method="post" action="actions/service.php" data-confirm="Delete the service “<?= h($s['name']) ?>”? Past tickets keep their lines. Tip: edit it and untick Active to hide it instead.">
                                        <?= csrf_field() ?><input type="hidden" name="op" value="price_delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <button class="icon-btn danger" title="Delete"><?= icon('trash') ?></button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ($isAdmin): ?>
            <?php foreach (['add' => 'Add service', 'edit' => 'Edit service'] as $mode => $title): ?>
                <?php modal_start('svc-' . $mode, $title); ?>
                <form method="post" action="actions/service.php" class="modal-body" autocomplete="off">
                    <?= csrf_field() ?><input type="hidden" name="op" value="price_save"><input type="hidden" name="id" value="0">
                    <div class="form-grid cols-2">
                        <label class="field span-2"><span>Service name *</span><input name="name" required maxlength="120" placeholder="e.g. Photocopy A4 — black & white"></label>
                        <label class="field"><span>Group</span>
                            <select name="grp"><?php foreach ($groups as $k => $g): ?><option value="<?= h($k) ?>"><?= h($g['label']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Charged per</span>
                            <select name="unit"><?php foreach (service_units() as $k => $u): ?><option value="<?= h($k) ?>"><?= h($u) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Price per unit *</span><input type="number" name="price" step="0.01" min="0" required></label>
                        <label class="field"><span>Cost per unit (optional)</span><input type="number" name="cost" step="0.01" min="0" value="0" placeholder="paper + toner"></label>
                        <label class="field"><span>Order in the list</span><input type="number" name="sort_order" step="1" value="0"></label>
                        <?php if ($mode === 'edit'): ?><label class="check"><input type="checkbox" name="active" value="1"><span>Active (shown when recording)</span></label><?php endif; ?>
                    </div>
                    <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
                </form>
                <?php modal_end(); ?>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php
});
