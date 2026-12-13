<?php
declare(strict_types=1);

require_once __DIR__ . '/config/helpers.php';

ensure_session();
security_headers();
if (!current_user()) {
    redirect('login.php');
}

$type = (string)($_GET['type'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$auto = isset($_GET['auto']);
$shop = shop_name();

// A4 Daily Sheet (same layout as the paper form)
if ($type === 'daily_sheet') {
    if (!has_role('admin', 'staff')) {
        http_response_code(404);
        exit('Document not found.');
    }
    require __DIR__ . '/components/print_daily_sheet.php';
    exit;
}

// A4 Loan Register of an institution / branch (same layout as the paper debt register)
if ($type === 'loan_register') {
    if (!has_role('admin', 'staff')) {
        http_response_code(404);
        exit('Document not found.');
    }
    require __DIR__ . '/components/print_loan_register.php';
    exit;
}

$doc = null;
$items = [];
if ($type === 'sale' && has_role('admin', 'staff')) {
    $doc = q_row('SELECT s.*, c.name AS customer, c.phone, u.name AS user FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ?', [$id]);
    $items = q_all('SELECT si.*, p.name, p.unit FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id = ?', [$id]);
} elseif ($type === 'purchase' && has_role('admin')) {
    $doc = q_row('SELECT pu.*, s.name AS supplier, c.name AS seller, c.phone, c.id_number, u.name AS user FROM purchases pu LEFT JOIN suppliers s ON s.id = pu.supplier_id LEFT JOIN customers c ON c.id = pu.customer_id LEFT JOIN users u ON u.id = pu.user_id WHERE pu.id = ?', [$id]);
    $items = q_all('SELECT pi.*, p.name FROM purchase_items pi JOIN products p ON p.id = pi.product_id WHERE pi.purchase_id = ?', [$id]);
} elseif ($type === 'service' && has_role('admin', 'staff') && services_ready()) {
    $doc = q_row('SELECT t.*, u.name AS user FROM service_sales t LEFT JOIN users u ON u.id = t.user_id WHERE t.id = ?', [$id]);
    $items = q_all('SELECT * FROM service_sale_items WHERE service_sale_id = ? ORDER BY id', [$id]);
} elseif ($type === 'loan' && has_role('admin', 'staff')) {
    $doc = q_row('SELECT l.*, u.name AS user, c.id_number FROM loans l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN customers c ON c.id = l.customer_id WHERE l.id = ?', [$id]);
    $items = q_all('SELECT * FROM loan_payments WHERE loan_id = ? ORDER BY paid_at, id', [$id]);
}
if (!$doc) {
    http_response_code(404);
    exit('Document not found.');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?= h(($doc['invoice_no'] ?? $doc['ref_no'] ?? $doc['loan_no'] ?? 'Print')) ?> · <?= h($shop) ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f4; font: 13px/1.45 "Segoe UI", Roboto, Arial, sans-serif; color: #111; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 14px; }
        .toolbar button, .toolbar a { background: #0a8a4f; color: #fff; border: 0; border-radius: 8px; padding: 9px 16px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
        .toolbar a { background: #1f2937; }
        .paper { width: 80mm; max-width: 100%; margin: 0 auto 24px; background: #fff; padding: 14px 14px 18px; box-shadow: 0 4px 20px rgba(0,0,0,.08); }
        .paper.wide { width: 148mm; }
        .head { text-align: center; border-bottom: 2px dashed #ccc; padding-bottom: 10px; margin-bottom: 10px; }
        .head img { width: 64px; height: 64px; border-radius: 12px; }
        .head h1 { font-size: 17px; margin: 6px 0 2px; }
        .head p { margin: 0; font-size: 11px; color: #555; }
        .doc-title { text-align: center; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 8px 0; font-size: 12px; }
        .meta { display: grid; grid-template-columns: auto 1fr; gap: 2px 10px; font-size: 12px; margin-bottom: 8px; }
        .meta dt { color: #666; } .meta dd { margin: 0; text-align: right; font-weight: 600; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th { text-align: left; border-bottom: 1px solid #111; padding: 4px 0; font-size: 11px; text-transform: uppercase; }
        td { padding: 5px 0; border-bottom: 1px dotted #ccc; vertical-align: top; }
        .r { text-align: right; }
        .small { font-size: 10.5px; color: #555; }
        .totals { margin-top: 8px; font-size: 12.5px; }
        .totals div { display: flex; justify-content: space-between; padding: 2px 0; }
        .totals .sls { font-weight: 700; }
        .totals .sls small { font-weight: 400; }
        .totals .grand { font-size: 16px; font-weight: 800; border-top: 2px solid #111; margin-top: 4px; padding-top: 6px; }
        .box { border: 1.5px solid #111; border-radius: 8px; padding: 8px; margin: 10px 0; }
        .box strong { display: block; font-size: 11px; text-transform: uppercase; color: #555; }
        .code { text-align: center; margin: 10px 0; }
        .code span { display: inline-block; font: 800 22px/1 "Consolas", monospace; letter-spacing: .18em; border: 2px solid #111; padding: 8px 12px; border-radius: 8px; }
        .foot { text-align: center; border-top: 2px dashed #ccc; margin-top: 12px; padding-top: 10px; font-size: 11px; color: #444; }
        .terms { font-size: 10px; color: #555; margin-top: 8px; }
        .sign { display: flex; gap: 16px; margin-top: 22px; } .sign div { flex: 1; border-top: 1px solid #111; text-align: center; font-size: 10px; padding-top: 3px; }
        .tag { border: 2px dashed #111; border-radius: 8px; padding: 8px; margin-top: 16px; text-align: center; }
        .tag b { font-size: 18px; letter-spacing: .06em; }
        .cut { text-align: center; font-size: 10px; color: #888; margin-top: 14px; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .paper { box-shadow: none; margin: 0 auto; padding: 0; }
            @page { margin: 6mm; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">🖨 Print</button>
    <a href="javascript:window.close()">Close</a>
</div>

<div class="paper <?= in_array($type, ['purchase', 'loan'], true) ? 'wide' : '' ?>">
    <div class="head">
        <img src="assets/images/logo-mark.png" alt="">
        <h1><?= h($shop) ?></h1>
        <?php if (setting('shop_tagline')): ?><p><?= h(setting('shop_tagline')) ?></p><?php endif; ?>
        <p><?= h(setting('shop_address')) ?><?= setting('shop_phone') ? ' · Tel ' . h(setting('shop_phone')) : '' ?></p>
    </div>

    <?php if ($type === 'sale'): ?>
        <div class="doc-title">Sales Receipt</div>
        <dl class="meta">
            <dt>Invoice</dt><dd><?= h($doc['invoice_no']) ?></dd>
            <dt>Date</dt><dd><?= h(fmt_datetime($doc['sold_at'])) ?></dd>
            <dt>Customer</dt><dd><?= h($doc['customer'] ?? 'Walk-in') ?></dd>
            <?php if ($doc['phone']): ?><dt>Phone</dt><dd><?= h($doc['phone']) ?></dd><?php endif; ?>
            <dt>Served by</dt><dd><?= h($doc['user'] ?? '') ?></dd>
        </dl>
        <table>
            <thead><tr><th>Item</th><th class="r">Qty</th><th class="r">Amount</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td><?= h($it['name']) ?><div class="small"><?= money($it['unit_price']) ?> / <?= h(unit_label($it['unit'] ?? 'pcs')) ?><?= $it['imei'] ? ' · IMEI ' . h($it['imei']) : '' ?></div></td>
                    <td class="r"><?= (int)$it['qty'] ?></td>
                    <td class="r"><?= money($it['qty'] * $it['unit_price']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="totals">
            <div><span>Subtotal</span><span><?= money($doc['subtotal']) ?></span></div>
            <?php if ((float)$doc['discount'] > 0): ?><div><span>Discount</span><span>− <?= money($doc['discount']) ?></span></div><?php endif; ?>
            <div class="grand"><span>TOTAL</span><span><?= money($doc['total']) ?></span></div>
            <?php $docRate = (float)($doc['sls_rate'] ?? 0) ?: sls_rate(); ?>
            <?php if ($docRate > 0 && setting('sls_show', '1') === '1'): ?><div class="sls"><span>Total in shillings <small>($1 = <?= h(number_format($docRate)) ?>)</small></span><span><?= h(money_sls($doc['total'], $docRate)) ?></span></div><?php endif; ?>
            <div><span>Paid (<?= h($doc['payment_method']) ?>)</span><span><?= money($doc['paid']) ?></span></div>
            <?php if ((float)$doc['total'] - (float)$doc['paid'] > 0.001): ?>
                <div><strong>Balance due</strong><strong><?= money((float)$doc['total'] - (float)$doc['paid']) ?></strong></div>
                <?php if (sls_on()): ?><div class="sls"><span>Balance in shillings (today's rate)</span><span><?= h(money_sls((float)$doc['total'] - (float)$doc['paid'])) ?></span></div><?php endif; ?>
                <?php if (!empty($doc['due_date'])): ?><div><span>To be paid by</span><span><?= h(fmt_date($doc['due_date'])) ?></span></div><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ((float)$doc['total'] - (float)$doc['paid'] > 0.001): ?>
            <p class="terms">I agree to pay the balance of <?= money((float)$doc['total'] - (float)$doc['paid']) ?> to <?= h($shop) ?><?= !empty($doc['due_date']) ? ' by ' . h(fmt_date($doc['due_date'])) : '' ?>.</p>
            <div class="sign"><div>Customer signature</div><div>For <?= h($shop) ?></div></div>
        <?php endif; ?>
        <?php if ($doc['notes']): ?><p class="small">Note: <?= h($doc['notes']) ?></p><?php endif; ?>
        <?php if (setting('sale_terms')): ?><p class="terms small"><?= nl2br(h(setting('sale_terms'))) ?></p><?php endif; ?>
        <div class="foot"><?= h(setting('receipt_footer', 'Thank you!')) ?></div>

    <?php elseif ($type === 'service'): ?>
        <div class="doc-title">Service Receipt</div>
        <dl class="meta">
            <dt>Ticket</dt><dd><?= h($doc['ref_no']) ?></dd>
            <dt>Date</dt><dd><?= h(fmt_datetime($doc['done_at'])) ?></dd>
            <dt>Customer</dt><dd><?= h($doc['customer_name'] ?: 'Walk-in') ?></dd>
            <?php if ($doc['customer_phone']): ?><dt>Phone</dt><dd><?= h($doc['customer_phone']) ?></dd><?php endif; ?>
            <dt>Served by</dt><dd><?= h($doc['user'] ?? '') ?></dd>
        </dl>
        <table>
            <thead><tr><th>Service</th><th class="r">Qty</th><th class="r">Amount</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td><?= h($it['name']) ?><div class="small"><?= money($it['unit_price']) ?> / <?= h($it['unit']) ?></div></td>
                    <td class="r"><?= (int)$it['qty'] ?></td>
                    <td class="r"><?= money($it['qty'] * $it['unit_price']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="totals">
            <div><span>Subtotal</span><span><?= money($doc['subtotal']) ?></span></div>
            <?php if ((float)$doc['discount'] > 0): ?><div><span>Discount</span><span>− <?= money($doc['discount']) ?></span></div><?php endif; ?>
            <div class="grand"><span>TOTAL</span><span><?= money($doc['total']) ?></span></div>
            <?php $docRate = (float)($doc['sls_rate'] ?? 0) ?: sls_rate(); ?>
            <?php if ($docRate > 0 && setting('sls_show', '1') === '1'): ?><div class="sls"><span>Total in shillings <small>($1 = <?= h(number_format($docRate)) ?>)</small></span><span><?= h(money_sls($doc['total'], $docRate)) ?></span></div><?php endif; ?>
            <div><span>Paid (<?= h($doc['payment_method']) ?>)</span><span><?= money($doc['total']) ?></span></div>
        </div>
        <?php if ($doc['notes']): ?><p class="small">Note: <?= h($doc['notes']) ?></p><?php endif; ?>
        <div class="foot"><?= h(setting('receipt_footer', 'Thank you!')) ?></div>

    <?php elseif ($type === 'loan'): ?>
        <?php
        $given = $doc['direction'] === 'given';
        $loanBal = loan_balance($doc);
        ?>
        <div class="doc-title"><?= $given ? 'Loan Agreement &amp; Statement' : 'Borrowing Record &amp; Statement' ?></div>
        <dl class="meta">
            <dt>Loan no.</dt><dd><?= h($doc['loan_no']) ?></dd>
            <dt>Date</dt><dd><?= h(fmt_date($doc['loan_date'])) ?></dd>
            <dt><?= $given ? 'Borrower' : 'Lender' ?></dt><dd><?= h($doc['party_name']) ?></dd>
            <?php if ($doc['party_phone']): ?><dt>Phone</dt><dd><?= h($doc['party_phone']) ?></dd><?php endif; ?>
            <?php if ($given && $doc['id_number']): ?><dt>ID number</dt><dd><?= h(mask_id($doc['id_number'])) ?></dd><?php endif; ?>
            <dt>Due date</dt><dd><?= h(fmt_date($doc['due_date'])) ?></dd>
            <dt>Status</dt><dd><?= $doc['status'] === 'paid' ? 'Fully paid' : ($doc['status'] === 'written_off' ? 'Written off' : 'Open') ?></dd>
        </dl>
        <div class="box">
            <strong><?= $given ? ($doc['kind'] === 'goods' ? 'Goods / service given on credit' : 'Money lent') : ($doc['kind'] === 'goods' ? 'Goods received on credit' : 'Money borrowed') ?></strong>
            <?= h($doc['description'] ?: ($doc['kind'] === 'goods' ? 'On credit' : 'Cash loan')) ?>
            <?php if ($doc['kind'] === 'money' && $doc['method']): ?><div class="small">Paid by <?= h($doc['method']) ?></div><?php endif; ?>
        </div>
        <?php $loanLines = loan_items_of((int)$doc['id']); ?>
        <?php if ($loanLines): ?>
            <table style="margin-bottom:10px">
                <thead><tr><th>Item</th><th>User / debtor</th><th>Details</th><th class="r">Qty</th><th class="r">Price</th><th class="r">Total</th></tr></thead>
                <tbody>
                <?php foreach ($loanLines as $ln): ?>
                    <tr><td><?= h($ln['item']) ?><?= $ln['category'] ? '<div class="small">' . h($ln['category']) . '</div>' : '' ?></td><td><?= h($ln['debtor'] ?? '') ?></td><td class="small"><?= h($ln['details'] ?? '') ?></td><td class="r"><?= h(rtrim(rtrim(number_format((float)$ln['qty'], 2), '0'), '.')) ?></td><td class="r"><?= money_cost($ln['unit_price']) ?></td><td class="r"><?= money($ln['total']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <table>
            <thead><tr><th>Payment date</th><th>Method</th><th>Note</th><th class="r">Amount</th></tr></thead>
            <tbody>
            <?php if (!$items): ?><tr><td colspan="4" class="small">No payments yet.</td></tr><?php endif; ?>
            <?php foreach ($items as $it): ?>
                <tr><td><?= h(fmt_date($it['paid_at'])) ?></td><td><?= h($it['method']) ?></td><td class="small"><?= h($it['note'] ?? '') ?></td><td class="r"><?= money($it['amount']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="totals">
            <div><span>Loan amount</span><span><?= money($doc['amount']) ?></span></div>
            <div><span><?= $given ? 'Paid back to us' : 'Paid back by us' ?></span><span>− <?= money($doc['paid']) ?></span></div>
            <div class="grand"><span><?= $doc['status'] === 'written_off' ? 'WRITTEN OFF' : 'BALANCE' ?></span><span><?= money($loanBal) ?></span></div>
        </div>
        <?php if ($doc['notes']): ?><p class="small">Note: <?= nl2br(h($doc['notes'])) ?></p><?php endif; ?>
        <?php if ($given): ?>
            <p class="terms">I, the borrower, confirm that I received the <?= $doc['kind'] === 'goods' ? 'goods / service' : 'money' ?> described above from <?= h($shop) ?> on credit and I agree to pay the balance<?= $doc['due_date'] ? ' by ' . h(fmt_date($doc['due_date'])) : '' ?>.</p>
            <div class="sign"><div>Borrower signature</div><div>For <?= h($shop) ?></div></div>
        <?php else: ?>
            <p class="terms"><?= h($shop) ?> confirms that it received the <?= $doc['kind'] === 'goods' ? 'goods' : 'money' ?> described above from the lender and will pay the balance<?= $doc['due_date'] ? ' by ' . h(fmt_date($doc['due_date'])) : '' ?>.</p>
            <div class="sign"><div>Lender signature</div><div>For <?= h($shop) ?></div></div>
        <?php endif; ?>
        <p class="small" style="text-align:center;margin-top:10px">Printed <?= h(date('d M Y, g:i A')) ?> · Recorded by <?= h($doc['user'] ?? '—') ?></p>

    <?php else: ?>
        <div class="doc-title"><?= $doc['source'] === 'customer' ? 'Used Device Purchase Agreement' : 'Purchase Record' ?></div>
        <dl class="meta">
            <dt>Reference</dt><dd><?= h($doc['ref_no']) ?></dd>
            <dt>Date</dt><dd><?= h(fmt_date($doc['purchased_at'])) ?></dd>
            <?php if ($doc['source'] === 'customer'): ?>
                <dt>Seller</dt><dd><?= h($doc['seller'] ?? '') ?></dd>
                <dt>Phone</dt><dd><?= h($doc['phone'] ?? '') ?></dd>
                <dt>ID number</dt><dd><?= h((has_role('admin') || strtotime((string)$doc['created_at']) > time() - 86400) ? ($doc['id_number'] ?? '—') : mask_id($doc['id_number'])) ?></dd>
            <?php else: ?>
                <dt>Supplier</dt><dd><?= h($doc['supplier'] ?? '—') ?></dd>
            <?php endif; ?>
        </dl>
        <table>
            <thead><tr><th>Item</th><th>IMEI / Serial</th><th class="r">Qty</th><th class="r">Cost</th><th class="r">Amount</th></tr></thead>
            <tbody><?php foreach ($items as $it): ?>
                <tr><td><?= h($it['name']) ?></td><td><?= h($it['imei'] ?? '') ?></td><td class="r"><?= (int)$it['qty'] ?></td><td class="r"><?= money($it['unit_cost']) ?></td><td class="r"><?= money($it['qty'] * $it['unit_cost']) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
        <div class="totals">
            <div class="grand"><span>TOTAL</span><span><?= money($doc['total']) ?></span></div>
            <div><span>Paid (<?= h($doc['payment_method']) ?>)</span><span><?= money($doc['paid']) ?></span></div>
        </div>
        <?php if ($doc['source'] === 'customer'): ?>
            <p class="terms">I, the seller, confirm that I am the legal owner of the device(s) listed above, that they are not stolen, lost or under any finance/contract, and I transfer full ownership to <?= h($shop) ?> for the amount shown.</p>
            <div class="sign"><div>Seller signature</div><div>For <?= h($shop) ?></div></div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php if ($auto): ?><script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script><?php endif; ?>
</body>
</html>
