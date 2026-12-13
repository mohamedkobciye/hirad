<?php
declare(strict_types=1);

require_once __DIR__ . '/../components/loan_register.php';

$f = loan_register_filters();
$parties = loan_parties_list(false);
if (!$f['party'] && $parties) {
    $f['party'] = (int)array_key_first($parties);
}
$d = $f['party'] ? loan_register_data($f) : null;
if (!$d) {
    set_flash('error', $parties ? 'Account not found.' : 'Add an institution or company first.');
    redirect('index.php?page=loan_accounts');
}
$query = array_filter(['party' => $f['party'], 'branch' => $f['branch'] ?: null, 'dir' => $f['dir'] === 'taken' ? 'taken' : null,
    'status' => $f['status'] !== 'open' ? $f['status'] : null, 'from' => $f['from'] ?: null, 'to' => $f['to'] ?: null]);

render_layout('Loan Register', 'loans', function () use ($d, $f, $parties, $query) {
    $p = $d['party'];
    ?>
    <link rel="stylesheet" href="assets/css/loan_register.css?v=<?= h(APP_VERSION) ?>">
    <div class="page-actions">
        <a href="index.php?page=loan_accounts" class="btn btn-light btn-sm"><?= icon('arrow-left') ?> Institutions</a>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="loan_register">
            <select name="party" aria-label="Account" onchange="this.form.branch.value='';this.form.submit()">
                <?php foreach ($parties as $pid => $pp): ?><option value="<?= (int)$pid ?>" <?= (int)$pid === (int)$p['id'] ? 'selected' : '' ?>><?= h($pp['name']) ?></option><?php endforeach; ?>
            </select>
            <select name="branch" aria-label="Branch" onchange="this.form.submit()">
                <option value="">All branches</option>
                <?php foreach ($d['branches'] as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $f['branch'] ? 'selected' : '' ?>><?= h($b['name']) ?></option><?php endforeach; ?>
            </select>
            <select name="dir" aria-label="Type" onchange="this.form.submit()">
                <option value="given" <?= $f['dir'] === 'given' ? 'selected' : '' ?>>Lent out — they owe us</option>
                <option value="taken" <?= $f['dir'] === 'taken' ? 'selected' : '' ?>>Borrowed — we owe them</option>
            </select>
            <select name="status" aria-label="Status" onchange="this.form.submit()">
                <option value="open" <?= $f['status'] === 'open' ? 'selected' : '' ?>>Unpaid only</option>
                <option value="paid" <?= $f['status'] === 'paid' ? 'selected' : '' ?>>Paid only</option>
                <option value="all" <?= $f['status'] === 'all' ? 'selected' : '' ?>>All loans</option>
            </select>
            <label class="field inline"><span>From</span><input type="date" name="from" value="<?= h($f['from']) ?>"></label>
            <label class="field inline"><span>To</span><input type="date" name="to" value="<?= h($f['to']) ?>"></label>
            <button class="btn btn-light"><?= icon('filter') ?> Show</button>
        </form>
        <div class="spacer"></div>
        <a class="btn btn-light" href="index.php?page=loans&party=<?= (int)$p['id'] ?>"><?= icon('eye') ?> Loans list</a>
        <a class="btn btn-light" target="_blank" href="print.php?<?= h(http_build_query(['type' => 'loan_register'] + $query)) ?>"><?= icon('printer') ?> Print</a>
        <a class="btn btn-primary" href="index.php?<?= h(http_build_query(['page' => 'loans', 'add' => 1, 'party_id' => (int)$p['id'], 'branch_id' => $f['branch'] ?: null, 'new_dir' => $f['dir'] === 'taken' ? 'taken' : null])) ?>"><?= icon('plus') ?> New loan</a>
    </div>

    <div class="stat-strip">
        <div><span>Loans shown</span><strong><?= (int)$d['sum']['loans'] ?></strong><small class="muted"><?= count($d['sections']) ?> branch section(s)</small></div>
        <div><span>Total amount</span><strong><?= money($d['sum']['amount']) ?></strong></div>
        <div><span><?= $f['dir'] === 'given' ? 'Paid to us' : 'Paid by us' ?></span><strong class="text-green"><?= money($d['sum']['paid']) ?></strong></div>
        <div><span><?= $f['dir'] === 'given' ? 'They owe us' : 'We owe them' ?></span><strong class="<?= $f['dir'] === 'given' && $d['sum']['balance'] > 0 ? 'text-red' : '' ?>"><?= money($d['sum']['balance']) ?></strong><?= sls_on() ? sls_sub($d['sum']['balance']) : '' ?></div>
    </div>

    <div class="card lr-card">
        <div class="table-wrap"><?php loan_register_render($d); ?></div>
    </div>
    <?php
}, ['subtitle' => loan_account_name($d['party']['name'], $d['branch']['name'] ?? null)]);
