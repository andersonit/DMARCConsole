<?php
require_once 'inc/bootstrap.php';

// Phase 3.6: explicit login gate (previously this page relied on the
// session being populated and bounced anonymous requests through a
// null-account path). Every action below is scoped to the caller's own
// account, so any authenticated role may use this page.
requireAdminLogin();

$page_title = 'Admin Profile';
$page_actions = [];

$message = '';
$message_type = '';
$message_persistent = false;

// Forced password change: explain why the admin landed on this page.
if (!empty($_SESSION['admin_must_change_password']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $message = 'You must change your temporary password before you can use the rest of the panel. Use the Change Password form below.';
    $message_type = 'danger';
    $message_persistent = true;
}

// Backup codes generated during this request (shown exactly once)
$show_backup_codes = null;

// Verify the current admin's password (used by the MFA disable and
// regenerate-backup-codes actions, mirroring Smarthost's account page,
// which requires the current password for both)
function profileVerifyCurrentPassword($conn, $admin_id, $password) {
    $stmt = $conn->prepare("SELECT password_hash FROM admin_users WHERE id = ?");
    $stmt->bind_param('i', $admin_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row && password_verify($password, $row['password_hash']);
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['action'])) {
            switch ($_POST['action']) {
                case 'update_profile':
                    $first_name = trim($_POST['first_name'] ?? '');
                    $last_name = trim($_POST['last_name'] ?? '');
                    $email = trim($_POST['email'] ?? '');
                    
                    if (empty($first_name) || empty($last_name) || empty($email)) {
                        throw new Exception('All fields are required.');
                    }
                    
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        throw new Exception('Please enter a valid email address.');
                    }
                    
                    // Check if email is already taken by another admin
                    $check_stmt = $conn->prepare("SELECT id FROM admin_users WHERE email = ? AND id != ?");
                    $check_stmt->bind_param('si', $email, $_SESSION['admin_id']);
                    $check_stmt->execute();
                    if ($check_stmt->get_result()->num_rows > 0) {
                        throw new Exception('This email address is already in use by another admin.');
                    }
                    
                    // Update profile
                    $update_stmt = $conn->prepare("
                        UPDATE admin_users 
                        SET first_name = ?, last_name = ?, email = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $update_stmt->bind_param('sssi', $first_name, $last_name, $email, $_SESSION['admin_id']);
                    
                    if ($update_stmt->execute()) {
                        // Log the activity
                        logAdminActivity($_SESSION['admin_id'], 'profile_updated', 'admin', $_SESSION['admin_id'], 'Updated profile information');
                        
                        $message = 'Profile updated successfully.';
                        $message_type = 'success';
                        
                        // Update session data
                        $_SESSION['admin_first_name'] = $first_name;
                        $_SESSION['admin_last_name'] = $last_name;
                        $_SESSION['admin_email'] = $email;
                    } else {
                        throw new Exception('Failed to update profile.');
                    }
                    break;
                    
                case 'change_password':
                    $current_password = $_POST['current_password'] ?? '';
                    $new_password = $_POST['new_password'] ?? '';
                    $confirm_password = $_POST['confirm_password'] ?? '';
                    
                    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
                        throw new Exception('All password fields are required.');
                    }
                    
                    if ($new_password !== $confirm_password) {
                        throw new Exception('New passwords do not match.');
                    }
                    
                    // Complexity policy mirrors the client area:
                    // 12+ chars with upper, lower, digit and symbol.
                    $password_rules = [
                        'at least 12 characters' => strlen($new_password) >= 12,
                        'an uppercase letter' => (bool)preg_match('/[A-Z]/', $new_password),
                        'a lowercase letter' => (bool)preg_match('/[a-z]/', $new_password),
                        'a digit' => (bool)preg_match('/[0-9]/', $new_password),
                        'a symbol' => (bool)preg_match('/[^A-Za-z0-9]/', $new_password),
                    ];
                    $password_missing = array_keys(array_filter($password_rules, function ($ok) { return !$ok; }));
                    if ($password_missing) {
                        throw new Exception('New password must contain ' . implode(', ', $password_missing) . '.');
                    }
                    
                    // Verify current password
                    $password_stmt = $conn->prepare("SELECT password_hash FROM admin_users WHERE id = ?");
                    $password_stmt->bind_param('i', $_SESSION['admin_id']);
                    $password_stmt->execute();
                    $result = $password_stmt->get_result();
                    
                    if ($result->num_rows === 0) {
                        throw new Exception('Admin user not found.');
                    }
                    
                    $admin_data = $result->fetch_assoc();
                    
                    if (!password_verify($current_password, $admin_data['password_hash'])) {
                        throw new Exception('Current password is incorrect.');
                    }
                    
                    // Update password
                    $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);
                    $update_password_stmt = $conn->prepare("
                        UPDATE admin_users 
                        SET password_hash = ?, must_change_password = 0, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $update_password_stmt->bind_param('si', $new_password_hash, $_SESSION['admin_id']);
                    
                    if ($update_password_stmt->execute()) {
                        // Sign out every other session for this account
                        // (session_version bump); this session adopts
                        // the new version and stays signed in.
                        require_once __DIR__ . '/inc/password_reset.php';
                        if (isset($pdo)) {
                            $newVersion = passwordResetBumpSessionVersion($pdo, $_SESSION['admin_id']);
                            if ($newVersion !== null) {
                                $_SESSION['admin_session_version'] = $newVersion;
                            }
                        }
                        // Log the activity
                        logAdminActivity($_SESSION['admin_id'], 'password_changed', 'admin', $_SESSION['admin_id'], 'Changed password');
                        
                        $message = 'Password changed successfully.';
                        unset($_SESSION['admin_must_change_password']);
                        $message_type = 'success';
                    } else {
                        throw new Exception('Failed to change password.');
                    }
                    break;
                    
                case 'setup_mfa':
                    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                        throw new Exception('Invalid security token. Please try again.');
                    }
                    if (adminHasMfa($conn, $_SESSION['admin_id'])) {
                        throw new Exception('MFA is already enabled for your account.');
                    }
                    if (!isset($_POST['enable_mfa'])) {
                        $message = 'MFA remains disabled.';
                        $message_type = 'info';
                        break;
                    }
                    // Generate a secret and hold it in the session until the
                    // user proves they can generate codes from it (verify step)
                    $_SESSION['mfa_setup_secret'] = generateMfaSecret();
                    $message = 'Scan the QR code with your authenticator app and enter a code to verify setup.';
                    $message_type = 'info';
                    break;

                case 'verify_mfa_setup':
                    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                        throw new Exception('Invalid security token. Please try again.');
                    }
                    if (!isset($_SESSION['mfa_setup_secret'])) {
                        throw new Exception('MFA setup session expired. Please start again.');
                    }
                    if (!verifyMfaCode($_SESSION['mfa_setup_secret'], $_POST['mfa_code'] ?? '')) {
                        throw new Exception('Invalid verification code. Please try again.');
                    }
                    if (enableMfa($conn, $_SESSION['admin_id'], $_SESSION['mfa_setup_secret'])) {
                        $mfa_details = getAdminMfaDetails($conn, $_SESSION['admin_id']);
                        $show_backup_codes = ($mfa_details && $mfa_details['mfa_backup_codes'])
                            ? json_decode($mfa_details['mfa_backup_codes'], true) : [];
                        unset($_SESSION['mfa_setup_secret']);
                        logAdminActivity($_SESSION['admin_id'], 'mfa_enabled', 'admin', $_SESSION['admin_id'], 'MFA enabled');
                        $message = 'MFA has been successfully enabled for your account. Your backup codes are shown below - please save them in a secure location as they will only be displayed once.';
                        $message_type = 'success';
                    } else {
                        throw new Exception('Failed to enable MFA. Please try again.');
                    }
                    break;

                case 'cancel_mfa_setup':
                    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                        throw new Exception('Invalid security token. Please try again.');
                    }
                    unset($_SESSION['mfa_setup_secret']);
                    $message = 'MFA setup cancelled.';
                    $message_type = 'info';
                    break;

                case 'disable_mfa':
                    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                        throw new Exception('Invalid security token. Please try again.');
                    }
                    // Verify current password before disabling MFA
                    if (!profileVerifyCurrentPassword($conn, $_SESSION['admin_id'], $_POST['current_password'] ?? '')) {
                        throw new Exception('Incorrect password. MFA was not disabled.');
                    }
                    if (disableMfa($conn, $_SESSION['admin_id'])) {
                        unset($_SESSION['mfa_setup_secret']);
                        logAdminActivity($_SESSION['admin_id'], 'mfa_disabled', 'admin', $_SESSION['admin_id'], 'MFA disabled');
                        $message = 'MFA has been disabled for your account.';
                        $message_type = 'success';
                    } else {
                        throw new Exception('Failed to disable MFA. Please try again.');
                    }
                    break;

                case 'regenerate_backup_codes':
                    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                        throw new Exception('Invalid security token. Please try again.');
                    }
                    if (!adminHasMfa($conn, $_SESSION['admin_id'])) {
                        throw new Exception('MFA is not enabled for your account.');
                    }
                    // Verify current password before regenerating backup codes
                    if (!profileVerifyCurrentPassword($conn, $_SESSION['admin_id'], $_POST['current_password'] ?? '')) {
                        throw new Exception('Incorrect password. Backup codes were not regenerated.');
                    }
                    $new_backup_codes = regenerateBackupCodes($conn, $_SESSION['admin_id']);
                    if ($new_backup_codes !== false) {
                        $show_backup_codes = $new_backup_codes;
                        logAdminActivity($_SESSION['admin_id'], 'mfa_backup_codes_regenerated', 'admin', $_SESSION['admin_id'], 'MFA backup codes regenerated');
                        $message = 'New backup codes generated successfully. Please save them in a secure location as they will only be shown once.';
                        $message_type = 'success';
                    } else {
                        throw new Exception('Failed to generate new backup codes. Please try again.');
                    }
                    break;

                case 'update_notification_preferences':
                    $preferences = [
                        'system_error' => isset($_POST['notify_system_error']),
                        'backup_status' => isset($_POST['notify_backup_status']),
                        'database_issue' => isset($_POST['notify_database_issue']),
                        'failed_login' => isset($_POST['notify_failed_login']),
                        'password_reset' => isset($_POST['notify_password_reset']),
                        'admin_created' => isset($_POST['notify_admin_created']),
                        'report_generated' => isset($_POST['notify_report_generated']),
                    ];
                    
                    $preferences_json = json_encode($preferences);
                    
                    $prefs_stmt = $conn->prepare("
                        UPDATE admin_users 
                        SET notification_preferences = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $prefs_stmt->bind_param('si', $preferences_json, $_SESSION['admin_id']);
                    
                    if ($prefs_stmt->execute()) {
                        // Log the activity
                        logAdminActivity($_SESSION['admin_id'], 'notification_preferences_updated', 'admin', $_SESSION['admin_id'], 'Updated notification preferences');
                        
                        $message = 'Notification preferences updated successfully.';
                        $message_type = 'success';
                    } else {
                        throw new Exception('Failed to update notification preferences.');
                    }
                    break;
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
        if (!empty($_SESSION['admin_must_change_password'])) {
            $message_persistent = true;
        }
    }
}

