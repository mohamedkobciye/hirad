<?php
/*
 | HIRAD Printing And Technology — web installer
 | Works on XAMPP and on online hosting (cPanel, hPanel, DirectAdmin, ...).
 | 1. Tests the database login you type in
 | 2. Saves it to config/db_config.php
 | 3. Creates all tables + your admin account
 | 4. Locks itself (config/installed.lock) so nobody can run it again
 |
 | NOTE: this file is written so it also runs on old PHP versions,
 | so it can show a clear message when the PHP version is too old.
 */

date_default_timezone_set('Africa/Mogadishu');
$minPhp = '8.1.0';
$lockFile = __DIR__ . '/config/installed.lock';
$cfgFile = __DIR__ . '/config/db_config.php';

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/**
 * Split SQL text into statements. Semicolons inside '...', "..." or `...`
 * (for example a note "paid; balance later") do not end a statement.
 */
function sql_statements($sql)
{
    $out = array();
    $buf = '';
    $len = strlen($sql);
    $q = '';
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($q !== '') {
            $buf .= $c;
            if ($c === '\\' && $q !== '`' && $i + 1 < $len) {
                $buf .= $sql[++$i];
            } elseif ($c === $q) {
                if ($i + 1 < $len && $sql[$i + 1] === $q) {
                    $buf .= $sql[++$i]; // doubled quote ''
                } else {
                    $q = '';
                }
            }
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $q = $c;
            $buf .= $c;
        } elseif ($c === '-' && substr($sql, $i, 3) === '-- ' || $c === '-' && substr($sql, $i, 3) === "--\n" || $c === '#') {
            $nl = strpos($sql, "\n", $i);
            $i = $nl === false ? $len : $nl;
            $buf .= "\n";
        } elseif ($c === '/' && substr($sql, $i, 2) === '/*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $len : $end + 1;
            $buf .= ' ';
        } elseif ($c === ';') {
            if (trim($buf) !== '') {
                $out[] = trim($buf);
            }
            $buf = '';
        } else {
            $buf .= $c;
        }
    }
    if (trim($buf) !== '') {
        $out[] = trim($buf);
    }
    return $out;
}

function run_sql_text(PDO $pdo, $sql)
{
    $n = 0;
    foreach (sql_statements($sql) as $stmt) {
        $pdo->exec($stmt);
        $n++;
    }
    return $n;
}

function run_sql_file(PDO $pdo, $file)
{
    return run_sql_text($pdo, (string)file_get_contents($file));
}

$errors = array();
$done = false;
$manualConfig = '';
$phpOk = version_compare(PHP_VERSION, $minPhp, '>=');
$pdoOk = extension_loaded('pdo_mysql');
$locked = is_file($lockFile);

