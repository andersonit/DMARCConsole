<?php
/**
 * Admin Authentication Functions
 * Handles admin login, logout, session management, and permissions
 */

// Admin configuration constants
define('ADMIN_SESSION_TIMEOUT', 3600 * 4); // 4 hours
define('ADMIN_SESSION_NAME', 'ADMIN_SESSION');
define('ADMIN_MAX_LOGIN_ATTEMPTS', 5);
define('ADMIN_LOCKOUT_DURATION', 900); // 15 minutes

/**
 * Check if admin is logged in
 */
function isAdminLoggedIn() {
    if (!isset($_SESSION['admin_id']) || !isset($_SESSION['admin_user'])) {
        return false;
    }
    
    // Check session timeout
    if (isset($_SESSION['admin_last_activity']) && 
        (time() - $_SESSION['admin_last_activity'] > ADMIN_SESSION_TIMEOUT)) {
        adminLogout();
        return false;
    }
    
    // Phase 3.6: re-validate the account against the database once per
    // request, so deactivation or a role change takes effect on the next
    // request instead of when the session happens to expire (Phase 3.4
    // audit, Finding 9).
    if (!revalidateAdminSession()) {
        return false;
    }
    
    // Update last activity
    $_SESSION['admin_last_activity'] = time();
    
    return true;
}

/**
 * Phase 3.6: confirm the session's account still exists and is active,
 * and refresh the session's role/profile snapshot from the database.
 * Runs at most once per request (static guard). Returns false — after
 * destroying the admin session — when the account is gone or deactivated.
 */
