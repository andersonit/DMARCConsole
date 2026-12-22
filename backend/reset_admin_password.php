<?php
/**
 * DMARCConsole emergency password reset (command line).
 *
 * For the locked-out self-hoster: run this from the host/container
 * shell with access to the installation and it sets a new password
 * for a named account directly in the database — no email, no web
 * panel, no manual SQL. This replaces the old "generate a bcrypt
 * hash and UPDATE admin_users by hand" recovery route.
 *
 * Usage:
 *   php backend/reset_admin_password.php <username> [options]
 *   php backend/reset_admin_password.php --list
 *
 * Options:
 *   --generate          Generate a strong temporary password and
 *                       print it once, instead of prompting.
 *   --password-stdin    Read the new password from stdin (one line).
 *                       For automation; the interactive prompt is
 *                       preferred — a password in a pipe can end up
 *                       in shell history or process listings.
 *   --no-force-change   Do not force a password change at next
 *                       sign-in. By default the account must choose
 *                       its own password at next sign-in, because
 *                       the password set here was typed/shown in a
 *                       terminal.
 *   --activate          Also reactivate the account (is_active = 1)
 *                       if it is deactivated. Soft-deleted accounts
 *                       are refused even with this flag; restore
 *                       them from User Management instead.
 *   --list              List accounts (username, email, role,
 *                       active) and exit. Handy when the username
 *                       itself is the thing that was forgotten.
 *   --help              Show this usage and exit.
 *
 * The password is prompted for with echo disabled, confirmed, hashed
 * inside PHP (password_hash), and never echoed, logged, or passed on
 * a command line. The reset also cancels any outstanding emailed
 * reset links and signs out the account's existing sessions
 * (session_version bump). MFA is NOT touched: an account with TOTP
 * enabled still needs its authenticator or a backup code at sign-in.
 *
 * Note on lockout: the panel's failed-login lockout is held in the
 * browser session, not the database, so there is no server-side
 * lockout row to clear — a fresh browser session (or clearing
 * cookies) after this reset signs in cleanly.
 *
 * Docker:  docker compose exec app php backend/reset_admin_password.php <username>
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

date_default_timezone_set('UTC');

$root = dirname(__DIR__);
if (!file_exists($root . '/config/conf.php')) {
    fwrite(STDERR, "config/conf.php not found — run this from a DMARCConsole installation.\n");
    exit(1);
}
require_once $root . '/config/conf.php';
require_once $root . '/admin/inc/password_reset.php';

function resetCliUsage() {
    echo "Usage:\n";
    echo "  php backend/reset_admin_password.php <username> [--generate] [--password-stdin]\n";
    echo "                                                  [--no-force-change] [--activate]\n";
    echo "  php backend/reset_admin_password.php --list\n";
    echo "  php backend/reset_admin_password.php --help\n";
}

$args = array_slice($argv, 1);
$flags = [];
$positional = [];
foreach ($args as $arg) {
    if (strpos($arg, '--') === 0) {
        $flags[$arg] = true;
    } else {
        $positional[] = $arg;
    }
}

if (isset($flags['--help']) || isset($flags['-h'])) {
    resetCliUsage();
    exit(0);
}

// Database connection (same bootstrap credentials as every backend script)
try {
    $dsn = 'mysql:host=' . $database['host']
        . ';port=' . (int)($database['port'] ?? 3306)
        . ';dbname=' . $database['name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $database['user'], $database['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Check the credentials in config/conf.php (or the DMARC_DB_* environment).\n");
    exit(1);
}

try {
    passwordResetEnsureSchema($pdo);
} catch (Exception $e) {
    fwrite(STDERR, 'Could not prepare the password-reset tables: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Apply db/migrations/003_password_reset.sql and try again.\n");
    exit(1);
}

if (isset($flags['--list'])) {
    $rows = $pdo->query("SELECT username, email, role, is_active, deleted_at
                         FROM admin_users ORDER BY id")->fetchAll();
    if (!$rows) {
        echo "No accounts exist yet. Create the first one with the web installer (/setup/).\n";
        exit(0);
    }
    printf("%-24s %-36s %-12s %s\n", 'USERNAME', 'EMAIL', 'ROLE', 'STATE');
    foreach ($rows as $row) {
        $state = $row['deleted_at'] !== null ? 'deleted'
            : ((int)$row['is_active'] === 1 ? 'active' : 'inactive');
        printf("%-24s %-36s %-12s %s\n", $row['username'], $row['email'], $row['role'], $state);
    }
    exit(0);
}

if (count($positional) !== 1) {
    resetCliUsage();
    exit(2);
}
$identifier = $positional[0];

// Username first, then email — whichever the operator remembers.
$stmt = $pdo->prepare("SELECT id, username, email, role, is_active, deleted_at, mfa_enabled
                       FROM admin_users WHERE username = ? OR email = ?
                       ORDER BY (username = ?) DESC LIMIT 1");
$stmt->execute([$identifier, $identifier, $identifier]);
$admin = $stmt->fetch();

if (!$admin) {
    fwrite(STDERR, "No account matches '$identifier'. Run with --list to see the accounts.\n");
    exit(1);
}
if ($admin['deleted_at'] !== null) {
    fwrite(STDERR, "Account '{$admin['username']}' is deleted. Restore it from User Management first.\n");
    exit(1);
}
if ((int)$admin['is_active'] !== 1 && !isset($flags['--activate'])) {
    fwrite(STDERR, "Account '{$admin['username']}' is deactivated. Re-run with --activate to reactivate it as part of the reset.\n");
    exit(1);
}

/** Read a line from the terminal with echo disabled (when possible). */
function resetCliPromptHidden($prompt) {
    $tty = @fopen('/dev/tty', 'r+');
    if ($tty) {
        fwrite($tty, $prompt);
        // stty against the tty directly; failure just means echo stays on.
        @shell_exec('stty -echo < /dev/tty 2>/dev/null');
        $line = fgets($tty);
        @shell_exec('stty echo < /dev/tty 2>/dev/null');
        fwrite($tty, "\n");
        fclose($tty);
        return $line === false ? '' : rtrim($line, "\r\n");
    }
    // No tty (piped input): read plainly from stdin.
    fwrite(STDERR, $prompt);
    $line = fgets(STDIN);
    return $line === false ? '' : rtrim($line, "\r\n");
}

