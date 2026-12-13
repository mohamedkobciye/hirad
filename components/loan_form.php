<?php
declare(strict_types=1);

/**
 * Fields of the "New loan" / "Edit loan" form.
 *
 * @param array $loan      Current values (empty array for a new loan)
 * @param array $customers Rows from loan_customer_options()
 * @param bool  $isEdit    Edit form: the direction cannot be changed any more
 * @param array $items     Item lines of the loan (edit form)
 */
function loan_form_fields(array $loan, array $customers, bool $isEdit = false, array $items = []): void
{
    $dirs = loan_directions();
    $direction = $loan['direction'] ?? 'given';
    $kind = $loan['kind'] ?? 'money';
    $customerId = (int)($loan['customer_id'] ?? 0);
    $partyId = (int)($loan['party_id'] ?? 0);
    $branchId = (int)($loan['branch_id'] ?? 0);
    $categoryId = (int)($loan['category_id'] ?? 0);
    $methods = payment_methods();
    $parties = loan_parties_list();
    // New loan: start on "Institution" when accounts exist (unless a customer was chosen); edit: keep what the loan is
    $who = $partyId > 0 ? 'account' : ($isEdit || $customerId > 0 || !$parties ? 'person' : 'account');
    $categories = loan_categories_list();
    $types = loan_party_types();
    // Branch list for the script: party id => [[id, name], ...]
    $branchMap = [];
    foreach ($parties as $pid => $p) {
        $branchMap[$pid] = array_map(fn($b) => [(int)$b['id'], $b['name']], $p['branches']);
    }
    // An inactive account / branch already on this loan stays selectable
    if ($partyId > 0 && !isset($parties[$partyId])) {
        $old = q_row('SELECT * FROM loan_parties WHERE id = ?', [$partyId]);
        if ($old) {
            $parties[$partyId] = $old + ['branches' => []];
            $branchMap[$partyId] = [];
        }
    }
    if ($branchId > 0 && $partyId > 0 && !in_array($branchId, array_column($branchMap[$partyId] ?? [], 0), true)) {
        $ob = q_row('SELECT id, name FROM loan_branches WHERE id = ?', [$branchId]);
        if ($ob) {
            $branchMap[$partyId][] = [(int)$ob['id'], $ob['name']];
        }
    }
    ?>
    <?php if ($isEdit): ?>
        <input type="hidden" name="direction" value="<?= h($direction) ?>">
        <p class="muted small"><?= loan_direction_badge($direction) ?> <?= h($dirs[$direction]['long']) ?></p>
    <?php else: ?>
        <div class="seg loan-seg" role="radiogroup" aria-label="Loan type">
            <?php foreach ($dirs as $k => $d): ?>
                <label><input type="radio" name="direction" value="<?= h($k) ?>" <?= $direction === $k ? 'checked' : '' ?>><span><?= h($d['long']) ?></span></label>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="seg loan-seg loan-who" role="radiogroup" aria-label="Who">
        <label><input type="radio" name="who_type" value="account" <?= $who === 'account' ? 'checked' : '' ?>><span><?= icon('store') ?> Institution / company / account</span></label>
        <label><input type="radio" name="who_type" value="person" <?= $who === 'person' ? 'checked' : '' ?>><span><?= icon('user') ?> One person (customer)</span></label>
    </div>

    <div class="form-grid cols-2">
        <!-- Institution / company account + branch -->
        <div class="span-2 form-grid cols-2" data-who="account">
            <label class="field">
                <span>Account (institution / company / personal) *</span>
                <select name="party_id" data-party>
                    <option value="">— Choose —</option>
                    <?php foreach ($types as $tk => $t): ?>
                        <?php $inType = array_filter($parties, fn($p) => $p['ptype'] === $tk); ?>
                        <?php if (!$inType) continue; ?>
                        <optgroup label="<?= h($t['plural']) ?>">
                            <?php foreach ($inType as $pid => $p): ?>
                                <option value="<?= (int)$pid ?>" <?= $partyId === (int)$pid ? 'selected' : '' ?>><?= h($p['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                    <option value="new">+ New account…</option>
                </select>
            </label>
            <label class="field" data-branch-wrap>
                <span>Branch</span>
                <select name="branch_id" data-branch data-selected="<?= $branchId ?: '' ?>"></select>
            </label>
            <div class="span-2 form-grid cols-3 hidden" data-new-party>
                <label class="field"><span>New account name *</span><input name="new_party_name" maxlength="150" placeholder="e.g. Orbit International College"></label>
                <label class="field"><span>Type</span><select name="new_party_type"><?php foreach ($types as $tk => $t): ?><option value="<?= h($tk) ?>"><?= h($t['label']) ?></option><?php endforeach; ?></select></label>
                <label class="field"><span>Phone</span><input name="new_party_phone" maxlength="50" placeholder="063…"></label>
            </div>
            <label class="field span-2 hidden" data-new-branch><span>New branch name</span><input name="new_branch_name" maxlength="120" placeholder="e.g. Hargeisa, Burco, Berbera (leave empty if no branches)"></label>
        </div>

        <!-- One person -->
        <label class="field span-2" data-who="person">
            <span><span data-show-dir="given">Borrower (who owes us)</span><span data-show-dir="taken">Lender (who we owe)</span></span>
            <select name="customer_id" data-searchable data-person>
                <option value="">+ New person — type the name below</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $customerId === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name'] . ($c['phone'] ? ' — ' . $c['phone'] : '')) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="span-2 form-grid cols-2" data-new-person data-who="person">
            <label class="field"><span>Name *</span><input name="party_name" maxlength="150" value="<?= h($customerId || $partyId ? '' : ($loan['party_name'] ?? '')) ?>" placeholder="Full name"></label>
            <label class="field"><span>Phone</span><input name="party_phone" maxlength="50" value="<?= h($customerId || $partyId ? '' : ($loan['party_phone'] ?? '')) ?>" placeholder="063…"></label>
            <p class="hint span-2" data-show-dir="given"><?= icon('info') ?> A new borrower is also added to Customers (or matched by phone number).</p>
        </div>

        <label class="field">
            <span>Category</span>
            <select name="category_id" data-loan-cat>
                <option value="">— None —</option>
                <?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $categoryId === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>What was <span data-show-dir="given">given</span><span data-show-dir="taken">received</span>?</span>
            <select name="kind" data-kind>
                <?php foreach (loan_kinds() as $k => $label): ?>
                    <option value="<?= h($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field" data-method>
            <span><span data-show-dir="given">Paid out with</span><span data-show-dir="taken">Received in</span></span>
            <select name="method"><?php foreach ($methods as $m): ?><option <?= ($loan['method'] ?? '') === $m ? 'selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?></select>
        </label>

        <!-- Item lines (like the paper debt register) -->
        <div class="span-2 li-box">
            <div class="li-head">
                <strong><?= icon('layers') ?> Items</strong>
                <span class="muted small">Optional — list what was taken: exam papers, books, ID cards… The amount is added up for you.</span>
            </div>
            <div class="table-wrap">
                <table class="li-table">
                    <thead><tr><th>Category</th><th>Item *</th><th>User / debtor</th><th>Details / pages</th><th class="num">Qty</th><th class="num">Unit price ($)</th><th class="num">Total</th><th></th></tr></thead>
                    <tbody data-li-body>
                    <?php foreach ($items as $it): ?>
                        <?php loan_item_row($categories, $it); ?>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><td colspan="4"><button type="button" class="btn btn-light btn-sm" data-li-add><?= icon('plus') ?> Add line</button></td><td class="num strong" data-li-qty></td><td></td><td class="num strong" data-li-total></td><td></td></tr></tfoot>
                </table>
            </div>
            <template data-li-tpl><?php loan_item_row($categories, []); ?></template>
        </div>

        <label class="field span-2"><span>Description</span><input name="description" maxlength="255" value="<?= h($loan['description'] ?? '') ?>" placeholder="e.g. December exams printing · Cash loan, pay at month end"></label>
        <label class="field"><span>Amount ($) * <small class="muted" data-amount-note></small></span><input type="number" name="amount" step="0.01" min="0.01" required value="<?= isset($loan['amount']) ? h((string)(float)$loan['amount']) : '' ?>"></label>
        <label class="field"><span>Loan date *</span><input type="date" name="loan_date" max="<?= h(date('Y-m-d')) ?>" required value="<?= h($loan['loan_date'] ?? date('Y-m-d')) ?>"></label>
        <label class="field"><span>Due date <small class="muted">(when it should be paid back)</small></span><input type="date" name="due_date" value="<?= h($loan['due_date'] ?? '') ?>"></label>
        <div class="field"><span>Quick due date</span>
            <span class="checks">
                <button type="button" class="chip" data-days="7">+1 week</button>
                <button type="button" class="chip" data-days="14">+2 weeks</button>
                <button type="button" class="chip" data-days="30">+1 month</button>
            </span>
        </div>
        <label class="field span-2"><span>Notes</span><textarea name="notes" rows="2" maxlength="2000" placeholder="Guarantor, agreement, anything to remember"><?= h($loan['notes'] ?? '') ?></textarea></label>
    </div>
    <script type="application/json" data-branch-map><?= json_encode($branchMap, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php
}

/** One editable item line of the loan form. */
function loan_item_row(array $categories, array $it): void
{
    $cat = (int)($it['category_id'] ?? 0);
    ?>
    <tr class="li-row">
        <td><select name="li_category[]"><option value="">—</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select></td>
        <td><input name="li_item[]" maxlength="150" value="<?= h($it['item'] ?? '') ?>" placeholder="Exam papers"></td>
        <td><input name="li_debtor[]" maxlength="150" value="<?= h($it['debtor'] ?? '') ?>" placeholder="Teacher / office"></td>
        <td><input name="li_details[]" maxlength="255" value="<?= h($it['details'] ?? '') ?>" placeholder="e.g. 40 pages, A4"></td>
        <td><input type="number" name="li_qty[]" min="0" step="any" class="num" value="<?= isset($it['qty']) ? h((string)(float)$it['qty']) : '1' ?>"></td>
        <td><input type="number" name="li_price[]" min="0" step="any" class="num" value="<?= isset($it['unit_price']) ? h(rtrim(rtrim(number_format((float)$it['unit_price'], 4, '.', ''), '0'), '.')) : '' ?>" placeholder="0.00"></td>
        <td class="num strong" data-li-line></td>
        <td><button type="button" class="icon-btn sm" data-li-remove aria-label="Remove line"><?= icon('trash') ?></button></td>
    </tr>
    <?php
}

/** Small script that makes the loan form react (who, account → branch, item lines, money / goods, quick due dates). */
function loan_form_script(): void
{
    ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const money = n => (APP.currency || '$') + (Math.round(n * 100) / 100).toFixed(2);
            document.querySelectorAll('form[data-loan-form]').forEach(function (form) {
                const person = form.querySelector('[data-person]');
                const newBox = form.querySelector('[data-new-person]');
                const kind = form.querySelector('[data-kind]');
                const method = form.querySelector('[data-method]');
                const party = form.querySelector('[data-party]');
                const branch = form.querySelector('[data-branch]');
                const body = form.querySelector('[data-li-body]');
                const tpl = form.querySelector('[data-li-tpl]');
                const amount = form.querySelector('[name="amount"]');
                let branchMap = {};
                try { branchMap = JSON.parse(form.querySelector('[data-branch-map]').textContent || '{}'); } catch (e) { /* ignore */ }

                const radio = n => { const r = form.querySelector('[name="' + n + '"]:checked') || form.querySelector('[name="' + n + '"]'); return r ? r.value : ''; };
                const show = (el, on) => { el.classList.toggle('hidden', !on); el.querySelectorAll('input,select,textarea').forEach(i => { i.disabled = !on; }); };

                function fillBranches() {
                    const list = branchMap[party.value] || [];
                    const want = branch.dataset.selected || branch.value;
                    branch.innerHTML = '';
                    if (party.value && party.value !== 'new') {
                        branch.add(new Option(list.length ? '— Choose branch —' : '— No branches —', ''));
                        list.forEach(b => branch.add(new Option(b[1], b[0])));
                    }
                    branch.add(new Option('+ New branch…', 'new'));
                    branch.value = want && [...branch.options].some(o => o.value === String(want)) ? String(want) : (party.value === 'new' ? 'new' : '');
                    branch.dataset.selected = '';
                }
                function sync() {
                    const who = radio('who_type') || 'person';
                    form.querySelectorAll('[data-who]').forEach(el => show(el, el.dataset.who === who));
                    if (who === 'account') {
                        show(form.querySelector('[data-new-party]'), party.value === 'new');
                        show(form.querySelector('[data-new-branch]'), branch.value === 'new');
                        party.required = true;
                    } else {
                        party.required = false;
                        const isNew = !person || person.value === '';
                        if (newBox) { const nm = newBox.querySelector('[name="party_name"]'); if (nm) nm.required = isNew; newBox.classList.toggle('hidden', !isNew); newBox.querySelectorAll('input').forEach(i => { i.disabled = !isNew; }); }
                    }
                    if (method && kind) method.classList.toggle('hidden', kind.value !== 'money');
                    const d = radio('direction') || 'given';
                    form.querySelectorAll('[data-show-dir]').forEach(el => el.classList.toggle('hidden', el.dataset.showDir !== d));
                }
                function totals() {
                    let sum = 0, qty = 0, lines = 0;
                    body.querySelectorAll('.li-row').forEach(r => {
                        const q = parseFloat(r.querySelector('[name="li_qty[]"]').value || '0');
                        const p = parseFloat(r.querySelector('[name="li_price[]"]').value || '0');
                        const has = r.querySelector('[name="li_item[]"]').value.trim() !== '' || q * p > 0;
                        r.querySelector('[data-li-line]').textContent = has ? money(q * p) : '';
                        if (has) { sum += q * p; qty += q; lines++; }
                    });
                    form.querySelector('[data-li-total]').textContent = lines ? money(sum) : '';
                    form.querySelector('[data-li-qty]').textContent = lines ? (Math.round(qty * 100) / 100) : '';
                    amount.readOnly = lines > 0;
                    amount.classList.toggle('readonly', lines > 0);
                    if (lines > 0) amount.value = (Math.round(sum * 100) / 100).toFixed(2);
                    form.querySelector('[data-amount-note]').textContent = lines > 0 ? '(total of the items)' : '';
                }
                function addLine() {
                    // Item lines are usually goods / services given on credit
                    if (!body.querySelector('.li-row') && kind && kind.value === 'money') { kind.value = 'goods'; sync(); }
                    const row = tpl.content.firstElementChild.cloneNode(true);
                    const def = form.querySelector('[data-loan-cat]').value;
                    if (def) row.querySelector('[name="li_category[]"]').value = def;
                    const last = body.querySelector('.li-row:last-child');
                    if (last) { // carry the category and user of the line above
                        const lc = last.querySelector('[name="li_category[]"]').value; if (lc) row.querySelector('[name="li_category[]"]').value = lc;
                        row.querySelector('[name="li_debtor[]"]').value = last.querySelector('[name="li_debtor[]"]').value;
                    }
                    body.appendChild(row);
                    row.querySelector('[name="li_item[]"]').focus();
                    totals();
                }

                party.addEventListener('change', () => { fillBranches(); sync(); });
                form.addEventListener('change', sync);
                body.addEventListener('input', totals);
                form.querySelector('[data-li-add]').addEventListener('click', addLine);
                body.addEventListener('click', e => { const b = e.target.closest('[data-li-remove]'); if (b) { b.closest('.li-row').remove(); totals(); } });
                form.querySelectorAll('[data-days]').forEach(function (b) {
                    b.addEventListener('click', function () {
                        const base = form.querySelector('[name="loan_date"]').value || new Date().toISOString().slice(0, 10);
                        const dt = new Date(base + 'T12:00:00');
                        dt.setDate(dt.getDate() + parseInt(b.dataset.days, 10));
                        form.querySelector('[name="due_date"]').value = dt.toISOString().slice(0, 10);
                    });
                });
                fillBranches();
                sync();
                totals();
            });
        });
    </script>
    <?php
}

/** "Record payment" modal used on the loans list and the loan page. */
function loan_pay_modal(?array $loan = null): void
{
    $dirs = loan_directions();
    modal_start('loan-pay', $loan ? $dirs[$loan['direction']]['pay'] : 'Record loan payment', 'modal-sm');
    ?>
    <form method="post" action="actions/loan.php" class="modal-body">
        <?= csrf_field() ?><?= back_field() ?>
        <input type="hidden" name="op" value="pay"><input type="hidden" name="id" value="<?= $loan ? (int)$loan['id'] : '' ?>">
        <label class="field"><span>Loan</span><input name="who" readonly tabindex="-1" class="readonly" value="<?= $loan ? h($loan['loan_no'] . ' · ' . $loan['party_name'] . ' · balance ' . money(loan_balance($loan))) : '' ?>"></label>
        <div class="form-grid cols-2">
            <label class="field"><span>Amount</span><input type="number" step="0.01" min="0.01" name="amount" required value="<?= $loan ? h((string)loan_balance($loan)) : '' ?>"<?= $loan ? ' max="' . h((string)loan_balance($loan)) . '"' : '' ?>></label>
            <label class="field"><span>Date</span><input type="date" name="paid_on" value="<?= h(date('Y-m-d')) ?>" max="<?= h(date('Y-m-d')) ?>" required></label>
        </div>
        <label class="field"><span>Method</span><select name="method"><?php foreach (payment_methods() as $m): ?><option><?= h($m) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Note</span><input name="note" maxlength="255" placeholder="Optional"></label>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary"><?= icon('money') ?> Save payment</button></div>
    </form>
    <?php
    modal_end();
}
