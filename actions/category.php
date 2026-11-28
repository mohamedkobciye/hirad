<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin'); // stock is for administrators only

$back = '../index.php?page=categories';
$name = post_string('name', 100);
$kind = (string)($_POST['kind'] ?? 'other');
if (!array_key_exists($kind, departments())) {
    $kind = 'other';
}

switch ($op) {
    case 'create':
    case 'update':
        $id = post_int('id');
        if ($name === '') {
            fail('Category name is required.', $back);
        }
        if (q_val('SELECT id FROM categories WHERE name = ? AND id <> ?', [$name, $id])) {
            fail('A category with that name already exists.', $back);
        }
        if ($op === 'create') {
            q('INSERT INTO categories (name, kind) VALUES (?, ?)', [$name, $kind]);
            ok('Category added.', $back);
        }
        q('UPDATE categories SET name = ?, kind = ? WHERE id = ?', [$name, $kind, $id]);
        ok('Category updated.', $back);

    case 'delete':
        q('DELETE FROM categories WHERE id = ?', [post_int('id')]);
        ok('Category deleted. Its products are now "Uncategorised".', $back);

    default:
        fail('Unknown action.', $back);
}
