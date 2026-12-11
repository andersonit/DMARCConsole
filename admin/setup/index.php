<?php
/**
 * DMARCConsole — web setup wizard.
 *
 * A self-contained installer for a fresh DMARCConsole instance. It
 * automates the manual installation flow: requirements check, database
 * creation/import (db/schema.sql + db/seed.sql), writing the two
 * bootstrap configuration files from their shipped samples, creating
 * the first super_admin account, initial instance settings, and an
 * optional GeoIP database download.
 *
 * HARD GATE: this wizard only runs on a not-yet-installed instance.
 * It refuses (HTTP 403, no form) when the install lock exists, or
 * when a bootstrap config (config/conf.php, admin/inc/config.php)
 * exists and the visiting session is not the one mid-install that
 * wrote it — and, as a third layer, the database step refuses to
 * import into a database whose admin_users already holds accounts.
 * The bootstrap configs are written only AFTER the schema import has
 * succeeded, so a failed database step never locks the wizard out of
 * an uninstalled instance.
 *
 * Paths are derived from __DIR__ at runtime; nothing is hardcoded to
 * an install location. Credentials handled here are never logged.
 */

// ---------------------------------------------------------------------
// Paths (this file lives at <root>/admin/setup/index.php)
// ---------------------------------------------------------------------
define('SETUP_ROOT', dirname(__DIR__, 2));
define('SETUP_CONF_FILE', SETUP_ROOT . '/config/conf.php');
define('SETUP_CONF_SAMPLE', SETUP_ROOT . '/config/conf.sample.php');
define('SETUP_ADMIN_CONF_FILE', SETUP_ROOT . '/admin/inc/config.php');
define('SETUP_ADMIN_CONF_SAMPLE', SETUP_ROOT . '/admin/inc/config.sample.php');
define('SETUP_LOCK_FILE', SETUP_ROOT . '/config/.installed');
define('SETUP_SCHEMA_FILE', SETUP_ROOT . '/db/schema.sql');
define('SETUP_SEED_FILE', SETUP_ROOT . '/db/seed.sql');

// ---------------------------------------------------------------------
// Session (own name, so it never collides with the panel session).
// Started before the gate: the gate needs to know whether THIS
// session is the one mid-install (it wrote the bootstrap configs in
// step 2 and is entitled to finish) versus any other visitor, for
// whom an installed instance is simply closed.
// ---------------------------------------------------------------------
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('DMARC_SETUP');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (!isset($_SESSION['setup']) || !is_array($_SESSION['setup'])) {
    $_SESSION['setup'] = [];
}
$setup = &$_SESSION['setup'];

// ---------------------------------------------------------------------
// Hard gate — runs before anything is rendered.
//
// Refuse when the instance is installed:
//   - the install lock exists (a completed install — absolute, even
//     the installing session is finished once the lock is written), or
//   - a bootstrap config exists and this session is not the one that
//     wrote it in step 2 (no in-progress install of its own).
// The database step adds a third layer: it refuses to import into a
// database whose admin_users table already holds accounts.
// ---------------------------------------------------------------------
function setup_install_refusal($setup) {
    if (file_exists(SETUP_LOCK_FILE)) {
        return true;
    }
    $configsExist = file_exists(SETUP_CONF_FILE) || file_exists(SETUP_ADMIN_CONF_FILE);
    if ($configsExist && empty($setup['db_done'])) {
        return true;
    }
    return false;
}

if (setup_install_refusal($setup)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="robots" content="noindex"><title>DMARCConsole — already installed</title></head>'
        . '<body style="font-family: sans-serif; margin: 3rem auto; max-width: 40rem; padding: 0 1rem;">'
        . '<h1>DMARCConsole is already installed</h1>'
        . '<p>The setup wizard is disabled on an installed instance. '
        . 'Sign in through the normal <a href="../login.php">admin login</a>.</p>'
        . '<p>If you deliberately need to reinstall, remove the bootstrap configuration '
        . 'files (<code>config/conf.php</code>, <code>admin/inc/config.php</code>) and the '
        . '<code>config/.installed</code> lock from the server shell first.</p>'
        . '</body></html>';
    exit;
}

// ---------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function setup_csrf_token() {
    if (empty($_SESSION['setup_csrf_token'])) {
        $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['setup_csrf_token'];
}

function setup_csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . e(setup_csrf_token()) . '">';
}

function setup_csrf_valid() {
    return isset($_SESSION['setup_csrf_token'], $_POST['csrf_token'])
        && hash_equals($_SESSION['setup_csrf_token'], (string)$_POST['csrf_token']);
}

function setup_flash_error($message) {
    $_SESSION['setup_errors'][] = $message;
}

function setup_take_errors() {
    $errors = $_SESSION['setup_errors'] ?? [];
    unset($_SESSION['setup_errors']);
    return $errors;
}

/** Current wizard step: the first incomplete one (1..6). */
function setup_current_step($setup) {
    if (empty($setup['req_done'])) return 1;
    if (empty($setup['db_done'])) return 2;
    if (empty($setup['admin_done'])) return 3;
    if (empty($setup['settings_done'])) return 4;
    if (empty($setup['geoip_done'])) return 5;
    return 6;
}

/** Load the backend bootstrap written in step 2 and return $database. */
function setup_bootstrap_database() {
    $database = null;
    require SETUP_CONF_FILE;
    return $database;
}

