<?php
declare(strict_types=1);

/*
 | Start fresh — clear all demo / practice data (administrators only).
 | Shows exactly what will be deleted and what is kept, offers a backup download,
 | and asks for the admin password + the word CLEAR before anything is deleted.
 */

require_once __DIR__ . '/../config/backup.php';

$me = current_user();
$preview = fresh_preview($pdo, (int)$me['id'], true, false);
$total = array_sum($preview);
// Only real business records count for "the system is empty" (the log always has entries)
$businessTotal = array_sum(array_diff_key($preview, array_flip(['activity_log', 'login_attempts', 'users'])));
$otherUsers = q_all('SELECT name, username, role FROM users WHERE id <> ? ORDER BY role, name', [(int)$me['id']]);
$catCount = (int)q_val('SELECT COUNT(*) FROM categories');
$backups = array_slice(backup_list(), 0, 5);
$done = isset($_GET['done']);

render_layout('Start Fresh', 'settings', function () use ($preview, $total, $businessTotal, $otherUsers, $catCount, $backups, $done, $me) {
    ?>
    <div class="page-actions">
        <a href="index.php?page=settings" class="btn btn-light"><?= icon('arrow-left') ?> Back to Shop Settings</a>
    </div>

    <?php if ($businessTotal === 0): ?>
        <div class="banner banner-success"><?= icon('check') ?><div><strong>The system is empty and ready for your real data.</strong>
            Start with <a class="link" href="index.php?page=categories">Categories</a>, then
            <a class="link" href="index.php?page=products">Products &amp; stock</a> (or <a class="link" href="index.php?page=purchase_new">Buy stock</a> to add opening stock with its cost),
            <a class="link" href="index.php?page=suppliers">Suppliers</a> and <a class="link" href="index.php?page=customers">Customers</a>.
            Add your staff in <a class="link" href="index.php?page=users">Users &amp; Roles</a>.</div></div>
    <?php endif; ?>

    <div class="form-layout">
        <div class="stack">
            <div class="card">
                <div class="card-head"><h3><?= icon('trash') ?> What will be deleted</h3><span class="muted small"><?= number_format($total) ?> records</span></div>
                <?php if ($preview): ?>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Data</th><th class="num">Records</th></tr></thead>
                            <tbody>
                            <?php foreach ($preview as $t => $n): ?>
                                <tr><td><?= h(fresh_table_label($t)) ?></td><td class="num"><?= number_format($n) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty"><div class="empty-icon"><?= icon('check') ?></div><h4>Nothing to delete</h4><p>There are no products, sales, customers, loans or other records in the system.</p></div>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-head"><h3><?= icon('shield') ?> What is kept</h3></div>
                <div class="card-body sum-lines">
                    <div><span>Your account</span><span><strong><?= h($me['name']) ?></strong> (<?= h($me['username']) ?>) — same password</span></div>
                    <div><span>Shop settings</span><span>name, phone, address, currency, payment methods, receipt text</span></div>
                    <div><span>Categories &amp; departments</span><span><?= $catCount ?> categories (unless you tick the box)</span></div>
                    <div><span>Services price list</span><span>photocopy, printing, typing … and your prices</span></div>
                    <div><span>Walk-in Customer</span><span>the default customer for quick sales</span></div>
                </div>
                <p class="card-body hint"><?= icon('info') ?> Numbering starts again from the beginning: the first real sale will be INV-000001, the first purchase PUR-000001 and the first loan LN-000001.</p>
            </div>
        </div>

        <aside class="stack sticky">
            <div class="card">
                <div class="card-head"><h3><?= icon('download') ?> 1. Backup</h3></div>
                <div class="card-body">
                    <p class="muted">Download a copy of everything first. You can bring it back any time in phpMyAdmin → Import.</p>
                    <form method="post" action="actions/backup.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="op" value="download">
                        <button class="btn btn-light btn-block"><?= icon('download') ?> Download backup (.sql)</button>
                    </form>
                    <p class="hint"><?= icon('info') ?> A backup is also saved automatically on the server before anything is deleted.</p>
                    <?php if ($backups): ?>
                        <div class="sum-lines">
                            <?php foreach ($backups as $b): ?>
                                <form method="post" action="actions/backup.php" style="margin:0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="op" value="saved">
                                    <input type="hidden" name="file" value="<?= h($b['name']) ?>">
                                    <div><span class="small"><?= h(date('d M Y H:i', $b['time'])) ?> · <?= number_format($b['size'] / 1024, 0) ?> KB</span>
                                        <button class="link" style="background:none;border:0;padding:0;cursor:pointer"><?= icon('download') ?> Download</button></div>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($total > 0 || $otherUsers): ?>
            <div class="card">
                <div class="card-head"><h3><?= icon('alert') ?> 2. Clear demo data</h3></div>
                <form method="post" action="actions/start_fresh.php" class="card-body" data-confirm="Delete ALL products, customers, sales, purchases, loans, expenses and daily sheets now? This cannot be undone (except by importing the backup).">
                    <?= csrf_field() ?>
                    <label class="check"><input type="checkbox" name="delete_users" value="1" checked>
                        <span>Also delete the other user accounts<?php if ($otherUsers): ?> (<?= h(implode(', ', array_column($otherUsers, 'username'))) ?>)<?php endif; ?></span></label>
                    <label class="check"><input type="checkbox" name="delete_categories" value="1">
                        <span>Also delete all categories (I will make my own)</span></label>
                    <label class="field"><span>Type <strong>CLEAR</strong> to confirm</span>
                        <input name="confirm_word" required autocomplete="off" pattern="[Cc][Ll][Ee][Aa][Rr]" placeholder="CLEAR"></label>
                    <label class="field"><span>Your password</span>
                        <input type="password" name="password" required autocomplete="current-password"></label>
                    <button class="btn btn-danger btn-lg btn-block"><?= icon('trash') ?> Delete all demo data</button>
                    <p class="hint"><?= icon('alert') ?> Use this only on a system with practice data. Never on a shop that already has real sales.</p>
                </form>
            </div>
            <?php endif; ?>
        </aside>
    </div>
    <?php
});
