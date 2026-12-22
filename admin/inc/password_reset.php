<?php
/**
 * Self-hosted password reset (forgot-password) support.
 *
 * Two recovery paths share this file:
 *
 *  1. Emailed reset link — admin/forgot-password.php requests a token,
 *     admin/reset-password.php consumes it. The token is 32 random
 *     bytes; only its SHA-256 hash is stored (admin_password_resets),
 *     it is single-use, and it expires after PASSWORD_RESET_LIFETIME
 *     (1 hour by default, from admin/inc/config.php). Requesting a new
 *     link invalidates every earlier unused link for the account.
 *     Responses are enumeration-safe: the request page answers the
 *     same whether or not the username/email matches an account, and
 *     requests are rate-limited per identifier and per IP
 *     (admin_password_reset_attempts) — silently, so the limit itself
 *     cannot be used to probe for accounts either.
 *
 *  2. Command-line emergency reset — backend/reset_admin_password.php
 *     for the locked-out operator with shell/container access. It uses
 *     passwordResetApplyNewPassword() below, so both paths invalidate
 *     outstanding tokens and existing sessions the same way.
 *
 * A password reset changes the password only. It never touches MFA:
 * an account with TOTP enabled still has to pass the TOTP (or backup
 * code) challenge at the next sign-in.
 *
 * Existing sessions: admin_users.session_version is bumped on every
 * password change/reset. completeAdminLogin() snapshots it into the
 * session and revalidateAdminSession() compares it on each request,
 * so other browsers signed in as that account are signed out on their
 * next request. Sessions created before this column existed carry no
 * snapshot; they are accepted only while the version is still 0 and
 * are signed out by the first password change after the upgrade.
 *
 * Schema: db/schema.sql (fresh installs) and
 * db/migrations/003_password_reset.sql (existing installs) define the
 * tables/column. passwordResetEnsureSchema() also creates them lazily
 * on first use, so an install that updates the code before applying
 * the migration still gets a working reset path (the database user
 * already needs CREATE/ALTER rights for the installer). If creation
 * fails, the web path degrades to the same generic response and logs
 * the error; the CLI path reports it and stops.
 *
 * All functions take a PDO handle so the web panel ($pdo from
 * admin/inc/bootstrap.php) and the CLI script (its own PDO from
 * config/conf.php) share one implementation.
 */

/** Reset-token lifetime in seconds (config constant, default 1 hour). */
function passwordResetLifetime() {
    return defined('PASSWORD_RESET_LIFETIME') && (int)PASSWORD_RESET_LIFETIME > 0
        ? (int)PASSWORD_RESET_LIFETIME
        : 3600;
}

/**
 * Create the reset tables and the session_version column if they are
 * missing. Idempotent; runs at most once per process. Throws on
 * failure — callers decide whether that is fatal (CLI) or a silent
 * generic response (web).
 */