/** mysqli connection built from the bootstrap written in step 2. */
function setup_db_connect() {
    $database = setup_bootstrap_database();
    if (!is_array($database)) {
        return null;
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @new mysqli($database['host'], $database['user'], $database['password'], $database['name'], (int)$database['port']);
    if ($conn->connect_errno) {
        return null;
    }
    $conn->set_charset('utf8mb4');
    return $conn;
}

/** Update one admin_settings row; returns false when the key is absent. */
function setup_set_setting($conn, $key, $value) {
    $stmt = $conn->prepare('UPDATE admin_settings SET setting_value = ? WHERE setting_key = ?');
    if (!$stmt) return false;
    $stmt->bind_param('ss', $value, $key);
    $ok = $stmt->execute() && $stmt->affected_rows >= 0;
    $stmt->close();
    return $ok;
}

// ---------------------------------------------------------------------
// Step 1 — requirements
// ---------------------------------------------------------------------
function setup_requirements() {
    $checks = [];

    $phpOk = version_compare(PHP_VERSION, '7.3.0', '>=');
    $checks[] = [
        'label' => 'PHP version',
        'ok' => $phpOk,
        'detail' => 'PHP ' . PHP_VERSION . ($phpOk
            ? (version_compare(PHP_VERSION, '8.1.0', '<') ? ' (works; 8.1+ recommended)' : '')
            : ' — DMARCConsole requires PHP 7.3 or newer'),
    ];

    foreach (['mysqli', 'pdo_mysql', 'mbstring', 'xml', 'zip', 'json', 'imap'] as $ext) {
        $loaded = extension_loaded($ext);
        $checks[] = [
            'label' => 'PHP extension: ' . $ext,
            'ok' => $loaded,
            'detail' => $loaded ? 'Loaded' : 'Missing — install the PHP ' . $ext . ' extension',
        ];
    }

    $writeChecks = [
        ['Backend configuration directory (config/)', SETUP_ROOT . '/config'],
        ['Panel configuration directory (admin/inc/)', SETUP_ROOT . '/admin/inc'],
        ['Log directory (logs/)', SETUP_ROOT . '/logs'],
        ['Backend directory (backend/) — GeoIP databases are written here', SETUP_ROOT . '/backend'],
    ];
    foreach ($writeChecks as [$label, $dir]) {
        $writable = is_dir($dir) && is_writable($dir);
        $checks[] = [
            'label' => $label,
            'ok' => $writable,
            'detail' => $writable ? 'Writable' : 'Not writable by the web server — fix ownership/permissions (see the installation guide)',
        ];
    }

    foreach ([['Schema file (db/schema.sql)', SETUP_SCHEMA_FILE], ['Seed file (db/seed.sql)', SETUP_SEED_FILE]] as [$label, $file]) {
        $readable = is_file($file) && is_readable($file);
        $checks[] = [
            'label' => $label,
            'ok' => $readable,
            'detail' => $readable ? 'Present' : 'Missing or unreadable',
        ];
    }

    $autoload = SETUP_ROOT . '/vendor/autoload.php';
    $hasAutoload = is_file($autoload);
    $checks[] = [
        'label' => 'Composer dependencies (vendor/)',
        'ok' => $hasAutoload,
        'detail' => $hasAutoload ? 'Installed' : 'Missing — run "composer install" in the install directory first',
    ];

    return $checks;
}

function setup_requirements_pass($checks) {
    foreach ($checks as $check) {
        if (!$check['ok']) return false;
    }
    return true;
}

// ---------------------------------------------------------------------
// Step 2 — SQL import + config writing
// ---------------------------------------------------------------------
/** Run a multi-statement SQL file; on failure $error holds the reason. */
function setup_import_sql($conn, $file, &$error) {
    $sql = file_get_contents($file);
    if ($sql === false) {
        $error = 'Could not read ' . basename($file) . '.';
        return false;
    }
    if (!$conn->multi_query($sql)) {
        $error = $conn->error;
        return false;
    }
    do {
        $result = $conn->store_result();
        if ($result) $result->free();
        if (!$conn->more_results()) break;
        if (!$conn->next_result()) {
            $error = $conn->error !== '' ? $conn->error : 'Unknown error during import.';
            return false;
        }
    } while (true);
    return true;
}

/**
 * Render a shipped sample config with real values substituted for the
 * placeholder fallbacks. Every substitution must land exactly once —
 * if a pattern is missing the sample has drifted and we stop rather
 * than write a wrong config.
 */
function setup_render_config($sampleFile, $kind, $values, &$error) {
    $content = file_get_contents($sampleFile);
    if ($content === false) {
        $error = 'Could not read the sample configuration ' . basename($sampleFile) . '.';
        return false;
    }
    $q = function ($v) { return var_export((string)$v, true); };
    // Substitutions use callbacks, not replacement strings: a plain
    // "$1" . $value replacement would let preg_replace read e.g.
    // "$13306" as a backreference when the value starts with digits.
    $subs = [];
    if ($kind === 'backend') {
        // config/conf.sample.php — $database array
        $subs = [
            "/('host'\\s*=>\\s*getenv\\('DMARC_DB_HOST'\\) \\?:\\s*)'[^']*'/" => $q($values['host']),
            "/('name'\\s*=>\\s*getenv\\('DMARC_DB_NAME'\\) \\?:\\s*)'[^']*'/" => $q($values['name']),
            "/('user'\\s*=>\\s*getenv\\('DMARC_DB_USER'\\) \\?:\\s*)'[^']*'/" => $q($values['user']),
            "/('password'\\s*=>\\s*getenv\\('DMARC_DB_PASS'\\) \\?:\\s*)'[^']*'/" => $q($values['password']),
            "/('port'\\s*=>\\s*intval\\(getenv\\('DMARC_DB_PORT'\\) \\?:\\s*)\\d+/" => (string)(int)$values['port'],
        ];
    } else {
        // admin/inc/config.sample.php — DB_* defines
        $subs = [
            "/(define\\('DB_HOST',\\s*getenv\\('DMARC_DB_HOST'\\) \\?:\\s*)'[^']*'/" => $q($values['host']),
            "/(define\\('DB_NAME',\\s*getenv\\('DMARC_DB_NAME'\\) \\?:\\s*)'[^']*'/" => $q($values['name']),
            "/(define\\('DB_USER',\\s*getenv\\('DMARC_DB_USER'\\) \\?:\\s*)'[^']*'/" => $q($values['user']),
            "/(define\\('DB_PASS',\\s*getenv\\('DMARC_DB_PASS'\\) \\?:\\s*)'[^']*'/" => $q($values['password']),
            "/(define\\('DB_PORT',\\s*intval\\(getenv\\('DMARC_DB_PORT'\\) \\?:\\s*)\\d+/" => (string)(int)$values['port'],
        ];
    }
    foreach ($subs as $pattern => $replacement) {
        $count = 0;
        $content = preg_replace_callback($pattern, function ($m) use ($replacement) {
            return $m[1] . $replacement;
        }, $content, 1, $count);
        if ($count !== 1) {
            $error = 'The sample configuration ' . basename($sampleFile) . ' did not match its expected shape; no file was written.';
            return false;
        }
    }
    // The rendered file must be valid PHP before it is written anywhere.
    try {
        token_get_all($content, TOKEN_PARSE);
    } catch (ParseError $parseError) {
        $error = 'The rendered configuration ' . basename($sampleFile) . ' is not valid PHP; no file was written.';
        return false;
    }
    return $content;
}

function setup_write_file($path, $content, &$error) {
    if (@file_put_contents($path, $content) === false) {
        $error = 'Could not write ' . $path . ' — check directory permissions.';
        return false;
    }
    @chmod($path, 0640);
    return true;
}

// ---------------------------------------------------------------------
// POST handlers (each ends in a redirect: post/redirect/get)
// ---------------------------------------------------------------------
function setup_redirect() {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!setup_csrf_valid()) {
        setup_flash_error('Invalid security token. Please try again.');
        setup_redirect();
    }
    $action = $_POST['action'] ?? '';
    $step = setup_current_step($setup);

    // ---- Step 1: requirements acknowledged --------------------------
    if ($action === 'requirements' && $step === 1) {
        $checks = setup_requirements();
        if (!setup_requirements_pass($checks)) {
            setup_flash_error('Some requirements are not met yet. Fix the items marked below and try again.');
        } else {
            $setup['req_done'] = true;
        }
        setup_redirect();
    }

    // ---- Step 2: database -------------------------------------------
    if ($action === 'database' && $step === 2) {
        $host = trim($_POST['db_host'] ?? '');
        $port = intval($_POST['db_port'] ?? 3306);
        $name = trim($_POST['db_name'] ?? '');
        $user = trim($_POST['db_user'] ?? '');
        $pass = (string)($_POST['db_pass'] ?? '');

        if ($host === '' || $name === '' || $user === '') {
            setup_flash_error('Host, database name and user are all required.');
            setup_redirect();
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            setup_flash_error('Database name may only contain letters, numbers and underscores.');
            setup_redirect();
        }
        if ($port < 1 || $port > 65535) {
            setup_flash_error('Port must be between 1 and 65535.');
            setup_redirect();
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new mysqli($host, $user, $pass, '', $port);
        if ($conn->connect_errno) {
            setup_flash_error('Could not connect to the database server: ' . $conn->connect_error);
            setup_redirect();
        }
        $conn->set_charset('utf8mb4');

        // Create the database if it does not exist yet (this also
        // proves the user holds CREATE privilege).
        if (!$conn->select_db($name)) {
            $created = $conn->query("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4");
            if (!$created || !$conn->select_db($name)) {
                setup_flash_error('Database "' . $name . '" does not exist and could not be created: ' . $conn->error);
                $conn->close();
                setup_redirect();
            }
        }

        // Privilege check: the schema import needs CREATE and ALTER.
        $grantsOk = false;
        $grantRes = $conn->query('SHOW GRANTS FOR CURRENT_USER');
        if ($grantRes) {
            while ($row = $grantRes->fetch_row()) {
                $line = $row[0];
                $scopeOk = (strpos($line, ' ON *.*') !== false)
                    || (strpos($line, " ON `$name`.*") !== false);
                if (!$scopeOk) continue;
                if (stripos($line, 'ALL PRIVILEGES') !== false) { $grantsOk = true; break; }
                if (stripos($line, 'CREATE') !== false && stripos($line, 'ALTER') !== false) { $grantsOk = true; break; }
            }
            $grantRes->free();
        }
        if (!$grantsOk) {
            setup_flash_error('The database user lacks the CREATE and ALTER privileges the schema import needs on "' . $name . '". Grant them (ALL PRIVILEGES on this database is the usual install-time grant) and try again.');
            $conn->close();
            setup_redirect();
        }

        // Existing-installation check: never import over a live install.
        $tableRes = $conn->query("SHOW TABLES LIKE 'admin_users'");
        if ($tableRes && $tableRes->num_rows > 0) {
            $countRes = $conn->query('SELECT COUNT(*) AS c FROM admin_users');
            $count = $countRes ? (int)$countRes->fetch_assoc()['c'] : 0;
            if ($count > 0) {
                setup_flash_error('This database already contains a DMARCConsole installation (' . $count . ' admin account(s)). The wizard will not import over it. Use a different, empty database.');
                $conn->close();
                setup_redirect();
            }
        }
        if ($tableRes) $tableRes->free();

        // Import schema, then seed. Config files are written only
        // after both succeed, so a failed import never trips the gate.
        $error = '';
        if (!setup_import_sql($conn, SETUP_SCHEMA_FILE, $error)) {
            setup_flash_error('Schema import failed: ' . $error);
            $conn->close();
            setup_redirect();
        }
        if (!setup_import_sql($conn, SETUP_SEED_FILE, $error)) {
            setup_flash_error('Seed import failed: ' . $error);
            $conn->close();
            setup_redirect();
        }
        $tableCount = 0;
        $countRes = $conn->query("SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = '" . $conn->real_escape_string($name) . "'");
        if ($countRes) $tableCount = (int)$countRes->fetch_assoc()['c'];
        $settingsCount = 0;
        $countRes = $conn->query('SELECT COUNT(*) AS c FROM admin_settings');
        if ($countRes) $settingsCount = (int)$countRes->fetch_assoc()['c'];
        if ($tableCount !== 13 || $settingsCount !== 53) {
            setup_flash_error("Import verification failed (found $tableCount tables and $settingsCount settings; expected 13 and 53). No configuration files were written.");
            $conn->close();
            setup_redirect();
        }
        $conn->close();

        // Write both bootstrap configs from the shipped samples.
        $values = ['host' => $host, 'port' => $port, 'name' => $name, 'user' => $user, 'password' => $pass];
        $confContent = setup_render_config(SETUP_CONF_SAMPLE, 'backend', $values, $error);
        if ($confContent === false) {
            setup_flash_error($error);
            setup_redirect();
        }
        $adminConfContent = setup_render_config(SETUP_ADMIN_CONF_SAMPLE, 'admin', $values, $error);
        if ($adminConfContent === false) {
            setup_flash_error($error);
            setup_redirect();
        }
        if (!setup_write_file(SETUP_CONF_FILE, $confContent, $error) || !setup_write_file(SETUP_ADMIN_CONF_FILE, $adminConfContent, $error)) {
            setup_flash_error($error);
            setup_redirect();
        }

        // Prove the written bootstrap actually connects.
        if (setup_db_connect() === null) {
            setup_flash_error('The configuration files were written but a connection using them failed. Check the values and re-run this step after removing the written files.');
            setup_redirect();
        }

        $setup['db'] = ['host' => $host, 'port' => $port, 'name' => $name, 'user' => $user];
        $setup['db_done'] = true;
        unset($pass);
        setup_redirect();
    }

    // ---- Step 3: first administrator --------------------------------
    if ($action === 'admin' && $step === 3) {
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');

        if ($username === '' || $email === '' || $password === '') {
            setup_flash_error('Username, email and password are all required.');
            setup_redirect();
        }
        if (preg_match('/\s/', $username) || strlen($username) > 50) {
            setup_flash_error('Username must be at most 50 characters and contain no spaces.');
            setup_redirect();
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setup_flash_error('Please enter a valid email address.');
            setup_redirect();
        }
        if (strlen($password) < 8) {
            setup_flash_error('Password must be at least 8 characters long.');
            setup_redirect();
        }
        if ($password !== $confirm) {
            setup_flash_error('The two passwords do not match.');
            setup_redirect();
        }

        $conn = setup_db_connect();
        if ($conn === null) {
            setup_flash_error('Database connection failed. Re-check the database step.');
            setup_redirect();
        }
        $countRes = $conn->query('SELECT COUNT(*) AS c FROM admin_users');
        if (!$countRes || (int)$countRes->fetch_assoc()['c'] > 0) {
            setup_flash_error('An admin account already exists in this database; step skipped.');
            $setup['admin_done'] = true;
            $conn->close();
            setup_redirect();
        }
        // Mirror admin/settings/admins.php: hash + role permission snapshot.
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $permissions = json_encode(array_fill_keys(['*'], true));
        $stmt = $conn->prepare('INSERT INTO admin_users (username, email, first_name, last_name, role, password_hash, permissions, is_active, created_at) VALUES (?, ?, ?, ?, \'super_admin\', ?, ?, 1, NOW())');
        $stmt->bind_param('ssssss', $username, $email, $firstName, $lastName, $hash, $permissions);
        if (!$stmt->execute()) {
            setup_flash_error('Could not create the admin account: ' . $stmt->error);
            $stmt->close();
            $conn->close();
            setup_redirect();
        }
        $stmt->close();

        // Instance identity defaults derived from the admin account.
        setup_set_setting($conn, 'admin_email', $email);
        setup_set_setting($conn, 'global_notification_email', $email);

        $setup['admin'] = ['username' => $username, 'email' => $email, 'name' => trim($firstName . ' ' . $lastName)];
        $setup['admin_done'] = true;
        $conn->close();
        setup_redirect();
    }

    // ---- Step 4: initial settings ------------------------------------
    if ($action === 'settings' && $step === 4) {
        if (isset($_POST['skip'])) {
            $setup['settings_done'] = true;
            $setup['settings_skipped'] = true;
            setup_redirect();
        }
        $conn = setup_db_connect();
        if ($conn === null) {
            setup_flash_error('Database connection failed. Re-check the database step.');
            setup_redirect();
        }

        $siteName = trim($_POST['site_name'] ?? '');
        $appUrl = rtrim(trim($_POST['app_url'] ?? ''), '/');
        $reportEmail = trim($_POST['dmarc_report_email'] ?? '');
        if ($siteName !== '') {
            setup_set_setting($conn, 'app_name', $siteName);
            setup_set_setting($conn, 'site_name', $siteName);
            $setup['summary']['site_name'] = $siteName;
        }
        if ($appUrl !== '') {
            if (!filter_var($appUrl, FILTER_VALIDATE_URL)) {
                setup_flash_error('The panel URL is not a valid URL.');
                $conn->close();
                setup_redirect();
            }
            setup_set_setting($conn, 'app_url', $appUrl);
            $setup['summary']['app_url'] = $appUrl;
        }
        if ($reportEmail !== '') {
            if (!filter_var($reportEmail, FILTER_VALIDATE_EMAIL)) {
                setup_flash_error('The DMARC report address is not a valid email address.');
                $conn->close();
                setup_redirect();
            }
            setup_set_setting($conn, 'dmarc_report_email', $reportEmail);
            $setup['summary']['report_email'] = $reportEmail;
        }

        // IMAP report mailbox (write whichever fields were provided).
        $imapHost = trim($_POST['imap_host'] ?? '');
        $imapUser = trim($_POST['imap_username'] ?? '');
        $imapPass = (string)($_POST['imap_password'] ?? '');
        $imapEncryption = $_POST['imap_encryption'] ?? 'ssl';
        $imapMailbox = trim($_POST['imap_mailbox'] ?? 'INBOX');
        if (!in_array($imapEncryption, ['ssl', 'starttls', 'none'], true)) $imapEncryption = 'ssl';
        if ($imapHost !== '' || $imapUser !== '') {
            if ($imapHost !== '') setup_set_setting($conn, 'imap_host', $imapHost);
            if ($imapUser !== '') {
                setup_set_setting($conn, 'imap_username', $imapUser);
                setup_set_setting($conn, 'imap_name', $imapUser);
            }
            setup_set_setting($conn, 'imap_encryption', $imapEncryption);
            if ($imapMailbox !== '') setup_set_setting($conn, 'imap_mailbox', $imapMailbox);
            if ($imapPass !== '') setup_set_setting($conn, 'imap_password', $imapPass);
            $setup['summary']['imap'] = $imapUser !== '' ? $imapUser : $imapHost;
        }

        // Turnstile: both keys or neither.
        $tsSite = trim($_POST['turnstile_site_key'] ?? '');
        $tsSecret = trim($_POST['turnstile_secret_key'] ?? '');
        if (($tsSite === '') !== ($tsSecret === '')) {
            setup_flash_error('Turnstile needs both the site key and the secret key, or neither.');
            $conn->close();
            setup_redirect();
        }
        if ($tsSite !== '') {
            setup_set_setting($conn, 'turnstile_site_key', $tsSite);
            setup_set_setting($conn, 'turnstile_secret_key', $tsSecret);
            setup_set_setting($conn, 'turnstile_enabled', '1');
            $setup['summary']['turnstile'] = true;
        } else {
            // Explicitly off (rather than the seed's inactive placeholder).
            setup_set_setting($conn, 'turnstile_site_key', '');
            setup_set_setting($conn, 'turnstile_secret_key', '');
            setup_set_setting($conn, 'turnstile_enabled', '0');
        }

        // First summary recipient (defaults to the admin account).
        if (!empty($_POST['create_recipient'])) {
            $recipEmail = trim($_POST['recipient_email'] ?? '');
            if ($recipEmail !== '' && filter_var($recipEmail, FILTER_VALIDATE_EMAIL)) {
                $check = $conn->prepare('SELECT id FROM dmarc_recipients WHERE email = ?');
                $check->bind_param('s', $recipEmail);
                $check->execute();
                $exists = $check->get_result()->num_rows > 0;
                $check->close();
                if (!$exists) {
                    $recipName = $setup['admin']['name'] ?? $setup['admin']['username'] ?? '';
                    $stmt = $conn->prepare('INSERT INTO dmarc_recipients (email, recipient_name, report_frequency, enabled, verified, email_verified_at, created_time, updated_time) VALUES (?, ?, \'daily\', 1, 1, NOW(), NOW(), NOW())');
                    $stmt->bind_param('ss', $recipEmail, $recipName);
                    $stmt->execute();
                    $stmt->close();
                    $setup['summary']['recipient'] = $recipEmail;
                }
            }
        }

        $setup['settings_done'] = true;
        $conn->close();
        setup_redirect();
    }

    // ---- Step 5: GeoIP ----------------------------------------------
    if ($action === 'geoip' && $step === 5) {
        if (isset($_POST['skip'])) {
            $setup['geoip_done'] = true;
            $setup['geoip_skipped'] = true;
            setup_redirect();
        }
        if (isset($_POST['download'])) {
            @set_time_limit(300);
            $script = SETUP_ROOT . '/backend/update_geoip_databases.php';
            $phpBin = null;
            $candidates = [];
            if (in_array(php_sapi_name(), ['cli', 'cli-server'], true)) $candidates[] = PHP_BINARY;
            $candidates[] = '/usr/bin/php';
            $candidates[] = '/usr/local/bin/php';
            foreach ($candidates as $candidate) {
                if ($candidate && is_executable($candidate)) { $phpBin = $candidate; break; }
            }
            if ($phpBin === null) $phpBin = 'php';
            $output = [];
            $exitCode = 1;
            exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);
            $files = ['GeoLite2-City.mmdb', 'GeoLite2-Country.mmdb', 'GeoLite2-ASN.mmdb'];
            $present = 0;
            foreach ($files as $f) {
                if (is_file(SETUP_ROOT . '/backend/' . $f)) $present++;
            }
            if ($present === 3) {
                $setup['geoip_done'] = true;
                $setup['geoip_downloaded'] = true;
            } else {
                // A failed download never fails the install.
                $setup['geoip_warning'] = 'The GeoIP download did not complete (' . $present . ' of 3 databases present). '
                    . 'You can run "php backend/update_geoip_databases.php" from the shell later, or let the nightly cron job fetch them. Last output: '
                    . implode(' ', array_slice($output, -3));
            }
            setup_redirect();
        }
        if (isset($_POST['continue'])) {
            $setup['geoip_done'] = true;
            setup_redirect();
        }
        setup_redirect();
    }

    // Unknown/out-of-order action: bounce back to the current step.
    setup_redirect();
}