// Get current admin data
$admin_stmt = $conn->prepare("
    SELECT id, username, email, first_name, last_name, role,
           notification_preferences, last_login, created_at, mfa_enabled, mfa_backup_codes
    FROM admin_users 
    WHERE id = ?
");
$admin_stmt->bind_param('i', $_SESSION['admin_id']);
$admin_stmt->execute();
$admin_data = $admin_stmt->get_result()->fetch_assoc();

if (!$admin_data) {
    header('Location: /admin/logout.php');
    exit;
}

// Permissions are derived live from the role map in admin_auth.php
// (Phase 3.6). Authorization never reads the stored permissions JSON —
// it is a derived snapshot written on user create/update — and this
// list shows exactly what hasAdminPermission() grants this account.
// (The previous code decoded the stored JSON here; the value was never
// rendered and the JSON itself had drifted across product eras.)
$permissions = getAdminRolePermissions($admin_data['role']);
// MFA state comes from the admin_users columns (the old permissions-JSON
// 'mfa_enabled' flag was a cosmetic preference with nothing behind it)
$mfa_enabled = !empty($admin_data['mfa_enabled']);
$mfa_backup_code_count = $mfa_enabled ? countBackupCodes($conn, $_SESSION['admin_id']) : 0;
$mfa_setup_in_progress = isset($_SESSION['mfa_setup_secret']);
$mfa_setup_secret = $_SESSION['mfa_setup_secret'] ?? null;
$mfa_otpauth_url = $mfa_setup_in_progress ? getMfaOtpAuthUrl($admin_data['email'], $mfa_setup_secret) : null;

// Parse notification preferences JSON
$notification_prefs = $admin_data['notification_preferences'] ? json_decode($admin_data['notification_preferences'], true) : [];

// Get recent login activity (from the admin activity log)
$activity_stmt = $conn->prepare("
    SELECT ip_address, user_agent, created_at
    FROM admin_activity_log
    WHERE admin_id = ? AND action = 'login'
    ORDER BY created_at DESC
    LIMIT 10
");
$activity_stmt->bind_param('i', $_SESSION['admin_id']);
$activity_stmt->execute();
$login_activity = $activity_stmt->get_result();

include 'inc/header.php';
?>

<!-- Alert Container -->
<div id="alert-container"></div>

<?php if ($message): ?>
<div class="alert alert-<?php echo htmlspecialchars($message_type ?: 'info'); ?><?php echo $message_persistent ? ' alert-persistent' : ' alert-dismissible fade show alert-auto-dismiss'; ?>" role="alert">
    <?php echo htmlspecialchars($message); ?>
    <?php if (!$message_persistent): ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-8">
            <!-- Profile Information -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-person me-2"></i>Profile Information
                    </h5>
                </div>
                <div class="card-body">
                    <form method="POST" id="profileForm">
                        <input type="hidden" name="action" value="update_profile">
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="first_name" class="form-label">First Name</label>
                                    <input type="text" class="form-control" id="first_name" name="first_name" 
                                           value="<?php echo htmlspecialchars($admin_data['first_name'] ?? ''); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="last_name" class="form-label">Last Name</label>
                                    <input type="text" class="form-control" id="last_name" name="last_name" 
                                           value="<?php echo htmlspecialchars($admin_data['last_name'] ?? ''); ?>" required>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="email" class="form-label">Email Address</label>
                            <input type="email" class="form-control" id="email" name="email" 
                                   value="<?php echo htmlspecialchars($admin_data['email']); ?>" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <input type="text" class="form-control" id="username" 
                                   value="<?php echo htmlspecialchars($admin_data['username']); ?>" disabled>
                            <div class="form-text">Username cannot be changed.</div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="role" class="form-label">Role</label>
                            <input type="text" class="form-control" id="role" 
                                   value="<?php echo ucfirst(str_replace('_', ' ', $admin_data['role'])); ?>" disabled>
                            <div class="form-text">Role is assigned by system administrators.</div>
                        </div>
                        
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-2"></i>Update Profile
                        </button>
                    </form>
                </div>
            </div>
            
            <!-- Change Password -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-shield-lock me-2"></i>Change Password
                    </h5>
                </div>
                <div class="card-body">
                    <form method="POST" id="passwordForm">
                        <input type="hidden" name="action" value="change_password">
                        
                        <div class="mb-3">
                            <label for="current_password" class="form-label">Current Password</label>
                            <input type="password" class="form-control" id="current_password" name="current_password" required>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="new_password" class="form-label">New Password</label>
                                    <input type="password" class="form-control" id="new_password" name="new_password" required autocomplete="new-password">
                                    <ul class="list-unstyled small mt-2 mb-0" id="passwordChecklist">
                                        <li data-rule="length"><i class="bi bi-circle me-1"></i>At least 12 characters</li>
                                        <li data-rule="upper"><i class="bi bi-circle me-1"></i>An uppercase letter</li>
                                        <li data-rule="lower"><i class="bi bi-circle me-1"></i>A lowercase letter</li>
                                        <li data-rule="digit"><i class="bi bi-circle me-1"></i>A digit</li>
                                        <li data-rule="symbol"><i class="bi bi-circle me-1"></i>A symbol</li>
                                    </ul>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="confirm_password" class="form-label">Confirm New Password</label>
                                    <input type="password" class="form-control" id="confirm_password" name="confirm_password" required>
                                </div>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-warning">
                            <i class="bi bi-key me-2"></i>Change Password
                        </button>
                    </form>
                </div>
            </div>
            
            <!-- Security Settings -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-shield-check me-2"></i>Security Settings
                    </h5>
                </div>
                <div class="card-body">
                                        <?php if ($show_backup_codes !== null): ?>
                    <div class="alert alert-success">
                        <h6 class="alert-heading"><i class="bi bi-life-preserver me-2"></i>Your MFA Backup Codes</h6>
                        <p class="mb-2">Save these codes somewhere safe. Each code can be used once to sign in if you lose access to your authenticator app. They will not be shown again.</p>
                        <div class="row row-cols-2 row-cols-md-5 g-2 text-center">
                            <?php foreach ($show_backup_codes as $backup_code): ?>
                            <div class="col"><code class="fs-6"><?php echo htmlspecialchars($backup_code); ?></code></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($mfa_setup_in_progress): ?>
                    <!-- MFA enrollment in progress: QR + manual key + verify -->
                    <p>Scan this QR code with your authenticator app (Google Authenticator, Authy, 1Password, etc.):</p>
                    <div class="text-center my-3">
                        <div id="mfa-qrcode" class="d-inline-block p-2 bg-white border rounded"></div>
                    </div>
                    <p class="mb-1">Or enter this key manually:</p>
                    <p><code class="fs-5"><?php echo htmlspecialchars($mfa_setup_secret); ?></code></p>
                    <form method="POST" class="mt-3">
                        <?php echo csrfTokenField(); ?>
                        <input type="hidden" name="action" value="verify_mfa_setup">
                        <div class="mb-3">
                            <label for="mfa_code" class="form-label">Verification Code</label>
                            <input type="text" class="form-control" id="mfa_code" name="mfa_code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="000000" required>
                            <div class="form-text">Enter the 6-digit code shown in your authenticator app to activate MFA.</div>
                        </div>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-shield-check me-2"></i>Verify &amp; Activate MFA
                        </button>
                    </form>
                    <form method="POST" class="mt-2">
                        <?php echo csrfTokenField(); ?>
                        <input type="hidden" name="action" value="cancel_mfa_setup">
                        <button type="submit" class="btn btn-outline-secondary">
                            <i class="bi bi-x-circle me-2"></i>Cancel Setup
                        </button>
                    </form>

                    <?php elseif ($mfa_enabled): ?>
                    <!-- MFA enabled: status, regenerate codes, disable -->
                    <div class="mb-3">
                        <span class="text-success"><i class="bi bi-shield-fill-check me-1"></i>MFA is currently enabled for your account.</span>
                        <div class="form-text">You have <?php echo (int)$mfa_backup_code_count; ?> unused backup code<?php echo $mfa_backup_code_count == 1 ? '' : 's'; ?> remaining.</div>
                    </div>
                    <hr>
                    <h6 class="fw-bold">Regenerate Backup Codes</h6>
                    <p class="form-text">Generate a new set of backup codes. Your existing backup codes will stop working immediately.</p>
                    <form method="POST" class="mb-4">
                        <?php echo csrfTokenField(); ?>
                        <input type="hidden" name="action" value="regenerate_backup_codes">
                        <div class="mb-3">
                            <label for="regen_password" class="form-label">Current Password</label>
                            <input type="password" class="form-control" id="regen_password" name="current_password" required>
                        </div>
                        <button type="submit" class="btn btn-warning">
                            <i class="bi bi-arrow-repeat me-2"></i>Regenerate Backup Codes
                        </button>
                    </form>
                    <hr>
                    <h6 class="fw-bold">Disable MFA</h6>
                    <p class="form-text">Turning MFA off removes the extra sign-in step and deletes your backup codes.</p>
                    <form method="POST">
                        <?php echo csrfTokenField(); ?>
                        <input type="hidden" name="action" value="disable_mfa">
                        <div class="mb-3">
                            <label for="disable_password" class="form-label">Current Password</label>
                            <input type="password" class="form-control" id="disable_password" name="current_password" required>
                        </div>
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-shield-slash me-2"></i>Disable MFA
                        </button>
                    </form>

                    <?php else: ?>
                    <!-- MFA disabled: the toggle starts enrollment -->
                    <form method="POST" id="securityForm">
                        <?php echo csrfTokenField(); ?>
                        <input type="hidden" name="action" value="setup_mfa">

                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="enable_mfa" name="enable_mfa">
                                <label class="form-check-label" for="enable_mfa">
                                    Enable Multi-Factor Authentication (MFA)
                                </label>
                                <div class="form-text">
                                    <span class="text-warning">MFA is currently disabled. Enable it for enhanced security.</span>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-info">
                            <i class="bi bi-shield-plus me-2"></i>Update Security Settings
                        </button>
                    </form>
                    <?php endif; ?>

                </div>
            </div>
            
            <?php if ($mfa_setup_in_progress): ?>
            <script src="/assets/js/qrcode.js"></script>
            <script>
                (function() {
                    var qr = qrcode(0, 'M');
                    qr.addData(<?php echo json_encode($mfa_otpauth_url); ?>);
                    qr.make();
                    document.getElementById('mfa-qrcode').innerHTML = qr.createImgTag(5, 8);
                })();
            </script>
            <?php endif; ?>

            <!-- Notification Preferences -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-bell me-2"></i>Notification Preferences
                    </h5>
                </div>
                <div class="card-body">
                    <form method="POST" id="notificationForm">
                        <input type="hidden" name="action" value="update_notification_preferences">
                        
                        <div class="mb-3">
                            <h6 class="fw-bold mb-2">System Events</h6>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="notify_system_error" name="notify_system_error" 
                                       <?php echo (!empty($notification_prefs['system_error']) && $notification_prefs['system_error']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_system_error">
                                    System Errors
                                </label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="notify_backup_status" name="notify_backup_status" 
                                       <?php echo (!empty($notification_prefs['backup_status']) && $notification_prefs['backup_status']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_backup_status">
                                    Backup Status
                                </label>
                            </div>
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="notify_database_issue" name="notify_database_issue" 
                                       <?php echo (!empty($notification_prefs['database_issue']) && $notification_prefs['database_issue']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_database_issue">
                                    Database Issues
                                </label>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <h6 class="fw-bold mb-2">Security Events</h6>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="notify_failed_login" name="notify_failed_login" 
                                       <?php echo (!empty($notification_prefs['failed_login']) && $notification_prefs['failed_login']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_failed_login">
                                    Failed Login Attempts
                                </label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="notify_password_reset" name="notify_password_reset" 
                                       <?php echo (!empty($notification_prefs['password_reset']) && $notification_prefs['password_reset']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_password_reset">
                                    Password Reset Requests
                                </label>
                            </div>
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="notify_admin_created" name="notify_admin_created" 
                                       <?php echo (!empty($notification_prefs['admin_created']) && $notification_prefs['admin_created']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_admin_created">
                                    New Admin Accounts
                                </label>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <h6 class="fw-bold mb-2">Business Events</h6>
                            
                            
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="notify_report_generated" name="notify_report_generated" 
                                       <?php echo (!empty($notification_prefs['report_generated']) && $notification_prefs['report_generated']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="notify_report_generated">
                                    Report Generation Complete
                                </label>
                            </div>
                        </div>
                        
                        <!-- Persistent Global Settings Banner -->
                        <div class="alert alert-primary border-0 shadow-sm mb-3">
                            <div class="d-flex align-items-center">
                                <div class="me-3">
                                    <i class="bi bi-gear-fill fs-4 text-primary"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <h6 class="alert-heading mb-1">Global Notification Settings</h6>
                                    <p class="mb-0 small">These preferences control which notifications <strong>you</strong> receive. System administrators can manage global notification settings and email configuration.</p>
                                </div>
                                <div class="ms-3">
                                    <a href="/settings/#notifications" class="btn btn-primary btn-sm">
                                        <i class="bi bi-gear me-1"></i>Global Settings
                                    </a>
                                </div>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-bell-check me-2"></i>Save Notification Preferences
                        </button>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <!-- Account Summary -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-info-circle me-2"></i>Account Summary
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <strong>Account Created:</strong><br>
                        <span class="text-muted"><?php echo date('F j, Y', strtotime($admin_data['created_at'])); ?></span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>Last Login:</strong><br>
                        <span class="text-muted">
                            <?php 
                            if ($admin_data['last_login']) {
                                echo date('F j, Y g:i A', strtotime($admin_data['last_login']));
                            } else {
                                echo 'Never';
                            }
                            ?>
                        </span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>Access Level:</strong><br>
                        <span class="badge bg-primary"><?php echo ucfirst(str_replace('_', ' ', $admin_data['role'])); ?></span>
                    </div>
                    
                    <div class="mb-3">
                        <strong>Permissions:</strong><br>
                        <?php if ($admin_data['role'] === 'super_admin'): ?>
                            <span class="text-muted">All permissions</span>
                        <?php elseif (!empty($permissions)): ?>
                            <?php foreach ($permissions as $permission): ?>
                                <span class="badge bg-secondary"><?php echo htmlspecialchars($permission); ?></span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="text-muted">None</span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="mb-0">
                        <strong>Security Status:</strong><br>
                        <?php if ($mfa_enabled): ?>
                            <span class="badge bg-success">MFA Enabled</span>
                        <?php else: ?>
                            <span class="badge bg-warning">MFA Disabled</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- Recent Login Activity -->
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-clock-history me-2"></i>Recent Login Activity
                    </h5>
                </div>
                <div class="card-body">
                    <?php if ($login_activity->num_rows > 0): ?>
                        <div class="list-group list-group-flush">
                            <?php while ($session = $login_activity->fetch_assoc()): ?>
                                <div class="list-group-item px-0 border-0">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <strong><?php echo htmlspecialchars($session['ip_address']); ?></strong><br>
                                            <small class="text-muted">
                                                <?php 
                                                $user_agent = $session['user_agent'];
                                                if (strlen($user_agent) > 50) {
                                                    echo htmlspecialchars(substr($user_agent, 0, 50)) . '...';
                                                } else {
                                                    echo htmlspecialchars($user_agent);
                                                }
                                                ?>
                                            </small>
                                        </div>
                                        <small class="text-muted">
                                            <?php echo date('M j, g:i A', strtotime($session['created_at'])); ?>
                                        </small>
                                    </div>
                                </div>
                            <?php endwhile; ?>
                        </div>
                    <?php else: ?>
                        <p class="text-muted mb-0">No recent login activity found.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Password confirmation validation
    const newPassword = document.getElementById('new_password');
    const confirmPassword = document.getElementById('confirm_password');
    
    function validatePasswords() {
        if (newPassword.value !== confirmPassword.value) {
            confirmPassword.setCustomValidity('Passwords do not match');
        } else {
            confirmPassword.setCustomValidity('');
        }
    }
    
    newPassword.addEventListener('input', validatePasswords);
    confirmPassword.addEventListener('input', validatePasswords);

    // Live password-complexity checklist (mirrors the server policy).
    const checklist = document.getElementById('passwordChecklist');
    function updateChecklist() {
        if (!checklist) return;
        const v = newPassword.value;
        const rules = {
            length: v.length >= 12,
            upper: /[A-Z]/.test(v),
            lower: /[a-z]/.test(v),
            digit: /[0-9]/.test(v),
            symbol: /[^A-Za-z0-9]/.test(v)
        };
        checklist.querySelectorAll('[data-rule]').forEach(function (li) {
            const ok = !!rules[li.getAttribute('data-rule')];
            li.classList.toggle('text-success', ok);
            li.classList.toggle('text-muted', !ok);
            const icon = li.querySelector('i');
            if (icon) icon.className = 'bi me-1 ' + (ok ? 'bi-check-circle-fill' : 'bi-circle');
        });
    }
    newPassword.addEventListener('input', updateChecklist);
    updateChecklist();
    
    // Clear forms after successful submission
    <?php if ($message_type === 'success'): ?>
        if (document.getElementById('passwordForm')) {
            document.getElementById('passwordForm').reset();
        }
    <?php endif; ?>
});
</script>

<?php include 'inc/footer.php'; ?>
