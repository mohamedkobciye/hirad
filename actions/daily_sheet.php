<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

$date = valid_date((string)($_POST['date'] ?? ''));
if ($date === '' || $date > date('Y-m-d')) {
    fail('Choose a valid date (today or earlier).', '../index.php?page=daily_sheet');
}
$back = '../index.php?page=daily_sheet&date=' . $date;
$sheet = ds_sheet_row($date);
$isClosed = ($sheet['status'] ?? 'open') === 'closed';

/** Stop if the day is closed (only an administrator can reopen it). */
function ensure_open(bool $isClosed, string $back): void
{
    if ($isClosed) {
        fail('This day is closed. An administrator must reopen it before anything can be changed.', $back);
    }
}

/** Create the sheet row for the date if it does not exist yet. */
function ensure_sheet(string $date): void
{
    q('INSERT IGNORE INTO daily_sheets (sheet_date, sls_rate, user_id) VALUES (?, ?, ?)', [
        $date,
        ds_sheet_row($date)['sls_rate'] ?: null,
        user_id(),
    ]);
}

/** Save the money boxes, shilling rate and notes from the form. */
function save_count(string $date): void
{
    ensure_sheet($date);
    $vals = [];
    foreach (array_keys(ds_boxes()) as $k) {
        $vals[$k] = max(0, round(post_float($k), 2));
    }
    $rate = post_float('sls_rate');
    q('UPDATE daily_sheets SET zd = :zd, zk = :zk, ed = :ed, ek = :ek, dh = :dh, kh = :kh, sls_rate = :rate, notes = :notes WHERE sheet_date = :d',
        $vals + ['rate' => $rate > 0 ? $rate : null, 'notes' => post_nullable('notes', 2000), 'd' => $date]);
    if ($rate > 0 && $date === date('Y-m-d')) {
        // Today's Daily Sheet rate becomes the shop rate (only when it changed; an old day never overwrites it)
        sls_set_rate($rate, 'daily sheet');
    }
}

switch ($op) {
    case 'add_item':
        ensure_open($isClosed, $back);
        $section = (string)($_POST['section'] ?? '');
        $sections = ds_sections();
        if (!isset($sections[$section])) {
            fail('Unknown section.', $back);
        }
        $item = post_string('item', 150);
        $qty = $sections[$section]['qty'] ? max(1, post_int('qty', 1)) : 1;
        $price = round(post_float('price'), 2);
        $cost = $sections[$section]['cost'] ? max(0, round(post_float('cost'), 2)) : 0;
        $method = post_string('method', 30) ?: 'Cash';
        if ($item === '' || $price <= 0) {
            fail('Write what it was and an amount greater than 0.', $back);
        }
        q('INSERT INTO daily_sheet_items (sheet_date, section, item, qty, price, cost, method, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$date, $section, $item, $qty, $price, $cost, $method, user_id()]);
        ensure_sheet($date);
        ok($sections[$section]['label'] . ' line added: ' . $item . ' (' . money($qty * $price) . ').', $back . '#sec-' . $section);

    case 'delete_item':
        ensure_open($isClosed, $back);
        $row = q_row('SELECT * FROM daily_sheet_items WHERE id = ? AND sheet_date = ?', [post_int('id'), $date]);
        if (!$row) {
            fail('Line not found.', $back);
        }
        if (!has_role('admin') && (int)$row['user_id'] !== user_id()) {
            fail('Only the person who wrote this line or an administrator can remove it.', $back);
        }
        q('DELETE FROM daily_sheet_items WHERE id = ?', [(int)$row['id']]);
        ok('Line removed: ' . $row['item'] . '.', $back . '#sec-' . $row['section']);

    case 'add_expense':
        ensure_open($isClosed, $back);
        $amount = round(post_float('amount'), 2);
        $category = post_string('category', 60) ?: 'Other';
        $desc = post_nullable('description', 255);
        if ($amount <= 0) {
            fail('Enter the amount spent.', $back);
        }
        q('INSERT INTO expenses (category, description, amount, method, spent_at, user_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$category, $desc, $amount, post_string('method', 30) ?: 'Cash', $date, user_id()]);
        ensure_sheet($date);
        ok('Kharash recorded: ' . ($desc ?: $category) . ' (' . money($amount) . ').', $back . '#sec-expenses');

    case 'delete_expense':
        ensure_open($isClosed, $back);
        require_roles('admin');
        q('DELETE FROM expenses WHERE id = ? AND spent_at = ?', [post_int('id'), $date]);
        ok('Expense removed.', $back . '#sec-expenses');

    case 'save_count':
        ensure_open($isClosed, $back);
        save_count($date);
        ok('Money count saved.', $back . '#sec-count');

    case 'close':
        ensure_open($isClosed, $back);
        save_count($date);
        $data = daily_sheet_data($date);
        if ($data['need_rate']) {
            fail('Enter today\'s shilling rate (shillings for $1) so the shilling boxes can be counted, then close the day.', $back . '#sec-count');
        }
        q("UPDATE daily_sheets SET status = 'closed', income_total = ?, out_total = ?, net_total = ?, counted_total = ?, closed_by = ?, closed_at = NOW() WHERE sheet_date = ?",
            [$data['income_total'], $data['out_total'], $data['net'], $data['counted_total'], user_id(), $date]);
        $diff = $data['difference'];
        $msg = 'Day closed. ' . ($data['counted_any']
            ? (abs($diff) < 0.01 ? 'The money matches exactly.' : ($diff > 0 ? 'Money is OVER by ' . money($diff) . '.' : 'Money is SHORT by ' . money(-$diff) . '.'))
            : 'No money count was entered.');
        ok($msg, $back);

    case 'reopen':
        require_roles('admin');
        if (!$isClosed) {
            fail('This day is already open.', $back);
        }
        q("UPDATE daily_sheets SET status = 'open', closed_by = NULL, closed_at = NULL WHERE sheet_date = ?", [$date]);
        ok('Day reopened for changes.', $back);

    default:
        fail('Unknown action.', $back);
}
