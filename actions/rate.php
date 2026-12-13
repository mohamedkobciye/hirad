<?php
declare(strict_types=1);

/* Quick update of the USD → Shilling rate (Shop Settings / top bar). Admin only. */
require_once __DIR__ . '/_bootstrap.php';
require_roles('admin');

// Go back to the page the admin was on (redirect_back uses the referring page of this app)
$back = '../index.php?page=settings';
$raw = trim((string)($_POST['sls_rate'] ?? ''));
$rate = is_numeric($raw) ? (float)$raw : 0.0;
if ($rate < 1 || $rate > 1000000) {
    fail('Type the rate as a number, e.g. 8500 (shillings for $1).', $back);
}
if (sls_set_rate($rate, 'quick update')) {
    ok('Rate updated: $1 = ' . number_format($rate) . ' ' . sls_symbol() . '.');
}
ok('The rate is already ' . number_format($rate) . '.');
