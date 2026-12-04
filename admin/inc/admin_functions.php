<?php
/**
 * Admin-specific functions
 * Helper functions for admin panel operations
 */

/**
 * Get system statistics for the single-admin dashboard
 */
function getSystemStats() {
    global $conn;
    
    $stats = [];
    
    // Domains
    $result = $conn->query("SELECT COUNT(*) as total FROM dmarc_domains");
    $stats['total_domains'] = $result->fetch_assoc()['total'];
    
    $result = $conn->query("SELECT COUNT(*) as total FROM dmarc_domains WHERE active = 1");
    $stats['active_domains'] = $result->fetch_assoc()['total'];
    
    // Recipients
    $result = $conn->query("SELECT COUNT(*) as total FROM dmarc_recipients WHERE enabled = 1");
    $stats['total_recipients'] = $result->fetch_assoc()['total'];
    
    // Total reports (last 30 days)
    $result = $conn->query("SELECT COUNT(*) as total FROM dmarc_reports WHERE loaded_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $stats['reports_30days'] = $result->fetch_assoc()['total'];
    
    return $stats;
}

/**
 * Get recent admin activity
 */
function getRecentAdminActivity($limit = 50) {
    global $conn;
    
    $stmt = $conn->prepare("
        SELECT aal.*, au.username, au.first_name, au.last_name 
        FROM admin_activity_log aal
        LEFT JOIN admin_users au ON aal.admin_id = au.id
        ORDER BY aal.created_at DESC
        LIMIT ?
    ");
    $stmt->bind_param("i", $limit);
    $stmt->execute();
    $result = $stmt->get_result();
    
    return $result->fetch_all(MYSQLI_ASSOC);
}

/**
 * Most recently received DMARC aggregate reports, with per-report
 * message totals and failure counts (same math as the reports list).
 */
function getRecentReports($limit = 8) {
    global $conn;

    $stmt = $conn->prepare("
        SELECT r.id, r.begin_time, r.end_time, r.org, r.policy_p, r.seen, r.loaded_time,
               dd.fqdn AS domain,
               COALESCE(SUM(rr.rcount), 0) AS total_messages,
               COALESCE(SUM(CASE WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) THEN rr.rcount ELSE 0 END), 0) AS failures
        FROM dmarc_reports r
        JOIN dmarc_domains dd ON r.domain_id = dd.id
        LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
        GROUP BY r.id, r.begin_time, r.end_time, r.org, r.policy_p, r.seen, r.loaded_time, dd.fqdn
        ORDER BY r.loaded_time DESC, r.id DESC
        LIMIT ?
    ");
    $stmt->bind_param("i", $limit);
    $stmt->execute();
    $result = $stmt->get_result();

    return $result->fetch_all(MYSQLI_ASSOC);
}

/**
 * Trigger a summary report run for all recipients (single-admin model).
 * Executes backend/summary_report.php with --all and an optional custom
 * date range / frequency filter. Returns the script output.
 */
function sendSummaryReportNow($start_date = null, $end_date = null, $frequency = null, $recipient_ids = null, $domain_ids = null) {
    $script = realpath(__DIR__ . '/../../backend/summary_report.php');
    if (!$script) {
        return ['success' => false, 'output' => 'Summary report script not found.'];
    }

    $cmd = 'php ' . escapeshellarg($script) . ' --all';
    if ($start_date && $end_date) {
        $cmd .= ' --start-date=' . escapeshellarg($start_date) . ' --end-date=' . escapeshellarg($end_date);
    }
    if ($frequency && in_array($frequency, ['daily', 'weekly'])) {
        $cmd .= ' --frequency=' . escapeshellarg($frequency);
    }
    if (is_array($recipient_ids) && $recipient_ids) {
        $cmd .= ' --recipients=' . escapeshellarg(implode(',', array_map('intval', $recipient_ids)));
    }
    if (is_array($domain_ids) && $domain_ids) {
        $cmd .= ' --domains=' . escapeshellarg(implode(',', array_map('intval', $domain_ids)));
    }
    $cmd .= ' 2>&1';
    
    $output = [];
    $exit_code = 0;
    exec($cmd, $output, $exit_code);
    
    return [
        'success' => $exit_code === 0,
        'output' => implode("\n", $output),
        'exit_code' => $exit_code
    ];
}

/**
 * Format date for admin display
 */
function formatAdminDate($date, $format = 'M j, Y g:i A') {
    if (!$date || $date === '0000-00-00 00:00:00') {
        return 'Never';
    }
    
    return date($format, strtotime($date));
}

/**
 * Get status badge HTML
 */
function getStatusBadge($status, $type = 'domain') {
    switch ($type) {
        case 'dns':
            return $status ? '<span class="badge bg-success">Good</span>' : '<span class="badge bg-warning">Issues</span>';
        case 'domain':
        default:
            return $status ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>';
    }
}

/**
 * Pagination helper
 */
function renderPagination($currentPage, $totalPages, $baseUrl, $params = []) {
    if ($totalPages <= 1) {
        return '';
    }
    
    $html = '<nav aria-label="Page navigation"><ul class="pagination">';
    
    // Build URL with existing parameters
    $buildUrl = function($page) use ($baseUrl, $params) {
        $params['page'] = $page;
        return $baseUrl . '?' . http_build_query($params);
    };
    
    // Previous button
    if ($currentPage > 1) {
        $html .= '<li class="page-item"><a class="page-link" href="' . $buildUrl($currentPage - 1) . '">Previous</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">Previous</span></li>';
    }
    
    // Page numbers
    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);
    
    if ($start > 1) {
        $html .= '<li class="page-item"><a class="page-link" href="' . $buildUrl(1) . '">1</a></li>';
        if ($start > 2) {
            $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
        }
    }
    
    for ($i = $start; $i <= $end; $i++) {
        if ($i == $currentPage) {
            $html .= '<li class="page-item active"><span class="page-link">' . $i . '</span></li>';
        } else {
            $html .= '<li class="page-item"><a class="page-link" href="' . $buildUrl($i) . '">' . $i . '</a></li>';
        }
    }
    
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $html .= '<li class="page-item disabled"><span class="page-link">...</span></li>';
        }
        $html .= '<li class="page-item"><a class="page-link" href="' . $buildUrl($totalPages) . '">' . $totalPages . '</a></li>';
    }
    
    // Next button
    if ($currentPage < $totalPages) {
        $html .= '<li class="page-item"><a class="page-link" href="' . $buildUrl($currentPage + 1) . '">Next</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">Next</span></li>';
    }
    
    $html .= '</ul></nav>';
    
    return $html;
}

