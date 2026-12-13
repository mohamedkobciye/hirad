<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/loan_form.php';

// "Credit sales" tab: POS invoices that still have a balance
if (get_string('tab') === 'credit') {
    require __DIR__ . '/loans_credit.php';
    return;
}

$term = get_string('q');
$dir = get_string('dir');
if (!in_array($dir, ['given', 'taken'], true)) {
    $dir = '';
}
$statusTabs = ['open' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'written_off' => 'Written off', 'all' => 'All'];
$status = get_string('status');
if (!isset($statusTabs[$status])) {
    $status = $term !== '' ? 'all' : 'open'; // a search looks through every loan of that person
}
$from = valid_date(get_string('from'));
$to = valid_date(get_string('to'));
if ($from !== '' && $to !== '' && $from > $to) {
    [$from, $to] = [$to, $from];
}
$partyF = get_string('party'); // account id, or "none" = individuals only
$partyF = $partyF === 'none' || ctype_digit($partyF) ? $partyF : '';
$page = max(1, get_int('p', 1));
$per = 30;

$where = ['1=1'];
$params = [];
if ($term !== '') {
    $where[] = '(l.loan_no LIKE :t OR l.party_name LIKE :t OR l.party_phone LIKE :t OR l.description LIKE :t OR l.notes LIKE :t OR c.name LIKE :t OR c.phone LIKE :t'
        . (preg_match_all('/\d/', $term) >= 4 ? " OR REPLACE(REPLACE(REPLACE(COALESCE(l.party_phone, ''), ' ', ''), '-', ''), '+', '') LIKE :digits" : '') . ')';
    $params[':t'] = '%' . $term . '%';
    if (preg_match_all('/\d/', $term) >= 4) {
        $params[':digits'] = '%' . preg_replace('/\D+/', '', $term) . '%';
    }
}
if ($dir !== '') {
    $where[] = 'l.direction = :dir';
    $params[':dir'] = $dir;
}
if ($status === 'open') {
    $where[] = "l.status = 'open'";
} elseif ($status === 'overdue') {
    $where[] = "l.status = 'open' AND l.due_date < CURDATE() AND l.paid < l.amount";
} elseif ($status !== 'all') {
    $where[] = 'l.status = :st';
    $params[':st'] = $status;
}
if ($partyF === 'none') {
    $where[] = 'l.party_id IS NULL';
} elseif ($partyF !== '') {
    $where[] = 'l.party_id = :party';
    $params[':party'] = (int)$partyF;
}
if ($from !== '') {
    $where[] = 'l.loan_date >= :from';
    $params[':from'] = $from;
}
if ($to !== '') {
    $where[] = 'l.loan_date <= :to';
    $params[':to'] = $to;
}
$w = implode(' AND ', $where);
$join = 'FROM loans l LEFT JOIN customers c ON c.id = l.customer_id';

