<?php
/**
 * DMARCConsole — environment-to-database settings sync (Docker).
 *
 * Run by docker/entrypoint.sh on every container start, right after the
 * headless install. The configuration resolver (inc/config_resolver.php)
 * already prefers environment variables over admin_settings at runtime,
 * but some consumers read the table directly — most visibly the stored
 * copy the Settings page started from, which otherwise keeps showing
 * the seed values on an environment-managed (e.g. hosted) instance.
 * This sync mirrors every environment-provided instance setting into
 * admin_settings so the table and the resolver agree.
 *
 * Only keys whose DMARC_<KEY> variable is actually present are written;
 * the key list comes from the resolver's own configuration map, never
 * a hand-maintained copy. Idempotent: values are upserted, so repeated
 * starts converge to the same table. Only key names are logged, never
 * values (several settings are secrets).
 */

$host = getenv('DMARC_DB_HOST');
$name = getenv('DMARC_DB_NAME') ?: 'dmarcconsole';
$user = getenv('DMARC_DB_USER') ?: 'dmarcconsole';
$pass = getenv('DMARC_DB_PASS') ?: '';
$port = intval(getenv('DMARC_DB_PORT') ?: 3306);

if (!$host) {
    exit(0);
}

require dirname(__DIR__) . '/inc/config_resolver.php';

// The install step just ran and already waited for the database; still,
// never let a sync problem block the container from starting — the
// resolver applies the environment at runtime regardless.
$db = null;
for ($i = 0; $i < 15; $i++) {
    $db = @new mysqli($host, $user, $pass, $name, $port);
    if (!$db->connect_errno) {
        break;
    }
    $db = null;
    sleep(2);
}
if (!$db) {
    fwrite(STDERR, "sync_env_settings: could not connect to database — skipping (environment still wins at runtime)\n");
    exit(0);
}
$db->set_charset('utf8mb4');

$table = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_settings'");
if (!$table || !$table->fetch_row()) {
    echo "sync_env_settings: admin_settings table not present yet — skipping\n";
    exit(0);
}

$stmt = $db->prepare("
    INSERT INTO admin_settings (setting_key, setting_value, setting_type, updated_at)
    VALUES (?, ?, ?, NOW())
    ON DUPLICATE KEY UPDATE
    setting_value = VALUES(setting_value),
    setting_type = VALUES(setting_type),
    updated_at = NOW()
");
if (!$stmt) {
    fwrite(STDERR, 'sync_env_settings: prepare failed: ' . $db->error . " — skipping\n");
    exit(0);
}

$written = [];
foreach (dmarc_config_map() as $key => $meta) {
    $raw = getenv(dmarc_env_name($key));
    if ($raw === false) {
        continue;
    }
    // Store in the shapes the rest of the app writes: booleans as
    // '1'/'0', integers normalised, everything else verbatim. The
    // resolver coerces on read, so these round-trip exactly.
    switch ($meta['type']) {
        case 'boolean':
            $value = dmarc_coerce_value($raw, 'boolean') ? '1' : '0';
            break;
        case 'integer':
            $value = (string)dmarc_coerce_value($raw, 'integer');
            break;
        default:
            $value = (string)$raw;
    }
    $type = $meta['type'];
    $stmt->bind_param('sss', $key, $value, $type);
    if ($stmt->execute()) {
        $written[] = $key;
    } else {
        fwrite(STDERR, "sync_env_settings: failed to write {$key}: " . $stmt->error . "\n");
    }
}
$stmt->close();
$db->close();

echo 'sync_env_settings: mirrored ' . count($written) . ' environment-provided settings into admin_settings'
    . ($written ? ' (' . implode(', ', $written) . ')' : '') . "\n";