function revalidateAdminSession() {
    static $validated = false;
    if ($validated) {
        return true;
    }
    
    global $conn;
    if (!isset($conn) || !($conn instanceof mysqli) || empty($_SESSION['admin_id'])) {
        return true; // No database handle to check against
    }
    
    // session_version may not exist on a database that predates the
    // password-reset migration; the prepare then fails and we fail
    // open below, exactly as before this column existed.
    $stmt = $conn->prepare("SELECT role, is_active, deleted_at, email, first_name, last_name, session_version FROM admin_users WHERE id = ?");
    if (!$stmt) {
        return true; // Fail open on a broken query rather than locking everyone out
    }
    $stmt->bind_param("i", $_SESSION['admin_id']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();

    if (!$row || (int)$row['is_active'] !== 1 || $row['deleted_at'] !== null) {
        // Account gone, deactivated, or soft-deleted (Phase 3.7b):
        // end the session now
        adminLogout();
        return false;
    }

    // Password changed/reset since this session signed in (the reset
    // flows bump session_version): end the session now, so a reset
    // signs out every other browser. Sessions created before the
    // column existed have no snapshot; accept them only while the
    // version is still 0, so the first password change after the
    // upgrade still signs them out.
    $dbSessionVersion = isset($row['session_version']) ? (int)$row['session_version'] : 0;
    if (!isset($_SESSION['admin_session_version'])) {
        if ($dbSessionVersion !== 0) {
            adminLogout();
            return false;
        }
        $_SESSION['admin_session_version'] = 0;
    } elseif ((int)$_SESSION['admin_session_version'] !== $dbSessionVersion) {
        adminLogout();
        return false;
    }
    
    // Refresh the session snapshot (role drives every permission check)
    $_SESSION['admin_user']['role'] = $row['role'];
    $_SESSION['admin_user']['email'] = $row['email'];
    $_SESSION['admin_user']['first_name'] = $row['first_name'];
    $_SESSION['admin_user']['last_name'] = $row['last_name'];
    $_SESSION['admin_role'] = $row['role'];
    
    $validated = true;
    return true;
}

/**
 * Get current admin user data
 */
function getCurrentAdmin() {
    if (!isAdminLoggedIn()) {
        return null;
    }
    
    return $_SESSION['admin_user'];
}

/**
 * The panel's role model (Phase 3.6 — Colin-approved 3-role model).
 *
 * This map is the SINGLE source of truth for authorization.
 * hasAdminPermission() evaluates only these lists, using the same
 * underscore permission names the page gates and menu call sites pass.
 * (Before Phase 3.6 the map used a dot-notation vocabulary no call site
 * ever used, so every non-super_admin role failed every check —
 * Phase 3.4 audit, Finding 4.) The stored admin_users.permissions JSON
 * is never consulted for authorization; user create/update writes it as
 * a derived snapshot from these same lists (see settings/admins.php).
 *
 * - super_admin: everything (short-circuits in hasAdminPermission()).
 * - admin: the operational data — domains and recipients (full CRUD),
 *   reports (view, mark read/unread, manual summary sends).
 * - reporter: read-only reporting — reports, analytics, TLS/forensic
 *   viewers, CSV export (all behind 'view_reports'); the dashboard is
 *   login-only. No domains/recipients pages, no state-changing actions.
 * System-tier pages (settings, user administration, global notification
 * settings, activity log, log files) hang off 'manage_settings' /
 * 'manage_admin_users', which no role below super_admin holds.
 */
function adminRolePermissions() {
    return [
        'admin' => [
            'view_reports',
            'manage_reports',
            'manage_domains',
            'create_domains',
            'edit_domains',
            'delete_domains',
            'manage_recipients',
            'create_recipients',
            'edit_recipients',
            'delete_recipients',
        ],
        'reporter' => [
            'view_reports',
        ],
    ];
}

/**
 * Effective permission list for a role (super_admin: ['*'] = all).
 * Used for authorization and for truthful display (profile page).
 */
function getAdminRolePermissions($role) {
    if ($role === 'super_admin') {
        return ['*'];
    }
    $map = adminRolePermissions();
    return $map[$role] ?? [];
}

/**
 * Check if admin has specific permission
 */
function hasAdminPermission($permission) {
    $admin = getCurrentAdmin();
    if (!$admin) {
        return false;
    }
    
    // Super admin has all permissions
    if ($admin['role'] === 'super_admin') {
        return true;
    }
    
    return in_array($permission, getAdminRolePermissions($admin['role']), true);
}

/**
 * Require admin login (redirect to login if not logged in)
 */
function requireAdminLogin() {
    if (!isAdminLoggedIn()) {
        // Store intended URL for redirect after login
        $_SESSION['admin_redirect_after_login'] = $_SERVER['REQUEST_URI'];
        header('Location: /login.php');
        exit();
    }

    // Forced password change: an account flagged must_change_password
    // (e.g. a provisioned temporary password) may only reach the profile
    // page — which hosts the change-password form — and logout until
    // the password has been changed.
    if (!empty($_SESSION['admin_must_change_password'])) {
        $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if ($script !== 'profile.php' && $script !== 'logout.php') {
            header('Location: /profile.php');
            exit();
        }
    }
}

/**
 * Require admin permission (redirect if not authorized)
 */
function requireAdminPermission($permission) {
    requireAdminLogin();
    
    if (!hasAdminPermission($permission)) {
        header('Location: /403.php');
        exit();
    }
}

/**
 * Attempt admin login
 */
function attemptAdminLogin($username, $password) {
    global $conn;
    
    // Check for too many failed attempts
    if (isAdminLockedOut($username)) {
        return ['success' => false, 'message' => 'Account temporarily locked due to too many failed attempts.'];
    }
    
    // Get admin user (Phase 3.7b: soft-deleted accounts are rejected
    // exactly like inactive ones — defense in depth, since deletion also
    // forces is_active = 0 and tombstones the username)
    $stmt = $conn->prepare("SELECT * FROM admin_users WHERE username = ? AND is_active = 1 AND deleted_at IS NULL");
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        recordFailedAdminLogin($username);
        return ['success' => false, 'message' => 'Invalid username or password.'];
    }
    
    $admin = $result->fetch_assoc();
    
    // Verify password
    if (!password_verify($password, $admin['password_hash'])) {
        recordFailedAdminLogin($username);
        return ['success' => false, 'message' => 'Invalid username or password.'];
    }
    
    // Successful login - clear failed attempts
    clearFailedAdminLogins($username);

    // MFA gate: if this admin has MFA enabled, hold the login at a pending
    // state (no admin session yet) until the TOTP/backup-code challenge in
    // verifyAdminMfaChallenge() succeeds.
    if (!empty($admin['mfa_enabled']) && !empty($admin['mfa_secret'])) {
        $_SESSION['mfa_pending_admin_id'] = $admin['id'];
        $_SESSION['mfa_pending_username'] = $admin['username'];
        $_SESSION['mfa_pending_since'] = time();
        $_SESSION['mfa_pending_attempts'] = 0;
        return ['success' => false, 'mfa_required' => true, 'message' => 'Multi-factor authentication required.'];
    }

    return completeAdminLogin($admin);
}

/**
 * Create the full admin session for an authenticated admin.
 * Called directly after password verification when MFA is not enabled,
 * or after a successful MFA challenge.
 */