$found = ['given' => ['n' => 0, 'amount' => 0.0, 'paid' => 0.0, 'balance' => 0.0], 'taken' => ['n' => 0, 'amount' => 0.0, 'paid' => 0.0, 'balance' => 0.0]];
foreach (q_all("SELECT l.direction, COUNT(*) n, COALESCE(SUM(l.amount),0) amount, COALESCE(SUM(l.paid),0) paid,
                       COALESCE(SUM(CASE WHEN l.status = 'open' THEN l.amount - l.paid ELSE 0 END),0) balance
                $join WHERE $w GROUP BY l.direction", $params) as $r) {
    $found[$r['direction']] = ['n' => (int)$r['n'], 'amount' => (float)$r['amount'], 'paid' => (float)$r['paid'], 'balance' => (float)$r['balance']];
}
$total = $found['given']['n'] + $found['taken']['n'];
$rows = q_all(
    "SELECT l.*, u.name AS user, lc.name AS category $join LEFT JOIN users u ON u.id = l.user_id LEFT JOIN loan_categories lc ON lc.id = l.category_id
     WHERE $w ORDER BY (l.status = 'open') DESC, l.loan_date DESC, l.id DESC LIMIT $per OFFSET " . (($page - 1) * $per),
    $params
);

// Position of the whole loan book (not filtered)
$book = q_row(
    "SELECT
        COALESCE(SUM(CASE WHEN direction = 'given' AND status = 'open' THEN amount - paid END), 0) AS owed_to_us,
        COUNT(CASE WHEN direction = 'given' AND status = 'open' THEN 1 END) AS owed_to_us_n,
        COALESCE(SUM(CASE WHEN direction = 'taken' AND status = 'open' THEN amount - paid END), 0) AS we_owe,
        COUNT(CASE WHEN direction = 'taken' AND status = 'open' THEN 1 END) AS we_owe_n,
        COALESCE(SUM(CASE WHEN direction = 'given' AND status = 'open' AND due_date < CURDATE() THEN amount - paid END), 0) AS overdue,
        COUNT(CASE WHEN direction = 'given' AND status = 'open' AND due_date < CURDATE() THEN 1 END) AS overdue_n,
        COUNT(CASE WHEN direction = 'taken' AND status = 'open' AND due_date < CURDATE() THEN 1 END) AS we_late_n,
        COUNT(*) AS all_n
     FROM loans"
);
$collectedMonth = (float)q_val("SELECT COALESCE(SUM(lp.amount),0) FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id WHERE l.direction = 'given' AND lp.paid_at >= ?", [date('Y-m-01')]);
$credit = q_row('SELECT COUNT(*) n, COALESCE(SUM(total - paid),0) owed, COUNT(CASE WHEN due_date < CURDATE() THEN 1 END) late_n FROM sales WHERE paid < total');

$customers = loan_customer_options();
$preset = [];
if (($cid = get_int('customer_id')) > 0) {
    $preset['customer_id'] = $cid;
}
if (($pid = get_int('party_id')) > 0) {
    $preset['party_id'] = $pid;
    $preset['branch_id'] = get_int('branch_id') ?: null;
}
if (get_string('new_dir') === 'taken' || ($dir === 'taken' && !isset($preset['customer_id']))) {
    $preset['direction'] = 'taken';
}
$autoOpen = isset($_GET['add']);
$filters = ['page' => 'loans', 'q' => $term, 'dir' => $dir, 'party' => $partyF, 'from' => $from, 'to' => $to];
$partyList = loan_parties_list(false);

render_layout('Loans & Credit', 'loans', function () use ($rows, $found, $total, $book, $collectedMonth, $credit, $term, $dir, $status, $statusTabs, $from, $to, $page, $per, $customers, $preset, $autoOpen, $filters, $partyF, $partyList) {
    $dirs = loan_directions();
    ?>
    <?php loans_tabs('loans'); ?>

    <div class="stat-strip">
        <div><span>Total owed to us</span><strong class="text-red"><?= money((float)$book['owed_to_us'] + (float)$credit['owed']) ?></strong><small class="muted">Loans + credit sales</small></div>
        <div><span>They owe us (loans)</span><strong class="text-red"><?= money($book['owed_to_us']) ?></strong><small class="muted"><?= (int)$book['owed_to_us_n'] ?> open loan(s)</small></div>
        <div><span>Credit sales owed</span><strong class="text-red"><?= money($credit['owed']) ?></strong><small class="muted"><a class="link" href="index.php?page=loans&tab=credit"><?= (int)$credit['n'] ?> invoice(s)<?= (int)$credit['late_n'] > 0 ? ' · ' . (int)$credit['late_n'] . ' late' : '' ?></a></small></div>
        <div><span>We owe</span><strong><?= money($book['we_owe']) ?></strong><small class="muted"><?= (int)$book['we_owe_n'] ?> open loan(s)<?= (int)$book['we_late_n'] > 0 ? ' · ' . (int)$book['we_late_n'] . ' late' : '' ?></small></div>
        <div><span>Overdue to collect</span><strong class="<?= (float)$book['overdue'] > 0 ? 'text-red' : '' ?>"><?= money($book['overdue']) ?></strong><small class="muted"><?= (int)$book['overdue_n'] ?> loan(s) past due date</small></div>
        <div><span>Collected this month</span><strong class="text-green"><?= money($collectedMonth) ?></strong><small class="muted">Repayments received since <?= h(fmt_date(date('Y-m-01'), 'd M')) ?></small></div>
    </div>

    <div class="page-actions">
        <form class="filters" method="get" role="search">
            <input type="hidden" name="page" value="loans">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Name, phone or loan no."></div>
            <select name="dir" aria-label="Type">
                <option value="">Lent out &amp; borrowed</option>
                <?php foreach ($dirs as $k => $d): ?><option value="<?= h($k) ?>" <?= $dir === $k ? 'selected' : '' ?>><?= h($d['long']) ?></option><?php endforeach; ?>
            </select>
            <select name="party" aria-label="Account">
                <option value="">All accounts &amp; people</option>
                <option value="none" <?= $partyF === 'none' ? 'selected' : '' ?>>Individuals only</option>
                <?php foreach ($partyList as $pid => $pp): ?><option value="<?= (int)$pid ?>" <?= $partyF === (string)$pid ? 'selected' : '' ?>><?= h($pp['name']) ?></option><?php endforeach; ?>
            </select>
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($from) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($to) ?>"></label>
            <button class="btn btn-light"><?= icon('filter') ?> Search</button>
            <?php if ($term !== '' || $dir !== '' || $partyF !== '' || $from !== '' || $to !== ''): ?><a class="btn btn-light" href="index.php?page=loans"><?= icon('x') ?> Clear</a><?php endif; ?>
        </form>
        <div class="spacer"></div>
        <?php if ($partyF !== '' && $partyF !== 'none'): ?>
            <a class="btn btn-light" href="index.php?page=loan_register&party=<?= (int)$partyF ?>"><?= icon('receipt') ?> Register</a>
        <?php endif; ?>
        <?php if (can_view('loan_report')): ?>
            <a class="btn btn-light" href="index.php?page=loan_report"><?= icon('trend') ?> Loan report</a>
        <?php endif; ?>
        <button class="btn btn-primary" data-modal-open="loan-add"><?= icon('plus') ?> New loan</button>
    </div>

    <div class="chips wrap loan-tabs">
        <?php foreach ($statusTabs as $k => $label): ?>
            <a class="chip<?= $status === $k ? ' active' : '' ?>" href="index.php?<?= h(http_build_query($filters + ['status' => $k])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <?php if (!$rows): ?>
            <?php if ((int)$book['all_n'] === 0): ?>
                <?php empty_state('money', 'No loans yet', 'Record money or goods you give on credit (deyn) and money the shop borrows. Repayments, balances and due dates are tracked here.', '<button class="btn btn-primary btn-sm" data-modal-open="loan-add">' . icon('plus') . ' New loan</button>'); ?>
            <?php else: ?>
                <?php empty_state('search', 'No loans match', $term !== '' ? 'Nothing found for “' . $term . '”. Try part of the name or phone number.' : 'Try another status or date range.'); ?>
            <?php endif; ?>
        <?php else: ?>
            <div class="card-head loan-found">
                <h3><?= $total ?> loan(s)<?= $term !== '' ? ' for “' . h($term) . '”' : '' ?></h3>
                <div class="loan-found-sums">
                    <?php foreach ($dirs as $k => $d): ?>
                        <?php if ($found[$k]['n'] === 0) continue; ?>
                        <span><?= loan_direction_badge($k) ?> <?= money($found[$k]['amount']) ?> · <?= h(strtolower($d['paid_word'])) ?> <?= money($found[$k]['paid']) ?> · <strong><?= h(strtolower($d['balance_word'])) ?> <?= money($found[$k]['balance']) ?></strong></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table loan-table">
                    <thead><tr><th>Loan</th><th>Person</th><th>Type</th><th>Description</th><th class="num">Amount</th><th class="num">Balance</th><th>Due</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $l): ?>
                        <?php $bal = loan_balance($l); $late = loan_days_late($l); ?>
                        <tr class="<?= $late > 0 ? 'loan-late' : '' ?>">
                            <td class="nowrap"><a class="link strong" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>"><?= h($l['loan_no']) ?></a><div class="muted small"><?= h(fmt_date($l['loan_date'])) ?></div></td>
                            <td>
                                <a class="strong" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>"><?= h($l['party_name']) ?></a>
                                <div class="muted small nowrap"><?php if ($l['party_id']): ?><a class="link" href="index.php?page=loan_register&party=<?= (int)$l['party_id'] ?><?= $l['branch_id'] ? '&branch=' . (int)$l['branch_id'] : '' ?>"><?= icon('store') ?> Register</a> · <?php endif; ?><?= $l['party_phone'] ? h($l['party_phone']) : '—' ?></div>
                            </td>
                            <td class="nowrap"><?= loan_direction_badge($l['direction']) ?><div class="muted small"><?= $l['kind'] === 'goods' ? 'Goods / service' : 'Money · ' . h($l['method'] ?? '') ?></div></td>
                            <td class="clip" title="<?= h($l['description'] ?? '') ?>"><?= $l['category'] ? '<span class="badge badge-slate">' . h($l['category']) . '</span> ' : '' ?><?= h($l['description'] ?? '') ?: ($l['category'] ? '' : '<span class="muted">—</span>') ?></td>
                            <td class="num"><?= money($l['amount']) ?><?php if ((float)$l['paid'] > 0): ?><div class="small text-green"><?= h(strtolower($dirs[$l['direction']]['paid_word'])) ?> <?= money($l['paid']) ?></div><?php endif; ?></td>
                            <td class="num strong <?= $l['status'] === 'open' && $bal > 0 ? ($l['direction'] === 'given' ? 'text-red' : '') : 'muted' ?>"><?= $l['status'] === 'written_off' ? '<s>' . money($bal) . '</s>' : money($bal) ?></td>
                            <td class="nowrap"><?= $l['due_date'] ? h(fmt_date($l['due_date'])) : '<span class="muted">—</span>' ?><?php if ($late > 0): ?><div class="text-red small strong"><?= $late ?> day<?= $late === 1 ? '' : 's' ?> late</div><?php endif; ?></td>
                            <td><?= loan_status_badge($l) ?></td>
                            <td class="actions">
                                <?php if ($l['status'] === 'open' && $bal > 0): ?>
                                    <button class="icon-btn" title="<?= h($dirs[$l['direction']]['pay']) ?>" data-modal-open="loan-pay" data-fill='<?= h(json_encode(['id' => (int)$l['id'], 'who' => $l['loan_no'] . ' · ' . $l['party_name'] . ' · ' . strtolower($dirs[$l['direction']]['balance_word']) . ' ' . money($bal), 'amount' => $bal])) ?>'><?= icon('money') ?></button>
                                <?php endif; ?>
                                <a class="icon-btn" title="Open" href="index.php?page=loan_view&id=<?= (int)$l['id'] ?>"><?= icon('eye') ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php pager($total, $per, $page, $filters + ['status' => $status]); ?>
        <?php endif; ?>
    </div>

    <?php modal_start('loan-add', 'New loan', 'modal-xl'); ?>
    <form method="post" action="actions/loan.php" class="modal-body" data-loan-form autocomplete="off">
        <?= csrf_field() ?><?= back_field() ?><input type="hidden" name="op" value="create">
        <?php loan_form_fields($preset, $customers); ?>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary"><?= icon('check') ?> Save loan</button></div>
    </form>
    <?php modal_end(); ?>

    <?php loan_pay_modal(); ?>
    <?php loan_form_script(); ?>
    <?php if ($autoOpen): ?><script>document.addEventListener('DOMContentLoaded', () => openModal('loan-add'));</script><?php endif; ?>
    <?php
});
