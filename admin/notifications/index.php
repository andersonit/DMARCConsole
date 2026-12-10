<?php
require_once '../inc/bootstrap.php';
requireAdminAuth();
requireCSRFToken();

$page_title = 'Notifications';
$page_header = 'Notifications';
$page_description = 'View and manage system notifications';

// Handle actions
if (($_POST['action'] ?? '') === 'mark_read') {
    $notification_id = (int)$_POST['notification_id'];
    $stmt = $pdo->prepare("UPDATE admin_notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND admin_id = ?");
    $stmt->execute([$notification_id, getCurrentAdminId()]);
    setAdminAlert('Notification marked as read.', 'success');
    header('Location: /notifications/');
    exit;
}

if (($_POST['action'] ?? '') === 'mark_all_read') {
    $stmt = $pdo->prepare("UPDATE admin_notifications SET is_read = 1, read_at = NOW() WHERE admin_id = ? AND is_read = 0");
    $stmt->execute([getCurrentAdminId()]);
    setAdminAlert('All notifications marked as read.', 'success');
    header('Location: /notifications/');
    exit;
}

if (($_POST['action'] ?? '') === 'delete') {
    $notification_id = (int)$_POST['notification_id'];
    $stmt = $pdo->prepare("DELETE FROM admin_notifications WHERE id = ? AND admin_id = ?");
    $stmt->execute([$notification_id, getCurrentAdminId()]);
    setAdminAlert('Notification deleted.', 'success');
    header('Location: /notifications/');
    exit;
}

// Get notifications
$limit = (int)($_GET['limit'] ?? 25);
$offset = (int)($_GET['offset'] ?? 0);
$filter = $_GET['filter'] ?? 'all'; // all, unread, read

$where_conditions = ["admin_id = ?"];
$params = [getCurrentAdminId()];

if ($filter === 'unread') {
    $where_conditions[] = "is_read = 0";
} elseif ($filter === 'read') {
    $where_conditions[] = "is_read = 1";
}

$where_clause = 'WHERE ' . implode(' AND ', $where_conditions);

// Get total count
$count_sql = "SELECT COUNT(*) FROM admin_notifications $where_clause";
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute($params);
$total_count = $count_stmt->fetchColumn();

// Get notifications
$sql = "SELECT * FROM admin_notifications $where_clause ORDER BY created_at DESC LIMIT ? OFFSET ?";
$params[] = $limit;
$params[] = $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$notifications = $stmt->fetchAll();

// Get unread count
$unread_stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_notifications WHERE admin_id = ? AND is_read = 0");
$unread_stmt->execute([getCurrentAdminId()]);
$unread_count = $unread_stmt->fetchColumn();

// Pagination
$total_pages = ceil($total_count / $limit);
$current_page = floor($offset / $limit) + 1;

include '../inc/header.php';
?>

<div class="row mb-4">
    <div class="col-md-12">
        <div class="d-flex justify-content-between align-items-center">
            <div class="d-flex gap-2">
                <a href="?filter=all" class="btn btn-outline-primary <?php echo $filter === 'all' ? 'active' : ''; ?>">
                    All (<?php echo $total_count; ?>)
                </a>
                <a href="?filter=unread" class="btn btn-outline-warning <?php echo $filter === 'unread' ? 'active' : ''; ?>">
                    Unread (<?php echo $unread_count; ?>)
                </a>
                <a href="?filter=read" class="btn btn-outline-success <?php echo $filter === 'read' ? 'active' : ''; ?>">
                    Read (<?php echo $total_count - $unread_count; ?>)
                </a>
            </div>
            
            <?php if ($unread_count > 0): ?>
                <form method="POST" class="d-inline">
                    <?php echo csrfTokenField(); ?>
                    <input type="hidden" name="action" value="mark_all_read">
                    <button type="submit" class="btn btn-success btn-sm" 
                            onclick="return confirm('Mark all notifications as read?')">
                        <i class="bi bi-check-all"></i> Mark All Read
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-12">
        <div class="card">
            <div class="card-body p-0">
                <?php if (empty($notifications)): ?>
                    <div class="text-center p-5">
                        <i class="bi bi-bell-slash fs-1 text-muted"></i>
                        <h5 class="mt-3 text-muted">No notifications found</h5>
                        <p class="text-muted">
                            <?php if ($filter === 'unread'): ?>
                                You have no unread notifications.
                            <?php elseif ($filter === 'read'): ?>
                                You have no read notifications.
                            <?php else: ?>
                                You have no notifications yet.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($notifications as $notification): ?>
                            <div class="list-group-item <?php echo !$notification['is_read'] ? 'list-group-item-light border-start border-4 border-primary' : ''; ?>">
                                <div class="d-flex w-100 justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <div class="d-flex align-items-center mb-2">
                                            <?php
                                            $icon_class = match($notification['type']) {
                                                'info' => 'bi-info-circle text-info',
                                                'success' => 'bi-check-circle text-success',
                                                'warning' => 'bi-exclamation-triangle text-warning',
                                                'error' => 'bi-x-circle text-danger',
                                                'system' => 'bi-gear text-secondary',
                                                default => 'bi-bell text-primary'
                                            };
                                            ?>
                                            <i class="<?php echo $icon_class; ?> me-2"></i>
                                            <h6 class="mb-0 <?php echo !$notification['is_read'] ? 'fw-bold' : ''; ?>">
                                                <?php echo htmlspecialchars($notification['title']); ?>
                                            </h6>
                                            <?php if (!$notification['is_read']): ?>
                                                <span class="badge bg-primary ms-2">New</span>
                                            <?php endif; ?>
                                        </div>
                                        
                                        <p class="mb-2 text-muted">
                                            <?php echo nl2br(htmlspecialchars($notification['message'])); ?>
                                        </p>
                                        
                                        <?php if ($notification['action_url']): ?>
                                            <a href="<?php echo htmlspecialchars($notification['action_url']); ?>" 
                                               class="btn btn-sm btn-outline-primary">
                                                <?php echo htmlspecialchars($notification['action_text'] ?: 'View'); ?>
                                            </a>
                                        <?php endif; ?>
                                        
                                        <small class="text-muted d-block mt-2">
                                            <?php echo formatTimeAgo($notification['created_at']); ?>
                                            <?php if ($notification['is_read']): ?>
                                                • Read <?php echo formatTimeAgo($notification['read_at']); ?>
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                    
                                    <div class="ms-3 d-flex gap-1 align-items-start">
                                        <?php if (!$notification['is_read']): ?>
                                            <form method="POST" class="d-inline">
                                                <?php echo csrfTokenField(); ?>
                                                <input type="hidden" name="action" value="mark_read">
                                                <input type="hidden" name="notification_id" value="<?php echo $notification['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Mark as Read">
                                                    <i class="bi bi-check"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="POST" class="d-inline">
                                            <?php echo csrfTokenField(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="notification_id" value="<?php echo $notification['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"
                                                    onclick="return confirm('Delete this notification?')">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                        <div class="card-footer">
                            <nav aria-label="Notifications pagination">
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

<?php include '../inc/footer.php'; ?>
