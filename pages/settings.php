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

$rateHistory = q_all('SELECT rate, source, username, created_at FROM exchange_rates ORDER BY id DESC LIMIT 8');

render_layout('Shop Settings', 'settings', function () use ($v, $s, $dbStats, $rateHistory) {
    $rate = sls_rate();
    ?>
    <form method="post" action="actions/settings.php" class="form-layout">
        <?= csrf_field() ?>
        <div class="stack">
            <div class="card rate-card" id="rate">
                <div class="card-head"><h3><?= icon('refresh') ?> Dollar → Shilling rate</h3><span class="muted small">All prices are in US dollars ($). Shillings are worked out from this rate.</span></div>
                <div class="card-body">
                    <div class="rate-now">
                        <div>
                            <span class="muted small">Current rate</span>
                            <strong><?= $rate > 0 ? '$1 = ' . h(number_format($rate)) . ' ' . h(sls_symbol()) : 'Not set yet' ?></strong>
                            <?php if ($rate > 0 && !empty($s['sls_rate_at'])): ?><small class="muted">Updated <?= h(fmt_datetime($s['sls_rate_at'])) ?><?= !empty($s['sls_rate_by']) ? ' by ' . h($s['sls_rate_by']) : '' ?></small><?php endif; ?>
                        </div>
                        <?php if ($rate > 0): ?><div class="rate-eg muted small">e.g. $10.00 = <?= h(money_sls(10)) ?> · $0.50 = <?= h(money_sls(0.5)) ?></div><?php endif; ?>
                    </div>
                    <div class="form-grid cols-2">
                        <label class="field"><span>New rate — shillings for $1 *</span><input type="number" name="sls_rate" id="slsRateInput" min="1" step="any" value="<?= $rate > 0 ? h((string)(float)$rate) : '' ?>" placeholder="e.g. 8500"></label>
                        <label class="field"><span>Round shilling prices to</span>
                            <select name="sls_round">
                                <?php foreach (['1' => 'Exact (1)', '10' => 'Nearest 10', '50' => 'Nearest 50', '100' => 'Nearest 100', '500' => 'Nearest 500', '1000' => 'Nearest 1,000'] as $rk => $rl): ?>
                                    <option value="<?= $rk ?>"<?= ($s['sls_round'] ?? '100') === (string)$rk ? ' selected' : '' ?>><?= h($rl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field"><span>Shilling symbol</span><input name="sls_symbol" maxlength="8" value="<?= $v('sls_symbol', 'SlSh') ?>"></label>
                        <label class="check"><input type="checkbox" name="sls_show" value="1"<?= ($s['sls_show'] ?? '1') === '1' ? ' checked' : '' ?>> <span>Show shilling prices (POS, products, receipts)</span></label>
                    </div>
                    <p class="hint"><?= icon('info') ?><span>Change the rate whenever the market changes. New sales use the new rate; old receipts keep the rate of the day they were made. The Daily Sheet rate updates this too.</span></p>
                </div>
            </div>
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
                    <label class="field"><span>Dollar symbol</span><input name="currency" maxlength="8" value="<?= $v('currency', '$') ?>"></label>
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
                <div class="card-head"><h3>Rate history</h3></div>
                <?php if ($rateHistory): ?>
                    <div class="card-body sum-lines">
                        <?php foreach ($rateHistory as $r): ?>
                            <div><span><?= h(fmt_datetime($r['created_at'])) ?><small class="muted"> · <?= h($r['username'] ?: $r['source']) ?></small></span><span class="mono"><?= h(number_format((float)$r['rate'])) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="card-body muted small">No rate entered yet.</p>
                <?php endif; ?>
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