/** Generate a temporary password that satisfies the panel policy. */
function resetCliGeneratePassword() {
    $sets = [
        'ABCDEFGHJKLMNPQRSTUVWXYZ',
        'abcdefghijkmnpqrstuvwxyz',
        '23456789',
        '!@#%^&*()-_=+',  // no $ or quotes: safe to copy anywhere
    ];
    $all = implode('', $sets);
    $password = '';
    foreach ($sets as $set) {
        $password .= $set[random_int(0, strlen($set) - 1)];
    }
    while (strlen($password) < 20) {
        $password .= $all[random_int(0, strlen($all) - 1)];
    }
    return str_shuffle($password);
}

$generated = false;
if (isset($flags['--generate'])) {
    $newPassword = resetCliGeneratePassword();
    $generated = true;
} elseif (isset($flags['--password-stdin'])) {
    $line = fgets(STDIN);
    $newPassword = $line === false ? '' : rtrim($line, "\r\n");
    if ($newPassword === '') {
        fwrite(STDERR, "No password received on stdin.\n");
        exit(1);
    }
} else {
    echo "Resetting password for '{$admin['username']}' ({$admin['email']}, {$admin['role']}).\n";
    $newPassword = resetCliPromptHidden('New password: ');
    $confirm = resetCliPromptHidden('Confirm new password: ');
    if ($newPassword !== $confirm) {
        fwrite(STDERR, "Passwords do not match. Nothing was changed.\n");
        exit(1);
    }
}

if (strlen($newPassword) < 8) {
    fwrite(STDERR, "Password must be at least 8 characters. Nothing was changed.\n");
    exit(1);
}
if (!isset($flags['--no-force-change'])) {
    // A temporary password: the account picks its real one (under the
    // full 12-character complexity policy) at next sign-in.
    $forceChange = true;
} else {
    $forceChange = false;
    $missing = passwordResetPolicyErrors($newPassword);
    if ($missing) {
        fwrite(STDERR, 'With --no-force-change the password must satisfy the panel policy: '
            . 'it still needs ' . implode(', ', $missing) . ". Nothing was changed.\n");
        exit(1);
    }
}

try {
    if ((int)$admin['is_active'] !== 1 && isset($flags['--activate'])) {
        $pdo->prepare("UPDATE admin_users SET is_active = 1 WHERE id = ?")
            ->execute([$admin['id']]);
    }
    passwordResetApplyNewPassword(
        $pdo,
        $admin['id'],
        $newPassword,
        $forceChange,
        'password_reset_cli',
        'Password reset from the command line (emergency recovery)',
        null
    );
} catch (Exception $e) {
    fwrite(STDERR, 'Password reset failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Password reset for '{$admin['username']}'.\n";
if ($generated) {
    echo "Temporary password (shown once): $newPassword\n";
}
if ($forceChange) {
    echo "The account must choose a new password at next sign-in.\n";
}
echo "Outstanding reset links were cancelled and existing sessions signed out.\n";
if (!empty($admin['mfa_enabled'])) {
    echo "Note: MFA is enabled on this account and was not changed — the authenticator\n";
    echo "code (or a backup code) is still required at sign-in.\n";
}
exit(0);
