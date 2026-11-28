<?php
declare(strict_types=1);

$s = settings_all(true);
$v = fn(string $k, string $d = '') => h($s[$k] ?? $d);

$dbStats = [
    'Products' => (int)q_val('SELECT COUNT(*) FROM products'),
    'Customers' => (int)q_val('SELECT COUNT(*) FROM customers'),
    'Sales' => (int)q_val('SELECT COUNT(*) FROM sales'),
    'Loans' => (int)q_val('SELECT COUNT(*) FROM loans'),
    'Purchases' => (int)q_val('SELECT COUNT(*) FROM purchases'),
];

render_layout('Shop Settings', 'settings', function () use ($v, $dbStats) {
    ?>
    <form method="post" action="actions/settings.php" class="form-layout">
        <?= csrf_field() ?>
        <div class="stack">
            <div class="card">
                <div class="card-head"><h3>Shop information</h3><span class="muted small">Printed on receipts and loan papers</span></div>
                <div class="card-body form-grid cols-2">
                    <label class="field"><span>Shop name *</span><input name="shop_name" required value="<?= $v('shop_name', APP_NAME) ?>"></label>
                    <label class="field"><span>Tagline</span><input name="shop_tagline" value="<?= $v('shop_tagline') ?>"></label>
                    <label class="field"><span>Phone</span><input name="shop_phone" value="<?= $v('shop_phone') ?>"></label>
                    <label class="field"><span>Email</span><input name="shop_email" value="<?= $v('shop_email') ?>"></label>
                    <label class="field span-2"><span>Address</span><input name="shop_address" value="<?= $v('shop_address') ?>"></label>
                </div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Money & payments</h3></div>
                <div class="card-body form-grid cols-2">
                    <label class="field"><span>Currency symbol</span><input name="currency" maxlength="8" value="<?= $v('currency', '$') ?>"></label>
                    <label class="field"><span>Auto sign-out after inactivity (minutes)</span><input type="number" min="5" max="1440" name="session_timeout" value="<?= $v('session_timeout', '60') ?>"></label>
                    <label class="field"><span>Credit sales: days to pay (default)</span><input type="number" min="1" max="365" name="credit_days" value="<?= $v('credit_days', '7') ?>"></label>
                    <label class="field span-2"><span>Payment methods (comma separated)</span><input name="payment_methods" value="<?= $v('payment_methods', 'Cash,Zaad,eDahab') ?>"></label>
                </div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Receipts</h3></div>
                <div class="card-body">
                    <label class="field"><span>Sales receipt footer</span><input name="receipt_footer" maxlength="255" value="<?= $v('receipt_footer') ?>"></label>
                    <label class="field"><span>Sales terms (printed small on every receipt)</span><textarea name="sale_terms" rows="3" maxlength="1000" placeholder="e.g. Devices: 7 days check warranty with this receipt. Books and stationery cannot be returned once used."><?= $v('sale_terms') ?></textarea></label>
                </div>
            </div>
        </div>
        <aside class="stack sticky">
            <div class="card">
                <div class="card-body center">
                    <img src="assets/images/logo.png" alt="Logo" class="settings-logo">
                    <p class="hint">To change the logo, replace <span class="mono">assets/images/logo.png</span> (and <span class="mono">logo-mark.png</span> for the small square icon).</p>
                    <button class="btn btn-primary btn-lg btn-block"><?= icon('check') ?> Save settings</button>
                </div>
            </div>
            <div class="card">
                <div class="card-head"><h3>System</h3></div>
                <div class="card-body sum-lines">
                    <?php foreach ($dbStats as $k => $n): ?><div><span><?= h($k) ?></span><span><?= $n ?></span></div><?php endforeach; ?>
                    <div class="muted"><span>Version</span><span><?= h(APP_VERSION) ?></span></div>
                </div>
                <p class="card-body hint"><?= icon('info') ?> Back up regularly: phpMyAdmin → database <span class="mono"><?= h(DB_NAME) ?></span> → Export, or use the backup button below.</p>
                <div class="card-body">
                    <button type="submit" form="backupDl" class="btn btn-primary btn-block"><?= icon('download') ?> Download full backup (.sql)</button>
                    <p class="hint"><?= icon('info') ?><span>All your data in one file. Keep a copy safe — and use it to <strong>move the system online</strong> (install.php → “Bring my data”).</span></p>
                    <a href="index.php?page=start_fresh" class="btn btn-light btn-block" style="margin-top:4px"><?= icon('refresh') ?> Start fresh (clear practice data)</a>
                </div>
            </div>
        </aside>
    </form>
    <form id="backupDl" method="post" action="actions/backup.php" hidden><?= csrf_field() ?><input type="hidden" name="op" value="download"></form>
    <?php
});