function completeAdminLogin($admin) {
    global $conn;

    // Create admin session
    $_SESSION['admin_id'] = $admin['id'];
    // Phase 3.6: several UI guards read the role from this flat key
    // (Phase 3.4 audit, Finding 7 — it was assigned nowhere). Set it at
    // login; revalidateAdminSession() keeps it current from the DB.
    $_SESSION['admin_role'] = $admin['role'];
    $_SESSION['admin_user'] = [
        'id' => $admin['id'],
        'username' => $admin['username'],
        'email' => $admin['email'],
        'role' => $admin['role'],
        'first_name' => $admin['first_name'],
        'last_name' => $admin['last_name'],
        'last_login' => $admin['last_login']
    ];
    $_SESSION['admin_last_activity'] = time();
    $_SESSION['admin_login_time'] = time();
    // Forced password change flag (enforced in requireAdminLogin()):
    // snapshot it into the session. The key is absent on databases
    // that predate the must_change_password column, where the
    // feature is simply off.
    $_SESSION['admin_must_change_password'] = !empty($admin['must_change_password']);
    // Session-version snapshot (password reset/change invalidation):
    // revalidateAdminSession() compares it against the database on
    // every request. Absent on pre-migration databases, where the
    // feature is simply off.
    $_SESSION['admin_session_version'] = isset($admin['session_version'])
        ? (int)$admin['session_version'] : 0;
    
    // Update last login in database
    $stmt = $conn->prepare("UPDATE admin_users SET last_login = NOW(), last_login_ip = ? WHERE id = ?");
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $stmt->bind_param("si", $ip, $admin['id']);
    $stmt->execute();
    
    // Log admin login
    logAdminActivity($admin['id'], 'login', 'admin', $admin['id'], 'Admin logged in');
    
    return ['success' => true, 'admin' => $admin];
}

/**
 * Verify a pending MFA challenge (TOTP code or single-use backup code).
 * On success, completes the login via completeAdminLogin().
 * Returns ['success' => bool, 'message' => string].
 */
function verifyAdminMfaChallenge($code, $backup_code = '') {
    global $conn;

    if (!isset($_SESSION['mfa_pending_admin_id'])) {
        return ['success' => false, 'message' => 'Session expired. Please log in again.'];
    }

    // Pending challenges expire after 10 minutes
    if ((time() - ($_SESSION['mfa_pending_since'] ?? 0)) > 600) {
        cancelAdminMfaChallenge();
        return ['success' => false, 'message' => 'Session expired. Please log in again.'];
    }

    $admin_id = $_SESSION['mfa_pending_admin_id'];
    $mfa_details = getAdminMfaDetails($conn, $admin_id);

    if (!$mfa_details || !$mfa_details['mfa_enabled']) {
        cancelAdminMfaChallenge();
        return ['success' => false, 'message' => 'Session expired. Please log in again.'];
    }

    $verified = false;
    $used_backup_code = false;
    if (!empty($code) && verifyMfaCode($mfa_details['mfa_secret'], $code)) {
        $verified = true;
    } elseif (!empty($backup_code) && verifyBackupCode($conn, $admin_id, $backup_code)) {
        $verified = true;
        $used_backup_code = true;
    }

    if (!$verified) {
        $_SESSION['mfa_pending_attempts'] = ($_SESSION['mfa_pending_attempts'] ?? 0) + 1;
        logAdminActivity($admin_id, 'mfa_failed', 'admin', $admin_id, 'Failed MFA challenge at login');
        if ($_SESSION['mfa_pending_attempts'] >= 5) {
            cancelAdminMfaChallenge();
            return ['success' => false, 'message' => 'Too many failed attempts. Please log in again.'];
        }
        return ['success' => false, 'message' => 'Invalid verification code. Please try again.'];
    }

    // Load the full admin row and complete the login
    // (Phase 3.7b: a soft-deleted account cannot complete an MFA login)
    $stmt = $conn->prepare("SELECT * FROM admin_users WHERE id = ? AND is_active = 1 AND deleted_at IS NULL");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();

    cancelAdminMfaChallenge();

    if (!$admin) {
        return ['success' => false, 'message' => 'Session expired. Please log in again.'];
    }

    $result = completeAdminLogin($admin);

    if ($used_backup_code) {
        logAdminActivity($admin_id, 'mfa_backup_code_used', 'admin', $admin_id, 'Logged in with an MFA backup code');
    }

    return $result;
}

/**
 * Abandon a pending MFA challenge (returns to the plain login form).
 */
function cancelAdminMfaChallenge() {
    unset($_SESSION['mfa_pending_admin_id']);
    unset($_SESSION['mfa_pending_username']);
    unset($_SESSION['mfa_pending_since']);
    unset($_SESSION['mfa_pending_attempts']);
}

