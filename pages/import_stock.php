<?php
declare(strict_types=1);

/*
 | Import products & stock from Excel (administrators only)
 | 1. upload  →  2. preview (new / existing products, warnings, totals)  →  3. import
 */

require_once __DIR__ . '/../config/importer.php';

// Download the empty template
if (get_string('download') === 'template') {
    $tpl = __DIR__ . '/../docs/stock_import_template.xlsx';
    if (is_file($tpl)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="HIRAD_stock_import_template.xlsx"');
        header('Content-Length: ' . filesize($tpl));
        readfile($tpl);
        exit;
    }
}

$imp = $_SESSION['stock_import'] ?? null;
$done = $_SESSION['stock_import_done'] ?? null;
if (isset($_GET['new'])) {
    unset($_SESSION['stock_import_done']);
    $done = null;
}
$preview = $imp ? import_preview($imp['parsed']) : null;
$depts = departments();

render_layout('Import from Excel', 'products', function () use ($imp, $preview, $done, $depts) {
    $kindLabel = fn(string $k) => $depts[$k]['label'] ?? 'Other';
    ?>
    <div class="page-actions">
        <a href="index.php?page=products" class="btn btn-light"><?= icon('arrow-left') ?> Products &amp; Stock</a>
        <div class="spacer"></div>
        <a href="index.php?page=import_stock&download=template" class="btn btn-light"><?= icon('download') ?> Download template</a>
    </div>

    <?php if ($done && !$imp): ?>
        <div class="card imp-done">
            <div class="card-body">
                <div class="imp-done-head"><span class="kpi-icon tone-green"><?= icon('check') ?></span>
                    <div><h3>Import finished</h3><p class="muted"><?= h($done['file']) ?> · backup saved as <span class="mono"><?= h($done['backup']) ?></span></p></div></div>
                <div class="stat-strip">
                    <div><span>New products</span><strong><?= (int)$done['products'] ?></strong></div>
                    <div><span>Restocked</span><strong><?= (int)$done['restocked'] ?></strong></div>
                    <div><span>Purchases</span><strong><?= count($done['purchases']) ?></strong></div>
                    <div><span>Stock bought</span><strong class="text-green"><?= money($done['total']) ?></strong></div>
                    <div><span>New categories</span><strong><?= (int)$done['categories'] ?></strong></div>
                    <?php if ($done['removed_categories']): ?><div><span>Unused categories removed</span><strong><?= (int)$done['removed_categories'] ?></strong></div><?php endif; ?>
                    <?php if ($done['suppliers']): ?><div><span>New suppliers</span><strong><?= (int)$done['suppliers'] ?></strong></div><?php endif; ?>
                    <?php if (!empty($done['updated'])): ?><div><span>Invoices corrected</span><strong class="text-amber"><?= count($done['updated']) ?></strong></div><?php endif; ?>
                </div>
                <?php if (!empty($done['updated'])): ?>
                    <div class="imp-links">
                        <?php foreach ($done['updated'] as $p): ?>
                            <a class="dept-pill" href="index.php?page=purchase_view&id=<?= (int)$p['id'] ?>"><?= icon('edit') ?><span><strong><?= h($p['ref']) ?> corrected</strong><small>Invoice <?= h($p['invoice'] ?: '—') ?> · <?= (int)$p['changes'] ?> product change(s)</small></span><em><?= money($p['total']) ?></em></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($done['purchases']): ?>
                    <div class="imp-links">
                        <?php foreach ($done['purchases'] as $p): ?>
                            <a class="dept-pill" href="index.php?page=purchase_view&id=<?= (int)$p['id'] ?>"><?= icon('receipt') ?><span><strong><?= h($p['ref']) ?></strong><small>Invoice <?= h($p['invoice'] ?: '—') ?> · <?= (int)$p['lines'] ?> lines</small></span><em><?= money($p['total']) ?></em></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($done['skipped']): ?><p class="hint"><?= icon('info') ?> Skipped (imported before): <?= h(implode(', ', $done['skipped'])) ?></p><?php endif; ?>
                <div class="imp-actions">
                    <a class="btn btn-primary" href="index.php?page=products"><?= icon('box') ?> See the products</a>
                    <a class="btn btn-light" href="index.php?page=purchases"><?= icon('layers') ?> Purchase history</a>
                    <a class="btn btn-ghost" href="index.php?page=import_stock&new=1"><?= icon('plus') ?> Import another file</a>
                </div>
            </div>
        </div>

    <?php elseif (!$imp): ?>
        <div class="form-layout">
            <div class="card">
                <div class="card-head"><h3><?= icon('download') ?> Upload an Excel file</h3></div>
                <form method="post" action="actions/import_stock.php" enctype="multipart/form-data" class="card-body">
                    <?= csrf_field() ?><input type="hidden" name="op" value="upload">
                    <label class="imp-drop">
                        <?= icon('layers') ?>
                        <strong>Choose the .xlsx (or .csv) file</strong>
                        <span class="muted small">One sheet = one supplier invoice. Nothing is saved until you check the preview and click Import.</span>
                        <input type="file" name="file" accept=".xlsx,.csv" required>
                    </label>
                    <button class="btn btn-primary btn-lg btn-block"><?= icon('arrow-right') ?> Read the file &amp; show preview</button>
                </form>
            </div>
            <aside class="stack">
                <div class="card">
                    <div class="card-head"><h3><?= icon('info') ?> How the file looks</h3></div>
                    <div class="card-body sum-lines">
                        <div><span>Top of each sheet</span><span>Supplier · Invoice No · Date · Paid by · Amount paid</span></div>
                        <div><span>Columns</span><span>Product · Category · Unit · Quantity · Total cost · Selling price</span></div>
                        <div><span>Bought in boxes / dozens?</span><span>Unit = box (or dozen) + optional column <strong>Pieces per box</strong> → stock in pieces, sold per piece</span></div>
                        <div><span>"Categories" sheet</span><span>Category · Department (optional)</span></div>
                        <div><span>Existing product?</span><span>same name → stock is added, cost averaged</span></div>
                        <div><span>Same invoice twice?</span><span>skipped automatically</span></div>
                    </div>
                    <p class="card-body hint"><?= icon('info') ?> Every invoice becomes a purchase from the supplier (paid on the invoice date), so stock, cost, profit and supplier history are all correct. A backup is saved before importing.</p>
                </div>
            </aside>
        </div>

    <?php else: ?>
        <?php $st = $preview['stats']; $canRun = $st['errors'] === 0 && ($st['invoices'] > $st['duplicates'] || $preview['new_categories'] || $st['updates'] > 0); ?>
        <div class="banner <?= $st['errors'] ? 'banner-warn imp-err' : 'banner-success' ?>"><?= icon($st['errors'] ? 'alert' : 'check') ?><div>
            <strong><?= h($imp['file']) ?></strong> —
            <?php if ($st['errors']): ?>
                <?= (int)$st['errors'] ?> problem(s) must be corrected in the file first (red below). Fix them in Excel and upload again.
            <?php else: ?>
                <?php if ($st['invoices'] === $st['duplicates'] && $st['updates']): ?>
                    <?= (int)$st['updates'] ?> invoice(s) imported before have changes (shown below). Check them, then click <strong>Update</strong>.
                <?php else: ?>
                    ready to import. Check the yellow warnings, then click <strong>Import</strong>.
                <?php endif; ?>
            <?php endif; ?>
        </div></div>
        <?php foreach ($preview['errors'] as $e): ?><div class="banner banner-warn imp-err"><?= icon('alert') ?><div><?= h($e) ?></div></div><?php endforeach; ?>

        <div class="stat-strip">
            <div><span>Invoices</span><strong><?= (int)$st['invoices'] - (int)$st['duplicates'] ?><?= $st['duplicates'] ? ' <small class="muted">+' . (int)$st['duplicates'] . ' done before</small>' : '' ?></strong></div>
            <div><span>Product lines</span><strong><?= (int)$st['lines'] ?></strong></div>
            <div><span>New products</span><strong class="text-green"><?= (int)$st['new_products'] ?></strong></div>
            <div><span>Already in the system</span><strong><?= (int)$st['existing'] ?></strong></div>
            <div><span>Units of stock</span><strong><?= number_format($st['units']) ?></strong></div>
            <div><span>Total cost</span><strong><?= money($st['total']) ?></strong></div>
            <?php if ($st['updates']): ?><div><span>Invoices to correct</span><strong class="text-amber"><?= (int)$st['updates'] ?></strong></div><?php endif; ?>
            <div><span>Warnings</span><strong class="<?= $st['warnings'] ? 'text-amber' : '' ?>"><?= (int)$st['warnings'] ?></strong></div>
        </div>

        <?php if ($preview['categories'] || $preview['new_categories']): ?>
            <div class="card">
                <div class="card-head"><h3><?= icon('tag') ?> Categories</h3><span class="muted small"><?= count($preview['new_categories']) ?> new</span></div>
                <div class="card-body imp-cats">
                    <?php foreach ($preview['categories'] + $preview['new_categories'] as $name => $kind): ?>
                        <span class="imp-cat<?= isset($preview['new_categories'][$name]) ? ' is-new' : '' ?>"><strong><?= h($name) ?></strong><small><?= h($kindLabel($kind)) ?><?= isset($preview['new_categories'][$name]) ? ' · new' : '' ?></small></span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php foreach ($preview['invoices'] as $inv): ?>
            <div class="card imp-inv<?= $inv['duplicate'] ? ' faded' : '' ?>">
                <div class="card-head">
                    <h3><?= icon('receipt') ?> <?= h($inv['sheet']) ?></h3>
                    <span class="muted small">
                        <?= h($inv['supplier'] ?: 'No supplier') ?><?= $inv['supplier'] && !$inv['supplier_exists'] ? ' (new supplier)' : '' ?>
                        · Invoice <?= h($inv['invoice'] ?: '—') ?> · <?= h($inv['date'] ? fmt_date($inv['date']) : 'no date') ?>
                        · <?= h($inv['method'] ?: 'Cash') ?> · <strong><?= money($inv['total']) ?></strong><?= $inv['paid'] !== null && $inv['paid'] < $inv['total'] ? ' (paid ' . money($inv['paid']) . ')' : '' ?>
                    </span>
                </div>
                <?php if ($inv['duplicate']): $df = $inv['diff']; ?>
                    <?php if (!$df['changes'] && !$df['header']): ?>
                        <p class="card-body hint"><?= icon('check') ?> Already imported as <?= h($inv['duplicate']) ?> and nothing has changed — this sheet will be skipped.</p>
                    <?php else: ?>
                        <div class="card-body imp-update">
                            <label class="check"><input type="checkbox" name="update[]" value="<?= h($inv['sheet']) ?>" form="impRun" checked>
                                <span><strong>Update <?= h($inv['duplicate']) ?></strong> (imported before) with these <?= count($df['changes']) + count($df['header']) ?> change(s). Stock moves by the difference, cost and selling prices are corrected.</span></label>
                            <?php if ($df['header']): ?><p class="imp-msg warn"><?= icon('info') ?> <?= h(implode(' · ', $df['header'])) ?></p><?php endif; ?>
                            <?php if ($df['changes']): ?>
                            <div class="table-wrap"><table class="table imp-diff">
                                <thead><tr><th>Product</th><th>Change</th><th class="num">Quantity</th><th class="num">Cost / unit</th><th class="num">Selling price</th></tr></thead>
                                <tbody>
                                <?php foreach ($df['changes'] as $c): $f4 = fn($v) => $v === null ? '—' : (abs($v - round($v, 2)) > 0.00001 ? h(setting('currency', '$')) . number_format($v, 4) : money($v)); ?>
                                    <tr>
                                        <td class="strong"><?= h($c['name']) ?><div class="muted small"><?= h($c['sku'] ?: 'new product') ?></div></td>
                                        <td><?= $c['type'] === 'add' ? badge('Added to invoice', 'green') : ($c['type'] === 'remove' ? badge('Removed from invoice', 'red') : badge('Changed', 'amber')) ?></td>
                                        <td class="num"><?= $c['old_qty'] !== $c['new_qty'] ? '<span class="muted">' . (int)$c['old_qty'] . ' →</span> <strong>' . (int)$c['new_qty'] . '</strong>' : (int)$c['new_qty'] ?></td>
                                        <td class="num"><?= $c['old_cost'] !== null && $c['new_cost'] !== null && abs($c['old_cost'] - $c['new_cost']) > 0.00005 ? '<span class="muted">' . $f4($c['old_cost']) . ' →</span> <strong>' . $f4($c['new_cost']) . '</strong>' : $f4($c['new_cost'] ?? $c['old_cost']) ?></td>
                                        <td class="num"><?= $c['new_sell'] !== null && $c['old_sell'] !== null && abs($c['new_sell'] - $c['old_sell']) > 0.0001 ? '<span class="muted">' . money($c['old_sell']) . ' →</span> <strong>' . money($c['new_sell']) . '</strong>' : ($c['new_sell'] !== null ? money($c['new_sell']) : ($c['old_sell'] !== null ? money($c['old_sell']) : '—')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php foreach ($inv['errors'] as $e): ?><p class="card-body imp-msg err"><?= icon('alert') ?> <?= h($e) ?></p><?php endforeach; ?>
                <?php foreach ($inv['warnings'] as $w): ?><p class="card-body imp-msg warn"><?= icon('alert') ?> <?= h($w) ?></p><?php endforeach; ?>
                <div class="table-wrap">
                    <table class="table imp-table">
                        <thead><tr><th>Row</th><th>Product</th><th>Category</th><th class="num">Qty</th><th class="num">Total cost</th><th class="num">Cost / unit</th><th class="num">Selling price</th><th class="num">Profit / unit</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($inv['lines'] as $l): $cls = $l['errors'] ? 'row-err' : ($l['warnings'] ? 'row-warn' : ''); ?>
                            <tr class="<?= $cls ?>">
                                <td class="muted"><?= (int)$l['row'] ?></td>
                                <td class="strong"><?= h($l['name']) ?>
                                    <?php foreach ($l['errors'] as $e): ?><div class="imp-msg err small"><?= h($e) ?></div><?php endforeach; ?>
                                    <?php foreach ($l['warnings'] as $w): ?><div class="imp-msg warn small"><?= h($w) ?></div><?php endforeach; ?>
                                </td>
                                <td class="muted"><?= h($l['category'] ?: '—') ?></td>
                                <td class="num"><?= number_format($l['qty']) ?> <span class="muted small"><?= h(unit_label($l['unit'], $l['qty'])) ?></span><?php if (!empty($l['note'])): ?><div class="muted small"><?= h($l['note']) ?></div><?php endif; ?></td>
                                <td class="num"><?= money($l['total']) ?></td>
                                <td class="num muted"><?= abs($l['cost'] - round($l['cost'], 2)) > 0.00001 ? h(setting('currency', '$')) . number_format($l['cost'], 4) : money($l['cost']) ?></td>
                                <td class="num strong"><?= $l['sell'] !== null ? money($l['sell']) : '<span class="text-amber">—</span>' ?></td>
                                <td class="num <?= $l['sell'] !== null && $l['sell'] - $l['cost'] < 0 ? 'text-red' : 'text-green' ?>"><?= $l['sell'] !== null ? money($l['sell'] - $l['cost']) : '' ?></td>
                                <td><?= $l['existing'] ? badge('Add to ' . $l['existing']['sku'], 'blue') : badge('New product', 'green') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr class="grand"><td></td><td>Total</td><td></td><td class="num"><?= number_format(array_sum(array_column($inv['lines'], 'qty'))) ?></td><td class="num"><?= money($inv['total']) ?></td><td colspan="4"></td></tr></tfoot>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="card imp-confirm">
            <form method="post" action="actions/import_stock.php" class="card-body" id="impRun" data-confirm="<?= $st['invoices'] > $st['duplicates'] ? 'Import ' . (int)$st['lines'] . ' product line(s) worth ' . h(money($st['total'])) . ' as ' . ((int)$st['invoices'] - (int)$st['duplicates']) . ' purchase(s)' : 'Apply the corrections to the invoice(s) imported before' ?>? A backup is saved first.">
                <?= csrf_field() ?><input type="hidden" name="op" value="run"><input type="hidden" name="token" value="<?= h($imp['token']) ?>">
                <label class="check"><input type="checkbox" name="remove_unused" value="1" <?= $preview['categories'] ? 'checked' : '' ?>>
                    <span>Tidy categories: remove categories that are <strong>not in this file</strong> and have <strong>no products</strong> (e.g. old example categories)</span></label>
                <div class="imp-actions">
                    <button class="btn btn-primary btn-lg" <?= $canRun ? '' : 'disabled' ?>><?= icon('check') ?> <?= $st['invoices'] > $st['duplicates'] ? 'Import' : 'Update' ?></button>
                    <button class="btn btn-light btn-lg" form="impCancel"><?= icon('x') ?> Cancel</button>
                </div>
            </form>
            <form method="post" action="actions/import_stock.php" id="impCancel"><?= csrf_field() ?><input type="hidden" name="op" value="cancel"></form>
        </div>
    <?php endif; ?>
    <?php
});
