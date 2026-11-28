<?php
declare(strict_types=1);

$date = valid_date(get_string('date')) ?: date('Y-m-d');
if ($date > date('Y-m-d')) {
    $date = date('Y-m-d');
}
$data = daily_sheet_data($date);
$canEdit = ds_can_edit($data);
$prev = date('Y-m-d', strtotime($date . ' -1 day'));
$next = date('Y-m-d', strtotime($date . ' +1 day'));
$isToday = $date === date('Y-m-d');
$recent = q_all('SELECT ds.*, u.name AS closed_by_name FROM daily_sheets ds LEFT JOIN users u ON u.id = ds.closed_by ORDER BY ds.sheet_date DESC LIMIT 10');
$methods = payment_methods();

/** One section card (lines + add form). */
$renderSection = function (string $key, array $sec, bool $compact = false) use ($data, $canEdit, $methods, $date) {
    ?>
    <section class="ds-sec" id="sec-<?= h($key) ?>">
        <header class="ds-sec-head">
            <h3><?= icon($sec['icon']) ?> <?= h($sec['label']) ?></h3>
            <strong class="ds-sec-total"><?= money($sec['total']) ?></strong>
        </header>
        <?php if (!$compact): ?><p class="ds-hint"><?= h($sec['hint']) ?><?php if ($key === 'service' && $date === date('Y-m-d')): ?> · <a class="link" href="index.php?page=services"><?= icon('plus') ?> Record service</a><?php endif; ?></p><?php endif; ?>
        <div class="ds-lines">
            <?php if (!$sec['lines']): ?>
                <div class="ds-empty">Nothing yet</div>
            <?php else: ?>
                <table>
                    <thead><tr><th>Item</th><?php if ($sec['qty']): ?><th class="num">Qty</th><?php endif; ?><th class="num">Price</th><?php if ($sec['qty']): ?><th class="num">Total</th><?php endif; ?><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($sec['lines'] as $l): ?>
                        <tr>
                            <td>
                                <span class="ds-item"><?= h($l['item']) ?></span>
                                <span class="ds-meta">
                                    <?php if ($l['source'] === 'pos'): ?><a class="ds-src ds-pos" href="<?= h($l['link']) ?>">POS · <?= h($l['ref']) ?></a>
                                    <?php elseif ($l['source'] === 'service'): ?><a class="ds-src ds-pos" href="<?= h($l['link']) ?>">Services · <?= h($l['ref']) ?></a>
                                    <?php else: ?><span class="ds-src ds-man">Written<?= $l['note'] ? ' · ' . h($l['note']) : '' ?></span><?php endif; ?>
                                    <span class="ds-method"><?= h($l['method']) ?></span>
                                </span>
                            </td>
                            <?php if ($sec['qty']): ?><td class="num"><?= (int)$l['qty'] ?></td><?php endif; ?>
                            <td class="num"><?= money($l['price']) ?></td>
                            <?php if ($sec['qty']): ?><td class="num strong"><?= money($l['total']) ?></td><?php endif; ?>
                            <td class="ds-x">
                                <?php if ($canEdit && $l['source'] === 'manual' && (has_role('admin') || ($l['user_id'] ?? 0) === user_id())): ?>
                                    <form method="post" action="actions/daily_sheet.php" data-confirm="Remove “<?= h($l['item']) ?>” from the sheet?">
                                        <?= csrf_field() ?><input type="hidden" name="op" value="delete_item"><input type="hidden" name="date" value="<?= h($date) ?>"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                        <button class="icon-btn" title="Remove"><?= icon('x') ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php if ($canEdit): ?>
            <form class="ds-add<?= $sec['qty'] ? ' with-qty' : '' ?>" method="post" action="actions/daily_sheet.php" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="op" value="add_item"><input type="hidden" name="date" value="<?= h($date) ?>"><input type="hidden" name="section" value="<?= h($key) ?>">
                <input name="item" maxlength="150" required placeholder="<?= $key === 'commission' ? 'Commission from…' : ($key === 'service' ? 'e.g. Photocopy A4' : 'Item sold without the POS') ?>" class="ds-in-item">
                <?php if ($sec['qty']): ?><input type="number" name="qty" value="1" min="1" step="1" class="ds-in-qty" title="Qty"><?php endif; ?>
                <input type="number" name="price" min="0.01" step="0.01" required placeholder="<?= $sec['qty'] ? 'Price' : 'Amount' ?>" class="ds-in-price">
                <?php if ($sec['cost']): ?><input type="number" name="cost" min="0" step="0.01" placeholder="Cost" class="ds-in-cost" title="What it cost the shop (optional, for profit)"><?php endif; ?>
                <select name="method" class="ds-in-method" title="Paid by"><?php foreach ($methods as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select>
                <button class="btn btn-primary btn-sm" title="Add"><?= icon('plus') ?><span class="hide-sm">Add</span></button>
            </form>
        <?php endif; ?>
    </section>
    <?php
};

render_layout('Daily Sheet', 'daily_sheet', function () use ($data, $date, $prev, $next, $isToday, $canEdit, $recent, $methods, $renderSection) {
    $S = $data['sections'];
    $sheet = $data['sheet'];
    $diff = $data['difference'];
    ?>
    <div class="page-actions ds-toolbar">
        <a class="btn btn-light" href="index.php?page=daily_sheet&date=<?= h($prev) ?>" title="Previous day"><?= icon('arrow-left') ?></a>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="daily_sheet">
            <input type="date" name="date" value="<?= h($date) ?>" max="<?= h(date('Y-m-d')) ?>" onchange="this.form.submit()">
        </form>
        <?php if (!$isToday): ?>
            <a class="btn btn-light" href="index.php?page=daily_sheet&date=<?= h($next) ?>" title="Next day"><?= icon('arrow-right') ?></a>
            <a class="chip" href="index.php?page=daily_sheet">Today</a>
        <?php endif; ?>
        <div class="spacer"></div>
        <?php if ($data['closed']): ?>
            <?= badge('Closed', 'green') ?>
        <?php else: ?>
            <?= badge($sheet['exists'] ? 'Open' : 'Not started', 'amber') ?>
        <?php endif; ?>
        <a class="btn btn-light" target="_blank" href="print.php?type=daily_sheet&date=<?= h($date) ?>"><?= icon('printer') ?> Print sheet</a>
    </div>

    <div class="ds-title">
        <div>
            <h2>Daily Sheet</h2>
            <p class="muted"><?= h(fmt_date($date, 'l, d F Y')) ?><?= $isToday ? ' · today' : '' ?></p>
        </div>
        <?php if ($data['closed']): ?>
            <p class="muted small">Closed by <strong><?= h($sheet['closed_by_name'] ?? '—') ?></strong> · <?= h(fmt_datetime($sheet['closed_at'])) ?></p>
        <?php endif; ?>
    </div>

    <?php if ($data['changed_since_close']): ?>
        <div class="banner banner-warn"><?= icon('alert') ?> Something was changed after this day was closed (net was <?= money($sheet['net_total']) ?>, now <?= money($data['net']) ?>). An administrator can reopen and close the day again to update it.</div>
    <?php endif; ?>

    <div class="ds-kpis">
        <div class="ds-kpi"><span>Total income</span><strong><?= money($data['income_total']) ?></strong><small>Sales + services + commissions</small></div>
        <div class="ds-kpi"><span>Kharashaad &amp; bought</span><strong class="text-red"><?= money($data['out_total']) ?></strong><small>Expenses + stock bought (paid)</small></div>
        <div class="ds-kpi strong-kpi"><span>Net — should be in hand</span><strong><?= money($data['net']) ?></strong><small>All money boxes together<?php $lnk = $data['loans_in'] - $data['loans_out']; ?><?= abs($lnk) >= 0.01 ? ' · loans ' . ($lnk > 0 ? '+' : '') . money($lnk) : '' ?></small></div>
        <div class="ds-kpi"><span>Counted (ZD…K:H)</span><strong><?= $data['counted_any'] ? money($data['counted_total']) : '—' ?></strong><small><?= $data['rate'] > 0 ? 'Rate ' . number_format($data['rate']) . ' Sh = $1' : 'No shilling rate yet' ?></small></div>
        <div class="ds-kpi <?= !$data['counted_any'] ? '' : (abs($diff) < 0.01 ? 'ok' : ($diff > 0 ? 'over' : 'short')) ?>">
            <span>Difference</span>
            <strong><?= $data['counted_any'] ? ($diff > 0 ? '+' : '') . money($diff) : '—' ?></strong>
            <small><?= !$data['counted_any'] ? 'Count the money below' : (abs($diff) < 0.01 ? 'Matches exactly' : ($diff > 0 ? 'Money over' : 'Money short')) ?></small>
        </div>
    </div>

    <div class="ds-sheet">
        <div class="ds-col-left">
            <div class="card ds-card">
                <div class="ds-split">
                    <?php $renderSection('device', $S['device']); ?>
                    <?php $renderSection('accessory', $S['accessory']); ?>
                </div>
            </div>
            <div class="card ds-card">
                <div class="ds-split">
                    <?php $renderSection('book', $S['book']); ?>
                    <?php $renderSection('stationery', $S['stationery']); ?>
                </div>
            </div>

            <div class="card ds-card" id="sec-expenses">
                <section class="ds-sec">
                    <header class="ds-sec-head">
                        <h3><?= icon('wallet') ?> Kharashaad <span class="muted small">(expenses)</span></h3>
                        <strong class="ds-sec-total text-red"><?= money($data['expenses_total']) ?></strong>
                    </header>
                    <div class="ds-lines">
                        <?php if (!$data['expenses']): ?><div class="ds-empty">No expenses</div><?php else: ?>
                            <table><tbody>
                            <?php foreach ($data['expenses'] as $e): ?>
                                <tr>
                                    <td><span class="ds-item"><?= h($e['description'] ?: $e['category']) ?></span><span class="ds-meta"><span class="ds-src ds-man"><?= h($e['category']) ?><?= $e['user'] ? ' · ' . h($e['user']) : '' ?></span><span class="ds-method"><?= h($e['method']) ?></span></span></td>
                                    <td class="num strong"><?= money($e['amount']) ?></td>
                                    <td class="ds-x">
                                        <?php if ($canEdit && has_role('admin')): ?>
                                            <form method="post" action="actions/daily_sheet.php" data-confirm="Delete this expense?">
                                                <?= csrf_field() ?><input type="hidden" name="op" value="delete_expense"><input type="hidden" name="date" value="<?= h($date) ?>"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                                                <button class="icon-btn" title="Delete"><?= icon('x') ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody></table>
                        <?php endif; ?>
                    </div>
                    <?php if ($canEdit): ?>
                        <form class="ds-add expense" method="post" action="actions/daily_sheet.php" autocomplete="off">
                            <?= csrf_field() ?><input type="hidden" name="op" value="add_expense"><input type="hidden" name="date" value="<?= h($date) ?>">
                            <input name="description" maxlength="255" placeholder="What was it for?" class="ds-in-item">
                            <select name="category" title="Category"><?php foreach (expense_categories() as $c): ?><option><?= h($c) ?></option><?php endforeach; ?></select>
                            <input type="number" name="amount" min="0.01" step="0.01" required placeholder="Amount" class="ds-in-price">
                            <select name="method" class="ds-in-method" title="Paid by"><?php foreach ($methods as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select>
                            <button class="btn btn-primary btn-sm"><?= icon('plus') ?><span class="hide-sm">Add</span></button>
                        </form>
                    <?php endif; ?>
                </section>
            </div>

            <?php if ($data['bought']): ?>
                <div class="card ds-card">
                    <section class="ds-sec">
                        <header class="ds-sec-head">
                            <h3><?= icon('cash-in') ?> Stock &amp; devices bought (paid)</h3>
                            <strong class="ds-sec-total text-red"><?= money($data['bought_total']) ?></strong>
                        </header>
                        <div class="ds-lines"><table><tbody>
                            <?php foreach ($data['bought'] as $b): ?>
                                <tr><td><span class="ds-item"><?= h($b['party'] ?: ($b['source'] === 'customer' ? 'Customer' : 'Supplier')) ?></span><span class="ds-meta"><?php if (has_role('admin')): ?><a class="ds-src ds-pos" href="index.php?page=purchase_view&id=<?= (int)$b['id'] ?>"><?= h($b['ref_no']) ?></a><?php else: ?><span class="ds-src ds-man"><?= h($b['ref_no']) ?></span><?php endif; ?><span class="ds-method"><?= h($b['method']) ?></span></span></td><td class="num strong"><?= money($b['amount']) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    </section>
                </div>
            <?php endif; ?>

            <?php if ($data['loans'] || can_view('loans')): ?>
                <div class="card ds-card" id="sec-loans">
                    <section class="ds-sec">
                        <header class="ds-sec-head">
                            <h3><?= icon('money') ?> Loans <span class="muted small">(deyn)</span></h3>
                            <?php $ln = $data['loans_in'] - $data['loans_out']; ?>
                            <strong class="ds-sec-total <?= $ln < 0 ? 'text-red' : ($ln > 0 ? 'text-green' : '') ?>"><?= $ln > 0 ? '+' : '' ?><?= money($ln) ?></strong>
                        </header>
                        <p class="ds-hint">Money lent or borrowed today and loan repayments. Goods given on credit are not money, so they are not here.</p>
                        <div class="ds-lines">
                            <?php if (!$data['loans']): ?><div class="ds-empty">No loan money today</div><?php else: ?>
                                <table><tbody>
                                <?php foreach ($data['loans'] as $l): ?>
                                    <tr>
                                        <td><span class="ds-item"><?= h($l['item']) ?></span><span class="ds-meta"><a class="ds-src ds-loan" href="index.php?page=loan_view&id=<?= (int)$l['loan_id'] ?>"><?= h($l['ref']) ?><?= $l['note'] ? ' · ' . h(mb_strimwidth((string)$l['note'], 0, 40, '…')) : '' ?></a><span class="ds-method"><?= h($l['method']) ?></span></span></td>
                                        <td class="num strong <?= $l['in'] ? 'text-green' : 'text-red' ?>"><?= $l['in'] ? '+' : '−' ?> <?= money($l['amount']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody></table>
                            <?php endif; ?>
                        </div>
                        <?php if (can_view('loans')): ?>
                            <div class="ds-add ds-add-link"><a class="link small" href="index.php?page=loans&add=1"><?= icon('plus') ?> Record a loan</a><a class="link small" href="index.php?page=loans"><?= icon('search') ?> Find a loan to receive a payment</a></div>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>
        </div>

        <div class="ds-col-right">
            <div class="card ds-card"><?php $renderSection('printing', $S['printing']); ?></div>
            <div class="card ds-card"><?php $renderSection('service', $S['service']); ?></div>
            <div class="card ds-card"><?php $renderSection('commission', $S['commission']); ?></div>
        </div>
    </div>

    <div class="grid ds-bottom">
        <div class="card" id="sec-count">
            <div class="card-head"><h3><?= icon('money') ?> Money count</h3><span class="muted small">Count what is in each account / drawer at closing</span></div>
            <form class="card-body" method="post" action="actions/daily_sheet.php" id="countForm">
                <?= csrf_field() ?><input type="hidden" name="date" value="<?= h($date) ?>">
                <div class="ds-boxes">
                    <?php foreach ($data['boxes'] as $key => $b): ?>
                        <label class="ds-box <?= $b['cur'] ?>">
                            <b><?= h($b['code']) ?></b>
                            <small><?= h($b['label']) ?></small>
                            <input type="number" name="<?= h($key) ?>" value="<?= $b['value'] != 0 ? h(rtrim(rtrim(number_format($b['value'], 2, '.', ''), '0'), '.')) : '' ?>" min="0" step="<?= $b['cur'] === 'sls' ? '1' : '0.01' ?>" placeholder="0" data-cur="<?= $b['cur'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
                            <em data-eq><?= $b['cur'] === 'sls' ? ($data['rate'] > 0 && $b['value'] ? '≈ ' . money($b['value'] / $data['rate']) : 'Shilling') : 'Dollar' ?></em>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="form-grid cols-3 ds-count-extra">
                    <label class="field"><span>Shilling rate (Sh for $1)</span><input type="number" name="sls_rate" id="slsRate" min="0" step="1" value="<?= $data['rate'] > 0 ? h((string)(float)$data['rate']) : '' ?>" placeholder="e.g. 8500" <?= $canEdit ? '' : 'disabled' ?>></label>
                    <label class="field span-2"><span>Notes</span><input name="notes" maxlength="2000" value="<?= h($sheet['notes'] ?? '') ?>" placeholder="Anything to remember about today" <?= $canEdit ? '' : 'disabled' ?>></label>
                </div>

                <div class="table-wrap">
                    <table class="table ds-check">
                        <thead><tr><th>Account</th><th class="num">System says</th><th class="num">Counted</th><th class="num">Difference</th></tr></thead>
                        <tbody>
                        <?php foreach ($data['channels'] as $ch => $c): ?>
                            <?php if ($ch === 'Other' && abs($c['expected']) < 0.01) continue; ?>
                            <?php $cd = $c['counted'] === null ? null : $c['counted'] - $c['expected']; ?>
                            <tr>
                                <td><strong><?= h($ch) ?></strong> <span class="muted small"><?= $ch === 'Zaad' ? 'ZD + ZK' : ($ch === 'eDahab' ? 'ED + EK' : ($ch === 'Cash' ? 'D:H + K:H' : 'EVC, bank… (not in the boxes)')) ?></span></td>
                                <td class="num"><?= money($c['expected']) ?></td>
                                <td class="num"><?= $c['counted'] === null ? '—' : ($data['counted_any'] ? money($c['counted']) : '—') ?></td>
                                <td class="num strong <?= $cd === null || !$data['counted_any'] ? '' : (abs($cd) < 0.01 ? 'text-green' : 'text-red') ?>"><?= $cd === null || !$data['counted_any'] ? '—' : ($cd > 0 ? '+' : '') . money($cd) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr class="grand"><td>Total</td><td class="num"><?= money($data['net']) ?></td><td class="num"><?= $data['counted_any'] ? money($data['counted_total']) : '—' ?></td><td class="num <?= !$data['counted_any'] ? '' : (abs($diff) < 0.01 ? 'text-green' : 'text-red') ?>"><?= $data['counted_any'] ? ($diff > 0 ? '+' : '') . money($diff) : '—' ?></td></tr></tfoot>
                    </table>
                </div>
                <?php if ($data['need_rate']): ?><p class="text-red small"><?= icon('alert') ?> Enter the shilling rate so the shilling boxes can be added up.</p><?php endif; ?>

                <div class="ds-count-actions">
                    <?php if ($canEdit): ?>
                        <button class="btn btn-light" name="op" value="save_count"><?= icon('check') ?> Save count</button>
                        <button class="btn btn-primary" name="op" value="close" onclick="return confirm('Close <?= h(fmt_date($date)) ?>? After closing, only an administrator can change this day.')"><?= icon('key') ?> Save &amp; close the day</button>
                    <?php elseif ($data['closed'] && has_role('admin')): ?>
                        <button class="btn btn-light" name="op" value="reopen"><?= icon('refresh') ?> Reopen this day</button>
                    <?php elseif ($data['closed']): ?>
                        <span class="muted small">This day is closed. Ask an administrator if something must change.</span>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="card ds-summary">
            <div class="card-head"><h3><?= icon('receipt') ?> Totals</h3></div>
            <div class="card-body sum-lines">
                <?php foreach ($data['sections'] as $k => $s): ?>
                    <div><span><?= h($s['label']) ?></span><span><?= money($s['total']) ?></span></div>
                <?php endforeach; ?>
                <div class="grand"><span>Total income</span><span><?= money($data['income_total']) ?></span></div>
                <?php if ($data['discounts'] > 0): ?><div><span>Discounts given</span><span class="text-red">− <?= money($data['discounts']) ?></span></div><?php endif; ?>
                <?php if ($data['credit'] > 0): ?><div><span>Sold on credit (not paid yet)</span><span class="text-red">− <?= money($data['credit']) ?></span></div><?php endif; ?>
                <?php if ($data['old_balances'] > 0): ?><div><span>Old balances collected</span><span class="text-green">+ <?= money($data['old_balances']) ?></span></div><?php endif; ?>
                <?php if ($data['discounts'] > 0 || $data['credit'] > 0 || $data['old_balances'] > 0): ?>
                    <div class="grand"><span>Money received</span><span><?= money($data['received']) ?></span></div>
                <?php endif; ?>
                <div><span>Kharashaad (expenses)</span><span class="text-red">− <?= money($data['expenses_total']) ?></span></div>
                <?php if ($data['bought_total'] > 0): ?><div><span>Stock / devices bought</span><span class="text-red">− <?= money($data['bought_total']) ?></span></div><?php endif; ?>
                <?php if ($data['loans_in'] > 0): ?><div><span>Loan money in (repaid / borrowed)</span><span class="text-green">+ <?= money($data['loans_in']) ?></span></div><?php endif; ?>
                <?php if ($data['loans_out'] > 0): ?><div><span>Loan money out (lent / paid back)</span><span class="text-red">− <?= money($data['loans_out']) ?></span></div><?php endif; ?>
                <div class="grand ds-net"><span>Net for the day</span><span><?= money($data['net']) ?></span></div>
                <?php if ($data['goods_cost'] > 0): ?>
                    <div class="muted small"><span>Goods profit (sales − cost)</span><span><?= money(array_sum(array_map(fn($k) => $data['sections'][$k]['total'], ['device', 'accessory', 'book', 'stationery', 'printing'])) - $data['goods_cost'] - $data['discounts']) ?></span></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h3><?= icon('calendar') ?> Recent sheets</h3><a class="link small" href="index.php?page=reports">All in Reports →</a></div>
        <?php if (!$recent): ?><p class="card-body muted">No sheets saved yet. The first one is created when you add a line or save the money count.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Date</th><th class="num">Income</th><th class="num">Out</th><th class="num">Net</th><th class="num">Counted</th><th class="num">Difference</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $r): ?>
                    <?php $rd = $r['counted_total'] !== null && $r['net_total'] !== null ? (float)$r['counted_total'] - (float)$r['net_total'] : null; ?>
                    <tr class="<?= $r['sheet_date'] === $date ? 'ds-current' : '' ?>">
                        <td><a class="link strong" href="index.php?page=daily_sheet&date=<?= h($r['sheet_date']) ?>"><?= h(fmt_date($r['sheet_date'], 'D, d M Y')) ?></a></td>
                        <td class="num"><?= $r['income_total'] !== null ? money($r['income_total']) : '<span class="muted">open</span>' ?></td>
                        <td class="num"><?= $r['out_total'] !== null ? money($r['out_total']) : '' ?></td>
                        <td class="num strong"><?= $r['net_total'] !== null ? money($r['net_total']) : '' ?></td>
                        <td class="num"><?= $r['counted_total'] !== null ? money($r['counted_total']) : '' ?></td>
                        <td class="num <?= $rd === null ? '' : (abs($rd) < 0.01 ? 'text-green' : 'text-red') ?>"><?= $rd === null ? '' : ($rd > 0 ? '+' : '') . money($rd) ?></td>
                        <td><?= $r['status'] === 'closed' ? badge('Closed', 'green') : badge('Open', 'amber') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </div>

    <script>
        (function () {
            const rateEl = document.getElementById('slsRate');
            const boxes = document.querySelectorAll('.ds-box input[data-cur="sls"]');
            function refresh() {
                const rate = parseFloat(rateEl && rateEl.value) || 0;
                boxes.forEach(function (inp) {
                    const v = parseFloat(inp.value) || 0;
                    const em = inp.parentElement.querySelector('[data-eq]');
                    if (em) em.textContent = rate > 0 && v > 0 ? '≈ ' + APP.currency + (v / rate).toFixed(2) : 'Shilling';
                });
            }
            if (rateEl) rateEl.addEventListener('input', refresh);
            boxes.forEach(b => b.addEventListener('input', refresh));
        })();
    </script>
    <?php
});