/**
 * Admin logout
 */
function adminLogout() {
    if (isset($_SESSION['admin_id'])) {
        logAdminActivity($_SESSION['admin_id'], 'logout', 'admin', $_SESSION['admin_id'], 'Admin logged out');
    }
    
    // Clear admin session variables
    unset($_SESSION['admin_id']);
    unset($_SESSION['admin_user']);
    unset($_SESSION['admin_role']);
    unset($_SESSION['admin_last_activity']);
    unset($_SESSION['admin_login_time']);
    unset($_SESSION['admin_session_version']);
    unset($_SESSION['admin_must_change_password']);
    cancelAdminMfaChallenge();
}

/**
 * Check if admin is locked out due to failed login attempts
 */
function isAdminLockedOut($username) {
    $attempts = $_SESSION['admin_failed_attempts'][$username] ?? [];
    $validAttempts = array_filter($attempts, function($time) {
        return (time() - $time) < ADMIN_LOCKOUT_DURATION;
    });
    
    return count($validAttempts) >= ADMIN_MAX_LOGIN_ATTEMPTS;
}

/**
 * Record failed admin login attempt
 */
function recordFailedAdminLogin($username) {
    if (!isset($_SESSION['admin_failed_attempts'])) {
        $_SESSION['admin_failed_attempts'] = [];
    }
    
    if (!isset($_SESSION['admin_failed_attempts'][$username])) {
        $_SESSION['admin_failed_attempts'][$username] = [];
    }
    
    $_SESSION['admin_failed_attempts'][$username][] = time();
    
    // Keep only recent attempts
    $_SESSION['admin_failed_attempts'][$username] = array_filter(
        $_SESSION['admin_failed_attempts'][$username],
        function($time) {
            return (time() - $time) < ADMIN_LOCKOUT_DURATION;
        }
    );
    
    // Send security notification for admin failed login
    if (function_exists('notifySecurityEvent')) {
        try {
            $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
            notifySecurityEvent(
                'admin_failed_login', 
                'Failed admin login attempt', 
                $ip_address, 
                ['username' => $username, 'user_agent' => $user_agent]
            );
        } catch (Exception $e) {
            error_log("Failed to send admin security notification: " . $e->getMessage());
        }
    }
}

/**
 * Clear failed login attempts for username
 */
function clearFailedAdminLogins($username) {
    if (isset($_SESSION['admin_failed_attempts'][$username])) {
        unset($_SESSION['admin_failed_attempts'][$username]);
    }
}

/**
 * Log admin activity
 */
function logAdminActivity($admin_id, $action, $target_type, $target_id = null, $details = null, $target_identifier = null) {
    global $conn;
    
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    // Ensure details is always valid JSON
    if ($details === null) {
        $details = '{}'; // Empty JSON object
    } elseif (is_array($details)) {
        $details = json_encode($details);
    } elseif (is_string($details)) {
        // Wrap string in JSON object with message key
        $details = json_encode(['message' => $details]);
    } else {
        // Convert any other type to JSON
        $details = json_encode($details);
    }
    
    $stmt = $conn->prepare("INSERT INTO admin_activity_log (admin_id, action, target_type, target_id, target_identifier, details, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("isssssss", $admin_id, $action, $target_type, $target_id, $target_identifier, $details, $ip, $user_agent);
    $stmt->execute();
}

/**
 * Generate CSRF token
 */
function generateCSRFToken() {
    if (!isset($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf_token'];
}

/**
 * Verify CSRF token
 */
function verifyCSRFToken($token) {
    return isset($_SESSION['admin_csrf_token']) && hash_equals($_SESSION['admin_csrf_token'], $token);
}

/**
 * Validate CSRF token (alias for verifyCSRFToken)
 */
function validateCSRFToken($token) {
    return verifyCSRFToken($token);
}

/**
 * Require valid CSRF token (for POST requests)
 */
function requireCSRFToken() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!verifyCSRFToken($token)) {
            http_response_code(403);
            die('CSRF token validation failed');
        }
    }
}

/**
 * Require admin authentication
 */
function requireAdminAuth() {
    if (!isAdminLoggedIn()) {
        if (isAjaxRequest()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Authentication required']);
            exit;
        } else {
            header('Location: /login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
            exit;
        }
    }
}

/**
 * Get current admin ID
 */
function getCurrentAdminId() {
    $admin = getCurrentAdmin();
    return $admin ? $admin['id'] : null;
}

/**
 * Check if request is AJAX
 */
function isAjaxRequest() {
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && 
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}
