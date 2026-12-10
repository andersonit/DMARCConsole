<?php
require_once '../inc/bootstrap.php';
requireAdminAuth();

// Phase 3.6: raw server log downloads are system-tier — restricted to
// super_admin ('manage_settings' is held only by super_admin under the
// unified role map in admin_auth.php). Previously login-only
// (Phase 3.4 audit, Finding 5).
if (!hasAdminPermission('manage_settings')) {
    http_response_code(403);
    die('Access denied');
}

// Security check - only allow specific log files
$allowed_logs = [
    'php_errors.log' => 'PHP Errors',
    'fetch_reports.log' => 'Fetch Reports',
    'cleanup_reports.log' => 'Cleanup Reports',
    'summary_reports.log' => 'Summary Reports',
    'geoip_update.log' => 'GeoIP Updates'
];

$log = $_GET['log'] ?? '';

// Validate log file
if (!$log || !array_key_exists($log, $allowed_logs)) {
    http_response_code(400);
    die('Invalid log file specified');
}

$logs_dir = __DIR__ . '/../../logs/';
$filepath = $logs_dir . $log;

// Check if file exists and is readable
if (!file_exists($filepath) || !is_readable($filepath)) {
    http_response_code(404);
    die('Log file not found or not readable');
}

// Log the download action
$admin = getCurrentAdmin();
$admin_id = $admin ? $admin['id'] : null;
logAdminActivity($admin_id, 'download_log', 'system', null, "Downloaded log file: $log", $log);

// Set headers for download
header('Content-Type: text/plain');
header('Content-Disposition: attachment; filename="' . $log . '"');
header('Content-Length: ' . filesize($filepath));
header('Cache-Control: no-cache, must-revalidate');
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');

// Output file contents
readfile($filepath);
?>
