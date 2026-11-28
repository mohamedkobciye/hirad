<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

$back = '../index.php?page=expenses';

switch ($op) {
    case 'create':
    case 'update':
        $data = [
            'category' => post_string('category', 60),
            'description' => post_nullable('description', 255),
            'amount' => post_float('amount'),
            'method' => post_string('method', 30) ?: 'Cash',
            'spent_at' => post_date('spent_at'),
        ];
        if ($data['category'] === '' || $data['amount'] <= 0 || $data['spent_at'] === '') {
            fail('Category, a positive amount and a date are required.', $back);
        }
        if ($op === 'create') {
            q('INSERT INTO expenses (category, description, amount, method, spent_at, user_id) VALUES (:category, :description, :amount, :method, :spent_at, :user_id)',
                $data + ['user_id' => user_id()]);
            ok('Expense recorded.');
        }
        q('UPDATE expenses SET category=:category, description=:description, amount=:amount, method=:method, spent_at=:spent_at WHERE id=:id',
            $data + ['id' => post_int('id')]);
        ok('Expense updated.');

    case 'delete':
        require_roles('admin');
        q('DELETE FROM expenses WHERE id = ?', [post_int('id')]);
        ok('Expense deleted.');

    default:
        fail('Unknown action.', $back);
}
