<?php
declare(strict_types=1);

/*
 | Printable A4 Daily Sheet — laid out like the shop's paper form.
 | Included from print.php (?type=daily_sheet&date=YYYY-MM-DD).
 */

$date = valid_date((string)($_GET['date'] ?? '')) ?: date('Y-m-d');
$data = daily_sheet_data($date);
$S = $data['sections'];
$sheet = $data['sheet'];

/** Rows of a section padded with blank lines so the sheet keeps its paper look. */
$pad = function (array $lines, int $min): array {
    while (count($lines) < $min) {
        $lines[] = null;
    }
    return $lines;
};
$amt = fn($v) => number_format((float)$v, 2);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Daily Sheet <?= h(fmt_date($date)) ?> · <?= h($shop) ?></title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f4; font: 11.5px/1.35 "Segoe UI", Roboto, Arial, sans-serif; color: #111; }
        :root { --ink: #141b5e; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 14px; }
        .toolbar button, .toolbar a { background: #0a8a4f; color: #fff; border: 0; border-radius: 8px; padding: 9px 16px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; }
        .toolbar a { background: #1f2937; }
        .page { width: 210mm; min-height: 297mm; margin: 0 auto 24px; background: #fff; padding: 12mm 12mm 10mm; box-shadow: 0 4px 20px rgba(0,0,0,.08); }
        .top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
        .top .brand { display: flex; align-items: center; gap: 10px; }
        .top .brand img { width: 40px; height: 40px; border-radius: 8px; }
        .top h1 { margin: 0; font: italic 800 22px/1 Georgia, "Times New Roman", serif; color: var(--ink); }
        .top .shop { font-size: 11px; color: #555; }
        .date { display: flex; align-items: center; gap: 8px; font: italic 800 15px Georgia, serif; color: var(--ink); }
        .date span { border: 1.5px solid var(--ink); border-radius: 8px; padding: 4px 12px; font: 700 12px "Segoe UI", Arial, sans-serif; color: #111; }
        .grid { display: grid; grid-template-columns: 55% 1fr; gap: 10px; }
        .col { display: flex; flex-direction: column; gap: 10px; }
        .box { border: 1.5px solid var(--ink); border-radius: 14px; padding: 6px 8px 8px; }
        .box h2 { margin: 0 0 4px; font-size: 11px; font-weight: 800; text-transform: uppercase; color: var(--ink); letter-spacing: .03em; }
        .split { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 10px; font-weight: 800; color: var(--ink); border: 1px solid var(--ink); padding: 3px 5px; background: #f3f6ff; }
        td { border: 1px solid #8ea2d8; padding: 3px 5px; height: 19px; vertical-align: top; }
        td.r, th.r { text-align: right; white-space: nowrap; }
        td .s { display: block; font-size: 9px; color: #666; }
        tfoot td { font-weight: 800; border-top: 1.5px solid var(--ink); background: #f8faff; }
        .tbox { border: 1.5px solid var(--ink); }
        .tbox h2 { margin: 0; padding: 3px 6px; font-size: 10.5px; font-weight: 800; color: var(--ink); border-bottom: 1px solid var(--ink); text-transform: none; }
        .tbox table th, .tbox table td { border-left: 0; }
        .tbox table tr > *:last-child { border-right: 0; }
        .kh h2 { text-align: center; font: italic 800 13px Georgia, serif; color: var(--ink); text-transform: none; }
        .boxes { display: grid; grid-template-columns: repeat(6, 1fr); border: 2px solid var(--ink); margin-top: 10px; }
        .boxes div { border-left: 2px solid var(--ink); padding: 5px 7px; min-height: 58px; display: flex; flex-direction: column; }
        .boxes div:first-child { border-left: 0; }
        .boxes b { font-size: 11px; color: var(--ink); }
        .boxes small { font-size: 8.5px; color: #666; }
        .boxes strong { margin-top: auto; text-align: right; font-size: 13.5px; }
        .totals { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-top: 10px; }
        .totals div { border: 1.5px solid var(--ink); border-radius: 10px; padding: 6px 8px; }
        .totals span { display: block; font-size: 9.5px; color: #555; text-transform: uppercase; font-weight: 700; }
        .totals strong { font-size: 15px; }
        .totals .net { background: #0a8a4f; color: #fff; } .totals .net span { color: #cdebda; }
        .foot { display: flex; justify-content: space-between; gap: 16px; margin-top: 16px; font-size: 10px; color: #444; }
        .foot .sig { flex: 1; border-top: 1px solid #111; text-align: center; padding-top: 3px; }
        .notes { margin-top: 8px; font-size: 10.5px; }
        .stamp { font-size: 10px; color: #555; margin-top: 6px; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .page { box-shadow: none; margin: 0; padding: 0; width: auto; min-height: 0; }
            @page { size: A4; margin: 9mm; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button onclick="window.print()">🖨 Print</button>
    <a href="index.php?page=daily_sheet&date=<?= h($date) ?>">Back to sheet</a>
</div>

<div class="page">
    <div class="top">
        <div class="brand">
            <img src="assets/images/logo-mark.png" alt="">
            <div><h1>Daily Sheet</h1><div class="shop"><?= h($shop) ?><?= setting('shop_phone') ? ' · ' . h(setting('shop_phone')) : '' ?></div></div>
        </div>
        <div class="date">Date <span><?= h(date('d / m / Y', strtotime($date))) ?></span></div>
    </div>

    <div class="grid">
        <div class="col">
            <?php foreach ([['device', 'accessory'], ['book', 'stationery']] as $pair): ?>
                <div class="box">
                    <div class="split">
                        <?php foreach ($pair as $k): ?>
                            <table>
                                <thead><tr><th colspan="2"><?= h(strtoupper($S[$k]['label'])) ?></th></tr></thead>
                                <tbody>
                                <?php foreach ($pad($S[$k]['lines'], 9) as $l): ?>
                                    <tr><?php if ($l): ?><td><?= h(mb_strimwidth(($l['qty'] > 1 ? $l['qty'] . '× ' : '') . $l['item'], 0, 26, '…')) ?><span class="s"><?= h($l['ref'] ?? $l['method']) ?></span></td><td class="r"><?= $amt($l['total']) ?></td><?php else: ?><td></td><td></td><?php endif; ?></tr>
                                <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><td>Total</td><td class="r"><?= $amt($S[$k]['total']) ?></td></tr></tfoot>
                            </table>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="col">
            <?php foreach (['printing' => 6, 'service' => 7] as $k => $rows): ?>
                <div class="tbox">
                    <h2><?= h($S[$k]['label']) ?></h2>
                    <table>
                        <thead><tr><th>Item</th><th class="r">Qty</th><th class="r">Amount</th></tr></thead>
                        <tbody><?php foreach ($pad($S[$k]['lines'], $rows) as $l): ?>
                            <tr><?php if ($l): ?><td><?= h(mb_strimwidth($l['item'], 0, 48, '…')) ?></td><td class="r"><?= (int)$l['qty'] ?></td><td class="r"><?= $amt($l['total']) ?></td><?php else: ?><td></td><td></td><td></td><?php endif; ?></tr>
                        <?php endforeach; ?></tbody>
                        <tfoot><tr><td colspan="2">Total</td><td class="r"><?= $amt($S[$k]['total']) ?></td></tr></tfoot>
                    </table>
                </div>
            <?php endforeach; ?>
            <div class="tbox">
                <h2>COMMISSIONS</h2>
                <table>
                    <tbody><?php foreach ($pad($S['commission']['lines'], 3) as $l): ?>
                        <tr><?php if ($l): ?><td><?= h(mb_strimwidth($l['item'], 0, 56, '…')) ?></td><td class="r"><?= $amt($l['total']) ?></td><?php else: ?><td></td><td></td><?php endif; ?></tr>
                    <?php endforeach; ?></tbody>
                    <tfoot><tr><td>Total</td><td class="r"><?= $amt($S['commission']['total']) ?></td></tr></tfoot>
                </table>
            </div>
            <div class="box kh">
                <h2>Kharashaad</h2>
                <table>
                    <tbody>
                    <?php foreach ($pad($data['expenses'], 5) as $e): ?>
                        <tr><?php if ($e): ?><td><?= h(mb_strimwidth((string)($e['description'] ?: $e['category']), 0, 44, '…')) ?></td><td class="r"><?= $amt($e['amount']) ?></td><?php else: ?><td></td><td></td><?php endif; ?></tr>
                    <?php endforeach; ?>
                    <?php foreach ($data['bought'] as $b): ?>
                        <tr><td>Bought: <?= h(mb_strimwidth((string)($b['party'] ?: $b['ref_no']), 0, 36, '…')) ?></td><td class="r"><?= $amt($b['amount']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><td>Total</td><td class="r"><?= $amt($data['out_total']) ?></td></tr></tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="boxes">
        <?php foreach ($data['boxes'] as $b): ?>
            <div>
                <b><?= h($b['code']) ?></b>
                <small><?= h($b['label']) ?></small>
                <strong><?= $b['value'] ? ($b['cur'] === 'sls' ? number_format($b['value'], 0) : $amt($b['value'])) : '' ?></strong>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="totals">
        <div><span>Total income</span><strong><?= money($data['income_total']) ?></strong></div>
        <div><span>Kharashaad &amp; bought</span><strong><?= money($data['out_total']) ?></strong></div>
        <div class="net"><span>Net for the day</span><strong><?= money($data['net']) ?></strong></div>
        <div><span>Counted · difference</span><strong><?= $data['counted_any'] ? money($data['counted_total']) : '—' ?></strong><?php if ($data['counted_any']): ?> <small><?= ($data['difference'] > 0 ? '+' : '') . money($data['difference']) ?></small><?php endif; ?></div>
    </div>
    <?php if ($data['loans']): ?>
        <p class="stamp"><strong>Loans (deyn):</strong>
            <?php foreach ($data['loans'] as $i => $l): ?><?= $i ? ' · ' : '' ?><?= h($l['ref'] . ' ' . $l['item']) ?> <?= $l['in'] ? '+' : '−' ?><?= $amt($l['amount']) ?><?php endforeach; ?>
            — in +<?= money($data['loans_in']) ?>, out −<?= money($data['loans_out']) ?> (included in the net)
        </p>
    <?php endif; ?>
    <?php if ($data['discounts'] > 0 || $data['credit'] > 0 || $data['old_balances'] > 0): ?>
        <p class="stamp">
            <?php if ($data['discounts'] > 0): ?>Discounts: −<?= money($data['discounts']) ?> · <?php endif; ?>
            <?php if ($data['credit'] > 0): ?>Sold on credit: −<?= money($data['credit']) ?> · <?php endif; ?>
            <?php if ($data['old_balances'] > 0): ?>Old balances collected: +<?= money($data['old_balances']) ?><?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($data['rate'] > 0): ?><p class="stamp">Shilling rate: <?= number_format($data['rate']) ?> Sh = $1</p><?php endif; ?>
    <?php if (!empty($sheet['notes'])): ?><p class="notes"><strong>Notes:</strong> <?= h($sheet['notes']) ?></p><?php endif; ?>

    <div class="foot">
        <div class="sig">Prepared by<?= $data['closed'] && $sheet['closed_by_name'] ? ': ' . h($sheet['closed_by_name']) : '' ?></div>
        <div class="sig">Checked by (manager)</div>
    </div>
    <p class="stamp"><?= $data['closed'] ? 'Closed ' . h(fmt_datetime($sheet['closed_at'])) : 'Not closed yet' ?> · Printed <?= h(date('d M Y H:i')) ?></p>
</div>
</body>
</html>
