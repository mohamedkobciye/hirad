<?php
declare(strict_types=1);

/* A4 print of the Loan Register (print.php?type=loan_register&party=…&branch=…). */
require_once __DIR__ . '/loan_register.php';

$f = loan_register_filters();
$d = $f['party'] ? loan_register_data($f) : null;
if (!$d) {
    http_response_code(404);
    exit('Document not found.');
}
$shop = shop_name();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Loan Register · <?= h(loan_account_name($d['party']['name'], $d['branch']['name'] ?? null)) ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <link rel="stylesheet" href="assets/css/loan_register.css?v=<?= h(APP_VERSION) ?>">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f4; font: 13px/1.45 "Segoe UI", Roboto, Arial, sans-serif; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 14px; }
        .toolbar button, .toolbar a { background: #0a8a4f; color: #fff; border: 0; border-radius: 8px; padding: 9px 16px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
        .toolbar a { background: #1f2937; }
        .sheet { width: 210mm; max-width: 100%; margin: 0 auto 24px; background: #fff; padding: 10mm; box-shadow: 0 4px 20px rgba(0,0,0,.08); }
        .shop { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; font-size: 11px; color: #555; }
        .shop img { width: 38px; height: 38px; border-radius: 8px; }
        .shop strong { display: block; font-size: 13px; color: #111; }
        .sign { display: flex; gap: 30px; margin-top: 34px; } .sign div { flex: 1; border-top: 1px solid #111; text-align: center; font-size: 10.5px; padding-top: 3px; }
        .printed { text-align: center; font-size: 10px; color: #777; margin-top: 14px; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { box-shadow: none; margin: 0; padding: 0; width: auto; }
            @page { size: A4; margin: 10mm; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">🖨 Print</button>
    <a href="javascript:window.close()">Close</a>
</div>
<div class="sheet">
    <div class="shop">
        <img src="assets/images/logo-mark.png" alt="">
        <div><strong><?= h($shop) ?></strong><?= h(setting('shop_address')) ?><?= setting('shop_phone') ? ' · Tel ' . h(setting('shop_phone')) : '' ?></div>
    </div>
    <?php loan_register_render($d, false); ?>
    <div class="sign">
        <div><?= $f['dir'] === 'given' ? 'Received / confirmed by (' . h($d['party']['name']) . ')' : 'For ' . h($d['party']['name']) ?></div>
        <div>For <?= h($shop) ?></div>
    </div>
    <p class="printed">Printed <?= h(date('d M Y, g:i A')) ?> by <?= h(current_user()['name'] ?? '') ?></p>
</div>
<?php if (isset($_GET['auto'])): ?><script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script><?php endif; ?>
</body>
</html>
