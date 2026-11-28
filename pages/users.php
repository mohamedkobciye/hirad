<?php
declare(strict_types=1);

$rows = q_all(
    "SELECT u.*,
            (SELECT COUNT(*) FROM sales s WHERE s.user_id = u.id AND s.sold_at >= ?) AS month_sales,
            (SELECT COALESCE(SUM(s.total),0) FROM sales s WHERE s.user_id = u.id AND s.sold_at >= ?) AS month_total
     FROM users u ORDER BY u.active DESC, u.role, u.name",
    [date('Y-m-01'), date('Y-m-01')]
);

// Warn when the practice (demo) accounts still use their well-known passwords
$weak = [];
foreach ([['staff', 'staff123'], ['tech', 'tech123'], ['sales', 'sales123'], ['admin', 'admin123']] as [$un, $pw]) {
    $hash = q_val('SELECT password_hash FROM users WHERE username = ? AND active = 1', [$un]);
    if ($hash && password_verify($pw, (string)$hash)) {
        $weak[] = $un;
    }
}

render_layout('Users & Roles', 'users', function () use ($rows, $weak) {
    ?>
    <?php if ($weak): ?>
        <div class="banner banner-warn"><?= icon('alert') ?><div><strong>Security warning:</strong> the account(s) <strong><?= h(implode(', ', $weak)) ?></strong> still use the default demo password. Change the password or disable these accounts now.</div></div>
    <?php endif; ?>
    <div class="page-actions">
        <div class="role-help">
            <span><?= badge('Administrator', 'blue') ?> everything, incl. profit, reports, users &amp; settings</span>
            <span><?= badge('Sales Staff', 'teal') ?> sales, copy &amp; print services, customers, loans &amp; credit, daily sheet, expenses — not the Stock section</span>
        </div>
        <div class="spacer"></div>
        <button class="btn btn-primary" data-modal-open="user-add"><?= icon('plus') ?> Add user</button>
    </div>

    <div class="cards-grid">
        <?php foreach ($rows as $u): ?>
            <?php $tone = ['admin' => 'blue', 'staff' => 'teal'][$u['role']] ?? 'slate'; ?>
            <div class="card tile <?= $u['active'] ? '' : 'faded' ?>">
                <div class="tile-top">
                    <span class="avatar lg"><?= h(initials($u['name'])) ?></span>
                    <div class="tile-actions">
                        <button class="icon-btn" data-modal-open="user-edit" data-fill='<?= h(json_encode(['id' => $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'], 'phone' => $u['phone'], 'active' => (int)$u['active']])) ?>'><?= icon('edit') ?></button>
                        <?php if ((int)$u['id'] !== user_id()): ?>
                            <form method="post" action="actions/user.php" data-confirm="Sign “<?= h($u['username']) ?>” out on every computer and phone now?">
                                <?= csrf_field() ?><input type="hidden" name="op" value="force_logout"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="icon-btn" title="Sign out on all devices"><?= icon('logout') ?></button>
                            </form>
                            <form method="post" action="actions/user.php" data-confirm="Delete user “<?= h($u['username']) ?>”? Tip: you can disable the account instead.">
                                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="icon-btn danger"><?= icon('trash') ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="tile-name"><?= h($u['name']) ?></div>
                <div class="muted small">@<?= h($u['username']) ?><?= $u['phone'] ? ' · ' . h($u['phone']) : '' ?></div>
                <div class="tile-foot">
                    <?= badge(role_label($u['role']), $tone) ?>
                    <?= $u['active'] ? '' : badge('Disabled', 'red') ?>
                    <?php if ((int)$u['month_sales'] > 0): ?><span class="muted small"><?= (int)$u['month_sales'] ?> sale(s) this month · <?= money($u['month_total']) ?></span><?php endif; ?>
                </div>
                <div class="muted small">Last login: <?= h($u['last_login'] ? time_ago($u['last_login']) : 'never') ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php foreach (['add' => 'Add user', 'edit' => 'Edit user'] as $mode => $title): ?>
        <?php modal_start('user-' . $mode, $title); ?>
        <form method="post" action="actions/user.php" class="modal-body" autocomplete="off">
            <?= csrf_field() ?><input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>"><input type="hidden" name="id">
            <div class="form-grid cols-2">
                <label class="field"><span>Full name *</span><input name="name" required maxlength="120"></label>
                <label class="field"><span>Username *</span><input name="username" required maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" autocomplete="off"></label>
                <label class="field"><span>Role</span>
                    <select name="role"><?php foreach (role_list() as $rk => $rl): ?><option value="<?= h($rk) ?>"><?= h($rl) ?></option><?php endforeach; ?></select>
                </label>
                <label class="field"><span>Phone</span><input name="phone" maxlength="40"></label>
                <label class="field span-2"><span><?= $mode === 'add' ? 'Password * (min ' . MIN_PASSWORD_LENGTH . ' characters, letters + numbers)' : 'New password (leave empty to keep)' ?></span>
                    <input type="password" name="password" minlength="<?= MIN_PASSWORD_LENGTH ?>" <?= $mode === 'add' ? 'required' : '' ?> autocomplete="new-password"></label>
                <?php if ($mode === 'edit'): ?><label class="check span-2"><input type="checkbox" name="active" value="1"><span>Account active (can log in)</span></label><?php endif; ?>
            </div>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php
});
