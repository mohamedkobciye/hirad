<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$back = '../index.php?page=customers';
$data = [
    'name' => post_string('name', 150),
    'phone' => post_nullable('phone', 50),
    'email' => post_nullable('email', 150),
    'address' => post_nullable('address', 255),
    'id_number' => post_nullable('id_number', 80),
    'notes' => post_nullable('notes', 255),
];

switch ($op) {
    case 'create':
        if ($data['name'] === '') {
            fail('Customer name is required.', $back);
        }
        if ($data['phone'] && ($dup = q_row('SELECT id, name FROM customers WHERE phone = ?', [$data['phone']]))) {
            fail('This phone number already belongs to customer "' . $dup['name'] . '".', $back);
        }
        q('INSERT INTO customers (name, phone, email, address, id_number, notes) VALUES (:name, :phone, :email, :address, :id_number, :notes)', $data);
        $id = (int)$pdo->lastInsertId();
        if (is_ajax()) {
            log_activity('customer.create', 'Added customer "' . $data['name'] . '"');
            json_out(['ok' => true, 'customer' => ['id' => $id, 'name' => $data['name'], 'phone' => $data['phone']]]);
        }
        ok('Customer added.', $back);

    case 'update':
        require_roles('admin', 'staff');
        $id = post_int('id');
        if ($id <= 0 || $data['name'] === '') {
            fail('Customer name is required.', $back);
        }
        if (!has_role('admin') && ($data['id_number'] === null || str_contains($data['id_number'], '•'))) {
            unset($data['id_number']); // non-admins see a masked ID: keep the stored one
            q('UPDATE customers SET name=:name, phone=:phone, email=:email, address=:address, notes=:notes WHERE id=:id', $data + ['id' => $id]);
        } else {
            q('UPDATE customers SET name=:name, phone=:phone, email=:email, address=:address, id_number=:id_number, notes=:notes WHERE id=:id', $data + ['id' => $id]);
        }
        ok('Customer updated.');

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        if ($id === 1) {
            fail('The default "Walk-in Customer" cannot be deleted.', $back);
        }
        q('DELETE FROM customers WHERE id = ?', [$id]);
        ok('Customer deleted. Their past sales and loans are kept.', $back);

    default:
        fail('Unknown action.', $back);
}
