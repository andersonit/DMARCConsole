<?php
/**
 * AJAX endpoint to mark reports as read/unread
 */

require_once __DIR__ . '/../inc/bootstrap.php';

header('Content-Type: application/json');

// Check permissions. Phase 3.6: marking read/unread is a state change,
// so it requires 'manage_reports' (admin and above) rather than riding
// on the 'view_reports' check — reporter accounts are read-only. (There
// is deliberately no report-delete endpoint anywhere in the panel;
// report removal is the retention cleanup job's business.)
if (!isAdminLoggedIn() || !hasAdminPermission('manage_reports')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit();
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        throw new Exception('Invalid JSON input');
    }
    
    // Handle both single report_id and multiple report_ids
    $report_ids = [];
    if (isset($input['report_id'])) {
        $report_ids = [intval($input['report_id'])];
    } elseif (isset($input['report_ids']) && is_array($input['report_ids'])) {
        $report_ids = array_map('intval', $input['report_ids']);
    } else {
        throw new Exception('Report ID(s) required');
    }
    
    $mark_as_read = (bool)($input['mark_as_read'] ?? true);
    
    if (empty($report_ids)) {
        throw new Exception('Report ID(s) required');
    }
    
    $success_count = 0;
    $errors = [];
    
    foreach ($report_ids as $report_id) {
        if ($report_id <= 0) {
            continue;
        }
        
        // Check if report exists
        $check_stmt = $conn->prepare("
            SELECT r.id, dd.fqdn
            FROM dmarc_reports r
            JOIN dmarc_domains dd ON r.domain_id = dd.id
            WHERE r.id = ?
        ");
        $check_stmt->bind_param('i', $report_id);
        $check_stmt->execute();
        $report = $check_stmt->get_result()->fetch_assoc();
        
        if (!$report) {
            $errors[] = "Report ID {$report_id} not found";
            continue;
        }
        
        // Update the read status - fix field name
        $read_time = $mark_as_read ? date('Y-m-d H:i:s') : null;
        $seen_value = $mark_as_read ? 1 : 0;
        $update_stmt = $conn->prepare("
            UPDATE dmarc_reports 
            SET seen = ?
            WHERE id = ?
        ");
        $update_stmt->bind_param('ii', $seen_value, $report_id);
        
        if ($update_stmt->execute()) {
            $success_count++;
            
            // Log the activity
            $action = $mark_as_read ? 'mark_report_read' : 'mark_report_unread';
            $details = $mark_as_read ? 'Marked report as read' : 'Marked report as unread';
            
            logAdminActivity(
                $_SESSION['admin_id'],
                $action,
                'report',
                $report_id,
                $details,
                $report['fqdn']
            );
        } else {
            $errors[] = "Failed to update report ID {$report_id}";
        }
    }
    
    if ($success_count > 0) {
        $message = "Successfully updated {$success_count} report(s)";
        if (!empty($errors)) {
            $message .= ". Errors: " . implode(', ', $errors);
        }
        
        echo json_encode([
            'success' => true,
            'message' => $message,
            'updated_count' => $success_count,
            'status' => $mark_as_read ? 'read' : 'unread'
        ]);
    } else {
        throw new Exception('No reports were updated. Errors: ' . implode(', ', $errors));
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>
