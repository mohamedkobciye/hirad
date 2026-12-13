<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | Loans (Deyn)
 |--------------------------------------------------------------------------
 | given = the shop lent money / gave goods on credit  → the person owes the shop
 | taken = the shop borrowed money / took goods on credit → the shop owes the person
 |
 | kind = money : cash or mobile money changed hands on the loan date
 |                (it shows on that day's Daily Sheet money count)
 | kind = goods : an item or service was given on credit, no money moved
 |
 | Repayments are stored in loan_payments. Every repayment is real money,
 | so it always shows on the Daily Sheet of the day it was paid.
 */

/** The two loan directions with their wording. */
function loan_directions(): array
{
    return [
        'given' => [
            'label' => 'Lent out', 'long' => 'Lent out — they owe us', 'tone' => 'orange',
            'party' => 'Borrower', 'pay' => 'Receive payment', 'paid_word' => 'Collected', 'balance_word' => 'Owes us',
        ],
        'taken' => [
            'label' => 'Borrowed', 'long' => 'Borrowed — we owe them', 'tone' => 'violet',
            'party' => 'Lender', 'pay' => 'Pay back', 'paid_word' => 'Paid back', 'balance_word' => 'We owe',
        ],
    ];
}

function loan_kinds(): array
{
    return [
        'money' => 'Money (cash / Zaad / eDahab)',
        'goods' => 'Goods or service on credit',
    ];
}

function loan_balance(array $loan): float
{
    return round(max(0, (float)$loan['amount'] - (float)$loan['paid']), 2);
}

/** Days past the due date (0 when not overdue). */
function loan_days_late(array $loan): int
{
    if (($loan['status'] ?? '') !== 'open' || empty($loan['due_date']) || loan_balance($loan) <= 0) {
        return 0;
    }
    $days = (int)floor((strtotime(date('Y-m-d')) - strtotime((string)$loan['due_date'])) / 86400);
    return max(0, $days);
}

function loan_is_overdue(array $loan): bool
{
    return loan_days_late($loan) > 0;
}

function loan_status_badge(array $loan): string
{
    if ($loan['status'] === 'paid') {
        return badge('Paid', 'green');
    }
    if ($loan['status'] === 'written_off') {
        return badge('Written off', 'slate');
    }
    if (loan_is_overdue($loan)) {
        return badge('Overdue', 'red');
    }
    return (float)$loan['paid'] > 0 ? badge('Partly paid', 'amber') : badge('Open', 'blue');
}

function loan_direction_badge(string $direction): string
{
    $d = loan_directions()[$direction] ?? loan_directions()['given'];
    return badge($d['label'], $d['tone']);
}

/** Recalculate paid + status of a loan from its payments. */
function recalc_loan(int $loanId): void
{
    $loan = q_row('SELECT id, amount, status, closed_at FROM loans WHERE id = ?', [$loanId]);
    if (!$loan) {
        return;
    }
    $paid = round((float)q_val('SELECT COALESCE(SUM(amount), 0) FROM loan_payments WHERE loan_id = ?', [$loanId]), 2);
    $status = $loan['status'];
    if ($status !== 'written_off') {
        $status = $paid + 0.001 >= (float)$loan['amount'] ? 'paid' : 'open';
    }
    $closedAt = $status === 'open' ? null : ($loan['closed_at'] ?: date('Y-m-d H:i:s'));
    q('UPDATE loans SET paid = ?, status = ?, closed_at = ? WHERE id = ?', [$paid, $status, $closedAt, $loanId]);
}

/** Open loans that are past their due date (for the menu badge). Never breaks the page. */
function loans_overdue_count(): int
{
    try {
        return (int)q_val("SELECT COUNT(*) FROM loans WHERE status = 'open' AND due_date IS NOT NULL AND due_date < CURDATE() AND paid < amount");
    } catch (Throwable $e) {
        return 0;
    }
}

/** Customers that can be picked as the other person on a loan (not the walk-in customer). */
function loan_customer_options(): array
{
    return q_all('SELECT id, name, phone FROM customers WHERE id <> 1 ORDER BY name LIMIT 3000');
}

/** WhatsApp reminder text for a loan that someone owes the shop. */
function loan_reminder_link(array $loan): string
{
    if ($loan['direction'] !== 'given' || $loan['status'] !== 'open' || loan_balance($loan) <= 0) {
        return '';
    }
    $msg = 'Salaan ' . $loan['party_name'] . ', waxaan ku xasuusinaynaa deynta ' . $loan['loan_no']
        . '. Haraaga: ' . money(loan_balance($loan))
        . (!empty($loan['due_date']) ? ' (ballanta: ' . fmt_date($loan['due_date']) . ')' : '')
        . '. Mahadsanid — ' . shop_name();
    return wa_link($loan['party_phone'], $msg);
}

/*
 |--------------------------------------------------------------------------
 | Credit sales (iib deyn ah)
 |--------------------------------------------------------------------------
 | A POS sale where the customer did not pay everything stays a sale with a
 | balance (sales.total − sales.paid) and an optional due date. It is NOT a
 | second loan record: there is one place the debt lives, so it can never be
 | counted twice. The Loans & Credit page and the Loan Report simply show
 | these balances next to the loans, and payments are taken on the sale.
 */

/** Credit sales whose promised payment date has passed. Never breaks the page. */
function credit_sales_overdue_count(): int
{
    try {
        return (int)q_val('SELECT COUNT(*) FROM sales WHERE paid < total AND due_date IS NOT NULL AND due_date < CURDATE()');
    } catch (Throwable $e) {
        return 0;
    }
}

/** Total still owed on credit sales. */
function credit_sales_owed(): float
{
    try {
        return round((float)q_val('SELECT COALESCE(SUM(total - paid), 0) FROM sales WHERE paid < total'), 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Days past the promised date (0 when not overdue or already paid). */
function credit_sale_days_late(array $sale): int
{
    if (empty($sale['due_date']) || (float)$sale['paid'] + 0.001 >= (float)$sale['total']) {
        return 0;
    }
    return max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime((string)$sale['due_date'])) / 86400));
}

/** WhatsApp reminder for a customer who still owes on a sale. */
function credit_sale_reminder_link(array $sale): string
{
    $balance = round((float)$sale['total'] - (float)$sale['paid'], 2);
    if ($balance <= 0 || empty($sale['phone'])) {
        return '';
    }
    $msg = 'Salaan ' . ($sale['customer'] ?? '') . ', waxaan ku xasuusinaynaa haraaga iibka ' . $sale['invoice_no']
        . ': ' . money($balance)
        . (!empty($sale['due_date']) ? ' (ballanta: ' . fmt_date($sale['due_date']) . ')' : '')
        . '. Mahadsanid — ' . shop_name();
    return wa_link($sale['phone'], $msg);
}

/*
 |--------------------------------------------------------------------------
 | Loan accounts (institutions, companies, personal accounts) and branches
 |--------------------------------------------------------------------------
 | e.g. Orbit International College → Hargeisa, Burco, Berbera.
 | A loan can belong to one account + branch, carry a category (Examination,
 | Books, ID Cards…) and item lines (item · user / debtor · details / pages ·
 | qty × unit price). The Loan Register shows them grouped like the paper
 | debt register: one section per category with subtotals, then a summary.
 */

function loan_party_types(): array
{
    return [
        'institution' => ['label' => 'Institution', 'plural' => 'Institutions', 'icon' => 'store', 'tone' => 'green'],
        'company' => ['label' => 'Company', 'plural' => 'Companies', 'icon' => 'handshake', 'tone' => 'blue'],
        'personal' => ['label' => 'Personal', 'plural' => 'Personal accounts', 'icon' => 'user', 'tone' => 'violet'],
    ];
}

function loan_party_type_badge(string $type): string
{
    $t = loan_party_types()[$type] ?? loan_party_types()['institution'];
    return badge($t['label'], $t['tone']);
}

/** Colours a category header can have (the register's coloured bars). */
function loan_category_tones(): array
{
    return ['green' => 'Green', 'orange' => 'Orange', 'blue' => 'Blue', 'teal' => 'Teal', 'violet' => 'Violet', 'amber' => 'Amber', 'red' => 'Red', 'slate' => 'Grey'];
}

function loan_categories_list(bool $activeOnly = true): array
{
    try {
        return q_all('SELECT * FROM loan_categories' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY sort, name');
    } catch (Throwable $e) {
        return [];
    }
}

/** Accounts with their branches: [id => party + ['branches' => [...]]]. */
function loan_parties_list(bool $activeOnly = true): array
{
    $out = [];
    try {
        foreach (q_all('SELECT * FROM loan_parties' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY FIELD(ptype, \'institution\', \'company\', \'personal\'), name') as $p) {
            $out[(int)$p['id']] = $p + ['branches' => []];
        }
        if ($out) {
            foreach (q_all('SELECT * FROM loan_branches' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY name') as $b) {
                if (isset($out[(int)$b['party_id']])) {
                    $out[(int)$b['party_id']]['branches'][] = $b;
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/** "Orbit International College — Hargeisa" (the name saved on the loan). */
function loan_account_name(string $party, ?string $branch): string
{
    return $branch !== null && $branch !== '' ? $party . ' — ' . $branch : $party;
}

/** Item lines of a loan, in order, with the category name. */
function loan_items_of(int $loanId): array
{
    try {
        return q_all('SELECT li.*, c.name AS category, c.tone, c.sort AS cat_sort FROM loan_items li LEFT JOIN loan_categories c ON c.id = li.category_id WHERE li.loan_id = ? ORDER BY li.sort, li.id', [$loanId]);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Item lines typed in the loan form (li_item[], li_category[], li_debtor[], li_details[], li_qty[], li_price[]).
 * Empty lines are skipped. Returns the lines and their total.
 */
function loan_items_from_post(?int $defaultCategory): array
{
    $items = [];
    $sum = 0.0;
    $names = (array)($_POST['li_item'] ?? []);
    $valid = array_map('intval', array_column(loan_categories_list(false), 'id'));
    foreach ($names as $i => $raw) {
        $item = mb_substr(trim((string)$raw), 0, 150);
        $qty = round(max(0, (float)(is_numeric($_POST['li_qty'][$i] ?? null) ? $_POST['li_qty'][$i] : 0)), 2);
        $price = round(max(0, (float)(is_numeric($_POST['li_price'][$i] ?? null) ? $_POST['li_price'][$i] : 0)), 4);
        if ($item === '' && $qty * $price <= 0) {
            continue;
        }
        if ($item === '') {
            fail('Line ' . ($i + 1) . ': write what the item is (e.g. Exam papers, ID card).');
        }
        if ($qty <= 0) {
            fail('Line ' . ($i + 1) . ' (' . $item . '): the quantity must be more than 0.');
        }
        $cat = (int)($_POST['li_category'][$i] ?? 0);
        $cat = in_array($cat, $valid, true) ? $cat : $defaultCategory;
        $total = round($qty * $price, 2);
        $sum += $total;
        $items[] = [
            'category_id' => $cat,
            'item' => $item,
            'debtor' => ($d = mb_substr(trim((string)($_POST['li_debtor'][$i] ?? '')), 0, 150)) !== '' ? $d : null,
            'details' => ($t = mb_substr(trim((string)($_POST['li_details'][$i] ?? '')), 0, 255)) !== '' ? $t : null,
            'qty' => $qty,
            'unit_price' => $price,
            'total' => $total,
        ];
    }
    return [$items, round($sum, 2)];
}

/** Replace the item lines of a loan. */
function loan_save_items(int $loanId, array $items): void
{
    q('DELETE FROM loan_items WHERE loan_id = ?', [$loanId]);
    foreach (array_values($items) as $n => $it) {
        q('INSERT INTO loan_items (loan_id, category_id, item, debtor, details, qty, unit_price, total, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$loanId, $it['category_id'], $it['item'], $it['debtor'], $it['details'], $it['qty'], $it['unit_price'], $it['total'], $n]);
    }
}

/** The 3 tabs at the top of Loans & Credit. */
function loans_tabs(string $active): void
{
    try {
        $loanN = (int)q_val("SELECT COUNT(*) FROM loans WHERE status = 'open'");
        $acctN = (int)q_val('SELECT COUNT(*) FROM loan_parties WHERE active = 1');
        $credit = q_row('SELECT COUNT(*) n, COUNT(CASE WHEN due_date < CURDATE() THEN 1 END) late_n FROM sales WHERE paid < total');
    } catch (Throwable $e) {
        $loanN = $acctN = 0;
        $credit = ['n' => 0, 'late_n' => 0];
    }
    $tabs = [
        'loans' => ['index.php?page=loans', 'money', 'Loans (deyn)', $loanN, false],
        'accounts' => ['index.php?page=loan_accounts', 'store', 'Institutions & branches', $acctN, false],
        'credit' => ['index.php?page=loans&tab=credit', 'credit', 'Credit sales', (int)$credit['n'], (int)$credit['late_n'] > 0],
    ];
    echo '<div class="seg-tabs">';
    foreach ($tabs as $k => [$href, $ico, $label, $n, $late]) {
        echo '<a class="seg-tab' . ($k === $active ? ' active' : '') . '" href="' . h($href) . '">' . icon($ico) . ' ' . h($label)
            . '<span class="seg-n' . ($late ? ' late' : '') . '">' . (int)$n . '</span></a>';
    }
    echo '</div>';
}
