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
