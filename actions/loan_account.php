<?php
declare(strict_types=1);

/*
 | Loan accounts: institutions / companies / personal accounts, their branches,
 | and the loan categories (Examination, Books, ID Cards…).
 */
require_once __DIR__ . '/_bootstrap.php';
require_roles('admin', 'staff');

$back = '../index.php?page=loan_accounts';

switch ($op) {
    case 'party_save':
        $id = post_int('id');
        $name = post_string('name', 150);
        $type = post_string('ptype', 12);
        $type = array_key_exists($type, loan_party_types()) ? $type : 'institution';
        if ($name === '') {
            fail('Write the account name, e.g. Orbit International College.', $back);
        }
        if (q_val('SELECT id FROM loan_parties WHERE name = ? AND id <> ?', [$name, $id])) {
            fail('An account called “' . $name . '” already exists.', $back);
        }
        $vals = [$name, $type, post_nullable('contact_person', 120), post_nullable('phone', 50), post_nullable('notes', 500)];
        if ($id > 0) {
            if (!q_val('SELECT id FROM loan_parties WHERE id = ?', [$id])) {
                fail('Account not found.', $back);
            }
            q('UPDATE loan_parties SET name = ?, ptype = ?, contact_person = ?, phone = ?, notes = ?, active = ? WHERE id = ?',
                array_merge($vals, [isset($_POST['active']) ? 1 : 0, $id]));
            // Keep the name shown on its loans in step ("Account — Branch")
            q("UPDATE loans l LEFT JOIN loan_branches b ON b.id = l.branch_id
               SET l.party_name = IF(b.id IS NULL, ?, CONCAT(?, ' — ', b.name)) WHERE l.party_id = ?", [$name, $name, $id]);
            ok($name . ' saved.', $back);
        }
        q('INSERT INTO loan_parties (name, ptype, contact_person, phone, notes) VALUES (?, ?, ?, ?, ?)', $vals);
        $id = (int)$pdo->lastInsertId();
        // Branches typed one per line (or separated by commas)
        $added = 0;
        foreach (preg_split('/[\r\n,]+/', post_string('branches', 2000)) as $b) {
            $b = mb_substr(trim($b), 0, 120);
            if ($b !== '') {
                $added += q('INSERT IGNORE INTO loan_branches (party_id, name) VALUES (?, ?)', [$id, $b])->rowCount();
            }
        }
        $_POST['id'] = (string)$id;
        ok($name . ' added' . ($added ? ' with ' . $added . ' branch' . ($added === 1 ? '' : 'es') : '') . '.', $back);

    case 'party_delete':
        require_roles('admin');
        $id = post_int('id');
        $p = q_row('SELECT name FROM loan_parties WHERE id = ?', [$id]);
        if (!$p) {
            fail('Account not found.', $back);
        }
        $n = (int)q_val('SELECT COUNT(*) FROM loans WHERE party_id = ?', [$id]);
        if ($n > 0) {
            fail($p['name'] . ' has ' . $n . ' loan(s), so it cannot be deleted. Edit it and untick “Active” to hide it instead.', $back);
        }
        q('DELETE FROM loan_parties WHERE id = ?', [$id]); // its branches go with it
        ok($p['name'] . ' deleted.', $back);

    case 'branch_save':
        $id = post_int('id');
        $partyId = post_int('party_id');
        $name = post_string('name', 120);
        $party = q_row('SELECT * FROM loan_parties WHERE id = ?', [$partyId]);
        if (!$party) {
            fail('Account not found.', $back);
        }
        if ($name === '') {
            fail('Write the branch name, e.g. Hargeisa.', $back);
        }
        if (q_val('SELECT id FROM loan_branches WHERE party_id = ? AND name = ? AND id <> ?', [$partyId, $name, $id])) {
            fail($party['name'] . ' already has a branch called “' . $name . '”.', $back);
        }
        if ($id > 0) {
            if (!q_val('SELECT id FROM loan_branches WHERE id = ? AND party_id = ?', [$id, $partyId])) {
                fail('Branch not found.', $back);
            }
            q('UPDATE loan_branches SET name = ?, contact_person = ?, phone = ?, active = ? WHERE id = ?',
                [$name, post_nullable('contact_person', 120), post_nullable('phone', 50), isset($_POST['active']) ? 1 : 0, $id]);
            q('UPDATE loans SET party_name = ? WHERE branch_id = ?', [loan_account_name($party['name'], $name), $id]);
            ok($party['name'] . ' — ' . $name . ' saved.', $back);
        }
        q('INSERT INTO loan_branches (party_id, name, contact_person, phone) VALUES (?, ?, ?, ?)',
            [$partyId, $name, post_nullable('contact_person', 120), post_nullable('phone', 50)]);
        ok('Branch ' . $name . ' added to ' . $party['name'] . '.', $back);

    case 'branch_delete':
        require_roles('admin');
        $b = q_row('SELECT b.*, p.name AS party FROM loan_branches b JOIN loan_parties p ON p.id = b.party_id WHERE b.id = ?', [post_int('id')]);
        if (!$b) {
            fail('Branch not found.', $back);
        }
        $n = (int)q_val('SELECT COUNT(*) FROM loans WHERE branch_id = ?', [(int)$b['id']]);
        if ($n > 0) {
            fail($b['party'] . ' — ' . $b['name'] . ' has ' . $n . ' loan(s), so it cannot be deleted. Edit it and untick “Active” instead.', $back);
        }
        q('DELETE FROM loan_branches WHERE id = ?', [(int)$b['id']]);
        ok('Branch ' . $b['name'] . ' deleted.', $back);

    case 'category_save':
        require_roles('admin');
        $id = post_int('id');
        $name = post_string('name', 80);
        $tone = post_string('tone', 20);
        $tone = array_key_exists($tone, loan_category_tones()) ? $tone : 'green';
        if ($name === '') {
            fail('Write the category name, e.g. Examination.', $back);
        }
        if (q_val('SELECT id FROM loan_categories WHERE name = ? AND id <> ?', [$name, $id])) {
            fail('The category “' . $name . '” already exists.', $back);
        }
        if ($id > 0) {
            q('UPDATE loan_categories SET name = ?, tone = ?, sort = ?, active = ? WHERE id = ?', [$name, $tone, post_int('sort'), isset($_POST['active']) ? 1 : 0, $id]);
            ok('Category ' . $name . ' saved.', $back);
        }
        $sort = post_int('sort', 0) ?: (int)q_val('SELECT COALESCE(MAX(sort), 0) + 10 FROM loan_categories WHERE sort < 99');
        q('INSERT INTO loan_categories (name, tone, sort) VALUES (?, ?, ?)', [$name, $tone, $sort]);
        ok('Category ' . $name . ' added.', $back);

    case 'category_delete':
        require_roles('admin');
        $c = q_row('SELECT * FROM loan_categories WHERE id = ?', [post_int('id')]);
        if (!$c) {
            fail('Category not found.', $back);
        }
        $n = (int)q_val('SELECT COUNT(*) FROM loans WHERE category_id = ?', [(int)$c['id']]) + (int)q_val('SELECT COUNT(*) FROM loan_items WHERE category_id = ?', [(int)$c['id']]);
        if ($n > 0) {
            fail('“' . $c['name'] . '” is used on ' . $n . ' loan(s) / line(s). Untick “Active” to hide it instead.', $back);
        }
        q('DELETE FROM loan_categories WHERE id = ?', [(int)$c['id']]);
        ok('Category ' . $c['name'] . ' deleted.', $back);

    default:
        fail('Unknown action.', $back);
}
