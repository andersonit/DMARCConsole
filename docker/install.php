<?php
/**
 * DMARCConsole — Docker headless install (idempotent).
 *
 * Run by docker/entrypoint.sh when DMARC_DB_HOST and
 * DMARC_ADMIN_PASSWORD are set. On an empty database it imports
 * db/schema.sql + db/seed.sql; when no admin account exists it creates
 * the first super_admin from DMARC_ADMIN_USER / DMARC_ADMIN_EMAIL /
 * DMARC_ADMIN_PASSWORD; then it materializes the (environment-driven)
 * bootstrap configs and writes the setup lock so the web wizard stays
 * closed. Safe to run on every container start: each step is skipped
 * when its result already exists.
 */

$host = getenv('DMARC_DB_HOST');
$name = getenv('DMARC_DB_NAME') ?: 'dmarcconsole';
$user = getenv('DMARC_DB_USER') ?: 'dmarcconsole';
$pass = getenv('DMARC_DB_PASS') ?: '';
$port = intval(getenv('DMARC_DB_PORT') ?: 3306);
$root = dirname(__DIR__);

if (!$host) {
    exit(0);
}

// Wait for the database to accept connections (compose healthchecks
// help, but a recreated app container can still race a busy server).
$db = null;
for ($i = 0; $i < 30; $i++) {
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if (!$db->connect_errno) {
        break;
    }
    $db = null;
    sleep(2);
}
if (!$db) {
    fwrite(STDERR, "install: could not connect to database at {$host}:{$port} — skipping headless install\n");
    exit(0);
}
$db->set_charset('utf8mb4');

function tableExists($db, $table) {
    $stmt = $db->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

function importSqlFile($db, $path) {
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new Exception("cannot read $path");
    }
    if (!$db->multi_query($sql)) {
        throw new Exception("import failed for $path: " . $db->error);
    }
    do {
        if ($result = $db->store_result()) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
    if ($db->errno) {
        throw new Exception("import failed for $path: " . $db->error);
    }
}

try {
    if (!tableExists($db, 'admin_settings')) {
        echo "install: empty database — importing schema and seed\n";
        importSqlFile($db, $root . '/db/schema.sql');
        importSqlFile($db, $root . '/db/seed.sql');
        echo "install: schema and seed imported\n";
    }

    $adminCount = 0;
    $result = $db->query("SELECT COUNT(*) AS c FROM admin_users");
    if ($result) {
        $adminCount = intval($result->fetch_assoc()['c']);
    }

    if ($adminCount === 0) {
        $adminUser = getenv('DMARC_ADMIN_USER') ?: 'admin';
        $adminEmail = getenv('DMARC_ADMIN_EMAIL') ?: 'admin@example.com';
        $adminPass = getenv('DMARC_ADMIN_PASSWORD');
        // Optional: force a password change at first login (used by
        // hosted provisioning, which emails a temporary password).
        $mustChangePassword = filter_var(getenv('DMARC_ADMIN_MUST_CHANGE_PASSWORD') ?: false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $hash = password_hash($adminPass, PASSWORD_DEFAULT);
        $permissions = json_encode(array_fill_keys(['*'], true));
        $stmt = $db->prepare("INSERT INTO admin_users (username, email, first_name, last_name, role, password_hash, permissions, is_active, must_change_password, created_at) VALUES (?, ?, 'Admin', '', 'super_admin', ?, ?, 1, ?, NOW())");
        $stmt->bind_param('ssssi', $adminUser, $adminEmail, $hash, $permissions, $mustChangePassword);
        $stmt->execute();
        $stmt->close();
        // Point instance notifications at the first admin, like the wizard.
        $db->query("UPDATE admin_settings SET setting_value = '" . $db->real_escape_string($adminEmail) . "' WHERE setting_key IN ('admin_email', 'global_notification_email')");
        echo "install: created super_admin '{$adminUser}' ({$adminEmail})\n";
    }

    // Bootstrap configs: the shipped samples resolve every value from
    // the environment, so a plain copy is the correct Docker config.
    if (!file_exists($root . '/config/conf.php')) {
        copy($root . '/config/conf.sample.php', $root . '/config/conf.php');
    }
    if (!file_exists($root . '/admin/inc/config.php')) {
        copy($root . '/admin/inc/config.sample.php', $root . '/admin/inc/config.php');
    }
    if (!file_exists($root . '/config/.installed')) {
        file_put_contents($root . '/config/.installed', "DMARCConsole installed via the Docker entrypoint on " . gmdate('Y-m-d H:i:s') . " UTC\n");
    }
    echo "install: headless install complete\n";
} catch (Exception $e) {
    fwrite(STDERR, 'install: ' . $e->getMessage() . "\n");
    exit(1);
}
