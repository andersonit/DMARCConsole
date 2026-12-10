<?php
/**
 * Send test admin notification
 * This file can be used to test the email notification system
 */
require_once '../inc/bootstrap.php';
requireAdminAuth();

// Phase 3.6: broadcasting a test notification to all admins is a
// system-tier action — restricted to super_admin ('manage_settings' is
// held only by super_admin under the unified role map in
// admin_auth.php). Previously login-only (Phase 3.4 audit, Finding 5).
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

$page_title = 'Test Notifications';
$page_header = 'Test Notification System';
$page_description = 'Send test notifications to verify email functionality';

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test'])) {
    requireCSRFToken();
    $test_type = $_POST['test_type'] ?? 'info';
    $send_email = isset($_POST['send_email']);
    $notify_all = isset($_POST['notify_all']);
    
    $title = "Test Notification - " . ucfirst($test_type);
    $notification_message = "This is a test " . $test_type . " notification sent at " . date('Y-m-d H:i:s') . ".\n\nThis message is being used to verify that the admin notification system is working correctly.";
    
    if ($notify_all) {
        // Send to all admins with admin or super_admin roles
        $count = notifyAdmins(
            $title,
            $notification_message,
            $test_type,
            '/notifications/',
            'View Notifications',
            ['super_admin', 'admin'],
            $send_email
        );
        
        if ($count > 0) {
            $message = "Test notification sent to $count admin(s)" . ($send_email ? " with email notifications" : " (no email)") . ".";
            $message_type = 'success';
        } else {
            $message = "Failed to send test notification.";
            $message_type = 'danger';
        }
    } else {
        // Send to current admin only
        $result = createAdminNotification(
            getCurrentAdminId(),
            $title,
            $notification_message,
            $test_type,
            '/notifications/',
            'View Notifications',
            $send_email
        );
        
        if ($result) {
            $message = "Test notification created" . ($send_email ? " and email sent" : " (no email)") . ".";
            $message_type = 'success';
        } else {
            $message = "Failed to create test notification.";
            $message_type = 'danger';
        }
    }
}

include '../inc/header.php';
?>

<div class="row">
    <div class="col-lg-8 mx-auto">
        <?php if (!empty($message)): ?>
            <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show alert-auto-dismiss">
                <i class="bi bi-<?php echo $message_type === 'success' ? 'check-circle' : 'exclamation-triangle'; ?> me-2"></i>
                <?php echo $message; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <div class="card">
            <div class="card-header">
                <h3><i class="bi bi-bell-fill me-2"></i>Send Test Notification</h3>
            </div>
            <div class="card-body">
                <div class="alert alert-info">
                    <i class="bi bi-info-circle me-2"></i>
                    <strong>Email notifications status:</strong> 
                    <?php if (isAdminEmailNotificationsEnabled()): ?>
                        <span class="text-success">Enabled</span> - Email notifications will be sent if the checkbox below is checked.
                    <?php else: ?>
                        <span class="text-warning">Disabled</span> - Email notifications are disabled in admin settings.
                    <?php endif; ?>
                </div>
                
                <form method="POST" action="">
                    <?php echo csrfTokenField(); ?>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="test_type" class="form-label">Notification Type</label>
                                <select class="form-select" id="test_type" name="test_type" required>
                                    <option value="info">Info</option>
                                    <option value="success">Success</option>
                                    <option value="warning">Warning</option>
                                    <option value="error">Error</option>
                                    <option value="system">System</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Options</label>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="send_email" name="send_email" checked>
                                    <label class="form-check-label" for="send_email">
                                        Send Email Notification
                                    </label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="notify_all" name="notify_all">
                                    <label class="form-check-label" for="notify_all">
                                        Send to All Admins (not just me)
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="d-grid">
                        <button type="submit" name="send_test" class="btn btn-primary btn-lg">
                            <i class="bi bi-send me-2"></i>Send Test Notification
                        </button>
                    </div>
                </form>
                
                <hr class="my-4">
                
                <div class="row">
                    <div class="col-md-6">
                        <h6>Available Functions:</h6>
                        <ul class="list-unstyled">
                            <li><code>createAdminNotification($admin_id, $title, $message, $type, $action_url, $action_text, $send_email)</code></li>
                            <li><code>notifyAdmins($title, $message, $type, $action_url, $action_text, $roles, $send_email)</code></li>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <h6>Usage Examples:</h6>
                        <pre><code>// Single admin notification
createAdminNotification(1, 'Test', 'Message', 'info');

// All admins notification  
notifyAdmins('Alert', 'System issue', 'error');</code></pre>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="text-center mt-4">
            <a href="/notifications/" class="btn btn-outline-primary">
                <i class="bi bi-list me-2"></i>View All Notifications
            </a>
        </div>
    </div>
</div>

<?php include '../inc/footer.php'; ?>
