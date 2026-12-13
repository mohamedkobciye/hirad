<?php
declare(strict_types=1);

/*
 | Loan Register — the paper "debt register" layout:
 |   ACCOUNT — BRANCH (title bar)
 |   one coloured section per category (Examination, Books, ID Cards…)
 |     No. · Date · Items · User / debtor · Details / pages · Qty · Unit price · Total
 |     CATEGORY SUBTOTAL
 |   Branch summary (category · total qty · total amount · paid · balance)
 |   Account summary when all branches are shown
 | Used by pages/loan_register.php (screen) and print.php?type=loan_register (A4).
 */

/** Filters from the query string (shared by the page and the print view). */
function loan_register_filters(): array
{
    $dir = get_string('dir') === 'taken' ? 'taken' : 'given';
    $status = in_array(get_string('status'), ['open', 'all', 'paid'], true) ? get_string('status') : 'open';
    $from = valid_date(get_string('from'));
    $to = valid_date(get_string('to'));
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    return ['party' => get_int('party'), 'branch' => get_int('branch'), 'dir' => $dir, 'status' => $status, 'from' => $from, 'to' => $to];
}

/** Everything the register shows, grouped branch → category → lines. Null when the account does not exist. */
function loan_register_data(array $f): ?array
{
    $party = q_row('SELECT * FROM loan_parties WHERE id = ?', [$f['party']]);
    if (!$party) {
        return null;
    }
    $branches = q_all('SELECT * FROM loan_branches WHERE party_id = ? ORDER BY name', [(int)$party['id']]);
    $branchById = array_column($branches, null, 'id');
    $branch = $f['branch'] > 0 ? ($branchById[$f['branch']] ?? null) : null;
    $cats = array_column(q_all('SELECT * FROM loan_categories ORDER BY sort, name'), null, 'id');

    $where = ['l.party_id = :p', 'l.direction = :d'];
    $params = [':p' => (int)$party['id'], ':d' => $f['dir']];
    if ($branch) {
        $where[] = 'l.branch_id = :b';
        $params[':b'] = (int)$branch['id'];
    }
    if ($f['status'] === 'open') {
        $where[] = "l.status = 'open'";
    } elseif ($f['status'] === 'paid') {
        $where[] = "l.status = 'paid'";
    }
    if ($f['from'] !== '') {
        $where[] = 'l.loan_date >= :from';
        $params[':from'] = $f['from'];
    }
    if ($f['to'] !== '') {
        $where[] = 'l.loan_date <= :to';
        $params[':to'] = $f['to'];
    }
    $loans = q_all('SELECT l.* FROM loans l WHERE ' . implode(' AND ', $where) . ' ORDER BY l.loan_date, l.id', $params);

    $itemsByLoan = [];
    if ($loans) {
        $ids = implode(',', array_map(fn($l) => (int)$l['id'], $loans));
        foreach (q_all("SELECT * FROM loan_items WHERE loan_id IN ($ids) ORDER BY loan_id, sort, id") as $it) {
            $itemsByLoan[(int)$it['loan_id']][] = $it;
        }
    }

    $blank = fn() => ['qty' => 0.0, 'total' => 0.0];
    $sections = [];
    $catTotals = [];
    $sum = ['amount' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'qty' => 0.0, 'loans' => 0];
    foreach ($loans as $l) {
        $bk = (int)($l['branch_id'] ?? 0);
        if (!isset($sections[$bk])) {
            $sections[$bk] = [
                'id' => $bk,
                'name' => $bk && isset($branchById[$bk]) ? $branchById[$bk]['name'] : 'No branch',
                'cats' => [], 'amount' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'qty' => 0.0, 'loans' => 0,
            ];
        }
        $s = &$sections[$bk];
        $lines = $itemsByLoan[(int)$l['id']] ?? [[
            'category_id' => $l['category_id'],
            'item' => $l['description'] ?: ($l['kind'] === 'money' ? 'Cash loan' : 'Goods / service on credit'),
            'debtor' => null, 'details' => null, 'qty' => 1, 'unit_price' => $l['amount'], 'total' => $l['amount'],
        ]];
        foreach ($lines as $ln) {
            $ck = (int)($ln['category_id'] ?? 0);
            $ck = isset($cats[$ck]) ? $ck : 0;
            if (!isset($s['cats'][$ck])) {
                $s['cats'][$ck] = ['cat' => $cats[$ck] ?? ['id' => 0, 'name' => 'Other', 'tone' => 'slate', 'sort' => 9999], 'lines' => []] + $blank();
            }
            $s['cats'][$ck]['lines'][] = $ln + ['loan' => $l];
            $s['cats'][$ck]['qty'] += (float)$ln['qty'];
            $s['cats'][$ck]['total'] += (float)$ln['total'];
            $s['qty'] += (float)$ln['qty'];
            $catTotals[$ck] ??= ['cat' => $s['cats'][$ck]['cat']] + $blank();
            $catTotals[$ck]['qty'] += (float)$ln['qty'];
            $catTotals[$ck]['total'] += (float)$ln['total'];
            $sum['qty'] += (float)$ln['qty'];
        }
        $bal = $l['status'] === 'open' ? loan_balance($l) : 0.0;
        $s['amount'] += (float)$l['amount'];
        $s['paid'] += (float)$l['paid'];
        $s['balance'] += $bal;
        $s['loans']++;
        $sum['amount'] += (float)$l['amount'];
        $sum['paid'] += (float)$l['paid'];
        $sum['balance'] += $bal;
        $sum['loans']++;
        unset($s);
    }
    $byCat = fn($a, $b) => [(int)$a['cat']['sort'], $a['cat']['name']] <=> [(int)$b['cat']['sort'], $b['cat']['name']];
    foreach ($sections as &$s) {
        uasort($s['cats'], $byCat);
    }
    unset($s);
    uasort($catTotals, $byCat);
    uasort($sections, fn($a, $b) => [$a['id'] === 0, $a['name']] <=> [$b['id'] === 0, $b['name']]);

    return [
        'party' => $party, 'branch' => $branch, 'branches' => $branches, 'filters' => $f,
        'sections' => $sections, 'cat_totals' => $catTotals, 'sum' => $sum,
    ];
}

