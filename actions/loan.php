<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

$back = '../index.php?page=loans';
$today = date('Y-m-d');

/** Read the person / account, items, amount and dates from the add / edit form (shared by create and update). Returns [data, items]. */
function loan_form_data(string $direction, string $back): array
{
    $today = date('Y-m-d');
    $kind = post_string('kind', 10) === 'goods' ? 'goods' : 'money';
    $data = [
        'kind' => $kind,
        'description' => post_nullable('description', 255),
        'amount' => round(post_float('amount'), 2),
        'method' => $kind === 'money' ? (post_string('method', 30) ?: 'Cash') : null,
        'loan_date' => post_date('loan_date'),
        'due_date' => post_date('due_date') ?: null,
        'notes' => post_nullable('notes', 2000),
    ];
    if ($data['loan_date'] === '' || $data['loan_date'] > $today) {
        fail('Choose the loan date (today or earlier).', $back);
    }
    if ($data['due_date'] !== null && $data['due_date'] < $data['loan_date']) {
        fail('The due date cannot be before the loan date.', $back);
    }

    // Category of the whole loan (Examination, Books, ID Cards…)
    $catId = post_id_or_null('category_id');
    if ($catId && !q_val('SELECT id FROM loan_categories WHERE id = ?', [$catId])) {
        $catId = null;
    }

    // Item lines: when there are any, the amount is their total
    [$items, $itemsTotal] = loan_items_from_post($catId);
    if ($items) {
        $data['amount'] = $itemsTotal;
        if ($catId === null) {
            $catId = $items[0]['category_id']; // the loan takes the category of its first line
        }
    }
    if ($data['amount'] <= 0) {
        fail('Enter an amount greater than 0' . ($items ? ' (the item lines add up to $0 — fill in the unit prices)' : '') . '.', $back);
    }
    $data['category_id'] = $catId;

    if (post_string('who_type', 10) === 'account') {
        // An institution / company / personal account, with an optional branch
        $data['customer_id'] = null;
        $raw = post_string('party_id', 10);
        if ($raw === 'new') {
            $pname = post_string('new_party_name', 150);
            if ($pname === '') {
                fail('Write the name of the new account (institution, company or person).', $back);
            }
            $ptype = post_string('new_party_type', 12);
            $ptype = array_key_exists($ptype, loan_party_types()) ? $ptype : 'institution';
            $partyId = (int)q_val('SELECT id FROM loan_parties WHERE name = ?', [$pname]);
            if (!$partyId) {
                q('INSERT INTO loan_parties (name, ptype, phone) VALUES (?, ?, ?)', [$pname, $ptype, post_nullable('new_party_phone', 50)]);
                $partyId = (int)db()->lastInsertId();
            }
        } else {
            $partyId = (int)$raw;
        }
        $party = $partyId > 0 ? q_row('SELECT * FROM loan_parties WHERE id = ?', [$partyId]) : null;
        if (!$party) {
            fail('Choose the institution / company account (or pick “+ New account…”).', $back);
        }
        $branch = null;
        $rawB = post_string('branch_id', 10);
        if ($rawB === 'new') {
            $bname = post_string('new_branch_name', 120);
            if ($bname !== '') {
                q('INSERT IGNORE INTO loan_branches (party_id, name) VALUES (?, ?)', [$partyId, $bname]);
                $branch = q_row('SELECT * FROM loan_branches WHERE party_id = ? AND name = ?', [$partyId, $bname]);
            }
        } elseif ((int)$rawB > 0) {
            $branch = q_row('SELECT * FROM loan_branches WHERE id = ? AND party_id = ?', [(int)$rawB, $partyId]);
            if (!$branch) {
                fail('That branch does not belong to ' . $party['name'] . '.', $back);
            }
        } elseif ((int)q_val('SELECT COUNT(*) FROM loan_branches WHERE party_id = ? AND active = 1', [$partyId]) > 0) {
            fail('Choose which branch of ' . $party['name'] . ' this loan is for.', $back);
        }
        $data['party_id'] = $partyId;
        $data['branch_id'] = $branch ? (int)$branch['id'] : null;
        $data['party_name'] = loan_account_name($party['name'], $branch['name'] ?? null);
        $data['party_phone'] = ($branch['phone'] ?? null) ?: ($party['phone'] ?: null);
        return [$data, $items];
    }

    // One person: an existing customer, or a name / phone typed in
    $data['party_id'] = null;
    $data['branch_id'] = null;
    $customerId = post_id_or_null('customer_id');
    $name = post_string('party_name', 150);
    $phone = post_string('party_phone', 50);
    if ($customerId) {
        $c = q_row('SELECT id, name, phone FROM customers WHERE id = ?', [$customerId]);
        if (!$c) {
            fail('That customer no longer exists. Choose another person.', $back);
        }
        $data['customer_id'] = (int)$c['id'];
        $data['party_name'] = $c['name'];
        $data['party_phone'] = $c['phone'] ?: ($phone !== '' ? $phone : null);
    } else {
        if ($name === '') {
            fail('Write the name of the ' . ($direction === 'taken' ? 'lender' : 'borrower') . '.', $back);
        }
        // People who borrow from the shop are also saved as customers (found again by phone number)
        $data['customer_id'] = $direction === 'given' ? resolve_customer(null, $name, $phone) : null;
        $data['party_name'] = $name;
        $data['party_phone'] = $phone !== '' ? $phone : null;
    }
    return [$data, $items];
}