function passwordResetEnsureSchema(PDO $pdo) {
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `admin_password_resets` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `admin_id` int(11) NOT NULL,
        `token_hash` char(64) NOT NULL,
        `expires_at` datetime NOT NULL,
        `used_at` datetime DEFAULT NULL,
        `requested_ip` varchar(45) DEFAULT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `token_hash` (`token_hash`),
        KEY `idx_admin_id` (`admin_id`),
        KEY `idx_expires_at` (`expires_at`),
        CONSTRAINT `fk_password_resets_admin` FOREIGN KEY (`admin_id`)
            REFERENCES `admin_users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `admin_password_reset_attempts` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `identifier_hash` char(64) NOT NULL,
        `ip_address` varchar(45) NOT NULL,
        `created_at` datetime NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_identifier_created` (`identifier_hash`, `created_at`),
        KEY `idx_ip_created` (`ip_address`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $column = $pdo->query("SHOW COLUMNS FROM `admin_users` LIKE 'session_version'")->fetch();
    if (!$column) {
        $pdo->exec("ALTER TABLE `admin_users`
            ADD COLUMN `session_version` int(11) NOT NULL DEFAULT 0 AFTER `must_change_password`");
    }

    $done = true;
}

/**
 * Whether emailed reset links can work on this installation: outbound
 * SMTP and the public panel URL must both be configured with real
 * values, not the seed placeholders (mail.example.com,
 * noreply@example.com, https://example.com). A reset link pointing at
 * a placeholder host would be worse than no link, so placeholders
 * count as "not configured" and the request page explains the
 * command-line alternative instead of pretending to send mail.
 *
 * Returns [bool $configured, string[] $problems] — the problem list is
 * for logs/docs, never shown verbatim to unauthenticated visitors.
 */
function passwordResetMailConfigured() {
    $problems = [];

    $isPlaceholderHost = function ($host) {
        $host = strtolower(trim((string)$host));
        return $host === ''
            || $host === 'example.com'
            || substr($host, -12) === '.example.com'
            || substr($host, -8) === '.example';
    };

    $smtpHost = defined('SMTP_HOST') ? (string)SMTP_HOST : '';
    if ($isPlaceholderHost($smtpHost)) {
        $problems[] = 'smtp_host is not configured';
    }

    $from = defined('SMTP_FROM_EMAIL') ? trim((string)SMTP_FROM_EMAIL) : '';
    $fromHost = ($at = strrpos($from, '@')) !== false ? substr($from, $at + 1) : '';
    if (!filter_var($from, FILTER_VALIDATE_EMAIL) || $isPlaceholderHost($fromHost)) {
        $problems[] = 'smtp_from_email is not configured';
    }

    $appUrl = defined('APP_URL') ? trim((string)APP_URL) : '';
    $appHost = parse_url($appUrl, PHP_URL_HOST);
    $appScheme = parse_url($appUrl, PHP_URL_SCHEME);
    if (($appScheme !== 'http' && $appScheme !== 'https') || $isPlaceholderHost($appHost)) {
        $problems[] = 'app_url is not configured';
    }

    return [empty($problems), $problems];
}

/**
 * Password complexity policy for a user-chosen new password — the
 * same rules the profile change-password form enforces. Returns the
 * list of unmet rule labels (empty = acceptable).
 */
function passwordResetPolicyErrors($password) {
    $rules = [
        'at least 12 characters' => strlen($password) >= 12,
        'an uppercase letter' => (bool)preg_match('/[A-Z]/', $password),
        'a lowercase letter' => (bool)preg_match('/[a-z]/', $password),
        'a digit' => (bool)preg_match('/[0-9]/', $password),
        'a symbol' => (bool)preg_match('/[^A-Za-z0-9]/', $password),
    ];
    return array_keys(array_filter($rules, function ($ok) { return !$ok; }));
}

/**
 * Record one reset request/attempt and report whether it is within
 * the rate limits. Every request is recorded — matching account or
 * not — keyed by a hash of the submitted identifier, so the limiter
 * cannot be used to enumerate accounts. Limits mirror the spirit of
 * the login lockout (5 failed attempts / 15 minutes, session-based):
 * 5 requests per identifier per hour and 10 per IP per hour for the
 * emailed-link path. Callers pass their own limits for other uses.
 */
function passwordResetRecordAttempt(PDO $pdo, $identifier, $ip, $perIdentifierLimit = 5, $perIpLimit = 10) {
    $identifierHash = hash('sha256', strtolower(trim((string)$identifier)));
    $ip = substr((string)$ip, 0, 45);

    // Opportunistic prune: attempts older than a day serve no purpose.
    $pdo->exec("DELETE FROM admin_password_reset_attempts
                WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

    $stmt = $pdo->prepare("INSERT INTO admin_password_reset_attempts
                           (identifier_hash, ip_address, created_at) VALUES (?, ?, NOW())");
    $stmt->execute([$identifierHash, $ip]);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_password_reset_attempts
                           WHERE identifier_hash = ?
                             AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->execute([$identifierHash]);
    if ((int)$stmt->fetchColumn() > $perIdentifierLimit) {
        return false;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_password_reset_attempts
                           WHERE ip_address = ?
                             AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->execute([$ip]);
    if ((int)$stmt->fetchColumn() > $perIpLimit) {
        return false;
    }

    return true;
}

/** Write an admin_activity_log row (PDO twin of logAdminActivity()). */
function passwordResetLogActivity(PDO $pdo, $adminId, $action, $message, $ip = null) {
    try {
        $stmt = $pdo->prepare("INSERT INTO admin_activity_log
            (admin_id, action, target_type, target_id, details, ip_address, user_agent)
            VALUES (?, ?, 'admin', ?, ?, ?, ?)");
        $stmt->execute([
            $adminId,
            $action,
            $adminId,
            json_encode(['message' => $message]),
            $ip !== null ? substr((string)$ip, 0, 45) : null,
            isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
        ]);
    } catch (Exception $e) {
        error_log('Password reset: failed to write activity log: ' . $e->getMessage());
    }
}

/**
 * Handle a forgot-password request. Always returns void and reveals
 * nothing: the caller shows the same generic message regardless of
 * whether the identifier matched an account, mail is configured, the
 * request was rate-limited, or sending failed. Details go to the
 * error log and the activity log only.
 *
 * $brandName is the white-label site name for the email subject/body.
 */
function passwordResetRequest(PDO $pdo, $identifier, $ip, $brandName = 'DMARCConsole') {
    $identifier = trim((string)$identifier);
    if ($identifier === '') {
        return;
    }

    try {
        passwordResetEnsureSchema($pdo);

        if (!passwordResetRecordAttempt($pdo, $identifier, $ip)) {
            error_log('Password reset: request rate-limited for identifier hash '
                . substr(hash('sha256', strtolower($identifier)), 0, 12) . ' from ' . $ip);
            return;
        }

        list($mailConfigured, $problems) = passwordResetMailConfigured();
        if (!$mailConfigured) {
            // The request page already explains this state instead of
            // showing the form; this is belt-and-braces for direct POSTs.
            error_log('Password reset: mail not configured (' . implode('; ', $problems) . ')');
            return;
        }

        $stmt = $pdo->prepare("SELECT id, username, email, first_name
                               FROM admin_users
                               WHERE (username = ? OR email = ?)
                                 AND is_active = 1 AND deleted_at IS NULL
                               LIMIT 1");
        $stmt->execute([$identifier, $identifier]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$admin) {
            // Do the same token-generation work as the hit path so the
            // response time does not obviously differ.
            hash('sha256', bin2hex(random_bytes(32)));
            return;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        // Only the newest link works: invalidate earlier unused tokens.
        $stmt = $pdo->prepare("UPDATE admin_password_resets SET used_at = NOW()
                               WHERE admin_id = ? AND used_at IS NULL");
        $stmt->execute([$admin['id']]);

        $stmt = $pdo->prepare("INSERT INTO admin_password_resets
                               (admin_id, token_hash, expires_at, requested_ip, created_at)
                               VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?, NOW())");
        $stmt->execute([$admin['id'], $tokenHash, passwordResetLifetime(), substr((string)$ip, 0, 45)]);

        $resetUrl = rtrim(APP_URL, '/') . '/reset-password.php?token=' . $token;
        $minutes = max(1, (int)round(passwordResetLifetime() / 60));
        $name = trim((string)($admin['first_name'] ?? '')) !== '' ? $admin['first_name'] : $admin['username'];

        if (!function_exists('phpMail')) {
            require_once __DIR__ . '/../../inc/shared_functions.php';
        }

        $subject = $brandName . ' password reset';
        $body = '<p>Hello ' . htmlspecialchars($name) . ',</p>'
            . '<p>A password reset was requested for your ' . htmlspecialchars($brandName)
            . ' account (<strong>' . htmlspecialchars($admin['username']) . '</strong>). '
            . 'Use the link below to choose a new password. The link expires in '
            . $minutes . ' minutes and can be used once.</p>'
            . '<p><a href="' . htmlspecialchars($resetUrl) . '">Reset your password</a></p>'
            . '<p>' . htmlspecialchars($resetUrl) . '</p>'
            . '<p>If you did not request this, you can ignore this email — your password '
            . 'will not change. Resetting your password does not change your '
            . 'multi-factor authentication settings.</p>';

        $result = phpMail($admin['email'], $subject, $body);
        if ($result !== 'success') {
            // Do not leave a live token the account holder never received.
            $stmt = $pdo->prepare("DELETE FROM admin_password_resets WHERE token_hash = ?");
            $stmt->execute([$tokenHash]);
            error_log('Password reset: failed to send reset email for admin id '
                . $admin['id'] . ': ' . $result);
            return;
        }

        passwordResetLogActivity($pdo, $admin['id'], 'password_reset_requested',
            'Password reset link emailed', $ip);
    } catch (Exception $e) {
        error_log('Password reset: request failed: ' . $e->getMessage());
    }
}

/**
 * Look up a reset token. Returns the admin row (id, username, email)
 * when the token exists, is unused and is unexpired; null otherwise.
 * The caller shows one generic "invalid or expired" message for
 * every failure mode.
 */
function passwordResetFindToken(PDO $pdo, $token) {
    $token = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        return null;
    }
    try {
        passwordResetEnsureSchema($pdo);
        $stmt = $pdo->prepare("SELECT r.id AS reset_id, r.admin_id, r.expires_at, r.used_at,
                                      a.username, a.email, a.is_active, a.deleted_at
                               FROM admin_password_resets r
                               JOIN admin_users a ON a.id = r.admin_id
                               WHERE r.token_hash = ?
                               LIMIT 1");
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['used_at'] !== null
            || strtotime($row['expires_at']) <= time()
            || (int)$row['is_active'] !== 1 || $row['deleted_at'] !== null) {
            return null;
        }
        return $row;
    } catch (Exception $e) {
        error_log('Password reset: token lookup failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Apply a new password to an account: hash it, set/clear the forced
 * change flag, bump session_version (signing out other sessions),
 * invalidate every outstanding reset token, and log the event.
 * Shared by the emailed-link flow, the CLI emergency reset, and —
 * via passwordResetBumpSessionVersion() — the profile/admin flows.
 */
function passwordResetApplyNewPassword(PDO $pdo, $adminId, $newPassword, $mustChange, $action, $message, $ip = null) {
    passwordResetEnsureSchema($pdo);

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("UPDATE admin_users
                           SET password_hash = ?, must_change_password = ?,
                               session_version = session_version + 1, updated_at = NOW()
                           WHERE id = ?");
    $stmt->execute([$hash, $mustChange ? 1 : 0, $adminId]);

    $stmt = $pdo->prepare("UPDATE admin_password_resets SET used_at = NOW()
                           WHERE admin_id = ? AND used_at IS NULL");
    $stmt->execute([$adminId]);

    passwordResetLogActivity($pdo, $adminId, $action, $message, $ip);
}

/**
 * Consume a reset token and set the account's new password,
 * atomically: the token row is claimed with a conditional UPDATE, so
 * two simultaneous submissions of the same link cannot both succeed.
 * Returns true on success. The password policy is the caller's job
 * (passwordResetPolicyErrors()) so it can show the specific rules.
 */
function passwordResetConsume(PDO $pdo, $token, $newPassword, $ip = null) {
    $token = trim((string)$token);
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
        return false;
    }
    $tokenHash = hash('sha256', $token);

    try {
        passwordResetEnsureSchema($pdo);
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE admin_password_resets SET used_at = NOW()
                               WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()");
        $stmt->execute([$tokenHash]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $stmt = $pdo->prepare("SELECT r.admin_id FROM admin_password_resets r
                               JOIN admin_users a ON a.id = r.admin_id
                               WHERE r.token_hash = ?
                                 AND a.is_active = 1 AND a.deleted_at IS NULL");
        $stmt->execute([$tokenHash]);
        $adminId = $stmt->fetchColumn();
        if (!$adminId) {
            $pdo->rollBack();
            return false;
        }

        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE admin_users
                               SET password_hash = ?, must_change_password = 0,
                                   session_version = session_version + 1, updated_at = NOW()
                               WHERE id = ?");
        $stmt->execute([$hash, $adminId]);

        // Any other outstanding links for this account die with the reset.
        $stmt = $pdo->prepare("UPDATE admin_password_resets SET used_at = NOW()
                               WHERE admin_id = ? AND used_at IS NULL");
        $stmt->execute([$adminId]);

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Password reset: consume failed: ' . $e->getMessage());
        return false;
    }

    passwordResetLogActivity($pdo, $adminId, 'password_reset_completed',
        'Password reset via emailed link', $ip);
    return true;
}

/**
 * Bump session_version without changing the password — used after a
 * password change through the profile page or User Management, where
 * the password_hash update already happened on the mysqli path.
 * Best-effort: a database that predates the column simply keeps the
 * old behaviour until the migration/lazy creation runs.
 */
function passwordResetBumpSessionVersion(PDO $pdo, $adminId) {
    try {
        passwordResetEnsureSchema($pdo);
        $stmt = $pdo->prepare("UPDATE admin_users
                               SET session_version = session_version + 1
                               WHERE id = ?");
        $stmt->execute([$adminId]);
        $stmt = $pdo->prepare("SELECT session_version FROM admin_users WHERE id = ?");
        $stmt->execute([$adminId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        error_log('Password reset: session version bump failed: ' . $e->getMessage());
        return null;
    }
}
