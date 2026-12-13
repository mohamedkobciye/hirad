<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_roles('admin');

$keys = [
    'shop_name' => 120, 'shop_tagline' => 150, 'shop_phone' => 60, 'shop_email' => 120, 'shop_address' => 200,
    'currency' => 8, 'receipt_footer' => 255, 'sale_terms' => 1000, 'credit_days' => 5, 'payment_methods' => 255, 'session_timeout' => 5,
    'sls_symbol' => 8, 'sls_round' => 5,
];

if (post_string('shop_name', 120) === '') {
    fail('Shop name is required.', '../index.php?page=settings');
}

$stmt = $pdo->prepare('INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)');
foreach ($keys as $k => $len) {
    $val = post_string($k, $len);
    if ($k === 'session_timeout') {
        $val = (string)min(1440, max(5, (int)$val ?: 60));
    }
    if ($k === 'credit_days') {
        $val = (string)min(365, max(1, (int)$val ?: 7));
    }
    if ($k === 'sls_symbol') {
        $val = $val !== '' ? $val : 'SlSh';
    }
    if ($k === 'sls_round') {
        $val = in_array($val, ['1', '10', '50', '100', '500', '1000'], true) ? $val : '100';
    }
    if ($k === 'payment_methods') {
        $val = implode(',', array_values(array_filter(array_map('trim', explode(',', $val))))) ?: 'Cash';
    }
    $stmt->execute([$k, $val]);
}
$stmt->execute(['sls_show', isset($_POST['sls_show']) ? '1' : '0']);

// Exchange rate: only saved (and written to the rate history) when it changed
settings_all(true);
$rateRaw = trim((string)($_POST['sls_rate'] ?? ''));
if ($rateRaw !== '') {
    $rate = is_numeric($rateRaw) ? (float)$rateRaw : 0.0;
    if ($rate < 1 || $rate > 1000000) {
        fail('The shilling rate must be a number like 8500 (shillings for $1).', '../index.php?page=settings#rate');
    }
    if (sls_set_rate($rate)) {
        ok('Settings saved. New rate: $1 = ' . number_format($rate) . ' ' . sls_symbol() . '.', '../index.php?page=settings#rate');
    }
}
ok('Settings saved.', '../index.php?page=settings');
