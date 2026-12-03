<?php
require_once '../inc/bootstrap.php';

header('Content-Type: application/json');

// Phase 3.5 security gate (Phase 3.4 audit, High 3): this endpoint
// previously returned any admin's username/email/role/last-login to
// anonymous callers. Its only callers are the Edit / Reset Password
// dialogs in settings/admins.php (Phase 3.5-gated to super_admin), so
// it carries the same gate: authenticated session +
// hasAdminPermission('manage_admin_users'). Phase 3.6 unified the
// permission vocabulary: 'manage_admin_users' is simply absent from
// the admin/reporter role maps in admin_auth.php, so this gate is
// super_admin-only by construction. Denial is JSON, mirroring
// reports/mark-read.php.
if (!isAdminLoggedIn() || !hasAdminPermission('manage_admin_users')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied']);
    exit;
}

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid admin ID']);
    exit;
}

$admin_id = intval($_GET['id']);

$stmt = $conn->prepare("
    SELECT id, username, email, first_name, last_name, role, is_active,
           last_login, created_at, updated_at
    FROM admin_users
    WHERE id = ? AND deleted_at IS NULL
");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Admin not found']);
    exit;
}

$admin = $result->fetch_assoc();

echo json_encode([
    'success' => true,
    'admin' => $admin
]);
?>
