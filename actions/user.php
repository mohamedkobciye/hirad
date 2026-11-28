<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$back = '../index.php?page=users';

/** Password rules: at least MIN_PASSWORD_LENGTH characters, letters and numbers. */
function password_problem(string $pw): ?string
{
    if (mb_strlen($pw) < MIN_PASSWORD_LENGTH) {
        return 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Password must contain both letters and numbers.';
    }
    return null;
}

switch ($op) {
    case 'profile':
        // Any user: update own name/phone and optionally the password
        $name = post_string('name', 120);
        $phone = post_nullable('phone', 40);
        if ($name === '') {
            fail('Name is required.');
        }
        q('UPDATE users SET name = ?, phone = ? WHERE id = ?', [$name, $phone, user_id()]);
        $new = (string)($_POST['new_password'] ?? '');
        if ($new !== '') {
            $current = (string)($_POST['current_password'] ?? '');
            $hash = (string)q_val('SELECT password_hash FROM users WHERE id = ?', [user_id()]);
            if (!password_verify($current, $hash)) {
                log_activity('password_change_failed', 'Wrong current password');
                fail('Your current password is not correct.');
            }
            if ($problem = password_problem($new)) {
                fail($problem);
            }
            if ($new !== (string)($_POST['confirm_password'] ?? '')) {
                fail('The new passwords do not match.');
            }
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), user_id()]);
            bump_session_version((int)user_id()); // other devices are signed out, this one stays
            log_activity('password_changed', 'Changed own password (other devices signed out)');
            ok('Password changed. You were signed out on all other devices.');
        }
        ok('Profile updated.');

    case 'create':
    case 'update':
        require_roles('admin');
        $id = post_int('id');
        $name = post_string('name', 120);
        $username = strtolower(post_string('username', 60));
        $role = (string)($_POST['role'] ?? 'staff');
        $phone = post_nullable('phone', 40);
        $password = (string)($_POST['password'] ?? '');
        $active = isset($_POST['active']) ? 1 : 0;
        if (!array_key_exists($role, role_list())) {
            $role = 'staff';
        }
        if ($name === '' || !preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
            fail('Enter a name and a username (3+ letters/numbers, no spaces).', $back);
        }
        if (q_val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $id])) {
            fail('That username is already taken.', $back);
        }
        if ($op === 'create') {
            if ($problem = password_problem($password)) {
                fail($problem, $back);
            }
            q('INSERT INTO users (name, username, password_hash, role, phone, active) VALUES (?, ?, ?, ?, ?, 1)',
                [$name, $username, password_hash($password, PASSWORD_DEFAULT), $role, $phone]);
            log_activity('user_created', 'Created user "' . $username . '" as ' . role_label($role));
            ok('User "' . $username . '" created.', $back);
        }
        $old = q_row('SELECT username, role, active FROM users WHERE id = ?', [$id]);
        if (!$old) {
            fail('User not found.', $back);
        }
        if ($id === user_id() && ($role !== 'admin' || !$active)) {
            fail('You cannot remove your own admin rights or disable yourself.', $back);
        }
        if ($password !== '' && ($problem = password_problem($password))) {
            fail($problem, $back);
        }
        q('UPDATE users SET name = ?, username = ?, role = ?, phone = ?, active = ? WHERE id = ?', [$name, $username, $role, $phone, $active, $id]);
        $changes = [];
        if ($old['role'] !== $role) {
            $changes[] = 'role ' . role_label($old['role']) . ' → ' . role_label($role);
        }
        if ((int)$old['active'] !== $active) {
            $changes[] = $active ? 'enabled' : 'DISABLED';
        }
        if ($password !== '') {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
            $changes[] = 'password reset';
        }
        // Role change, disabling or new password → sign the user out everywhere immediately
        if ($old['role'] !== $role || !$active || $password !== '') {
            bump_session_version($id);
        }
        log_activity('user_updated', 'Updated "' . $username . '"' . ($changes ? ': ' . implode(', ', $changes) : ''));
        ok('User updated.' . ($changes ? ' (' . implode(', ', $changes) . ')' : ''), $back);

    case 'force_logout':
        require_roles('admin');
        $id = post_int('id');
        $u = q_row('SELECT username FROM users WHERE id = ?', [$id]);
        if (!$u) {
            fail('User not found.', $back);
        }
        bump_session_version($id);
        log_activity('user_force_logout', 'Signed out "' . $u['username'] . '" on all devices');
        ok('"' . $u['username'] . '" has been signed out on all devices.', $back);

    case 'delete':
        require_roles('admin');
        $id = post_int('id');
        if ($id === user_id()) {
            fail('You cannot delete your own account.', $back);
        }
        $u = q_row('SELECT username FROM users WHERE id = ?', [$id]);
        q('DELETE FROM users WHERE id = ?', [$id]);
        log_activity('user_deleted', 'Deleted user "' . ($u['username'] ?? ('#' . $id)) . '"');
        ok('User deleted.', $back);

    default:
        fail('Unknown action.', $back);
}
