<?php
/**
 * AJAX endpoint to get unread report count
 */

require_once __DIR__ . '/../inc/bootstrap.php';

header('Content-Type: application/json');

// Check permissions
if (!isAdminLoggedIn() || !hasAdminPermission('view_reports')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied']);
    exit();
}

try {
    // Get unread count
        
    $where_conditions = ['(r.seen = 0 OR r.seen IS NULL)'];
    $params = [];
    $param_types = '';
    
    $where_clause = 'WHERE ' . implode(' AND ', $where_conditions);
    
    $count_query = "
        SELECT COUNT(DISTINCT r.id) as unread_count
        FROM dmarc_reports r
        JOIN dmarc_domains dd ON r.domain_id = dd.id
        {$where_clause}
    ";
    
    if (!empty($params)) {
        $count_stmt = $conn->prepare($count_query);
        $count_stmt->bind_param($param_types, ...$params);
        $count_stmt->execute();
        $result = $count_stmt->get_result();
    } else {
        $result = $conn->query($count_query);
    }
    
    $count_data = $result->fetch_assoc();
    
    echo json_encode([
        'success' => true,
        'unread_count' => intval($count_data['unread_count'])
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>
