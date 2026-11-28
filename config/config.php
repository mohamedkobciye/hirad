<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | HIRAD Printing And Technology — configuration
 |--------------------------------------------------------------------------
 | Database settings are saved automatically by install.php into
 | config/db_config.php. If that file does not exist yet, the XAMPP
 | defaults below are used (localhost, user root, no password).
 |
 | Shop name, phone, currency, etc. are edited inside the app (Settings).
 */

define('APP_NAME', 'HIRAD Printing And Technology');
define('APP_VERSION', '3.1');

// Settings written by the installer (online hosting)
if (is_file(__DIR__ . '/db_config.php')) {
    require __DIR__ . '/db_config.php';
}

// Fallback: XAMPP defaults
defined('DB_HOST') || define('DB_HOST', '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', 3306);
defined('DB_NAME') || define('DB_NAME', 'orbittech');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');

// Local time zone (Somaliland = UTC+3)
date_default_timezone_set('Africa/Mogadishu');

// Show PHP errors only on your own computer (localhost), never on the live website.
$__host = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'))[0]);
defined('APP_DEBUG') || define('APP_DEBUG', in_array($__host, ['localhost', '127.0.0.1', '::1'], true));
unset($__host);

ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
