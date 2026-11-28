<?php
declare(strict_types=1);

$u = q_row('SELECT * FROM users WHERE id = ?', [user_id()]);

render_layout('My Profile', 'profile', function () use ($u) {
    ?>
    <form method="post" action="actions/user.php" class="narrow">
        <?= csrf_field() ?><input type="hidden" name="op" value="profile">
        <div class="card">
            <div class="card-body">
                <div class="person big">
                    <span class="avatar xl"><?= h(initials($u['name'])) ?></span>
                    <div><h2><?= h($u['name']) ?></h2><div class="muted">@<?= h($u['username']) ?> · <?= h(role_label($u['role'])) ?></div></div>
                </div>
                <div class="form-grid cols-2">
                    <label class="field"><span>Full name</span><input name="name" required value="<?= h($u['name']) ?>"></label>
                    <label class="field"><span>Phone</span><input name="phone" value="<?= h($u['phone']) ?>"></label>
                </div>
                <h4 class="section-title"><?= icon('key') ?> Change password</h4>
                <div class="form-grid cols-3">
                    <label class="field"><span>Current password</span><input type="password" name="current_password" autocomplete="current-password"></label>
                    <label class="field"><span>New password</span><input type="password" name="new_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" autocomplete="new-password"></label>
                    <label class="field"><span>Repeat new password</span><input type="password" name="confirm_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" autocomplete="new-password"></label>
                </div>
                <p class="hint">Leave the password fields empty to keep your current password. A new password needs at least <?= MIN_PASSWORD_LENGTH ?> characters with letters and numbers. Changing it signs you out on all your other devices.</p>
                <button class="btn btn-primary"><?= icon('check') ?> Save</button>
            </div>
        </div>
    </form>
    <?php
});
