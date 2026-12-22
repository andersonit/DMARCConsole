<?php
require_once '../inc/bootstrap.php';

// Phase 3.5 security gate (Phase 3.4 audit, Critical 1): this page
// previously ran with no authentication, permission, or CSRF check at
// all. User administration is restricted to super_admin. Mechanism:
// requireAdminLogin() + hasAdminPermission('manage_admin_users').
// Phase 3.6 unified the permission vocabulary: 'manage_admin_users'
// is simply absent from the admin/reporter role maps in
// admin_auth.php, so this gate is super_admin-only by construction.
requireAdminLogin();
if (!hasAdminPermission('manage_admin_users')) {
    header('Location: /403.php');
    exit();
}

$page_title = 'Admin User Management';
$page_actions = [
    [
        'label' => 'Add Admin User',
        'url' => '#',
        'icon' => 'bi-person-plus',
        'class' => 'btn-primary',
        'onclick' => 'showAddAdminModal()'
    ],
    [
        'label' => 'System Settings',
        'url' => '/settings/',
        'icon' => 'bi-gear',
        'class' => 'btn-outline-secondary'
    ]
];

$message = '';
$message_type = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        // Validate CSRF token (panel idiom, cf. domains/index.php)
        if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
            throw new Exception('Invalid security token. Please try again.');
        }

        switch ($_POST['action']) {
            case 'create_admin':
                $username = trim($_POST['username'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $first_name = trim($_POST['first_name'] ?? '');
                $last_name = trim($_POST['last_name'] ?? '');
                $role = $_POST['role'] ?? 'admin';
                $password = $_POST['password'] ?? '';
                
                // Validation
                if (empty($username) || empty($email) || empty($first_name) || empty($last_name) || empty($password)) {
                    throw new Exception('All fields are required.');
                }
                
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Please enter a valid email address.');
                }
                
                if (strlen($password) < 8) {
                    throw new Exception('Password must be at least 8 characters long.');
                }
                
                if (!in_array($role, ['super_admin', 'admin', 'reporter'])) {
                    throw new Exception('Invalid role selected.');
                }
                
                // Check for existing username/email
                $check_stmt = $conn->prepare("SELECT id FROM admin_users WHERE username = ? OR email = ?");
                $check_stmt->bind_param('ss', $username, $email);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    throw new Exception('Username or email already exists.');
                }
                
                // Create admin user. The permissions column is written as
                // a snapshot derived from the role map (Phase 3.6) —
                // authorization itself is always evaluated live from the
                // role in admin_auth.php, never from this JSON.
                $password_hash = password_hash($password, PASSWORD_DEFAULT);
                $permissions_json = json_encode(array_fill_keys(getAdminRolePermissions($role), true));
                $create_stmt = $conn->prepare("
                    INSERT INTO admin_users (username, email, first_name, last_name, role, password_hash, permissions, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $create_stmt->bind_param('sssssss', $username, $email, $first_name, $last_name, $role, $password_hash, $permissions_json);
                
                if ($create_stmt->execute()) {
                    $new_admin_id = $conn->insert_id;
                    
                    // Log the activity
                    logAdminActivity($_SESSION['admin_id'], 'admin_created', 'admin', $new_admin_id, 
                                   "Created admin user: $username ($email)");
                    
                    $message = 'Admin user created successfully.';
                    $message_type = 'success';
                } else {
                    throw new Exception('Failed to create admin user.');
                }
                break;
                
            case 'update_admin':
                $admin_id = intval($_POST['admin_id'] ?? 0);
                $email = trim($_POST['email'] ?? '');
                $first_name = trim($_POST['first_name'] ?? '');
                $last_name = trim($_POST['last_name'] ?? '');
                $role = $_POST['role'] ?? 'admin';
                $is_active = isset($_POST['is_active']) ? 1 : 0;
                
                if (!$admin_id || empty($email) || empty($first_name) || empty($last_name)) {
                    throw new Exception('All fields are required.');
                }
                
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Please enter a valid email address.');
                }
                
                if (!in_array($role, ['super_admin', 'admin', 'reporter'])) {
                    throw new Exception('Invalid role selected.');
                }
                
                // Check for existing email (excluding current user)
                $check_stmt = $conn->prepare("SELECT id FROM admin_users WHERE email = ? AND id != ?");
                $check_stmt->bind_param('si', $email, $admin_id);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    throw new Exception('Email already exists for another user.');
                }
                
                // Update admin user (permissions snapshot re-derived from
                // the role map, as on create — see create_admin above)
                $permissions_json = json_encode(array_fill_keys(getAdminRolePermissions($role), true));
                $update_stmt = $conn->prepare("
                    UPDATE admin_users 
                    SET email = ?, first_name = ?, last_name = ?, role = ?, is_active = ?, permissions = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $update_stmt->bind_param('ssssisi', $email, $first_name, $last_name, $role, $is_active, $permissions_json, $admin_id);
                
                if ($update_stmt->execute()) {
                    // Log the activity
                    logAdminActivity($_SESSION['admin_id'], 'admin_updated', 'admin', $admin_id, 
                                   "Updated admin user: $email");
                    
                    $message = 'Admin user updated successfully.';
                    $message_type = 'success';
                } else {
                    throw new Exception('Failed to update admin user.');
                }
                break;
                
            case 'reset_password':
                $admin_id = intval($_POST['admin_id'] ?? 0);
                $new_password = $_POST['new_password'] ?? '';
                
                if (!$admin_id || empty($new_password)) {
                    throw new Exception('Admin ID and new password are required.');
                }
                
                if (strlen($new_password) < 8) {
                    throw new Exception('Password must be at least 8 characters long.');
                }
                
                // Update password
                $password_hash = password_hash($new_password, PASSWORD_DEFAULT);
                $reset_stmt = $conn->prepare("
                    UPDATE admin_users 
                    SET password_hash = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $reset_stmt->bind_param('si', $password_hash, $admin_id);
                
                if ($reset_stmt->execute()) {
                    // Sign out the account's existing sessions
                    // (session_version bump) and cancel any
                    // outstanding emailed reset links.
                    require_once __DIR__ . '/../inc/password_reset.php';
                    if (isset($pdo)) {
                        passwordResetBumpSessionVersion($pdo, $admin_id);
                        try {
                            $pdo->prepare("UPDATE admin_password_resets SET used_at = NOW()
                                           WHERE admin_id = ? AND used_at IS NULL")
                                ->execute([$admin_id]);
                        } catch (Exception $e) {
                            error_log('Password reset: token invalidation failed: ' . $e->getMessage());
                        }
                    }
                    // Get admin info for logging
                    $info_stmt = $conn->prepare("SELECT username, email FROM admin_users WHERE id = ?");
                    $info_stmt->bind_param('i', $admin_id);
                    $info_stmt->execute();
                    $admin_info = $info_stmt->get_result()->fetch_assoc();
                    
                    // Log the activity
                    logAdminActivity($_SESSION['admin_id'], 'password_reset', 'admin', $admin_id, 
                                   "Reset password for admin: " . $admin_info['username']);
                    
                    $message = 'Password reset successfully.';
                    $message_type = 'success';
                } else {
                    throw new Exception('Failed to reset password.');
                }
                break;

            case 'delete_admin':
                // Phase 3.7b: soft delete. The row is never removed —
                // admin_activity_log.admin_id references admin_users(id)
                // ON DELETE CASCADE, so a hard delete would erase the
                // account's audit history along with it. Deletion sets
                // deleted_at, forces is_active = 0, and tombstones
                // username/email to '<value>#deleted-<id>' so the
                // originals are freed under the UNIQUE indexes for
                // immediate reuse while the row stays identifiable.
                $admin_id = intval($_POST['admin_id'] ?? 0);

                if (!$admin_id) {
                    throw new Exception('Admin ID is required.');
                }

                if ($admin_id === intval($_SESSION['admin_id'])) {
                    throw new Exception('You cannot delete your own account.');
                }

                // Load the target account
                $target_stmt = $conn->prepare("SELECT username, email, role, is_active, deleted_at FROM admin_users WHERE id = ?");
                $target_stmt->bind_param('i', $admin_id);
                $target_stmt->execute();
                $target = $target_stmt->get_result()->fetch_assoc();

                if (!$target) {
                    throw new Exception('Admin user not found.');
                }

                if ($target['deleted_at'] !== null) {
                    throw new Exception('Admin user is already deleted.');
                }

                // Guard: never delete the last active super_admin
                if ($target['role'] === 'super_admin' && intval($target['is_active']) === 1) {
                    $count_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM admin_users WHERE role = 'super_admin' AND is_active = 1 AND deleted_at IS NULL AND id != ?");
                    $count_stmt->bind_param('i', $admin_id);
                    $count_stmt->execute();
                    $others = intval($count_stmt->get_result()->fetch_assoc()['c']);
                    if ($others === 0) {
                        throw new Exception('Cannot delete the last active Super Admin account.');
                    }
                }

                $suffix = '#deleted-' . $admin_id;
                // substr() guards the varchar(50)/varchar(255) columns
                // against overflow when the suffix is appended. The
                // suffix is appended only if not already present: an
                // account restored under its archived (tombstoned) name
                // and later deleted again must not stack suffixes, or a
                // subsequent restore could not strip back to the
                // original identity.
                $deleted_username = str_ends_with($target['username'], $suffix)
                    ? $target['username']
                    : substr($target['username'], 0, 50 - strlen($suffix)) . $suffix;
                $deleted_email = str_ends_with($target['email'], $suffix)
                    ? $target['email']
                    : substr($target['email'], 0, 255 - strlen($suffix)) . $suffix;

                $conn->begin_transaction();
                try {
                    $del_stmt = $conn->prepare("
                        UPDATE admin_users
                        SET deleted_at = NOW(), is_active = 0, username = ?, email = ?, updated_at = NOW()
                        WHERE id = ? AND deleted_at IS NULL
                    ");
                    $del_stmt->bind_param('ssi', $deleted_username, $deleted_email, $admin_id);
                    $del_stmt->execute();
                    if ($del_stmt->affected_rows !== 1) {
                        throw new Exception('Failed to delete admin user.');
                    }
                    $conn->commit();
                } catch (Exception $e) {
                    $conn->rollback();
                    throw $e;
                }

                // Log the activity (with the original, pre-tombstone identity)
                logAdminActivity($_SESSION['admin_id'], 'admin_deleted', 'admin', $admin_id,
                               "Deleted admin user: {$target['username']} ({$target['email']})");

                $message = 'Admin user deleted. The account is hidden and can be restored from the Deleted view (Status filter).';
                $message_type = 'success';
                break;

            case 'restore_admin':
                // Phase 3.7b: reverse a soft delete. The account comes
                // back inactive (a Super Admin re-activates it via Edit).
                // The tombstone suffix is stripped only when BOTH the
                // original username and email are still free; otherwise
                // the account keeps its archived identity (its email can
                // still be changed via Edit; usernames are immutable in
                // this panel).
                $admin_id = intval($_POST['admin_id'] ?? 0);

                if (!$admin_id) {
                    throw new Exception('Admin ID is required.');
                }

                $target_stmt = $conn->prepare("SELECT username, email, deleted_at FROM admin_users WHERE id = ?");
                $target_stmt->bind_param('i', $admin_id);
                $target_stmt->execute();
                $target = $target_stmt->get_result()->fetch_assoc();

                if (!$target || $target['deleted_at'] === null) {
                    throw new Exception('Admin user not found or not deleted.');
                }

                $suffix = '#deleted-' . $admin_id;
                $suffix_len = strlen($suffix);
                $restored_username = $target['username'];
                $restored_email = $target['email'];
                $untombstoned = false;

                if (str_ends_with($target['username'], $suffix) && str_ends_with($target['email'], $suffix)) {
                    $candidate_username = substr($target['username'], 0, -$suffix_len);
                    $candidate_email = substr($target['email'], 0, -$suffix_len);

                    $taken_stmt = $conn->prepare("SELECT id FROM admin_users WHERE (username = ? OR email = ?) AND id != ?");
                    $taken_stmt->bind_param('ssi', $candidate_username, $candidate_email, $admin_id);
                    $taken_stmt->execute();
                    if ($taken_stmt->get_result()->num_rows === 0) {
                        $restored_username = $candidate_username;
                        $restored_email = $candidate_email;
                        $untombstoned = true;
                    }
                }

                $restore_stmt = $conn->prepare("
                    UPDATE admin_users
                    SET deleted_at = NULL, is_active = 0, username = ?, email = ?, updated_at = NOW()
                    WHERE id = ? AND deleted_at IS NOT NULL
                ");
                $restore_stmt->bind_param('ssi', $restored_username, $restored_email, $admin_id);
                $restore_stmt->execute();
                if ($restore_stmt->affected_rows !== 1) {
                    throw new Exception('Failed to restore admin user.');
                }

                // Log the activity
                logAdminActivity($_SESSION['admin_id'], 'admin_restored', 'admin', $admin_id,
                               "Restored deleted admin user: $restored_username ($restored_email)");

                if ($untombstoned) {
                    $message = 'Admin user restored (inactive). Re-activate it via Edit if it should be able to log in.';
                } else {
                    $message = 'Admin user restored (inactive) under its archived name "' . $restored_username . '" because the original username or email is now in use by another account. (The email can be changed via Edit; the archived username would need a direct database change.)';
                }
                $message_type = 'success';
                break;
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
    }
}

// Get admin users with pagination
$page = intval($_GET['page'] ?? 1);
$per_page = 25;
$offset = ($page - 1) * $per_page;

$search = trim($_GET['search'] ?? '');
$role_filter = $_GET['role'] ?? '';
$status_filter = $_GET['status'] ?? '';

// Build query
$where_conditions = [];
$params = [];
$param_types = '';

if (!empty($search)) {
    $where_conditions[] = "(username LIKE ? OR email LIKE ? OR first_name LIKE ? OR last_name LIKE ?)";
    $search_param = '%' . $search . '%';
    $params = array_merge($params, [$search_param, $search_param, $search_param, $search_param]);
    $param_types .= 'ssss';
}

if (!empty($role_filter)) {
    $where_conditions[] = "role = ?";
    $params[] = $role_filter;
    $param_types .= 's';
}

// Phase 3.7b: the Status filter doubles as the deleted-account view.
// The default / Active / Inactive lists only ever show live accounts;
// status=deleted lists ONLY soft-deleted accounts.
$show_deleted = ($status_filter === 'deleted');
if ($show_deleted) {
    $where_conditions[] = "deleted_at IS NOT NULL";
} else {
    $where_conditions[] = "deleted_at IS NULL";
    if ($status_filter !== '') {
        $where_conditions[] = "is_active = ?";
        $params[] = intval($status_filter);
        $param_types .= 'i';
    }
}

$where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';

// Get total count
$count_query = "SELECT COUNT(*) as total FROM admin_users $where_clause";
$count_stmt = $conn->prepare($count_query);
if (!empty($params)) {
    $count_stmt->bind_param($param_types, ...$params);
}
$count_stmt->execute();
$total_admins = $count_stmt->get_result()->fetch_assoc()['total'];
$total_pages = ceil($total_admins / $per_page);

// Get admin users
$query = "
    SELECT id, username, email, first_name, last_name, role, is_active, deleted_at,
           last_login, created_at, updated_at
    FROM admin_users 
    $where_clause
    ORDER BY created_at DESC 
    LIMIT ? OFFSET ?
";

$stmt = $conn->prepare($query);
$params[] = $per_page;
$params[] = $offset;
$param_types .= 'ii';
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$admins = $stmt->get_result();

include '../inc/header.php';
?>

<!-- Alert Container -->
<div id="alert-container">
<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($message_type ?: 'info'); ?> alert-dismissible fade show alert-auto-dismiss" role="alert">
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
</div>

<div class="container-fluid">
    <!-- Filters -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label for="search" class="form-label">Search</label>
                    <input type="text" class="form-control" id="search" name="search" 
                           value="<?php echo htmlspecialchars($search); ?>" 
                           placeholder="Username, email, or name...">
                </div>
                <div class="col-md-3">
                    <label for="role" class="form-label">Role</label>
                    <select class="form-select" id="role" name="role">
                        <option value="">All Roles</option>
                        <option value="super_admin" <?php echo $role_filter === 'super_admin' ? 'selected' : ''; ?>>Super Admin</option>
                        <option value="admin" <?php echo $role_filter === 'admin' ? 'selected' : ''; ?>>Admin</option>
                        <option value="reporter" <?php echo $role_filter === 'reporter' ? 'selected' : ''; ?>>Reporter</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="status" class="form-label">Status</label>
                    <select class="form-select" id="status" name="status">
                        <option value="">All Status</option>
                        <option value="1" <?php echo $status_filter === '1' ? 'selected' : ''; ?>>Active</option>
                        <option value="0" <?php echo $status_filter === '0' ? 'selected' : ''; ?>>Inactive</option>
                        <option value="deleted" <?php echo $status_filter === 'deleted' ? 'selected' : ''; ?>>Deleted</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">&nbsp;</label>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-outline-primary">
                            <i class="bi bi-search me-2"></i>Filter
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Admin Users Table -->
    <div class="card">
        <div class="card-header">
            <div class="d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">
                    <i class="bi bi-people me-2"></i>Admin Users
                    <span class="badge bg-primary ms-2"><?php echo $total_admins; ?></span>
                </h5>
            </div>
        </div>
        <div class="card-body p-0">
            <?php if ($admins->num_rows > 0): ?>
                <div class="table-responsive">
                    <table class="table table-striped table-hover mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>User</th>
                                <th>Email</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Last Login</th>
                                <th>Created</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($admin = $admins->fetch_assoc()): ?>
                                <?php
                                // Phase 3.7b display choice: in the Deleted view, show the
                                // account's original identity with the '#deleted-<id>'
                                // tombstone suffix stripped (the stored values keep it);
                                // the row is shaded and badged Deleted so the state is
                                // unmistakable.
                                $display_username = $admin['username'];
                                $display_email = $admin['email'];
                                if (!empty($admin['deleted_at'])) {
                                    $tombstone = '#deleted-' . $admin['id'];
                                    if (str_ends_with($display_username, $tombstone)) {
                                        $display_username = substr($display_username, 0, -strlen($tombstone));
                                    }
                                    if (str_ends_with($display_email, $tombstone)) {
                                        $display_email = substr($display_email, 0, -strlen($tombstone));
                                    }
                                }
                                ?>
                                <tr<?php echo !empty($admin['deleted_at']) ? ' class="table-secondary"' : ''; ?>>
                                    <td>
                                        <div>
                                            <strong><?php echo htmlspecialchars($display_username); ?></strong><br>
                                            <small class="text-muted">
                                                <?php echo htmlspecialchars($admin['first_name'] . ' ' . $admin['last_name']); ?>
                                            </small>
                                        </div>
                                    </td>
                                    <td><?php echo htmlspecialchars($display_email); ?></td>
                                    <td>
                                        <span class="badge bg-<?php 
                                            echo match($admin['role']) {
                                                'super_admin' => 'danger',
                                                'admin' => 'primary',
                                                'reporter' => 'secondary',
                                                default => 'secondary'
                                            };
                                        ?>">
                                            <?php echo ucfirst(str_replace('_', ' ', $admin['role'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (!empty($admin['deleted_at'])): ?>
                                            <span class="badge bg-dark">Deleted</span>
                                        <?php elseif ($admin['is_active']): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($admin['last_login']): ?>
                                            <span data-bs-toggle="tooltip" 
                                                  title="<?php echo date('F j, Y g:i A', strtotime($admin['last_login'])); ?>">
                                                <?php echo timeAgo($admin['last_login']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted">Never</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span data-bs-toggle="tooltip" 
                                              title="<?php echo date('F j, Y g:i A', strtotime($admin['created_at'])); ?>">
                                            <?php echo date('M j, Y', strtotime($admin['created_at'])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <?php if (!empty($admin['deleted_at'])): ?>
                                                <?php // Phase 3.7b: deleted accounts get Restore as their
                                                      // only action. A plain POST form + confirm() is used
                                                      // (here and for Delete) so the new actions work
                                                      // independently of the page's modal dialogs. ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Restore this deleted account? It comes back inactive, under its original username/email if they are still free.');">
                                                    <input type="hidden" name="action" value="restore_admin">
                                                    <?php echo csrfTokenField(); ?>
                                                    <input type="hidden" name="admin_id" value="<?php echo $admin['id']; ?>">
                                                    <button type="submit" class="btn btn-outline-success">
                                                        <i class="bi bi-arrow-counterclockwise" data-bs-toggle="tooltip" title="Restore"></i>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-outline-primary"
                                                        onclick="editAdmin(<?php echo $admin['id']; ?>)">
                                                    <i class="bi bi-pencil" data-bs-toggle="tooltip" title="Edit"></i>
                                                </button>
                                                <?php if ($admin['id'] != $_SESSION['admin_id']): ?>
                                                    <button type="button" class="btn btn-outline-warning"
                                                            onclick="resetPassword(<?php echo $admin['id']; ?>)">
                                                        <i class="bi bi-key" data-bs-toggle="tooltip" title="Reset Password"></i>
                                                    </button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Delete this admin account? This is a soft delete: the account is hidden, can no longer log in, and its username/email are freed for reuse. It can be restored from the Deleted view.');">
                                                        <input type="hidden" name="action" value="delete_admin">
                                                        <?php echo csrfTokenField(); ?>
                                                        <input type="hidden" name="admin_id" value="<?php echo $admin['id']; ?>">
                                                        <button type="submit" class="btn btn-outline-danger">
                                                            <i class="bi bi-trash" data-bs-toggle="tooltip" title="Delete"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
                
                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                    <div class="card-footer">
                        <nav aria-label="Admin users pagination">
                            <ul class="pagination justify-content-center mb-0">
                                <?php if ($page > 1): ?>
                                    <li class="page-item">
                                        <a class="page-link" href="?page=<?php echo ($page - 1); ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $role_filter ? '&role=' . urlencode($role_filter) : ''; ?><?php echo $status_filter !== '' ? '&status=' . urlencode($status_filter) : ''; ?>">Previous</a>
                                    </li>
                                <?php endif; ?>
                                
                                <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                                    <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                                        <a class="page-link" href="?page=<?php echo $i; ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $role_filter ? '&role=' . urlencode($role_filter) : ''; ?><?php echo $status_filter !== '' ? '&status=' . urlencode($status_filter) : ''; ?>"><?php echo $i; ?></a>
                                    </li>
                                <?php endfor; ?>
                                
                                <?php if ($page < $total_pages): ?>
                                    <li class="page-item">
                                        <a class="page-link" href="?page=<?php echo ($page + 1); ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $role_filter ? '&role=' . urlencode($role_filter) : ''; ?><?php echo $status_filter !== '' ? '&status=' . urlencode($status_filter) : ''; ?>">Next</a>
                                    </li>
                                <?php endif; ?>
                            </ul>
                        </nav>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="bi bi-people display-1 text-muted"></i>
                    <h5 class="mt-3">No Admin Users Found</h5>
                    <p class="text-muted">No admin users match your current filters.</p>
                    <button type="button" class="btn btn-primary" onclick="showAddAdminModal()">
                        <i class="bi bi-person-plus me-2"></i>Add First Admin User
                    </button>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Add Admin Modal -->
<div class="modal fade" id="addAdminModal" tabindex="-1" aria-labelledby="addAdminModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addAdminModalLabel">Add Admin User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" id="addAdminForm">
                <input type="hidden" name="action" value="create_admin">
                <?php echo csrfTokenField(); ?>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="add_first_name" class="form-label">First Name</label>
                                <input type="text" class="form-control" id="add_first_name" name="first_name" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="add_last_name" class="form-label">Last Name</label>
                                <input type="text" class="form-control" id="add_last_name" name="last_name" required>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="add_username" class="form-label">Username</label>
                        <input type="text" class="form-control" id="add_username" name="username" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="add_email" class="form-label">Email</label>
                        <input type="email" class="form-control" id="add_email" name="email" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="add_role" class="form-label">Role</label>
                        <select class="form-select" id="add_role" name="role" required>
                            <option value="admin">Admin</option>
                            <option value="reporter">Reporter</option>
                            <?php if (($_SESSION['admin_role'] ?? '') === 'super_admin'): ?>
                                <option value="super_admin">Super Admin</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label for="add_password" class="form-label">Password</label>
                        <input type="password" class="form-control" id="add_password" name="password" required>
                        <div class="form-text">Must be at least 8 characters long.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Admin User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Admin Modal -->
<div class="modal fade" id="editAdminModal" tabindex="-1" aria-labelledby="editAdminModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="editAdminModalLabel">Edit Admin User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" id="editAdminForm">
                <input type="hidden" name="action" value="update_admin">
                <?php echo csrfTokenField(); ?>
                <input type="hidden" name="admin_id" id="edit_admin_id">
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="edit_first_name" class="form-label">First Name</label>
                                <input type="text" class="form-control" id="edit_first_name" name="first_name" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="edit_last_name" class="form-label">Last Name</label>
                                <input type="text" class="form-control" id="edit_last_name" name="last_name" required>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="edit_username" class="form-label">Username</label>
                        <input type="text" class="form-control" id="edit_username" disabled>
                        <div class="form-text">Username cannot be changed.</div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="edit_email" class="form-label">Email</label>
                        <input type="email" class="form-control" id="edit_email" name="email" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="edit_role" class="form-label">Role</label>
                        <select class="form-select" id="edit_role" name="role" required>
                            <option value="admin">Admin</option>
                            <option value="reporter">Reporter</option>
                            <?php if (($_SESSION['admin_role'] ?? '') === 'super_admin'): ?>
                                <option value="super_admin">Super Admin</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="edit_is_active" name="is_active">
                            <label class="form-check-label" for="edit_is_active">
                                Active
                            </label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update Admin User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Reset Password Modal -->
<div class="modal fade" id="resetPasswordModal" tabindex="-1" aria-labelledby="resetPasswordModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="resetPasswordModalLabel">Reset Password</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" id="resetPasswordForm">
                <input type="hidden" name="action" value="reset_password">
                <?php echo csrfTokenField(); ?>
                <input type="hidden" name="admin_id" id="reset_admin_id">
                <div class="modal-body">
                    <div class="alert alert-warning alert-permanent">
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        This will reset the password for <strong id="reset_admin_name"></strong>.
                    </div>
                    
                    <div class="mb-3">
                        <label for="new_password" class="form-label">New Password</label>
                        <input type="password" class="form-control" id="new_password" name="new_password" required>
                        <div class="form-text">Must be at least 8 characters long.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning">Reset Password</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function showAddAdminModal() {
    const modal = new bootstrap.Modal(document.getElementById('addAdminModal'));
    modal.show();
}

function editAdmin(adminId) {
    // Fetch admin data via AJAX (simplified - you'd want to implement this properly)
    fetch(`/api/get_admin.php?id=${adminId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const admin = data.admin;
                document.getElementById('edit_admin_id').value = admin.id;
                document.getElementById('edit_first_name').value = admin.first_name;
                document.getElementById('edit_last_name').value = admin.last_name;
                document.getElementById('edit_username').value = admin.username;
                document.getElementById('edit_email').value = admin.email;
                document.getElementById('edit_role').value = admin.role;
                document.getElementById('edit_is_active').checked = admin.is_active == 1;
                
                const modal = new bootstrap.Modal(document.getElementById('editAdminModal'));
                modal.show();
            } else {
                alert('Failed to load admin data: ' + data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Failed to load admin data');
        });
}

function resetPassword(adminId) {
    // Fetch admin data for display
    fetch(`/api/get_admin.php?id=${adminId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const admin = data.admin;
                document.getElementById('reset_admin_id').value = admin.id;
                document.getElementById('reset_admin_name').textContent = `${admin.first_name} ${admin.last_name} (${admin.username})`;
                document.getElementById('new_password').value = '';
                
                const modal = new bootstrap.Modal(document.getElementById('resetPasswordModal'));
                modal.show();
            } else {
                alert('Failed to load admin data: ' + data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Failed to load admin data');
        });
}

// Initialize tooltips
document.addEventListener('DOMContentLoaded', function() {
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
});
</script>

<?php include '../inc/footer.php'; ?>
