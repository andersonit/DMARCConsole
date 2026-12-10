<?php
require_once '../inc/bootstrap.php';
requireAdminAuth();

// Phase 3.6: the activity log covers every admin's actions and is
// system-tier — restricted to super_admin ('manage_settings' is held
// only by super_admin under the unified role map in admin_auth.php).
// Previously login-only (Phase 3.4 audit, Finding 5).
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

$page_title = 'Activity Log';
$page_header = 'Activity Log';
$page_description = 'View system and admin activity logs';

// Handle filters
$limit = (int)($_GET['limit'] ?? 50);
$offset = (int)($_GET['offset'] ?? 0);
$admin_filter = $_GET['admin'] ?? '';
$action_filter = $_GET['action'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Build WHERE clause
$where_conditions = [];
$params = [];

if ($admin_filter) {
    $where_conditions[] = "admin_id = ?";
    $params[] = $admin_filter;
}

if ($action_filter) {
    $where_conditions[] = "action LIKE ?";
    $params[] = "%$action_filter%";
}

if ($date_from) {
    $where_conditions[] = "created_at >= ?";
    $params[] = $date_from . ' 00:00:00';
}

if ($date_to) {
    $where_conditions[] = "created_at <= ?";
    $params[] = $date_to . ' 23:59:59';
}

$where_clause = $where_conditions ? 'WHERE ' . implode(' AND ', $where_conditions) : '';

// Get total count
$count_sql = "SELECT COUNT(*) FROM admin_activity_log $where_clause";
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute($params);
$total_count = $count_stmt->fetchColumn();

// Get logs
$sql = "SELECT aal.*, au.username, au.first_name, au.last_name 
        FROM admin_activity_log aal 
        LEFT JOIN admin_users au ON aal.admin_id = au.id 
        $where_clause 
        ORDER BY aal.created_at DESC 
        LIMIT ? OFFSET ?";

$params[] = $limit;
$params[] = $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Get admin users for filter
$admin_users_sql = "SELECT id, username, first_name, last_name FROM admin_users ORDER BY username";
$admin_users = $pdo->query($admin_users_sql)->fetchAll();

// Get unique actions for filter
$actions_sql = "SELECT DISTINCT action FROM admin_activity_log ORDER BY action";
$actions = $pdo->query($actions_sql)->fetchAll(PDO::FETCH_COLUMN);

// Pagination
$total_pages = ceil($total_count / $limit);
$current_page = floor($offset / $limit) + 1;

include '../inc/header.php';
?>

<div class="row mb-4">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Filters</h5>
            </div>
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-3">
                        <label for="admin" class="form-label">Admin User</label>
                        <select name="admin" id="admin" class="form-select">
                            <option value="">All Admins</option>
                            <?php foreach ($admin_users as $user): ?>
                                <option value="<?php echo $user['id']; ?>" 
                                        <?php echo $admin_filter == $user['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($user['username'] . ' (' . $user['first_name'] . ' ' . $user['last_name'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-3">
                        <label for="action" class="form-label">Action</label>
                        <select name="action" id="action" class="form-select">
                            <option value="">All Actions</option>
                            <?php foreach ($actions as $action): ?>
                                <option value="<?php echo htmlspecialchars($action); ?>" 
                                        <?php echo $action_filter == $action ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($action); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-2">
                        <label for="date_from" class="form-label">From Date</label>
                        <input type="date" name="date_from" id="date_from" class="form-control" 
                               value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    
                    <div class="col-md-2">
                        <label for="date_to" class="form-label">To Date</label>
                        <input type="date" name="date_to" id="date_to" class="form-control" 
                               value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    
                    <div class="col-md-2">
                        <label for="limit" class="form-label">Results per page</label>
                        <select name="limit" id="limit" class="form-select">
                            <option value="25" <?php echo $limit == 25 ? 'selected' : ''; ?>>25</option>
                            <option value="50" <?php echo $limit == 50 ? 'selected' : ''; ?>>50</option>
                            <option value="100" <?php echo $limit == 100 ? 'selected' : ''; ?>>100</option>
                            <option value="200" <?php echo $limit == 200 ? 'selected' : ''; ?>>200</option>
                        </select>
                    </div>
                    
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="activity.php" class="btn btn-secondary">Clear Filters</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">Activity Log</h5>
                <span class="badge bg-secondary"><?php echo number_format($total_count); ?> entries</span>
            </div>
            
            <div class="card-body p-0">
                <?php if (empty($logs)): ?>
                    <div class="text-center p-4">
                        <i class="bi bi-clipboard-data fs-1 text-muted"></i>
                        <p class="text-muted mt-2">No activity logs found matching your criteria.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Date/Time</th>
                                    <th>Admin User</th>
                                    <th>Action</th>
                                    <th>Resource</th>
                                    <th>IP Address</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($logs as $log): ?>
                                    <tr>
                                        <td>
                                            <span class="fw-medium"><?php echo date('M j, Y', strtotime($log['created_at'])); ?></span><br>
                                            <small class="text-muted"><?php echo date('g:i A', strtotime($log['created_at'])); ?></small>
                                        </td>
                                        <td>
                                            <?php if ($log['username']): ?>
                                                <span class="fw-medium"><?php echo htmlspecialchars($log['username']); ?></span><br>
                                                <small class="text-muted"><?php echo htmlspecialchars($log['first_name'] . ' ' . $log['last_name']); ?></small>
                                            <?php else: ?>
                                                <span class="text-muted">System</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            $action_color = match(true) {
                                                str_contains($log['action'], 'login') => 'success',
                                                str_contains($log['action'], 'logout') => 'info',
                                                str_contains($log['action'], 'create') => 'primary',
                                                str_contains($log['action'], 'update') => 'warning',
                                                str_contains($log['action'], 'delete') => 'danger',
                                                default => 'secondary'
                                            };
                                            ?>
                                            <span class="badge bg-<?php echo $action_color; ?>">
                                                <?php echo htmlspecialchars($log['action']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($log['resource_type'] && $log['resource_id']): ?>
                                                <span class="fw-medium"><?php echo htmlspecialchars($log['resource_type']); ?></span><br>
                                                <small class="text-muted">ID: <?php echo htmlspecialchars($log['resource_id']); ?></small>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <code class="small"><?php echo htmlspecialchars($log['ip_address'] ?? 'Unknown'); ?></code>
                                        </td>
                                        <td>
                                            <?php if ($log['details']): ?>
                                                <button class="btn btn-sm btn-outline-secondary" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#detailsModal" 
                                                        data-details="<?php echo htmlspecialchars($log['details']); ?>"
                                                        data-action="<?php echo htmlspecialchars($log['action']); ?>"
                                                        data-time="<?php echo htmlspecialchars($log['created_at']); ?>">
                                                    View Details
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                        <div class="card-footer">
                            <nav aria-label="Activity log pagination">
                                <ul class="pagination mb-0">
                                    <?php if ($current_page > 1): ?>
                                        <li class="page-item">
                                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['offset' => ($current_page - 2) * $limit])); ?>">
                                                Previous
                                            </a>
                                        </li>
                                    <?php endif; ?>
                                    
                                    <?php
                                    $start_page = max(1, $current_page - 2);
                                    $end_page = min($total_pages, $current_page + 2);
                                    
                                    for ($i = $start_page; $i <= $end_page; $i++):
                                    ?>
                                        <li class="page-item <?php echo $i == $current_page ? 'active' : ''; ?>">
                                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['offset' => ($i - 1) * $limit])); ?>">
                                                <?php echo $i; ?>
                                            </a>
                                        </li>
                                    <?php endfor; ?>
                                    
                                    <?php if ($current_page < $total_pages): ?>
                                        <li class="page-item">
                                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['offset' => $current_page * $limit])); ?>">
                                                Next
                                            </a>
                                        </li>
                                    <?php endif; ?>
                                </ul>
                            </nav>
                            
                            <div class="mt-2 text-muted small">
                                Showing <?php echo number_format($offset + 1); ?> to <?php echo number_format(min($offset + $limit, $total_count)); ?> 
                                of <?php echo number_format($total_count); ?> entries
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Details Modal -->
<div class="modal fade" id="detailsModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Activity Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <strong>Action:</strong> <span id="modalAction"></span>
                </div>
                <div class="mb-3">
                    <strong>Time:</strong> <span id="modalTime"></span>
                </div>
                <div>
                    <strong>Details:</strong>
                    <pre id="modalDetails" class="mt-2 p-3 bg-light rounded"></pre>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const detailsModal = document.getElementById('detailsModal');
    
    detailsModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        const details = button.getAttribute('data-details');
        const action = button.getAttribute('data-action');
        const time = button.getAttribute('data-time');
        
        document.getElementById('modalDetails').textContent = details;
        document.getElementById('modalAction').textContent = action;
        document.getElementById('modalTime').textContent = new Date(time).toLocaleString();
    });
});
</script>

<?php include '../inc/footer.php'; ?>