/** Prints the register. $links = true on screen (line → loan page). */
function loan_register_render(array $d, bool $links = true): void
{
    $f = $d['filters'];
    $given = $f['dir'] === 'given';
    $title = loan_account_name($d['party']['name'], $d['branch']['name'] ?? null);
    $period = $f['from'] !== '' || $f['to'] !== ''
        ? ($f['from'] !== '' ? fmt_date($f['from']) : 'start') . ' – ' . ($f['to'] !== '' ? fmt_date($f['to']) : fmt_date(date('Y-m-d')))
        : 'All dates';
    $statusWord = ['open' => 'Unpaid loans', 'paid' => 'Paid loans', 'all' => 'All loans'][$f['status']];
    $multi = !$d['branch'] && count($d['sections']) > 1;
    $num = fn(float $n) => rtrim(rtrim(number_format($n, 2), '0'), '.');
    ?>
    <div class="lr">
        <div class="lr-title"><?= h(mb_strtoupper($title)) ?></div>
        <div class="lr-sub">
            <?= $given ? 'LOAN / DEBT REGISTER — THEY OWE US' : 'BORROWING REGISTER — WE OWE THEM' ?>
            &nbsp;|&nbsp; <?= h($statusWord) ?> &nbsp;|&nbsp; <?= h($period) ?> &nbsp;|&nbsp; Date: <?= h(date('d/m/Y')) ?>
        </div>

        <?php if (!$d['sections']): ?>
            <p class="lr-empty">No <?= $f['status'] === 'open' ? 'unpaid ' : '' ?>loans for <?= h($title) ?><?= $period !== 'All dates' ? ' in this period' : '' ?>.</p>
        <?php endif; ?>

        <?php foreach ($d['sections'] as $s): ?>
            <?php if ($multi || !$d['branch']): ?><div class="lr-branch"><?= h(mb_strtoupper($d['party']['name'] . ' — ' . $s['name'])) ?></div><?php endif; ?>
            <?php foreach ($s['cats'] as $c): ?>
                <div class="lr-cat lr-<?= h($c['cat']['tone'] ?? 'green') ?>"><?= h(mb_strtoupper($c['cat']['name'])) ?></div>
                <table class="lr-table">
                    <thead><tr><th class="c">NO.</th><th>DATE</th><th>ITEMS</th><th>USER / DEBTOR</th><th>DETAILS / PAGES</th><th class="r">QUANTITY</th><th class="r">UNIT PRICE ($)</th><th class="r">TOTAL ($)</th></tr></thead>
                    <tbody>
                    <?php foreach ($c['lines'] as $i => $ln): ?>
                        <?php $l = $ln['loan']; ?>
                        <tr class="<?= $l['status'] !== 'open' ? 'lr-closed' : '' ?>">
                            <td class="c"><?= $i + 1 ?></td>
                            <td class="nowrap"><?= h(fmt_date($l['loan_date'], 'd/m/Y')) ?>
                                <div class="lr-no"><?php if ($links): ?><a href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>"><?= h($l['loan_no']) ?></a><?php else: ?><?= h($l['loan_no']) ?><?php endif; ?><?= $l['status'] === 'paid' ? ' · paid' : ($l['status'] === 'written_off' ? ' · written off' : '') ?></div></td>
                            <td><?= h($ln['item']) ?></td>
                            <td><?= h($ln['debtor'] ?? '') ?></td>
                            <td><?= h($ln['details'] ?? '') ?></td>
                            <td class="r"><?= h($num((float)$ln['qty'])) ?></td>
                            <td class="r"><?= money_cost($ln['unit_price']) ?></td>
                            <td class="r"><?= money($ln['total']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><td colspan="5"><?= h(mb_strtoupper($c['cat']['name'])) ?> SUBTOTAL</td><td class="r"><?= h($num($c['qty'])) ?></td><td></td><td class="r"><?= money($c['total']) ?></td></tr></tfoot>
                </table>
            <?php endforeach; ?>

            <table class="lr-summary">
                <thead><tr><th colspan="3" class="lr-sum-head"><?= h(mb_strtoupper(($s['id'] ? $s['name'] . ' ' : '') . 'BRANCH SUMMARY')) ?></th></tr>
                <tr><th>CATEGORY</th><th class="r">TOTAL QUANTITY</th><th class="r">TOTAL AMOUNT ($)</th></tr></thead>
                <tbody>
                <?php foreach ($s['cats'] as $c): ?>
                    <tr><td><?= h(mb_strtoupper($c['cat']['name'])) ?></td><td class="r"><?= h($num($c['qty'])) ?></td><td class="r"><?= money($c['total']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="lr-grand"><td>GRAND TOTAL</td><td class="r"><?= h($num($s['qty'])) ?></td><td class="r"><?= money($s['amount']) ?></td></tr>
                    <tr><td><?= $given ? 'PAID TO US' : 'PAID BY US' ?></td><td></td><td class="r"><?= money($s['paid']) ?></td></tr>
                    <tr class="lr-bal"><td><?= $given ? 'BALANCE — THEY OWE US' : 'BALANCE — WE OWE' ?></td><td></td><td class="r"><?= money($s['balance']) ?><?= sls_on() && $s['balance'] > 0 ? '<small>' . h(money_sls($s['balance'])) . '</small>' : '' ?></td></tr>
                </tfoot>
            </table>
        <?php endforeach; ?>

        <?php if ($multi): ?>
            <table class="lr-summary lr-account">
                <thead><tr><th colspan="5" class="lr-sum-head"><?= h(mb_strtoupper($d['party']['name'])) ?> — ALL BRANCHES SUMMARY</th></tr>
                <tr><th>BRANCH</th><th class="r">QUANTITY</th><th class="r">AMOUNT ($)</th><th class="r">PAID ($)</th><th class="r">BALANCE ($)</th></tr></thead>
                <tbody>
                <?php foreach ($d['sections'] as $s): ?>
                    <tr><td><?= h(mb_strtoupper($s['name'])) ?></td><td class="r"><?= h($num($s['qty'])) ?></td><td class="r"><?= money($s['amount']) ?></td><td class="r"><?= money($s['paid']) ?></td><td class="r"><?= money($s['balance']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="lr-grand"><td>GRAND TOTAL</td><td class="r"><?= h($num($d['sum']['qty'])) ?></td><td class="r"><?= money($d['sum']['amount']) ?></td><td class="r"><?= money($d['sum']['paid']) ?></td><td class="r"><?= money($d['sum']['balance']) ?><?= sls_on() && $d['sum']['balance'] > 0 ? '<small>' . h(money_sls($d['sum']['balance'])) . '</small>' : '' ?></td></tr></tfoot>
            </table>
            <table class="lr-summary">
                <thead><tr><th colspan="3" class="lr-sum-head">BY CATEGORY — ALL BRANCHES</th></tr>
                <tr><th>CATEGORY</th><th class="r">TOTAL QUANTITY</th><th class="r">TOTAL AMOUNT ($)</th></tr></thead>
                <tbody>
                <?php foreach ($d['cat_totals'] as $c): ?>
                    <tr><td><?= h(mb_strtoupper($c['cat']['name'])) ?></td><td class="r"><?= h($num($c['qty'])) ?></td><td class="r"><?= money($c['total']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="lr-grand"><td>GRAND TOTAL</td><td class="r"><?= h($num($d['sum']['qty'])) ?></td><td class="r"><?= money($d['sum']['amount']) ?></td></tr></tfoot>
            </table>
        <?php endif; ?>
    </div>
    <?php
}
