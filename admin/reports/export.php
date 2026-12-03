<?php
/**
 * Export reports to CSV
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    header('Location: /403.php');
    exit();
}

try {
    // Get filter parameters
    $period = intval($_GET['period'] ?? 30);
    $domain_filter = trim($_GET['domain'] ?? '');
        $status_filter = $_GET['status'] ?? '';
    
    // Validate period
    if (!in_array($period, [7, 30, 90, 365, 0])) {
        $period = 30;
    }
    
    // Build WHERE conditions
    $where_conditions = [];
    $params = [];
    $param_types = '';
    
    if ($period > 0) {
        $where_conditions[] = 'r.end_time >= DATE_SUB(NOW(), INTERVAL ? DAY)';
        $params[] = $period;
        $param_types .= 'i';
    }
    
    if (!empty($domain_filter)) {
        $where_conditions[] = 'dd.fqdn LIKE ?';
        $params[] = '%' . $domain_filter . '%';
        $param_types .= 's';
    }
    
    if ($status_filter === 'unread') {
        $where_conditions[] = '(r.seen = 0 OR r.seen IS NULL)';
    } elseif ($status_filter === 'read') {
        $where_conditions[] = 'r.seen = 1';
    }
    
    $where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';
    
    // Get reports data for export
    $export_query = "
        SELECT 
            r.id as report_id,
            dd.fqdn as domain,
            r.org as reporting_org,
            r.begin_time,
            r.end_time,
            r.policy_p as policy,
            r.policy_sp as subdomain_policy,
            r.policy_pct as policy_percentage,
            COALESCE(SUM(rr.rcount), 0) as total_messages,
            COALESCE(SUM(CASE WHEN rr.disposition = 0 THEN rr.rcount ELSE 0 END), 0) as none_messages,
            COALESCE(SUM(CASE WHEN rr.disposition = 1 THEN rr.rcount ELSE 0 END), 0) as quarantine_messages,
            COALESCE(SUM(CASE WHEN rr.disposition = 2 THEN rr.rcount ELSE 0 END), 0) as reject_messages,
            COALESCE(SUM(CASE WHEN rr.dkim_align = 1 THEN rr.rcount ELSE 0 END), 0) as dkim_aligned,
            COALESCE(SUM(CASE WHEN rr.spf_align = 1 THEN rr.rcount ELSE 0 END), 0) as spf_aligned,
            COALESCE(SUM(CASE WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) THEN rr.rcount ELSE 0 END), 0) as auth_failures,
            r.seen as read_status
        FROM dmarc_reports r
        JOIN dmarc_domains dd ON r.domain_id = dd.id
        LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
        {$where_clause}
        GROUP BY r.id, dd.fqdn, r.org, r.begin_time, r.end_time, r.policy_p, r.policy_sp, r.policy_pct, r.seen
        ORDER BY r.end_time DESC
    ";
    
    if (!empty($params)) {
        $export_stmt = $conn->prepare($export_query);
        $export_stmt->bind_param($param_types, ...$params);
        $export_stmt->execute();
        $result = $export_stmt->get_result();
    } else {
        $result = $conn->query($export_query);
    }
    
    // Generate filename
    $filename = 'dmarc_reports_' . date('Y-m-d_H-i-s') . '.csv';
    
    // Set CSV headers
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, must-revalidate');
    header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
    
    // Create CSV output
    $output = fopen('php://output', 'w');
    
    // Write CSV headers
    $headers = [
        'Report ID',
        'Domain',
        'Reporting Organization',
        'Begin Time',
        'End Time',
        'Policy',
        'Subdomain Policy',
        'Policy Percentage',
        'Total Messages',
        'None (No Action)',
        'Quarantine',
        'Reject',
        'DKIM Aligned',
        'SPF Aligned',
        'Auth Failures',
        'Failure Rate (%)',
        'Read Status',
    ];
    
    fputcsv($output, $headers);
    
    // Write data rows
    while ($row = $result->fetch_assoc()) {
        $failure_rate = $row['total_messages'] > 0 ? 
            round(($row['auth_failures'] / $row['total_messages']) * 100, 2) : 0;
        
        $csv_row = [
            $row['report_id'],
            $row['domain'],
            $row['reporting_org'],
            $row['begin_time'],
            $row['end_time'],
            strtoupper($row['policy']),
            strtoupper($row['subdomain_policy'] ?? ''),
            $row['policy_percentage'] ?? '',
            $row['total_messages'],
            $row['none_messages'],
            $row['quarantine_messages'],
            $row['reject_messages'],
            $row['dkim_aligned'],
            $row['spf_aligned'],
            $row['auth_failures'],
            $failure_rate,
            $row['read_status'] ? 'Read' : 'Unread'
        ];
        
        fputcsv($output, $csv_row);
    }
    
    fclose($output);
    
    // Log the export activity
    $filter_description = [];
    if ($period > 0) $filter_description[] = "last {$period} days";
    if (!empty($domain_filter)) $filter_description[] = "domain: {$domain_filter}";
    if (!empty($status_filter)) $filter_description[] = "status: {$status_filter}";
    
    $details = 'Exported reports to CSV';
    if (!empty($filter_description)) {
        $details .= ' (filters: ' . implode(', ', $filter_description) . ')';
    }
    
    logAdminActivity(
        $_SESSION['admin_id'],
        'export_reports',
        'system',
        0,
        $details,
        $filename
    );
    
} catch (Exception $e) {
    // Handle errors by redirecting back with error message
    header('Location: /reports/?error=' . urlencode('Export failed: ' . $e->getMessage()));
    exit();
}
?>