// ---------------------------------------------------------------------
// Rendering
// ---------------------------------------------------------------------
$step = setup_current_step($setup);
$errors = setup_take_errors();

// Step 6 locks the installation before the finish page is shown: the
// lock file joins the two bootstrap configs as a gate trigger, and the
// wizard session is destroyed so nothing can be replayed.
$finishSummary = null;
if ($step === 6) {
    $conn = setup_db_connect();
    $finishSummary = [
        'database' => $setup['db']['name'] ?? '',
        'db_user' => $setup['db']['user'] ?? '',
        'admin' => $setup['admin']['username'] ?? '',
        'admin_email' => $setup['admin']['email'] ?? '',
        'site_name' => $setup['summary']['site_name'] ?? null,
        'app_url' => $setup['summary']['app_url'] ?? null,
        'report_email' => $setup['summary']['report_email'] ?? null,
        'imap' => $setup['summary']['imap'] ?? null,
        'recipient' => $setup['summary']['recipient'] ?? null,
        'turnstile' => !empty($setup['summary']['turnstile']),
        'settings_skipped' => !empty($setup['settings_skipped']),
        'geoip' => !empty($setup['geoip_downloaded']) ? 'downloaded' : (!empty($setup['geoip_skipped']) ? 'skipped' : 'pending'),
    ];
    if ($conn !== null) {
        $res = $conn->query('SELECT COUNT(*) AS c FROM admin_users');
        $finishSummary['admin_count'] = $res ? (int)$res->fetch_assoc()['c'] : 0;
        $conn->close();
    }
    $installRoot = dirname(__DIR__, 2);
    $cronOwner = 'the user who owns this installation';
    if (function_exists('posix_getpwuid')) {
        $ownerInfo = @posix_getpwuid(@fileowner($installRoot));
        if ($ownerInfo && !empty($ownerInfo['name'])) {
            $cronOwner = $ownerInfo['name'];
        }
    }
    $finishSummary['cron_owner'] = $cronOwner;
    $finishSummary['cron_lines'] = implode("\n", [
        '*/30 * * * * cd ' . $installRoot . '/backend && php fetch_reports.php >> ' . $installRoot . '/logs/fetch_reports.log 2>&1',
        '0 8 * * * cd ' . $installRoot . '/backend && php summary_report.php --all --period=last1day --frequency=daily >> ' . $installRoot . '/logs/summary_reports.log 2>&1',
        '0 8 * * 1 cd ' . $installRoot . '/backend && php summary_report.php --all --period=last7days --frequency=weekly >> ' . $installRoot . '/logs/summary_reports.log 2>&1',
        '0 2 * * * cd ' . $installRoot . '/backend && php cleanup_reports.php >> ' . $installRoot . '/logs/cleanup_reports.log 2>&1',
        '0 3 * * * cd ' . $installRoot . ' && php backend/update_geoip_databases.php --quiet >> ' . $installRoot . '/logs/geoip.log 2>&1',
    ]);
    @file_put_contents(SETUP_LOCK_FILE, "DMARCConsole installed via the web setup wizard on " . gmdate('Y-m-d H:i:s') . " UTC\n");
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
}

