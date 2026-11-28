<?php
declare(strict_types=1);

$from = valid_date(get_string('from')) ?: date('Y-m-d', strtotime('-7 days'));
$to = valid_date(get_string('to')) ?: date('Y-m-d');
$uid = get_int('user');
$kind = get_string('kind');
$term = get_string('q');
$page = max(1, get_int('p', 1));
$per = 50;

$kinds = [
    'security' => ['Security alerts', "a.action IN ('login_failed','login_blocked','access_denied','csrf_rejected','password_change_failed')"],
    'logins' => ['Sign-ins & sign-outs', "a.action IN ('login','logout','login_failed','login_blocked')"],
    'exports' => ['Data exports', "a.action = 'export'"],
    'users' => ['User & role changes', "a.action LIKE 'user\\_%' OR a.action LIKE 'password%'"],
    'deletes' => ['Deletes & voids', "a.action LIKE '%.delete'"],
    'money' => ['Sales, payments, purchases & loans', "a.action LIKE 'sale.%' OR a.action LIKE 'purchase.%' OR a.action LIKE 'loan.%'"],
];

$where = ['DATE(a.created_at) BETWEEN :from AND :to'];
$params = [':from' => $from, ':to' => $to];
if ($uid > 0) {
    $where[] = 'a.user_id = :uid';
    $params[':uid'] = $uid;
}
if (isset($kinds[$kind])) {
    $where[] = '(' . $kinds[$kind][1] . ')';
}
if ($term !== '') {
    $where[] = '(a.details LIKE :t OR a.username LIKE :t OR a.ip LIKE :t OR a.action LIKE :t)';
    $params[':t'] = '%' . $term . '%';
}
$w = implode(' AND ', $where);

$total = (int)q_val("SELECT COUNT(*) FROM activity_log a WHERE $w", $params);
$rows = q_all("SELECT a.* FROM activity_log a WHERE $w ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);
$users = q_all('SELECT id, CONCAT(name, " (@", username, ")") AS label FROM users ORDER BY name');

$stats = [
    'failed' => (int)q_val("SELECT COUNT(*) FROM activity_log WHERE action IN ('login_failed','login_blocked') AND created_at > NOW() - INTERVAL 1 DAY"),
    'denied' => (int)q_val("SELECT COUNT(*) FROM activity_log WHERE action IN ('access_denied','csrf_rejected') AND created_at > NOW() - INTERVAL 7 DAY"),
    'exports' => (int)q_val("SELECT COUNT(*) FROM activity_log WHERE action = 'export' AND created_at > NOW() - INTERVAL 30 DAY"),
    'active' => (int)q_val("SELECT COUNT(DISTINCT user_id) FROM activity_log WHERE action = 'login' AND created_at > NOW() - INTERVAL 1 DAY"),
];

function activity_tone(string $action): string
{
    if (in_array($action, ['login_failed', 'login_blocked', 'access_denied', 'csrf_rejected', 'password_change_failed', 'user_deleted'], true) || str_ends_with($action, '.delete')) {
        return 'red';
    }
    if (in_array($action, ['export', 'user_updated', 'user_force_logout', 'password_changed', 'settings.save'], true)) {
        return 'amber';
    }
    if ($action === 'login' || $action === 'logout') {
        return 'green';
    }
    return 'slate';
}

function activity_label(string $action): string
{
    $map = [
        'login' => 'Signed in', 'logout' => 'Signed out', 'login_failed' => 'Failed sign-in', 'login_blocked' => 'Sign-in blocked',
        'access_denied' => 'Access denied', 'csrf_rejected' => 'Invalid form', 'export' => 'Data export',
        'user_created' => 'User created', 'user_updated' => 'User changed', 'user_deleted' => 'User deleted', 'user_force_logout' => 'Forced sign-out',
        'password_changed' => 'Password changed', 'password_change_failed' => 'Password change failed',
    ];
    if (isset($map[$action])) {
        return $map[$action];
    }
    [$area, $op] = array_pad(explode('.', $action, 2), 2, '');
    return ucfirst($area) . ($op !== '' ? ' · ' . str_replace('_', ' ', $op) : '');
}

render_layout('Activity Log', 'activity', function () use ($rows, $users, $kinds, $from, $to, $uid, $kind, $term, $total, $page, $per, $stats) {
    ?>
    <div class="stat-strip">
        <div><span>Failed sign-ins (24 h)</span><strong class="<?= $stats['failed'] > 0 ? 'text-red' : '' ?>"><?= $stats['failed'] ?></strong></div>
        <div><span>Access denied (7 days)</span><strong class="<?= $stats['denied'] > 0 ? 'text-red' : '' ?>"><?= $stats['denied'] ?></strong></div>
        <div><span>Data exports (30 days)</span><strong><?= $stats['exports'] ?></strong></div>
        <div><span>Users signed in today</span><strong><?= $stats['active'] ?></strong></div>
    </div>

    <div class="page-actions">
        <form class="filters" method="get">
            <input type="hidden" name="page" value="activity">
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
            <select name="user"><option value="0">All users</option><?= options($users, 'id', 'label', $uid) ?></select>
            <select name="kind">
                <option value="">All activity</option>
                <?php foreach ($kinds as $k => [$label]): ?><option value="<?= h($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
            </select>
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Details, username, IP"></div>
            <button class="btn btn-light"><?= icon('filter') ?> Filter</button>
        </form>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <?php empty_state('clock', 'No activity in this period', 'Sign-ins, changes, exports and blocked attempts will appear here.'); ?>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When</th><th>User</th><th>Activity</th><th>Details</th><th>IP address</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $a): ?>
                        <tr>
                            <td class="muted" style="white-space:nowrap"><?= h(fmt_datetime($a['created_at'])) ?></td>
                            <td><?= $a['username'] ? '<strong>' . h($a['username']) . '</strong>' : '<span class="muted">—</span>' ?></td>
                            <td><?= badge(activity_label($a['action']), activity_tone($a['action'])) ?></td>
                            <td><?= h($a['details'] ?? '') ?></td>
                            <td class="mono muted"><?= h($a['ip'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php pager($total, $per, $page, ['page' => 'activity', 'from' => $from, 'to' => $to, 'user' => $uid, 'kind' => $kind, 'q' => $term]); ?>
        <?php endif; ?>
    </div>
    <p class="hint"><?= icon('info') ?> Every sign-in, change, payment, delete, data export and blocked attempt is recorded here with the user and IP address. Only administrators can see this page.</p>
    <?php
});
