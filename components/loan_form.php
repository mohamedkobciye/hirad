<?php
declare(strict_types=1);

/**
 * Fields of the "New loan" / "Edit loan" form.
 *
 * @param array $loan      Current values (empty array for a new loan)
 * @param array $customers Rows from loan_customer_options()
 * @param bool  $isEdit    Edit form: the direction cannot be changed any more
 */
function loan_form_fields(array $loan, array $customers, bool $isEdit = false): void
{
    $dirs = loan_directions();
    $direction = $loan['direction'] ?? 'given';
    $kind = $loan['kind'] ?? 'money';
    $customerId = (int)($loan['customer_id'] ?? 0);
    $methods = payment_methods();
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

    <div class="form-grid cols-2">
        <label class="field span-2">
            <span><span data-show-dir="given">Borrower (who owes us)</span><span data-show-dir="taken">Lender (who we owe)</span></span>
            <select name="customer_id" data-searchable data-person>
                <option value="">+ New person — type the name below</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $customerId === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name'] . ($c['phone'] ? ' — ' . $c['phone'] : '')) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="span-2 form-grid cols-2" data-new-person>
            <label class="field"><span>Name *</span><input name="party_name" maxlength="150" value="<?= h($customerId ? '' : ($loan['party_name'] ?? '')) ?>" placeholder="Full name"></label>
            <label class="field"><span>Phone</span><input name="party_phone" maxlength="50" value="<?= h($customerId ? '' : ($loan['party_phone'] ?? '')) ?>" placeholder="063…"></label>
            <p class="hint span-2" data-show-dir="given"><?= icon('info') ?> A new borrower is also added to Customers (or matched by phone number).</p>
        </div>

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

        <label class="field span-2"><span>Description</span><input name="description" maxlength="255" value="<?= h($loan['description'] ?? '') ?>" placeholder="e.g. Cash loan · 2 reams A4 paper for the school, pay at month end"></label>
        <label class="field"><span>Amount *</span><input type="number" name="amount" step="0.01" min="0.01" required value="<?= isset($loan['amount']) ? h((string)(float)$loan['amount']) : '' ?>"></label>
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
    <?php
}

/** Small script that makes the loan form react (new person, money / goods, direction wording, quick due dates). */
function loan_form_script(): void
{
    ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('form[data-loan-form]').forEach(function (form) {
                const person = form.querySelector('[data-person]');
                const newBox = form.querySelector('[data-new-person]');
                const kind = form.querySelector('[data-kind]');
                const method = form.querySelector('[data-method]');
                function dir() {
                    const r = form.querySelector('[name="direction"]:checked') || form.querySelector('[name="direction"]');
                    return r ? r.value : 'given';
                }
                function sync() {
                    const isNew = !person || person.value === '';
                    if (newBox) {
                        newBox.classList.toggle('hidden', !isNew);
                        const nm = newBox.querySelector('[name="party_name"]');
                        if (nm) nm.required = isNew;
                    }
                    if (method && kind) method.classList.toggle('hidden', kind.value !== 'money');
                    const d = dir();
                    form.querySelectorAll('[data-show-dir]').forEach(function (el) { el.classList.toggle('hidden', el.dataset.showDir !== d); });
                }
                form.addEventListener('change', sync);
                form.querySelectorAll('[data-days]').forEach(function (b) {
                    b.addEventListener('click', function () {
                        const base = form.querySelector('[name="loan_date"]').value || new Date().toISOString().slice(0, 10);
                        const dt = new Date(base + 'T12:00:00');
                        dt.setDate(dt.getDate() + parseInt(b.dataset.days, 10));
                        form.querySelector('[name="due_date"]').value = dt.toISOString().slice(0, 10);
                    });
                });
                sync();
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