switch ($op) {
    case 'create':
        $direction = post_string('direction', 10) === 'taken' ? 'taken' : 'given';
        try {
            $pdo->beginTransaction();
            [$data, $items] = loan_form_data($direction, $back);
            q('INSERT INTO loans (direction, kind, customer_id, party_id, branch_id, category_id, party_name, party_phone, description, amount, method, loan_date, due_date, notes, user_id)
               VALUES (:direction, :kind, :customer_id, :party_id, :branch_id, :category_id, :party_name, :party_phone, :description, :amount, :method, :loan_date, :due_date, :notes, :user_id)',
                $data + ['direction' => $direction, 'user_id' => user_id()]);
            $id = (int)$pdo->lastInsertId();
            loan_save_items($id, $items);
            $loanNo = 'LN-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
            q('UPDATE loans SET loan_no = ? WHERE id = ?', [$loanNo, $id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail('Could not save the loan: ' . $e->getMessage(), $back);
        }
        $_POST['id'] = (string)$id; // so the activity log shows the loan number
        ok($loanNo . ' saved — ' . ($direction === 'given' ? $data['party_name'] . ' owes ' : 'we owe ' . $data['party_name'] . ' ') . money($data['amount']) . '.',
            '../index.php?page=loan_view&id=' . $id . '&new=1');

    case 'update':
        $id = post_int('id');
        $loan = q_row('SELECT * FROM loans WHERE id = ?', [$id]);
        if (!$loan) {
            fail('Loan not found.', $back);
        }
        $viewBack = '../index.php?page=loan_view&id=' . $id;
        try {
            $pdo->beginTransaction();
            [$data, $items] = loan_form_data($loan['direction'], $viewBack);
            if ($data['amount'] + 0.001 < (float)$loan['paid']) {
                throw new RuntimeException('The amount cannot be less than what has already been paid (' . money($loan['paid']) . ').');
            }
            q('UPDATE loans SET kind = :kind, customer_id = :customer_id, party_id = :party_id, branch_id = :branch_id, category_id = :category_id,
                    party_name = :party_name, party_phone = :party_phone, description = :description,
                    amount = :amount, method = :method, loan_date = :loan_date, due_date = :due_date, notes = :notes WHERE id = :id',
                $data + ['id' => $id]);
            loan_save_items($id, $items);
            recalc_loan($id);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not save the loan: ' . $e->getMessage(), $viewBack);
        }
        $changed = abs((float)$loan['amount'] - $data['amount']) > 0.001 ? ' Amount ' . money($loan['amount']) . ' → ' . money($data['amount']) . '.' : '';
        ok($loan['loan_no'] . ' updated.' . $changed, $viewBack);

    case 'pay':
        $id = post_int('id');
        $amount = round(post_float('amount'), 2);
        $method = post_string('method', 30) ?: 'Cash';
        $date = post_date('paid_on') ?: $today;
        try {
            $pdo->beginTransaction();
            $loan = q_row('SELECT * FROM loans WHERE id = ? FOR UPDATE', [$id]);
            if (!$loan) {
                throw new RuntimeException('Loan not found.');
            }
            if ($loan['status'] !== 'open') {
                throw new RuntimeException('This loan is ' . ($loan['status'] === 'paid' ? 'already fully paid' : 'written off') . '.');
            }
            $balance = loan_balance($loan);
            if ($amount <= 0 || $amount > $balance + 0.001) {
                throw new RuntimeException('Enter an amount between 0 and the balance (' . money($balance) . ').');
            }
            if ($date > $today || $date < $loan['loan_date']) {
                throw new RuntimeException('The payment date must be between the loan date and today.');
            }
            $paidAt = $date === $today ? date('Y-m-d H:i:s') : $date . ' 12:00:00';
            q('INSERT INTO loan_payments (loan_id, amount, method, note, paid_at, user_id) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $amount, $method, post_nullable('note', 255), $paidAt, user_id()]);
            recalc_loan($id);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail($e instanceof RuntimeException ? $e->getMessage() : 'Could not save the payment: ' . $e->getMessage());
        }
        $left = round($balance - $amount, 2);
        ok(($loan['direction'] === 'given' ? 'Received ' . money($amount) . ' from ' : 'Paid back ' . money($amount) . ' to ') . $loan['party_name']
            . ' (' . $loan['loan_no'] . '). ' . ($left > 0 ? 'Balance left: ' . money($left) . '.' : 'The loan is now fully paid.'));

    case 'delete_payment':
        require_roles('admin');
        $pay = q_row('SELECT lp.*, l.loan_no FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id WHERE lp.id = ?', [post_int('payment_id')]);
        if (!$pay) {
            fail('Payment not found.', $back);
        }
        $pdo->beginTransaction();
        q('DELETE FROM loan_payments WHERE id = ?', [(int)$pay['id']]);
        recalc_loan((int)$pay['loan_id']);
        $pdo->commit();
        $_POST['id'] = (string)$pay['loan_id'];
        ok('Payment of ' . money($pay['amount']) . ' removed from ' . $pay['loan_no'] . '.', '../index.php?page=loan_view&id=' . (int)$pay['loan_id']);

    case 'write_off':
        require_roles('admin');
        $id = post_int('id');
        $loan = q_row('SELECT * FROM loans WHERE id = ?', [$id]);
        if (!$loan || $loan['status'] !== 'open') {
            fail('Only an open loan can be written off.', $back);
        }
        $reason = post_string('reason', 255);
        $note = trim((string)$loan['notes'] . "\n" . 'Written off ' . date('d M Y') . ' by ' . (current_user()['name'] ?? '') . ' (' . money(loan_balance($loan)) . ')' . ($reason !== '' ? ': ' . $reason : ''));
        q("UPDATE loans SET status = 'written_off', closed_at = NOW(), notes = ? WHERE id = ?", [$note, $id]);
        ok($loan['loan_no'] . ' written off — ' . money(loan_balance($loan)) . ' will not be collected.', '../index.php?page=loan_view&id=' . $id);

    case 'reopen':
        require_roles('admin');
        $id = post_int('id');
        $loan = q_row('SELECT * FROM loans WHERE id = ?', [$id]);
        if (!$loan || $loan['status'] !== 'written_off') {
            fail('Only a written-off loan can be reopened.', $back);
        }
        q("UPDATE loans SET status = 'open', closed_at = NULL WHERE id = ?", [$id]);
        recalc_loan($id);
        ok($loan['loan_no'] . ' reopened.', '../index.php?page=loan_view&id=' . $id);

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        $loan = q_row('SELECT loan_no, party_name, amount FROM loans WHERE id = ?', [$id]);
        if (!$loan) {
            fail('Loan not found.', $back);
        }
        q('DELETE FROM loans WHERE id = ?', [$id]); // its payments are removed with it
        ok($loan['loan_no'] . ' (' . $loan['party_name'] . ', ' . money($loan['amount']) . ') and its payments were deleted.', $back);

    default:
        fail('Unknown action.', $back);
}