// Current values (XAMPP defaults, or what is already saved)
$isLocal = in_array(strtolower(explode(':', isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost')[0]), array('localhost', '127.0.0.1', '::1'), true);
$v = array(
    'db_host' => $isLocal ? '127.0.0.1' : 'localhost',
    'db_port' => '3306',
    'db_name' => $isLocal ? 'orbittech' : '',
    'db_user' => $isLocal ? 'root' : '',
    'db_pass' => '',
    'admin_name' => 'Administrator',
    'admin_user' => 'admin',
    'admin_pass' => '',
    'shop_phone' => '',
    'demo' => '',
    'mode' => 'fresh',
    'overwrite' => '',
);
$restored = null;

if (!$locked && $phpOk && $pdoOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($v as $k => $default) {
        $v[$k] = isset($_POST[$k]) ? trim((string)$_POST[$k]) : '';
    }
    $v['db_pass'] = isset($_POST['db_pass']) ? (string)$_POST['db_pass'] : '';
    $v['admin_pass'] = isset($_POST['admin_pass']) ? (string)$_POST['admin_pass'] : '';
    if ($v['db_port'] === '' || !ctype_digit($v['db_port'])) {
        $v['db_port'] = '3306';
    }

    if ($v['db_host'] === '' || $v['db_name'] === '' || $v['db_user'] === '') {
        $errors[] = 'Fill in the database host, name and user.';
    }
    $restore = $v['mode'] === 'restore';
    $backupSql = '';
    if ($restore) {
        // Bring my data: the .sql backup downloaded from the system on the computer (Settings → Download full backup)
        $f = isset($_FILES['backup']) ? $_FILES['backup'] : null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            // No file: allowed only when the data was already imported in phpMyAdmin (checked after connecting)
        } elseif ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = 'The backup file is larger than this server allows (' . ini_get('upload_max_filesize') . '). Import it in phpMyAdmin instead (your database → Import → choose the file), then come back here, choose “Bring my data” and leave the file empty.';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The backup file could not be uploaded (error ' . (int)$f['error'] . ').';
        } elseif (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'sql') {
            $errors[] = 'The backup must be the .sql file from Settings → Download full backup.';
        } else {
            $backupSql = (string)file_get_contents($f['tmp_name']);
            if (substr($backupSql, 0, 3) === "\xEF\xBB\xBF") {
                $backupSql = substr($backupSql, 3);
            }
            if (stripos($backupSql, 'CREATE TABLE `users`') === false || stripos($backupSql, 'CREATE TABLE `settings`') === false) {
                $errors[] = 'This file is not a full backup of this system (the users / settings tables are missing).';
                $backupSql = '';
            }
        }
        // Optional: new password for one user (if you forgot it)
        if ($v['admin_pass'] !== '' && (strlen($v['admin_pass']) < 8 || !preg_match('/[A-Za-z]/', $v['admin_pass']) || !preg_match('/\d/', $v['admin_pass']))) {
            $errors[] = 'New password must be at least 8 characters and contain letters and numbers.';
        }
    } else {
        if (!preg_match('/^[a-z0-9._-]{3,60}$/', strtolower($v['admin_user']))) {
            $errors[] = 'Admin username: at least 3 letters/numbers, no spaces.';
        }
        if (strlen($v['admin_pass']) < 8 || !preg_match('/[A-Za-z]/', $v['admin_pass']) || !preg_match('/\d/', $v['admin_pass'])) {
            $errors[] = 'Admin password must be at least 8 characters and contain letters and numbers.';
        }
    }

    if (!$errors) {
        $opts = array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION);
        $pdo = null;
        try {
            // Online hosting: the database already exists (created in cPanel) — connect to it directly.
            $pdo = new PDO('mysql:host=' . $v['db_host'] . ';port=' . $v['db_port'] . ';dbname=' . $v['db_name'] . ';charset=utf8mb4', $v['db_user'], $v['db_pass'], $opts);
        } catch (Exception $ex) {
            // XAMPP: the database may not exist yet — try to create it.
            try {
                $pdo = new PDO('mysql:host=' . $v['db_host'] . ';port=' . $v['db_port'] . ';charset=utf8mb4', $v['db_user'], $v['db_pass'], $opts);
                $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $v['db_name']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo->exec('USE `' . str_replace('`', '', $v['db_name']) . '`');
            } catch (Exception $ex2) {
                $pdo = null;
                $errors[] = 'Could not connect to the database. Check the name, user and password (on hosting, the name and user usually start with your account prefix, e.g. abcd_orbittech). Details: ' . $ex->getMessage();
            }
        }

        if ($pdo) {
            try {
                $exists = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
                if ($restore && $backupSql === '' && !$exists) {
                    throw new RuntimeException('Choose the backup file (.sql) you downloaded from the system on your computer (Settings → Download full backup).');
                }
                if ($restore && $backupSql === '') {
                    // Data already imported in phpMyAdmin: just connect to it
                    $restored = array();
                }
                if ($restore && $backupSql !== '') {
                    if ($exists && $v['overwrite'] !== '1') {
                        throw new RuntimeException('This database already has data. To replace it with your backup, tick “Replace what is in this database”.');
                    }
                    @set_time_limit(600);
                    $pdo->exec('SET NAMES utf8mb4');
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                    $n = run_sql_text($pdo, $backupSql);
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    $backupSql = '';
                    $restored = array('statements' => $n);
                }
                if ($restore) {
                    $restored = $restored + array(
                        'statements' => 0,
                        'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
                        'products' => $pdo->query("SHOW TABLES LIKE 'products'")->fetchColumn() ? (int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() : 0,
                        'sales' => $pdo->query("SHOW TABLES LIKE 'sales'")->fetchColumn() ? (int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() : 0,
                        'admins' => $pdo->query("SELECT username FROM users WHERE role = 'admin' AND active = 1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
                        'reset' => '',
                    );
                    // Optional new password for one user
                    if ($v['admin_pass'] !== '' && $v['admin_user'] !== '') {
                        $st = $pdo->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE username = ?');
                        $st->execute(array(password_hash($v['admin_pass'], PASSWORD_DEFAULT), strtolower($v['admin_user'])));
                        if ($st->rowCount() === 0) {
                            $errors[] = 'Your data was restored, but there is no user called “' . $v['admin_user'] . '” — the password was not changed. Sign in with your usual password.';
                        } else {
                            $restored['reset'] = strtolower($v['admin_user']);
                        }
                    }
                } else {
                    if (!$exists) {
                        run_sql_file($pdo, __DIR__ . '/database.sql');
                        if ($v['demo'] === '1') {
                            run_sql_file($pdo, __DIR__ . '/docs/demo_data.sql');
                        }
                    }
                    // Admin account = the one typed in the form
                    $st = $pdo->prepare('UPDATE users SET name = ?, username = ?, password_hash = ?, role = \'admin\', active = 1 WHERE id = 1');
                    $st->execute(array($v['admin_name'] !== '' ? $v['admin_name'] : 'Administrator', strtolower($v['admin_user']), password_hash($v['admin_pass'], PASSWORD_DEFAULT)));
                    if ($v['shop_phone'] !== '') {
                        $pdo->prepare("UPDATE settings SET svalue = ? WHERE skey = 'shop_phone'")->execute(array($v['shop_phone']));
                    }
                }

                // Save the database settings
                $config = "<?php\n// Written by install.php on " . date('Y-m-d H:i') . ". Keep this file private.\n"
                    . 'define(\'DB_HOST\', ' . var_export($v['db_host'], true) . ");\n"
                    . 'define(\'DB_PORT\', ' . (int)$v['db_port'] . ");\n"
                    . 'define(\'DB_NAME\', ' . var_export($v['db_name'], true) . ");\n"
                    . 'define(\'DB_USER\', ' . var_export($v['db_user'], true) . ");\n"
                    . 'define(\'DB_PASS\', ' . var_export($v['db_pass'], true) . ");\n";
                if (@file_put_contents($cfgFile, $config) === false) {
                    $manualConfig = $config;
                }
                @file_put_contents($lockFile, 'Installed ' . date('c') . "\nDelete this file only if you want to run install.php again.\n");
                $done = true;
            } catch (Exception $ex) {
                $errors[] = 'Installation failed: ' . $ex->getMessage();
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Install · HIRAD Printing And Technology</title>
    <link rel="icon" type="image/png" href="assets/images/favicon.png">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body class="auth-body">
<div class="install">
    <div class="card install-card" style="max-width:620px">
        <div class="card-body">
            <img src="assets/images/logo-mark.png" alt="" class="auth-mark">
            <h1>HIRAD Printing And Technology — Setup</h1>

            <?php if (!$phpOk): ?>
                <div class="alert alert-error">This system needs PHP <?= e($minPhp) ?> or newer. Your server runs PHP <?= e(PHP_VERSION) ?>.
                    In your hosting control panel open <strong>Select PHP Version</strong> (or <strong>PHP Configuration</strong>) and choose PHP 8.1, 8.2 or 8.3, then reload this page.</div>
            <?php elseif (!$pdoOk): ?>
                <div class="alert alert-error">The PHP extension <strong>pdo_mysql</strong> is not enabled. Enable it in your hosting's PHP settings (Select PHP Version → Extensions), then reload this page.</div>
            <?php elseif ($done): ?>
                <div class="alert alert-success">Installation complete! The installer is now locked.</div>
                <?php if ($manualConfig !== ''): ?>
                    <div class="alert alert-error">The server did not allow saving <strong>config/db_config.php</strong>. Create that file in the File Manager and paste this into it:</div>
                    <textarea readonly rows="8" style="font-family:monospace;font-size:12px"><?= e($manualConfig) ?></textarea>
                <?php endif; ?>
                <?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endforeach; ?>
                <?php if ($restored): ?>
                    <p>Your data was moved: <strong><?= (int)$restored['products'] ?></strong> products, <strong><?= (int)$restored['sales'] ?></strong> sales, <strong><?= (int)$restored['users'] ?></strong> user account(s).</p>
                    <p class="muted">Sign in with the <strong>same username and password as on your computer</strong><?= $restored['admins'] ? ' (administrator: <strong>' . e(implode(', ', $restored['admins'])) . '</strong>)' : '' ?><?= $restored['reset'] !== '' ? '. The password of <strong>' . e($restored['reset']) . '</strong> is the new one you typed' : '' ?>.</p>
                <?php else: ?>
                    <p class="muted">Sign in with the username <strong><?= e(strtolower($v['admin_user'])) ?></strong> and the password you just chose.</p>
                <?php endif; ?>
                <a class="btn btn-primary btn-block btn-lg" href="login.php">Go to sign in</a>
            <?php elseif ($locked): ?>
                <div class="alert alert-info">The system is already installed, so this installer is locked.</div>
                <p class="muted">To run it again (for example after moving to a new server), delete <span class="mono">config/installed.lock</span> in the File Manager.</p>
                <a class="btn btn-primary btn-block btn-lg" href="login.php">Go to sign in</a>
            <?php else: ?>
                <?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endforeach; ?>
                <form method="post" autocomplete="off" enctype="multipart/form-data">
                    <h4 class="section-title" style="border:0;padding-top:0;margin-top:6px">1. Database</h4>
                    <p class="hint"><span>On online hosting, first create a MySQL database and user in your control panel (cPanel → <strong>MySQL Databases</strong>), give the user <strong>ALL PRIVILEGES</strong>, then type the details here.</span></p>
                    <div class="form-grid cols-2">
                        <label class="field"><span>Database host</span><input name="db_host" value="<?= e($v['db_host']) ?>" required></label>
                        <label class="field"><span>Port</span><input name="db_port" value="<?= e($v['db_port']) ?>"></label>
                        <label class="field span-2"><span>Database name</span><input name="db_name" value="<?= e($v['db_name']) ?>" placeholder="e.g. abcd_hirad" required></label>
                        <label class="field"><span>Database user</span><input name="db_user" value="<?= e($v['db_user']) ?>" placeholder="e.g. abcd_admin" required></label>
                        <label class="field"><span>Database password</span><input type="password" name="db_pass" value="<?= e($v['db_pass']) ?>"></label>
                    </div>

                    <h4 class="section-title">2. Start with…</h4>
                    <label class="check"><input type="radio" name="mode" value="restore" <?= $v['mode'] === 'restore' ? 'checked' : '' ?>>
                        <span><strong>Bring my data</strong> — upload the backup from the system on my computer (Settings → <em>Download full backup</em>). Products, stock, sales, customers, loans, users and passwords all come with it.</span></label>
                    <label class="check"><input type="radio" name="mode" value="fresh" <?= $v['mode'] !== 'restore' ? 'checked' : '' ?>>
                        <span><strong>Fresh, empty system</strong> — create a new admin account and enter everything from the start.</span></label>

                    <div data-mode="restore">
                        <label class="field"><span>Backup file (.sql) — max <?= e(ini_get('upload_max_filesize')) ?></span><input type="file" name="backup" accept=".sql"></label>
                        <p class="hint">Backup too big for the upload? Import it in phpMyAdmin first (your database → Import), then choose “Bring my data” here and leave the file empty.</p>
                        <label class="check"><input type="checkbox" name="overwrite" value="1" <?= $v['overwrite'] === '1' ? 'checked' : '' ?>><span>Replace what is in this database (only needed if it is not empty)</span></label>
                        <details style="margin:4px 0 14px"><summary class="muted">Forgot a password? Set a new one (optional)</summary>
                            <div class="form-grid cols-2" style="margin-top:10px">
                                <label class="field"><span>Username</span><input name="admin_user" value="<?= e($v['mode'] === 'restore' ? $v['admin_user'] : '') ?>" data-restore-user></label>
                                <label class="field"><span>New password</span><input type="password" name="admin_pass" autocomplete="new-password" data-restore-pass></label>
                            </div>
                        </details>
                    </div>

                    <div data-mode="fresh">
                        <h4 class="section-title">3. Your admin account</h4>
                        <div class="form-grid cols-2">
                            <label class="field"><span>Your name</span><input name="admin_name" value="<?= e($v['admin_name']) ?>"></label>
                            <label class="field"><span>Username</span><input name="admin_user" value="<?= e($v['mode'] === 'restore' ? 'admin' : $v['admin_user']) ?>" data-required></label>
                            <label class="field"><span>Password (min 8, letters + numbers)</span><input type="password" name="admin_pass" minlength="8" autocomplete="new-password" data-required></label>
                            <label class="field"><span>Shop phone (optional)</span><input name="shop_phone" value="<?= e($v['shop_phone']) ?>"></label>
                        </div>
                        <label class="check"><input type="checkbox" name="demo" value="1" <?= $v['demo'] === '1' ? 'checked' : '' ?>><span>Load demo data (sample products, sales, credit and loans — for practice only)</span></label>
                    </div>
                    <button class="btn btn-primary btn-block btn-lg" type="submit">Install now</button>
                    <script>
                    (function () {
                        // Show only the part for the chosen option; the hidden part's fields are switched off so they are not sent
                        var radios = document.querySelectorAll('input[name="mode"]');
                        function sync() {
                            var mode = document.querySelector('input[name="mode"]:checked').value;
                            document.querySelectorAll('[data-mode]').forEach(function (box) {
                                var on = box.getAttribute('data-mode') === mode;
                                box.style.display = on ? '' : 'none';
                                box.querySelectorAll('input').forEach(function (i) { i.disabled = !on; if (i.hasAttribute('data-required')) i.required = on; });
                            });
                            
                        }
                        radios.forEach(function (r) { r.addEventListener('change', sync); });
                        sync();
                    })();
                    </script>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