/**
 * Generate CSRF token field for forms
 */
function generateCSRFField() {
    if (!isset($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['admin_csrf_token']) . '">';
}

/**
 * Convert timestamp to human-readable "time ago" format
 */
function timeAgo($datetime) {
    $time = time() - strtotime($datetime);
    
    if ($time < 1) return 'just now';
    
    $tokens = [
        31536000 => 'year',
        2592000 => 'month',
        604800 => 'week',
        86400 => 'day',
        3600 => 'hour',
        60 => 'minute',
        1 => 'second'
    ];
    
    foreach ($tokens as $unit => $text) {
        if ($time < $unit) continue;
        $numberOfUnits = floor($time / $unit);
        return $numberOfUnits . ' ' . $text . (($numberOfUnits > 1) ? 's' : '') . ' ago';
    }
}

/**
 * Format time ago (alias for timeAgo)
 */
function formatTimeAgo($datetime) {
    return timeAgo($datetime);
}

/**
 * Create admin notification
 */
function createAdminNotification($admin_id, $title, $message, $type = 'info', $action_url = null, $action_text = null, $send_email = true) {
    global $pdo, $conn;
    
    // Use PDO if available, otherwise use mysqli
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO admin_notifications (admin_id, title, message, type, action_url, action_text, created_at) 
                VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$admin_id, $title, $message, $type, $action_url, $action_text]);
            $notification_id = $pdo->lastInsertId();
            
            // Send email notification if requested
            if ($send_email && $notification_id) {
                sendAdminNotificationEmail($admin_id, $title, $message, $type, $action_url, $action_text);
            }
            
            return $notification_id;
        } catch (Exception $e) {
            error_log("Failed to create admin notification: " . $e->getMessage());
            return false;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("
                INSERT INTO admin_notifications (admin_id, title, message, type, action_url, action_text, created_at) 
                VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->bind_param("isssss", $admin_id, $title, $message, $type, $action_url, $action_text);
            $stmt->execute();
            $notification_id = $conn->insert_id;
            
            // Send email notification if requested
            if ($send_email && $notification_id) {
                sendAdminNotificationEmail($admin_id, $title, $message, $type, $action_url, $action_text);
            }
            
            return $notification_id;
        } catch (Exception $e) {
            error_log("Failed to create admin notification: " . $e->getMessage());
            return false;
        }
    }
    
    return false;
}

