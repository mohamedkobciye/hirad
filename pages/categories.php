<?php
declare(strict_types=1);

$rows = q_all(
    'SELECT c.*, COUNT(p.id) AS products, COALESCE(SUM(GREATEST(p.quantity,0)),0) AS units,
            COALESCE(SUM(GREATEST(p.quantity,0) * p.cost_price),0) AS value
     FROM categories c LEFT JOIN products p ON p.category_id = c.id AND p.active = 1
     GROUP BY c.id ORDER BY c.name'
);
$depts = departments();
$grouped = [];
foreach ($rows as $r) {
    $k = isset($depts[$r['kind']]) ? $r['kind'] : 'other';
    $grouped[$k][] = $r;
}

render_layout('Categories', 'categories', function () use ($grouped, $depts) {
    $isAdmin = has_role('admin');
    ?>
    <div class="page-actions">
        <p class="muted">Every category belongs to a department. The department decides where its sales are counted on the Daily Sheet and in the reports, and whether IMEI / serial numbers are asked for.</p>
        <div class="spacer"></div>
        <button class="btn btn-primary" data-modal-open="cat-add"><?= icon('plus') ?> Add category</button>
    </div>

    <?php foreach ($depts as $k => $d): ?>
        <?php if (empty($grouped[$k])) continue; ?>
        <div class="dept-group">
            <h3 class="dept-group-head"><span class="dept-ico tone-<?= h($d['tone']) ?>"><?= icon($d['icon']) ?></span> <?= h($d['label']) ?> <span class="muted small"><?= h($d['hint']) ?></span></h3>
            <div class="cards-grid">
                <?php foreach ($grouped[$k] as $c): ?>
                    <div class="card tile">
                        <div class="tile-top">
                            <span class="tile-icon tone-<?= h($d['tone']) ?>"><?= icon($d['icon']) ?></span>
                            <div class="tile-actions">
                                <button class="icon-btn" data-modal-open="cat-edit" data-fill='<?= h(json_encode(['id' => $c['id'], 'name' => $c['name'], 'kind' => $k])) ?>'><?= icon('edit') ?></button>
                                <form method="post" action="actions/category.php" data-confirm="Delete category “<?= h($c['name']) ?>”? Products stay but become uncategorised.">
                                    <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button class="icon-btn danger"><?= icon('trash') ?></button>
                                </form>
                            </div>
                        </div>
                        <a href="index.php?page=products&cat=<?= (int)$c['id'] ?>" class="tile-name"><?= h($c['name']) ?></a>
                        <div class="muted small"><?= (int)$c['products'] ?> product(s) · <?= (int)$c['units'] ?> in stock<?= $isAdmin && (float)$c['value'] > 0 ? ' · ' . money($c['value']) : '' ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (!$grouped): ?>
        <div class="card"><?php empty_state('tag', 'No categories yet', 'Add categories such as Smartphones, Textbooks, Pens & Pencils or Printer Ink.'); ?></div>
    <?php endif; ?>

    <?php foreach (['add' => 'Add category', 'edit' => 'Edit category'] as $mode => $title): ?>
        <?php modal_start('cat-' . $mode, $title, 'modal-sm'); ?>
        <form method="post" action="actions/category.php" class="modal-body">
            <?= csrf_field() ?>
            <input type="hidden" name="op" value="<?= $mode === 'add' ? 'create' : 'update' ?>"><input type="hidden" name="id">
            <label class="field"><span>Name</span><input name="name" required maxlength="100" placeholder="e.g. Exercise Books"></label>
            <label class="field"><span>Department</span>
                <select name="kind"><?php foreach ($depts as $k => $d): ?><option value="<?= h($k) ?>"><?= h($d['label']) ?></option><?php endforeach; ?></select>
            </label>
            <div class="modal-foot"><button type="button" class="btn btn-light" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
        <?php modal_end(); ?>
    <?php endforeach; ?>
    <?php
});
