<?php
declare(strict_types=1);

/*
 | Institutions & branches: every account (institution / company / personal)
 | with its branches and what each one owes us / we owe them.
 */
$types = loan_party_types();
$type = get_string('type');
$type = isset($types[$type]) ? $type : '';
$term = get_string('q');
$showInactive = isset($_GET['inactive']);

$parties = loan_parties_list(!$showInactive);
if ($type !== '') {
    $parties = array_filter($parties, fn($p) => $p['ptype'] === $type);
}
if ($term !== '') {
    $t = mb_strtolower($term);
    $parties = array_filter($parties, function ($p) use ($t) {
        $hay = mb_strtolower($p['name'] . ' ' . $p['contact_person'] . ' ' . $p['phone'] . ' ' . implode(' ', array_column($p['branches'], 'name')));
        return str_contains($hay, $t);
    });
}

// Open balances per account / branch / direction
$bal = [];
foreach (q_all("SELECT party_id, COALESCE(branch_id, 0) AS branch_id, direction, COUNT(*) n, COALESCE(SUM(amount - paid), 0) bal
                FROM loans WHERE status = 'open' AND party_id IS NOT NULL GROUP BY party_id, COALESCE(branch_id, 0), direction") as $r) {
    $bal[(int)$r['party_id']][(int)$r['branch_id']][$r['direction']] = ['n' => (int)$r['n'], 'bal' => (float)$r['bal']];
}
$all = q_row("SELECT
        COALESCE(SUM(CASE WHEN party_id IS NOT NULL AND direction = 'given' THEN amount - paid END), 0) acct_given,
        COALESCE(SUM(CASE WHEN party_id IS NOT NULL AND direction = 'taken' THEN amount - paid END), 0) acct_taken,
        COALESCE(SUM(CASE WHEN party_id IS NULL AND direction = 'given' THEN amount - paid END), 0) person_given,
        COUNT(CASE WHEN party_id IS NULL AND direction = 'given' THEN 1 END) person_given_n,
        COALESCE(SUM(CASE WHEN party_id IS NULL AND direction = 'taken' THEN amount - paid END), 0) person_taken
     FROM loans WHERE status = 'open'");
$categories = loan_categories_list(false);
$catUse = [];
foreach (q_all('SELECT category_id, COUNT(*) n FROM loans WHERE category_id IS NOT NULL GROUP BY category_id') as $r) {
    $catUse[(int)$r['category_id']] = (int)$r['n'];
}

render_layout('Loans & Credit', 'loans', function () use ($parties, $types, $type, $term, $showInactive, $bal, $all, $categories, $catUse) {
    $cell = fn(array $x, string $dir) => $x[$dir] ?? ['n' => 0, 'bal' => 0.0];
    loans_tabs('accounts');
    ?>
    <div class="stat-strip">
        <div><span>Institutions / companies owe us</span><strong class="text-red"><?= money($all['acct_given']) ?></strong><?= sls_on() ? sls_sub($all['acct_given']) : '' ?></div>
        <div><span>We owe institutions / companies</span><strong><?= money($all['acct_taken']) ?></strong></div>
        <div><span>Individuals owe us</span><strong class="text-red"><?= money($all['person_given']) ?></strong><small class="muted"><a class="link" href="index.php?page=loans&party=none&dir=given"><?= (int)$all['person_given_n'] ?> open loan(s)</a></small></div>
        <div><span>We owe individuals</span><strong><?= money($all['person_taken']) ?></strong></div>
    </div>

    <div class="page-actions">
        <form class="filters" method="get" role="search">
            <input type="hidden" name="page" value="loan_accounts">
            <div class="input-icon"><?= icon('search') ?><input type="search" name="q" value="<?= h($term) ?>" placeholder="Institution, branch or phone"></div>
            <select name="type" onchange="this.form.submit()" aria-label="Type">
                <option value="">All types</option>
                <?php foreach ($types as $k => $t): ?><option value="<?= h($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= h($t['plural']) ?></option><?php endforeach; ?>
            </select>
            <label class="check"><input type="checkbox" name="inactive" value="1" <?= $showInactive ? 'checked' : '' ?> onchange="this.form.submit()"><span>Show hidden</span></label>
        </form>
        <div class="spacer"></div>
        <?php if (has_role('admin')): ?><button class="btn btn-light" data-modal-open="loan-cats"><?= icon('tag') ?> Categories</button><?php endif; ?>
        <button class="btn btn-primary" data-modal-open="party-add"><?= icon('plus') ?> New institution / company</button>
    </div>

    <?php if (!$parties): ?>
        <div class="card">
            <?php empty_state('store', $term !== '' || $type !== '' ? 'No accounts match' : 'No institutions yet',
                'Add an institution, company or personal account (e.g. Orbit International College) with its branches (Hargeisa, Burco, Berbera). Then each branch has its own loans, grouped by category.',
                '<button class="btn btn-primary btn-sm" data-modal-open="party-add">' . icon('plus') . ' New institution / company</button>'); ?>
        </div>
    <?php endif; ?>

    <div class="acct-grid">
        <?php foreach ($parties as $pid => $p): ?>
            <?php
            $pb = $bal[$pid] ?? [];
            $rows = [];
            foreach ($p['branches'] as $b) {
                $rows[] = ['id' => (int)$b['id'], 'name' => $b['name'], 'active' => (int)$b['active'], 'raw' => $b] + ['x' => $pb[(int)$b['id']] ?? []];
            }
            if (isset($pb[0]) || !$p['branches']) {
                $rows[] = ['id' => 0, 'name' => $p['branches'] ? 'No branch' : 'Main', 'active' => 1, 'raw' => null, 'x' => $pb[0] ?? []];
            }
            $tg = $tt = 0.0;
            foreach ($pb as $x) {
                $tg += $cell($x, 'given')['bal'];
                $tt += $cell($x, 'taken')['bal'];
            }
            $pFill = ['id' => $pid, 'name' => $p['name'], 'ptype' => $p['ptype'], 'contact_person' => $p['contact_person'], 'phone' => $p['phone'], 'notes' => $p['notes'], 'active' => (int)$p['active']];
            ?>
            <div class="card acct-card<?= (int)$p['active'] ? '' : ' acct-off' ?>">
                <div class="acct-head">
                    <span class="acct-ico tone-<?= h($types[$p['ptype']]['tone'] ?? 'green') ?>"><?= icon($types[$p['ptype']]['icon'] ?? 'store') ?></span>
                    <div class="grow">
                        <h3><a href="index.php?page=loan_register&party=<?= (int)$pid ?>"><?= h($p['name']) ?></a></h3>
                        <div class="muted small"><?= loan_party_type_badge($p['ptype']) ?><?= (int)$p['active'] ? '' : ' ' . badge('Hidden', 'slate') ?>
                            <?= $p['contact_person'] ? ' · ' . h($p['contact_person']) : '' ?><?= $p['phone'] ? ' · ' . h($p['phone']) : '' ?></div>
                    </div>
                    <div class="acct-total">
                        <span class="muted small">Owes us</span>
                        <strong class="<?= $tg > 0 ? 'text-red' : '' ?>"><?= money($tg) ?></strong>
                        <?php if ($tt > 0): ?><small class="muted">We owe <?= money($tt) ?></small><?php endif; ?>
                    </div>
                </div>
                <table class="table acct-branches">
                    <thead><tr><th>Branch</th><th class="num">Open</th><th class="num">Owes us</th><th class="num">We owe</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <?php $g = $cell($r['x'], 'given'); $tk = $cell($r['x'], 'taken'); ?>
                        <tr class="<?= $r['active'] ? '' : 'muted' ?>">
                            <td><a class="strong" href="index.php?page=loan_register&party=<?= (int)$pid ?><?= $r['id'] ? '&branch=' . $r['id'] : '' ?>"><?= icon('layers') ?> <?= h($r['name']) ?></a>
                                <?php if ($r['raw'] && ($r['raw']['contact_person'] || $r['raw']['phone'])): ?><div class="muted small"><?= h(trim($r['raw']['contact_person'] . ' ' . $r['raw']['phone'])) ?></div><?php endif; ?></td>
                            <td class="num"><?= $g['n'] + $tk['n'] ?: '<span class="muted">0</span>' ?></td>
                            <td class="num <?= $g['bal'] > 0 ? 'text-red strong' : 'muted' ?>"><?= money($g['bal']) ?></td>
                            <td class="num <?= $tk['bal'] > 0 ? 'strong' : 'muted' ?>"><?= money($tk['bal']) ?></td>
                            <td class="actions nowrap">
                                <a class="icon-btn" title="Register (grouped like the paper)" href="index.php?page=loan_register&party=<?= (int)$pid ?><?= $r['id'] ? '&branch=' . $r['id'] : '' ?>"><?= icon('receipt') ?></a>
                                <a class="icon-btn" title="New loan for this branch" href="index.php?<?= h(http_build_query(['page' => 'loans', 'add' => 1, 'party_id' => $pid, 'branch_id' => $r['id'] ?: null])) ?>"><?= icon('plus') ?></a>
                                <?php if ($r['raw']): ?>
                                    <button class="icon-btn" title="Edit branch" data-modal-open="branch-form" data-fill='<?= h(json_encode(['id' => $r['id'], 'party_id' => $pid, 'party_label' => $p['name'], 'name' => $r['name'], 'contact_person' => $r['raw']['contact_person'], 'phone' => $r['raw']['phone'], 'active' => $r['active']])) ?>'><?= icon('edit') ?></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="acct-foot">
                    <a class="btn btn-light btn-sm" href="index.php?page=loan_register&party=<?= (int)$pid ?>"><?= icon('receipt') ?> Register (all branches)</a>
                    <button class="btn btn-light btn-sm" data-modal-open="branch-form" data-fill='<?= h(json_encode(['id' => '', 'party_id' => $pid, 'party_label' => $p['name'], 'name' => '', 'contact_person' => '', 'phone' => '', 'active' => 1])) ?>'><?= icon('plus') ?> Branch</button>
                    <div class="spacer"></div>
                    <button class="icon-btn" title="Edit account" data-modal-open="party-edit" data-fill='<?= h(json_encode($pFill)) ?>'><?= icon('edit') ?></button>
                    <?php if (has_role('admin')): ?>
                        <form method="post" action="actions/loan_account.php" data-confirm="Delete <?= h($p['name']) ?> and its branches? (Only possible when it has no loans.)">
                            <?= csrf_field() ?><input type="hidden" name="op" value="party_delete"><input type="hidden" name="id" value="<?= (int)$pid ?>">
                            <button class="icon-btn danger" title="Delete account"><?= icon('trash') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php /* ---------- New account ---------- */ modal_start('party-add', 'New institution / company / account'); ?>
    <form method="post" action="actions/loan_account.php" class="modal-body">
        <?= csrf_field() ?><input type="hidden" name="op" value="party_save"><input type="hidden" name="id" value="0">
        <div class="form-grid cols-2">
            <label class="field span-2"><span>Name *</span><input name="name" maxlength="150" required placeholder="e.g. Orbit International College"></label>
            <label class="field"><span>Type</span><select name="ptype"><?php foreach ($types as $k => $t): ?><option value="<?= h($k) ?>"><?= h($t['label']) ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Phone</span><input name="phone" maxlength="50" placeholder="063…"></label>
            <label class="field span-2"><span>Contact person</span><input name="contact_person" maxlength="120" placeholder="e.g. Finance office / Director"></label>
            <label class="field span-2"><span>Branches <small class="muted">(one per line — leave empty if none)</small></span><textarea name="branches" rows="3" placeholder="Hargeisa&#10;Burco&#10;Berbera"></textarea></label>
            <label class="field span-2"><span>Notes</span><input name="notes" maxlength="500"></label>
        </div>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary"><?= icon('check') ?> Save</button></div>
    </form>
    <?php modal_end(); ?>

    <?php /* ---------- Edit account ---------- */ modal_start('party-edit', 'Edit account'); ?>
    <form method="post" action="actions/loan_account.php" class="modal-body">
        <?= csrf_field() ?><input type="hidden" name="op" value="party_save"><input type="hidden" name="id">
        <div class="form-grid cols-2">
            <label class="field span-2"><span>Name *</span><input name="name" maxlength="150" required></label>
            <label class="field"><span>Type</span><select name="ptype"><?php foreach ($types as $k => $t): ?><option value="<?= h($k) ?>"><?= h($t['label']) ?></option><?php endforeach; ?></select></label>
            <label class="field"><span>Phone</span><input name="phone" maxlength="50"></label>
            <label class="field span-2"><span>Contact person</span><input name="contact_person" maxlength="120"></label>
            <label class="field span-2"><span>Notes</span><input name="notes" maxlength="500"></label>
            <label class="check span-2"><input type="checkbox" name="active" value="1"><span>Active (shown when adding loans)</span></label>
        </div>
        <p class="hint"><?= icon('info') ?><span>Renaming also updates the name on its loans.</span></p>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save changes</button></div>
    </form>
    <?php modal_end(); ?>

    <?php /* ---------- Branch add / edit ---------- */ modal_start('branch-form', 'Branch', 'modal-sm'); ?>
    <form method="post" action="actions/loan_account.php" class="modal-body">
        <?= csrf_field() ?><input type="hidden" name="op" value="branch_save"><input type="hidden" name="id"><input type="hidden" name="party_id">
        <label class="field"><span>Account</span><input name="party_label" readonly tabindex="-1" class="readonly"></label>
        <label class="field"><span>Branch name *</span><input name="name" maxlength="120" required placeholder="e.g. Burco"></label>
        <label class="field"><span>Contact person</span><input name="contact_person" maxlength="120"></label>
        <label class="field"><span>Phone</span><input name="phone" maxlength="50"></label>
        <label class="check"><input type="checkbox" name="active" value="1" checked><span>Active</span></label>
        <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary"><?= icon('check') ?> Save branch</button></div>
    </form>
    <?php modal_end(); ?>

    <?php if (has_role('admin')): ?>
        <?php /* ---------- Categories ---------- */ modal_start('loan-cats', 'Loan categories', 'modal-lg'); ?>
        <div class="modal-body">
            <p class="muted small">Each category is one coloured section in the register (like EXAMINATION, BOOKS, ID CARDS on the paper). Lower “Order” numbers come first.</p>
            <div class="table-wrap">
                <table class="table cat-table">
                    <thead><tr><th>Name</th><th>Colour</th><th class="num">Order</th><th>Active</th><th class="num">Loans</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($categories as $c): ?>
                        <tr>
                            <td colspan="4">
                                <form method="post" action="actions/loan_account.php" class="cat-row">
                                    <?= csrf_field() ?><input type="hidden" name="op" value="category_save"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <span class="cat-dot lr-<?= h($c['tone']) ?>"></span>
                                    <input name="name" maxlength="80" required value="<?= h($c['name']) ?>">
                                    <select name="tone"><?php foreach (loan_category_tones() as $tk => $tl): ?><option value="<?= h($tk) ?>" <?= $c['tone'] === $tk ? 'selected' : '' ?>><?= h($tl) ?></option><?php endforeach; ?></select>
                                    <input type="number" name="sort" value="<?= (int)$c['sort'] ?>" class="num">
                                    <label class="check"><input type="checkbox" name="active" value="1" <?= (int)$c['active'] ? 'checked' : '' ?>><span></span></label>
                                    <button class="btn btn-light btn-sm">Save</button>
                                </form>
                            </td>
                            <td class="num"><?= (int)($catUse[(int)$c['id']] ?? 0) ?></td>
                            <td class="actions">
                                <form method="post" action="actions/loan_account.php" data-confirm="Delete the category <?= h($c['name']) ?>?">
                                    <?= csrf_field() ?><input type="hidden" name="op" value="category_delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="icon-btn danger" title="Delete"><?= icon('trash') ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <form method="post" action="actions/loan_account.php" class="cat-row cat-new">
                <?= csrf_field() ?><input type="hidden" name="op" value="category_save"><input type="hidden" name="id" value="0">
                <strong class="small">New:</strong>
                <input name="name" maxlength="80" required placeholder="e.g. Certificates">
                <select name="tone"><?php foreach (loan_category_tones() as $tk => $tl): ?><option value="<?= h($tk) ?>"><?= h($tl) ?></option><?php endforeach; ?></select>
                <input type="number" name="sort" placeholder="Order" class="num">
                <button class="btn btn-primary btn-sm"><?= icon('plus') ?> Add category</button>
            </form>
        </div>
        <?php modal_end(); ?>
    <?php endif; ?>
    <link rel="stylesheet" href="assets/css/loan_register.css?v=<?= h(APP_VERSION) ?>">
    <?php
});
