<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin'); // stock is for administrators only

$back = '../index.php?page=suppliers';
$data = [
    'name' => post_string('name', 150),
    'phone' => post_nullable('phone', 50),
    'email' => post_nullable('email', 150),
    'address' => post_nullable('address', 255),
    'notes' => post_nullable('notes', 255),
];

switch ($op) {
    case 'create':
        if ($data['name'] === '') {
            fail('Supplier name is required.', $back);
        }
        q('INSERT INTO suppliers (name, phone, email, address, notes) VALUES (:name, :phone, :email, :address, :notes)', $data);
        ok('Supplier added.', $back);

    case 'update':
        $id = post_int('id');
        if ($id <= 0 || $data['name'] === '') {
            fail('Supplier name is required.', $back);
        }
        q('UPDATE suppliers SET name=:name, phone=:phone, email=:email, address=:address, notes=:notes WHERE id=:id', $data + ['id' => $id]);
        ok('Supplier updated.', $back);

    case 'delete':
        require_roles('admin');
        q('DELETE FROM suppliers WHERE id = ?', [post_int('id')]);
        ok('Supplier deleted.', $back);

    default:
        fail('Unknown action.', $back);
}