$stepNames = [1 => 'Requirements', 2 => 'Database', 3 => 'Administrator', 4 => 'Settings', 5 => 'GeoIP', 6 => 'Done'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>DMARCConsole Setup — Step <?php echo $step; ?>: <?php echo e($stepNames[$step]); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.7/dist/spacelab/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            min-height: 100vh;
            display: flex;
            align-items: flex-start;
            justify-content: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            padding: 2rem 0;
        }
        .setup-container {
            background: white;
            border-radius: 15px;
            box-shadow: 0 15px 35px rgba(0,0,0,0.1);
            overflow: hidden;
            width: 100%;
            max-width: 720px;
            margin: 0 1rem;
        }
        .setup-header {
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            color: white;
            padding: 1.75rem 2rem;
            text-align: center;
        }
        .setup-header h1 { font-size: 1.5rem; margin: 0; font-weight: 600; }
        .setup-header p { margin: 0.5rem 0 0 0; opacity: 0.9; font-size: 0.9rem; }
        .setup-steps { display: flex; flex-wrap: wrap; gap: 0.25rem; justify-content: center; margin-top: 1rem; }
        .setup-steps span { font-size: 0.78rem; padding: 0.2rem 0.55rem; border-radius: 1rem; background: rgba(255,255,255,0.18); color: #eaf1f8; }
        .setup-steps span.active { background: #fff; color: #3f658f; font-weight: 600; }
        .setup-steps span.done { background: rgba(255,255,255,0.45); color: #fff; }
        .setup-body { padding: 2rem; }
    </style>
</head>
<body>
<div class="setup-container">
    <div class="setup-header">
        <h1><i class="bi bi-envelope-check me-2"></i>DMARCConsole Setup</h1>
        <p>Install wizard — this page disables itself when setup completes.</p>
        <div class="setup-steps">
            <?php foreach ($stepNames as $n => $name): ?>
                <span class="<?php echo $n === $step ? 'active' : ($n < $step ? 'done' : ''); ?>"><?php echo $n; ?>. <?php echo e($name); ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="setup-body">
        <?php foreach ($errors as $error): ?>
            <div class="alert alert-danger" role="alert"><?php echo e($error); ?></div>
        <?php endforeach; ?>

<?php if ($step === 1): $checks = setup_requirements(); ?>
        <h2 class="h4 mb-3">Requirements check</h2>
        <p class="text-muted">DMARCConsole needs the following before it can be installed. Anything marked with a red cross must be fixed before continuing.</p>
        <table class="table table-sm align-middle">
            <tbody>
            <?php foreach ($checks as $check): ?>
                <tr>
                    <td style="width:2rem;" class="<?php echo $check['ok'] ? 'text-success' : 'text-danger'; ?>">
                        <i class="bi <?php echo $check['ok'] ? 'bi-check-circle-fill' : 'bi-x-circle-fill'; ?>"></i>
                    </td>
                    <td><?php echo e($check['label']); ?></td>
                    <td class="text-muted"><?php echo e($check['detail']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post">
            <?php echo setup_csrf_field(); ?>
            <input type="hidden" name="action" value="requirements">
            <button type="submit" class="btn btn-primary" <?php echo setup_requirements_pass($checks) ? '' : 'disabled'; ?>>
                Continue <i class="bi bi-arrow-right ms-1"></i>
            </button>
            <?php if (!setup_requirements_pass($checks)): ?>
                <span class="text-muted ms-2">Fix the failing items, then reload this page.</span>
            <?php endif; ?>
        </form>

<?php elseif ($step === 2): ?>
        <h2 class="h4 mb-3">Database</h2>
        <p class="text-muted">The wizard connects with this user, creates the database if it does not exist, imports the schema and default settings, and writes the two bootstrap configuration files. The user needs CREATE and ALTER privileges on the database (ALL PRIVILEGES is the usual install-time grant).</p>
        <form method="post" autocomplete="off">
            <?php echo setup_csrf_field(); ?>
            <input type="hidden" name="action" value="database">
            <div class="row g-3">
                <div class="col-md-8">
                    <label class="form-label" for="db_host">Host</label>
                    <input class="form-control" id="db_host" name="db_host" value="<?php echo e($setup['db']['host'] ?? '127.0.0.1'); ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="db_port">Port</label>
                    <input class="form-control" id="db_port" name="db_port" type="number" min="1" max="65535" value="<?php echo e($setup['db']['port'] ?? 3306); ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="db_name">Database name</label>
                    <input class="form-control" id="db_name" name="db_name" value="<?php echo e($setup['db']['name'] ?? 'dmarcconsole'); ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="db_user">Database user</label>
                    <input class="form-control" id="db_user" name="db_user" value="<?php echo e($setup['db']['user'] ?? 'dmarcconsole'); ?>" required>
                </div>
                <div class="col-12">
                    <label class="form-label" for="db_pass">Database password</label>
                    <input class="form-control" id="db_pass" name="db_pass" type="password" value="">
                    <div class="form-text">Written only into the two bootstrap configuration files on this server — never logged or sent anywhere.</div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary mt-4">Create database &amp; continue <i class="bi bi-arrow-right ms-1"></i></button>
        </form>

<?php elseif ($step === 3): ?>
        <h2 class="h4 mb-3">First administrator</h2>
        <p class="text-muted">This account is created with the <strong>super_admin</strong> role. Enable MFA on it right after your first sign-in.</p>
        <form method="post" autocomplete="off">
            <?php echo setup_csrf_field(); ?>
            <input type="hidden" name="action" value="admin">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="username">Username</label>
                    <input class="form-control" id="username" name="username" value="<?php echo e($setup['admin']['username'] ?? 'admin'); ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="email">Email</label>
                    <input class="form-control" id="email" name="email" type="email" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="first_name">First name <span class="text-muted">(optional)</span></label>
                    <input class="form-control" id="first_name" name="first_name">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="last_name">Last name <span class="text-muted">(optional)</span></label>
                    <input class="form-control" id="last_name" name="last_name">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" id="password" name="password" type="password" required>
                    <div class="form-text">At least 8 characters.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirm">Confirm password</label>
                    <input class="form-control" id="password_confirm" name="password_confirm" type="password" required>
                </div>
            </div>
            <button type="submit" class="btn btn-primary mt-4">Create administrator <i class="bi bi-arrow-right ms-1"></i></button>
        </form>

<?php elseif ($step === 4): ?>
        <h2 class="h4 mb-3">Initial settings</h2>
        <p class="text-muted">Everything on this page is optional and can be changed later under <strong>System → System Settings</strong> in the panel. Blank fields keep their seeded defaults.</p>
        <form method="post" autocomplete="off">
            <?php echo setup_csrf_field(); ?>
            <input type="hidden" name="action" value="settings">
            <h3 class="h6 mt-2">Site identity</h3>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="site_name">Site name</label>
                    <input class="form-control" id="site_name" name="site_name" placeholder="DMARC Reporting Service">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="app_url">Panel URL</label>
                    <input class="form-control" id="app_url" name="app_url" type="url" placeholder="https://admin.example.com">
                    <div class="form-text">Public URL of this panel, used for links in emails.</div>
                </div>
            </div>
            <h3 class="h6 mt-4">DMARC reports</h3>
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label" for="dmarc_report_email">DMARC report address</label>
                    <input class="form-control" id="dmarc_report_email" name="dmarc_report_email" type="email" placeholder="dmarc@example.com">
                    <div class="form-text">The address your domains' DMARC records point rua/ruf at; the DNS checker validates records against it.</div>
                </div>
            </div>
            <h3 class="h6 mt-4">Report mailbox (IMAP)</h3>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="imap_host">IMAP host</label>
                    <input class="form-control" id="imap_host" name="imap_host" placeholder="mail.example.com">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="imap_encryption">Encryption</label>
                    <select class="form-select" id="imap_encryption" name="imap_encryption">
                        <option value="ssl" selected>SSL/TLS (port 993)</option>
                        <option value="starttls">STARTTLS (port 143)</option>
                        <option value="none">None (port 143)</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="imap_username">Mailbox username</label>
                    <input class="form-control" id="imap_username" name="imap_username" placeholder="dmarc@example.com">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="imap_password">Mailbox password</label>
                    <input class="form-control" id="imap_password" name="imap_password" type="password">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="imap_mailbox">Folder to scan</label>
                    <input class="form-control" id="imap_mailbox" name="imap_mailbox" value="INBOX">
                </div>
            </div>
            <h3 class="h6 mt-4">Login security — Cloudflare Turnstile <span class="text-muted">(optional)</span></h3>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="turnstile_site_key">Site key</label>
                    <input class="form-control" id="turnstile_site_key" name="turnstile_site_key">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="turnstile_secret_key">Secret key</label>
                    <input class="form-control" id="turnstile_secret_key" name="turnstile_secret_key" type="password">
                </div>
                <div class="col-12 form-text">Leave both blank to keep Turnstile off (recommended for a private install). Provide both to enable it on the login form.</div>
            </div>
            <h3 class="h6 mt-4">Summary emails</h3>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="create_recipient" name="create_recipient" value="1" checked>
                <label class="form-check-label" for="create_recipient">Add a summary recipient:</label>
            </div>
            <div class="row g-3 mt-1">
                <div class="col-md-8">
                    <input class="form-control" name="recipient_email" type="email" value="<?php echo e($setup['admin']['email'] ?? ''); ?>">
                    <div class="form-text">Receives the daily summary. Created verified, covering all monitored domains; adjustable later under Recipients.</div>
                </div>
                <div class="col-md-4 pt-2 text-muted">Daily summary</div>
            </div>
            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary">Save settings <i class="bi bi-arrow-right ms-1"></i></button>
                <button type="submit" name="skip" value="1" class="btn btn-outline-secondary" formnovalidate>Skip this step</button>
            </div>
        </form>

<?php elseif ($step === 5): ?>
        <h2 class="h4 mb-3">GeoIP databases</h2>
        <p class="text-muted">Sender identification reads local MaxMind GeoLite2 databases (City, Country and ASN). Download them now — the same updater the nightly cron job runs — or skip and let cron fetch them later.</p>
        <?php if (!empty($setup['geoip_warning'])): ?>
            <div class="alert alert-warning" role="alert"><?php echo e($setup['geoip_warning']); ?></div>
        <?php endif; ?>
        <form method="post">
            <?php echo setup_csrf_field(); ?>
            <input type="hidden" name="action" value="geoip">
            <div class="d-flex gap-2">
                <button type="submit" name="download" value="1" class="btn btn-primary"><i class="bi bi-download me-1"></i>Download now</button>
                <?php if (!empty($setup['geoip_warning'])): ?>
                    <button type="submit" name="continue" value="1" class="btn btn-outline-primary">Continue anyway</button>
                <?php endif; ?>
                <button type="submit" name="skip" value="1" class="btn btn-outline-secondary">Skip</button>
            </div>
        </form>

<?php elseif ($step === 6 && $finishSummary !== null): ?>
        <h2 class="h4 mb-3"><i class="bi bi-check-circle-fill text-success me-2"></i>Installation complete</h2>
        <table class="table table-sm">
            <tbody>
                <tr><th style="width:14rem;">Database</th><td><?php echo e($finishSummary['database']); ?> (user <?php echo e($finishSummary['db_user']); ?>) — schema and defaults imported</td></tr>
                <tr><th>Administrator</th><td><?php echo e($finishSummary['admin']); ?> (<?php echo e($finishSummary['admin_email']); ?>) — super_admin</td></tr>
                <?php if ($finishSummary['settings_skipped']): ?>
                    <tr><th>Initial settings</th><td>Skipped — set them under System → System Settings after sign-in</td></tr>
                <?php else: ?>
                    <?php if ($finishSummary['site_name']): ?><tr><th>Site name</th><td><?php echo e($finishSummary['site_name']); ?></td></tr><?php endif; ?>
                    <?php if ($finishSummary['app_url']): ?><tr><th>Panel URL</th><td><?php echo e($finishSummary['app_url']); ?></td></tr><?php endif; ?>
                    <?php if ($finishSummary['report_email']): ?><tr><th>DMARC report address</th><td><?php echo e($finishSummary['report_email']); ?></td></tr><?php endif; ?>
                    <?php if ($finishSummary['imap']): ?><tr><th>Report mailbox</th><td><?php echo e($finishSummary['imap']); ?></td></tr><?php endif; ?>
                    <?php if ($finishSummary['recipient']): ?><tr><th>Summary recipient</th><td><?php echo e($finishSummary['recipient']); ?> (daily)</td></tr><?php endif; ?>
                    <tr><th>Turnstile</th><td><?php echo $finishSummary['turnstile'] ? 'Enabled with your keys' : 'Off'; ?></td></tr>
                <?php endif; ?>
                <tr><th>GeoIP databases</th><td><?php echo $finishSummary['geoip'] === 'downloaded' ? 'Downloaded' : ($finishSummary['geoip'] === 'skipped' ? 'Skipped — the nightly cron job will fetch them' : 'Not downloaded — run backend/update_geoip_databases.php'); ?></td></tr>
            </tbody>
        </table>
        <div class="alert alert-warning" role="alert">
            <strong>One manual step remains — DMARCConsole will not work without it.</strong>
            The installer cannot schedule background jobs. The five cron entries below are what fetch
            your DMARC reports, send the summaries, clean up, and keep the GeoIP databases current —
            until they are installed, none of that happens.
        </div>
        <p>Log in as <code><?php echo e($finishSummary['cron_owner']); ?></code> — the user who owns this
        installation, whose crontab the jobs belong in — run <code>crontab -e</code>, and paste these five lines:</p>
        <pre class="bg-light border rounded p-3 small"><?php echo e($finishSummary['cron_lines']); ?></pre>
        <p class="small text-muted">The times are UTC. The same entries, with the reasoning and an
        <code>/etc/cron.d</code> alternative, are in step 7 of the installation guide.</p>
        <div class="alert alert-info" role="alert">
            <strong>The setup wizard is now locked.</strong> This page refuses all further visits.
            As belt-and-braces you may delete the <code>admin/setup/</code> directory — the panel does not need it to run.
        </div>
        <p>Next steps:</p>
        <ol>
            <li>Sign in at the <a href="../login.php">admin login</a> with the account you just created.</li>
            <li><strong>Enable MFA</strong> on the account (Profile → enable MFA) and store the backup codes safely.</li>
            <li>Add your first domain under <strong>Domains</strong> and publish its DMARC record pointing at your report address.</li>
            <li>Install the cron jobs above — without them, no reports are fetched and no summaries are sent.</li>
        </ol>
        <a class="btn btn-primary" href="../login.php"><i class="bi bi-box-arrow-in-right me-1"></i>Go to the login page</a>
<?php endif; ?>
    </div>
</div>
</body>
</html>