/**
 * Send email notification to admin
 */
function sendAdminNotificationEmail($admin_id, $title, $message, $type = 'info', $action_url = null, $action_text = null) {
    global $pdo, $conn;
    
    // Check if email notifications are enabled
    if (!isAdminEmailNotificationsEnabled()) {
        return false;
    }
    
    // Get admin email address
    $admin_email = null;
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT email, first_name, last_name FROM admin_users WHERE id = ? AND is_active = 1");
            $stmt->execute([$admin_id]);
            $admin = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($admin) {
                $admin_email = $admin['email'];
                $admin_name = trim($admin['first_name'] . ' ' . $admin['last_name']) ?: 'Admin';
            }
        } catch (Exception $e) {
            error_log("Failed to get admin email: " . $e->getMessage());
            return false;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT email, first_name, last_name FROM admin_users WHERE id = ? AND is_active = 1");
            $stmt->bind_param("i", $admin_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $admin = $result->fetch_assoc();
            if ($admin) {
                $admin_email = $admin['email'];
                $admin_name = trim($admin['first_name'] . ' ' . $admin['last_name']) ?: 'Admin';
            }
        } catch (Exception $e) {
            error_log("Failed to get admin email: " . $e->getMessage());
            return false;
        }
    }
    
    if (!$admin_email) {
        error_log("No email address found for admin ID: $admin_id");
        return false;
    }
    
    // Load the phpMail function if not already loaded
    if (!function_exists('phpMail')) {
        require_once __DIR__ . '/../../inc/shared_functions.php';
    }

    // White-label brand for the header and subject (Settings -> Site Name / Logo URL)
    if (function_exists('dmarc_brand')) {
        $brand = dmarc_brand($pdo ?? $conn ?? null);
    } else {
        $brand = ['name' => 'DMARCConsole', 'logo_url' => ''];
    }
    $brand_name = $brand['name'];
    $brand_logo_url = $brand['logo_url'];
    if ($brand_logo_url === '' && defined('APP_URL') && APP_URL !== '') {
        $brand_logo_url = rtrim(APP_URL, '/') . '/assets/logo-white.svg';
    }
    $brand_logo_html = $brand_logo_url !== '' ? "<img src='" . htmlspecialchars($brand_logo_url) . "' alt='' style='height:40px; margin-bottom:8px;'><br>" : '';

    
    // Prepare email content
    $email_title = $brand_name . " Admin Alert: " . $title;
    $priority_class = match($type) {
        'error' => 'high-priority',
        'warning' => 'medium-priority',
        default => 'normal-priority'
    };
    
    $type_icon = match($type) {
        'info' => '🔵', 
        'success' => '✅',
        'warning' => '⚠️',
        'error' => '🚨',
        'system' => '⚙️',
        default => '🔔'
    };
    
    $email_body = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <meta name='viewport' content='width=device-width, initial-scale=1.0'>
            <title>Admin Notification</title>
            <style>
                body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; margin: 0; padding: 20px; background-color: #f8f9fa; }
                .container { max-width: 600px; margin: 0 auto; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
                .header { background: linear-gradient(135deg, #446e9b 0%, #3f658f 100%); color: white; padding: 20px; border-radius: 8px 8px 0 0; }
                .content { padding: 30px; }
                .notification-type { display: inline-block; padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: bold; text-transform: uppercase; margin-bottom: 15px; }
                .type-info { background: #d1ecf1; color: #0c5460; }
                .type-success { background: #d4edda; color: #155724; }
                .type-warning { background: #fff3cd; color: #856404; }
                .type-error { background: #f8d7da; color: #721c24; }
                .type-system { background: #e2e3e5; color: #383d41; }
                .message { line-height: 1.6; color: #333; margin: 20px 0; }
                .action-button { display: inline-block; background: #007bff; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; margin-top: 15px; }
                .footer { background: #f8f9fa; padding: 20px; border-radius: 0 0 8px 8px; text-align: center; color: #6c757d; font-size: 14px; }
                .timestamp { color: #6c757d; font-size: 14px; margin-top: 20px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin: 0; font-size: 24px;'>$brand_logo_html$type_icon $brand_name</h1>
                    <p style='margin: 5px 0 0 0; opacity: 0.9;'>System Notification</p>
                </div>
                <div class='content'>
                    <div class='notification-type type-$type'>$type notification</div>
                    <h2 style='margin: 0 0 15px 0; color: #333;'>$title</h2>
                    <div class='message'>" . nl2br(htmlspecialchars($message)) . "</div>";
    
    if ($action_url) {
        $action_text = $action_text ?: 'View Details';
        $full_url = (strpos($action_url, 'http') === 0) ? $action_url : (defined('APP_URL') ? rtrim(APP_URL, '/') : '') . $action_url;
        $email_body .= "<a href='$full_url' class='action-button'>$action_text</a>";
    }
    
    $email_body .= "
                    <div class='timestamp'>
                        <strong>Time:</strong> " . date('Y-m-d H:i:s T') . "<br>
                        <strong>Recipient:</strong> $admin_name ($admin_email)
                    </div>
                </div>
                <div class='footer'>
                    <p>This is an automated notification from the $brand_name admin panel.<br>
                    You can manage your notification preferences in the admin settings.</p>
                </div>
            </div>
        </body>
        </html>
    ";
    
    // Send the email
    $result = phpMail($admin_email, $email_title, $email_body);
    
    if ($result === 'success') {
        error_log("Admin notification email sent successfully to: $admin_email");
        return true;
    } else {
        error_log("Failed to send admin notification email to $admin_email: $result");
        return false;
    }
}

/**
 * Send email notification to global notification email address
 */
function sendGlobalNotificationEmail($title, $message, $type = 'info', $action_url = null, $action_text = null) {
    // Check if email notifications are enabled
    if (!isAdminEmailNotificationsEnabled()) {
        return false;
    }
    
    // Get global notification email
    $global_email = getGlobalNotificationEmail();
    if (!$global_email) {
        return false;
    }
    
    // Load the phpMail function if not already loaded
    if (!function_exists('phpMail')) {
        require_once __DIR__ . '/../../inc/shared_functions.php';
    }

    // White-label brand for the header and subject (Settings -> Site Name / Logo URL)
    if (function_exists('dmarc_brand')) {
        $brand = dmarc_brand($pdo ?? $conn ?? null);
    } else {
        $brand = ['name' => 'DMARCConsole', 'logo_url' => ''];
    }
    $brand_name = $brand['name'];
    $brand_logo_url = $brand['logo_url'];
    if ($brand_logo_url === '' && defined('APP_URL') && APP_URL !== '') {
        $brand_logo_url = rtrim(APP_URL, '/') . '/assets/logo-white.svg';
    }
    $brand_logo_html = $brand_logo_url !== '' ? "<img src='" . htmlspecialchars($brand_logo_url) . "' alt='' style='height:40px; margin-bottom:8px;'><br>" : '';

    
    // Prepare email content
    $email_title = $brand_name . " Admin Alert: " . $title;
    $priority_class = match($type) {
        'error' => 'high-priority',
        'warning' => 'medium-priority',
        default => 'normal-priority'
    };
    
    $type_icon = match($type) {
        'info' => '🔵', 
        'success' => '✅',
        'warning' => '⚠️',
        'error' => '🚨',
        default => '📧'
    };
    
    $email_body = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <title>$email_title</title>
            <style>
                body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; padding: 0; background: #f8f9fa; }
                .container { max-width: 600px; margin: 20px auto; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); overflow: hidden; }
                .header { background: linear-gradient(135deg, #446e9b 0%, #3f658f 100%); color: white; padding: 30px; text-align: center; }
                .content { padding: 30px; }
                .notification-type { display: inline-block; padding: 8px 16px; border-radius: 20px; font-size: 12px; font-weight: bold; text-transform: uppercase; margin-bottom: 20px; }
                .type-info { background: #d1ecf1; color: #0c5460; }
                .type-success { background: #d4edda; color: #155724; }
                .type-warning { background: #fff3cd; color: #856404; }
                .type-error { background: #f8d7da; color: #721c24; }
                .type-system { background: #e2e3e5; color: #383d41; }
                .message { line-height: 1.6; color: #333; margin: 20px 0; }
                .action-button { display: inline-block; background: #007bff; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; margin-top: 15px; }
                .footer { background: #f8f9fa; padding: 20px; border-radius: 0 0 8px 8px; text-align: center; color: #6c757d; font-size: 14px; }
                .timestamp { color: #6c757d; font-size: 14px; margin-top: 20px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1 style='margin: 0; font-size: 24px;'>$brand_logo_html$type_icon $brand_name</h1>
                    <p style='margin: 5px 0 0 0; opacity: 0.9;'>Global System Notification</p>
                </div>
                <div class='content'>
                    <div class='notification-type type-$type'>$type notification</div>
                    <h2 style='margin: 0 0 15px 0; color: #333;'>$title</h2>
                    <div class='message'>" . nl2br(htmlspecialchars($message)) . "</div>";
    
    if ($action_url) {
        $action_text = $action_text ?: 'View Details';
        $full_url = (strpos($action_url, 'http') === 0) ? $action_url : (defined('APP_URL') ? rtrim(APP_URL, '/') : '') . $action_url;
        $email_body .= "<a href='$full_url' class='action-button'>$action_text</a>";
    }
    
    $email_body .= "
                    <div class='timestamp'>
                        <strong>Time:</strong> " . date('Y-m-d H:i:s T') . "<br>
                        <strong>Recipient:</strong> Global Admin ($global_email)
                    </div>
                </div>
                <div class='footer'>
                    <p>This is an automated global notification from the $brand_name admin panel.<br>
                    Global notification settings can be managed in the admin panel.</p>
                </div>
            </div>
        </body>
        </html>
    ";
    
    // Send the email
    $result = phpMail($global_email, $email_title, $email_body);
    
    if ($result === 'success') {
        error_log("Global notification email sent successfully to: $global_email");
        return true;
    } else {
        error_log("Failed to send global notification email to $global_email: $result");
        return false;
    }
}

/**
 * Send notification to all admins with specific roles
 */
function notifyAdmins($title, $message, $type = 'info', $action_url = null, $action_text = null, $roles = ['super_admin', 'admin'], $send_email = true) {
    global $pdo, $conn;
    
    $admin_ids = [];
    $roles_placeholder = implode(',', array_fill(0, count($roles), '?'));
    
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT id FROM admin_users WHERE role IN ($roles_placeholder) AND is_active = 1 AND deleted_at IS NULL");
            $stmt->execute($roles);
            $admin_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Exception $e) {
            error_log("Failed to get admin IDs: " . $e->getMessage());
            return false;
        }
    } else if (isset($conn)) {
        try {
            $types = str_repeat('s', count($roles));
            $stmt = $conn->prepare("SELECT id FROM admin_users WHERE role IN ($roles_placeholder) AND is_active = 1 AND deleted_at IS NULL");
            $stmt->bind_param($types, ...$roles);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $admin_ids[] = $row['id'];
            }
        } catch (Exception $e) {
            error_log("Failed to get admin IDs: " . $e->getMessage());
            return false;
        }
    }
    
    $success_count = 0;
    foreach ($admin_ids as $admin_id) {
        if (createAdminNotification($admin_id, $title, $message, $type, $action_url, $action_text, $send_email)) {
            $success_count++;
        }
    }
    
    return $success_count;
}

/**
 * Check if admin email notifications are enabled
 */
function isAdminEmailNotificationsEnabled() {
    global $pdo, $conn;
    
    // Default to enabled if no setting exists
    $default_enabled = true;
    
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'enable_email_notifications' LIMIT 1");
            $stmt->execute();
            $result = $stmt->fetchColumn();
            return $result !== false ? (bool)$result : $default_enabled;
        } catch (Exception $e) {
            error_log("Failed to check email notifications setting: " . $e->getMessage());
            return $default_enabled;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'enable_email_notifications' LIMIT 1");
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                return (bool)$row['setting_value'];
            }
            return $default_enabled;
        } catch (Exception $e) {
            error_log("Failed to check email notifications setting: " . $e->getMessage());
            return $default_enabled;
        }
    }
    
    return $default_enabled;
}

/**
 * Check if a specific notification type is enabled globally
 */
function isNotificationTypeEnabled($type) {
    global $pdo, $conn;
    
    $setting_key = "notifications_$type";
    
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = ? LIMIT 1");
            $stmt->execute([$setting_key]);
            $result = $stmt->fetchColumn();
            return $result !== false ? (bool)$result : true; // Default enabled
        } catch (Exception $e) {
            error_log("Failed to check notification type setting: " . $e->getMessage());
            return true;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = ? LIMIT 1");
            $stmt->bind_param("s", $setting_key);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                return (bool)$row['setting_value'];
            }
            return true; // Default enabled
        } catch (Exception $e) {
            error_log("Failed to check notification type setting: " . $e->getMessage());
            return true;
        }
    }
    
    return true;
}

/**
 * Get global notification email address
 */
function getGlobalNotificationEmail() {
    global $pdo, $conn;
    
    if (isset($pdo)) {
        try {
            // First try global_notification_email, then fall back to admin_email
            $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'global_notification_email' LIMIT 1");
            $stmt->execute();
            $result = $stmt->fetchColumn();
            
            if ($result) {
                return $result;
            }
            
            // Fallback to admin_email if global_notification_email is not set
            $stmt = $pdo->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'admin_email' LIMIT 1");
            $stmt->execute();
            $result = $stmt->fetchColumn();
            
            return $result ?: 'admin@spoofmon.com'; // Default fallback
        } catch (Exception $e) {
            error_log("Failed to get global notification email: " . $e->getMessage());
            return 'admin@spoofmon.com';
        }
    } else if (isset($conn)) {
        try {
            // First try global_notification_email, then fall back to admin_email
            $stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'global_notification_email' LIMIT 1");
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                if ($row['setting_value']) {
                    return $row['setting_value'];
                }
            }
            
            // Fallback to admin_email if global_notification_email is not set
            $stmt = $conn->prepare("SELECT setting_value FROM admin_settings WHERE setting_key = 'admin_email' LIMIT 1");
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                return $row['setting_value'] ?: 'admin@spoofmon.com';
            }
            
            return 'admin@spoofmon.com';
        } catch (Exception $e) {
            error_log("Failed to get global notification email: " . $e->getMessage());
            return 'admin@spoofmon.com';
        }
    }
    
    return 'admin@spoofmon.com';
}

/**
 * Check if an admin user wants to receive specific notification types
 */
function adminWantsNotification($admin_id, $notification_type) {
    global $pdo, $conn;
    
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT notification_preferences FROM admin_users WHERE id = ? LIMIT 1");
            $stmt->execute([$admin_id]);
            $preferences_json = $stmt->fetchColumn();
            
            if ($preferences_json) {
                $preferences = json_decode($preferences_json, true);
                return isset($preferences[$notification_type]) ? (bool)$preferences[$notification_type] : true; // Default enabled
            }
            return true; // Default enabled if no preferences set
        } catch (Exception $e) {
            error_log("Failed to check admin notification preferences: " . $e->getMessage());
            return true;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT notification_preferences FROM admin_users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $admin_id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $preferences_json = $row['notification_preferences'];
                if ($preferences_json) {
                    $preferences = json_decode($preferences_json, true);
                    return isset($preferences[$notification_type]) ? (bool)$preferences[$notification_type] : true;
                }
            }
            return true; // Default enabled
        } catch (Exception $e) {
            error_log("Failed to check admin notification preferences: " . $e->getMessage());
            return true;
        }
    }
    
    return true;
}

/**
 * Smart notification function that respects global and user preferences
 */
function sendSmartNotification($notification_type, $title, $message, $type = 'info', $action_url = null, $action_text = null, $specific_admin_ids = null) {
    // Check if this notification type is enabled globally
    if (!isNotificationTypeEnabled($notification_type)) {
        return 0; // Notification type disabled globally
    }
    
    // Check if email notifications are enabled globally
    $send_email = isAdminEmailNotificationsEnabled();
    
    // If specific admin IDs provided, use those; otherwise get all active admins
    if ($specific_admin_ids) {
        $admin_ids = $specific_admin_ids;
    } else {
        $admin_ids = getAllActiveAdminIds();
    }
    
    $success_count = 0;
    foreach ($admin_ids as $admin_id) {
        // Check if this admin wants this type of notification
        if (adminWantsNotification($admin_id, $notification_type)) {
            if (createAdminNotification($admin_id, $title, $message, $type, $action_url, $action_text, $send_email)) {
                $success_count++;
            }
        }
    }
    
    // Also send to global notification email if configured and email notifications are enabled
    if ($send_email) {
        sendGlobalNotificationEmail($title, $message, $type, $action_url, $action_text);
    }
    
    return $success_count;
}

/**
 * Get all active admin IDs
 */
function getAllActiveAdminIds() {
    global $pdo, $conn;
    
    $admin_ids = [];
    
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT id FROM admin_users WHERE is_active = 1 AND deleted_at IS NULL");
            $stmt->execute();
            $admin_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Exception $e) {
            error_log("Failed to get active admin IDs: " . $e->getMessage());
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT id FROM admin_users WHERE is_active = 1 AND deleted_at IS NULL");
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $admin_ids[] = $row['id'];
            }
        } catch (Exception $e) {
            error_log("Failed to get active admin IDs: " . $e->getMessage());
        }
    }
    
    return $admin_ids;
}

// System Events
function notifySystemError($error_message, $context = '', $severity = 'error') {
    $title = "System Error Detected";
    $message = "A system error has occurred:\n\nError: $error_message" . 
               ($context ? "\nContext: $context" : "") . 
               "\nTime: " . date('Y-m-d H:i:s T');
    
    return sendSmartNotification(
        'system_errors',
        $title,
        $message,
        $severity,
        "/settings/logs.php",
        'View Logs'
    );
}

// Security Events
function notifySecurityEvent($event_type, $details, $ip_address = null, $user_info = null) {
    $title = "Security Event: " . ucwords(str_replace('_', ' ', $event_type));
    if (is_array($user_info)) {
        $pairs = [];
        foreach ($user_info as $k => $v) {
            $pairs[] = $k . ': ' . (is_array($v) ? json_encode($v) : $v);
        }
        $user_display = $pairs ? implode(', ', $pairs) : null;
    } else {
        $user_display = $user_info ?: null;
    }
    $message = "Security event detected:\n\nEvent: $event_type\nDetails: $details" .
               ($ip_address ? "\nIP Address: $ip_address" : "") .
               ($user_display ? "\nUser Info: $user_display" : "") .
               "\nTime: " . date('Y-m-d H:i:s T');
    
    return sendSmartNotification(
        'security_events',
        $title,
        $message,
        'error',
        "/settings/activity.php",
        'View Activity Log'
    );
}

// Business Events
/**
 * Get unread notification count for admin
 */
/**
 * Get recent notifications for an admin (used by the header bell dropdown)
 */
function getRecentAdminNotifications($admin_id = null, $limit = 5) {
    global $pdo, $conn;

    if (!$admin_id) {
        $admin_id = getCurrentAdminId();
    }

    if (!$admin_id) {
        return [];
    }

    $limit = max(1, (int)$limit);

    // Use PDO if available, otherwise use mysqli
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT id, title, message, type, action_url, action_text, is_read, created_at FROM admin_notifications WHERE admin_id = ? ORDER BY created_at DESC LIMIT ?");
            $stmt->bindValue(1, $admin_id, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("Failed to get recent notifications: " . $e->getMessage());
            return [];
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT id, title, message, type, action_url, action_text, is_read, created_at FROM admin_notifications WHERE admin_id = ? ORDER BY created_at DESC LIMIT ?");
            $stmt->bind_param("ii", $admin_id, $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            return $result->fetch_all(MYSQLI_ASSOC);
        } catch (Exception $e) {
            error_log("Failed to get recent notifications: " . $e->getMessage());
            return [];
        }
    }

    return [];
}

function getUnreadNotificationCount($admin_id = null) {
    global $pdo, $conn;
    
    if (!$admin_id) {
        $admin_id = getCurrentAdminId();
    }
    
    if (!$admin_id) {
        return 0;
    }
    
    // Use PDO if available, otherwise use mysqli
    if (isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_notifications WHERE admin_id = ? AND is_read = 0");
            $stmt->execute([$admin_id]);
            return $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log("Failed to get unread notification count: " . $e->getMessage());
            return 0;
        }
    } else if (isset($conn)) {
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) as count FROM admin_notifications WHERE admin_id = ? AND is_read = 0");
            $stmt->bind_param("i", $admin_id);
            $stmt->execute();
            $result = $stmt->get_result();
            return $result->fetch_assoc()['count'];
        } catch (Exception $e) {
            error_log("Failed to get unread notification count: " . $e->getMessage());
            return 0;
        }
    }
    
    return 0;
}
