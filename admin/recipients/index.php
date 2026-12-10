<?php
/**
 * Admin Recipient Management - List Recipients
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('manage_recipients')) {
    header('Location: /403.php');
    exit();
}

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action']) && isset($_POST['selected_recipients'])) {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
        $error_message = 'Invalid security token. Please try again.';
    } else {
        $bulk_action = $_POST['bulk_action'];
        $selected_recipients = array_map('intval', $_POST['selected_recipients']);
        $success_count = 0;
        
        if (!empty($selected_recipients)) {
            $placeholders = implode(',', array_fill(0, count($selected_recipients), '?'));
            
            try {
                switch ($bulk_action) {
                    case 'enable':
                        $stmt = $conn->prepare("UPDATE dmarc_recipients SET enabled = 1, updated_time = NOW() WHERE id IN ($placeholders)");
                        $stmt->bind_param(str_repeat('i', count($selected_recipients)), ...$selected_recipients);
                        $stmt->execute();
                        $success_count = $stmt->affected_rows;
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_enable_recipients',
                            'recipient',
                            null,
                            ['recipient_ids' => $selected_recipients, 'count' => $success_count],
                            null
                        );
                        
                        $success_message = "Successfully enabled $success_count recipient(s).";
                        break;
                        
                    case 'disable':
                        $stmt = $conn->prepare("UPDATE dmarc_recipients SET enabled = 0, updated_time = NOW() WHERE id IN ($placeholders)");
                        $stmt->bind_param(str_repeat('i', count($selected_recipients)), ...$selected_recipients);
                        $stmt->execute();
                        $success_count = $stmt->affected_rows;
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_disable_recipients',
                            'recipient',
                            null,
                            ['recipient_ids' => $selected_recipients, 'count' => $success_count],
                            null
                        );
                        
                        $success_message = "Successfully disabled $success_count recipient(s).";
                        break;
                        
                    case 'verify':
                        $stmt = $conn->prepare("UPDATE dmarc_recipients SET verified = 1, email_verified_at = NOW(), updated_time = NOW() WHERE id IN ($placeholders)");
                        $stmt->bind_param(str_repeat('i', count($selected_recipients)), ...$selected_recipients);
                        $stmt->execute();
                        $success_count = $stmt->affected_rows;
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_verify_recipients',
                            'recipient',
                            null,
                            ['recipient_ids' => $selected_recipients, 'count' => $success_count],
                            null
                        );
                        
                        $success_message = "Successfully verified $success_count recipient(s).";
                        break;
                        
                    case 'delete':
                        if (hasAdminPermission('delete_recipients')) {
                            // Delete the recipients' domain selections
                            $stmt = $conn->prepare("DELETE FROM dmarc_recipient_domains WHERE recipient_id IN ($placeholders)");
                            $stmt->bind_param(str_repeat('i', count($selected_recipients)), ...$selected_recipients);
                            $stmt->execute();
                            $stmt->close();

                            // Delete recipients
                            $stmt = $conn->prepare("DELETE FROM dmarc_recipients WHERE id IN ($placeholders)");
                            $stmt->bind_param(str_repeat('i', count($selected_recipients)), ...$selected_recipients);
                            $stmt->execute();
                            $success_count = $stmt->affected_rows;
                            
                            logAdminActivity(
                                getCurrentAdmin()['id'],
                                'bulk_delete_recipients',
                                'recipient',
                                null,
                                ['recipient_ids' => $selected_recipients, 'count' => $success_count],
                                null
                            );
                            
                            $success_message = "Successfully deleted $success_count recipient(s).";
                        } else {
                            $error_message = 'You do not have permission to delete recipients.';
                        }
                        break;
                }
            } catch (Exception $e) {
                $error_message = 'Error performing bulk action: ' . $e->getMessage();
            }
        } else {
            $error_message = 'No recipients selected for bulk action.';
        }
    }
}

// Success message passed back via redirect (e.g. a recipient deleted from its edit page,
// or from this list via the same handler)
if (isset($_GET['success'])) {
    $success_message = $_GET['success'];
}

// Get filter parameters
$search = trim($_GET['search'] ?? '');
$status_filter = $_GET['status'] ?? '';
$verified_filter = $_GET['verified'] ?? '';
$frequency_filter = $_GET['frequency'] ?? '';

// Pagination
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 25;
$offset = ($page - 1) * $per_page;

// Build query
$where_conditions = ['1=1'];
$params = [];
$param_types = '';

if (!empty($search)) {
    $where_conditions[] = '(u.email LIKE ? OR u.recipient_name LIKE ?)';
    $params[] = "%$search%";
    $params[] = "%$search%";
    $param_types .= 'ss';
}

if ($status_filter !== '') {
    $where_conditions[] = 'u.enabled = ?';
    $params[] = intval($status_filter);
    $param_types .= 'i';
}

if ($verified_filter !== '') {
    $where_conditions[] = 'u.verified = ?';
    $params[] = intval($verified_filter);
    $param_types .= 'i';
}

if (!empty($frequency_filter)) {
    $where_conditions[] = 'u.report_frequency = ?';
    $params[] = $frequency_filter;
    $param_types .= 's';
}

$where_clause = implode(' AND ', $where_conditions);

// Get total count
$count_query = "
    SELECT COUNT(*) as total
    FROM dmarc_recipients u
    WHERE $where_clause
";

if (!empty($params)) {
    $count_stmt = $conn->prepare($count_query);
    $count_stmt->bind_param($param_types, ...$params);
    $count_stmt->execute();
    $total_recipients = $count_stmt->get_result()->fetch_assoc()['total'];
} else {
    $count_result = $conn->query($count_query);
    $total_recipients = $count_result->fetch_assoc()['total'];
}
$total_pages = ceil($total_recipients / $per_page);

// Get recipients (with each recipient's selected-domain count)
$query = "
    SELECT u.*,
        (SELECT COUNT(*) FROM dmarc_recipient_domains rd
         INNER JOIN dmarc_domains d ON d.id = rd.domain_id AND d.active = 1
         WHERE rd.recipient_id = u.id) AS domain_count
    FROM dmarc_recipients u
    WHERE $where_clause
    ORDER BY u.updated_time DESC, u.email ASC
    LIMIT ? OFFSET ?
";

$params[] = $per_page;
$params[] = $offset;
$param_types .= 'ii';

$stmt = $conn->prepare($query);
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$recipients = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get recipient statistics
$stats_query = "
    SELECT 
        COUNT(*) as total_recipients,
        SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) as enabled_recipients,
        SUM(CASE WHEN verified = 1 THEN 1 ELSE 0 END) as verified_recipients,
        SUM(CASE WHEN report_frequency = 'daily' THEN 1 ELSE 0 END) as daily_frequency,
        SUM(CASE WHEN report_frequency = 'weekly' THEN 1 ELSE 0 END) as weekly_frequency
    FROM dmarc_recipients
";
$stats_result = $conn->query($stats_query);
$stats = $stats_result->fetch_assoc();

// Total active monitored domains (for the per-recipient coverage badge)
$total_active_domains = intval($conn->query("SELECT COUNT(*) AS c FROM dmarc_domains WHERE active = 1")->fetch_assoc()['c']);

$page_title = 'All Recipients';
$page_header = 'Recipient Management';
$page_description = 'Manage summary report recipients';

include __DIR__ . '/../inc/header.php';
?>

<!-- Page Actions -->
<?php if (hasAdminPermission('create_recipients')): ?>
    <div class="d-flex justify-content-end mb-4">
        <a href="/recipients/create.php" class="btn btn-primary">
            <i class="bi bi-plus-circle me-2"></i>Add Recipient
        </a>
    </div>
<?php endif; ?>

<!-- Success/Error Messages -->
<?php if (isset($success_message)): ?>
    <div class="alert alert-success alert-dismissible fade show alert-auto-dismiss" role="alert">
        <i class="bi bi-check-circle me-2"></i>
        <?php echo htmlspecialchars($success_message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if (isset($error_message)): ?>
    <div class="alert alert-danger alert-dismissible fade show alert-auto-dismiss" role="alert">
        <i class="bi bi-exclamation-triangle me-2"></i>
        <?php echo htmlspecialchars($error_message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Statistics Cards -->
<div class="row mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card stats-card">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-primary me-3">
                        <i class="bi bi-people"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['total_recipients']); ?></div>
                        <div class="text-muted small">Total Recipients</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card stats-card">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-success me-3">
                        <i class="bi bi-check-circle"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['enabled_recipients']); ?></div>
                        <div class="text-muted small">Enabled</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card stats-card">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-info me-3">
                        <i class="bi bi-shield-check"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['verified_recipients']); ?></div>
                        <div class="text-muted small">Verified</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card stats-card">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-warning me-3">
                        <i class="bi bi-clock"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['daily_frequency']); ?></div>
                        <div class="text-muted small">Daily Reports</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Filters and Search -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-3">
                <label for="search" class="form-label">Search Recipients</label>
                <input type="text" class="form-control" id="search" name="search" 
                       value="<?php echo htmlspecialchars($search); ?>" 
                       placeholder="Email or name...">
            </div>
            
            <div class="col-md-2">
                <label for="status" class="form-label">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Status</option>
                    <option value="1" <?php echo $status_filter === '1' ? 'selected' : ''; ?>>Enabled</option>
                    <option value="0" <?php echo $status_filter === '0' ? 'selected' : ''; ?>>Disabled</option>
                </select>
            </div>
            
            <div class="col-md-2">
                <label for="verified" class="form-label">Verified</label>
                <select class="form-select" id="verified" name="verified">
                    <option value="">All</option>
                    <option value="1" <?php echo $verified_filter === '1' ? 'selected' : ''; ?>>Verified</option>
                    <option value="0" <?php echo $verified_filter === '0' ? 'selected' : ''; ?>>Unverified</option>
                </select>
            </div>
            
            <div class="col-md-2">
                <label for="frequency" class="form-label">Frequency</label>
                <select class="form-select" id="frequency" name="frequency">
                    <option value="">All</option>
                    <option value="daily" <?php echo $frequency_filter === 'daily' ? 'selected' : ''; ?>>Daily</option>
                    <option value="weekly" <?php echo $frequency_filter === 'weekly' ? 'selected' : ''; ?>>Weekly</option>
                </select>
            </div>
            
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary me-2">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <a href="/recipients/" class="btn btn-outline-secondary">
                    <i class="bi bi-x-circle me-1"></i>Clear
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Recipients Table -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="bi bi-people me-2"></i>
                Recipients (<?php echo number_format($total_recipients); ?>)
            </h5>
            
            <!-- Bulk Actions -->
            <form method="POST" id="bulkForm" class="d-flex align-items-center">
                <?php echo generateCSRFField(); ?>
                <select name="bulk_action" class="form-select form-select-sm me-2" style="width: auto;">
                    <option value="">Bulk Actions...</option>
                    <option value="enable">Enable</option>
                    <option value="disable">Disable</option>
                    <option value="verify">Mark Verified</option>
                    <?php if (hasAdminPermission('delete_recipients')): ?>
                        <option value="delete">Delete</option>
                    <?php endif; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary" onclick="return confirmBulkAction()">
                    Apply
                </button>
            </form>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (empty($recipients)): ?>
            <div class="text-center py-5">
                <i class="bi bi-people text-muted" style="font-size: 3rem;"></i>
                <h5 class="text-muted mt-3">No recipients found</h5>
                <p class="text-muted">No recipients match your current filters.</p>
                <?php if (hasAdminPermission('create_recipients')): ?>
                    <a href="/recipients/create.php" class="btn btn-primary">
                        <i class="bi bi-plus-circle me-2"></i>Add First Recipient
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th width="40">
                                <input type="checkbox" class="form-check-input" id="selectAll">
                            </th>
                            <th>Recipient</th>
                            <th>Status</th>
                            <th>Verification</th>
                            <th>Frequency</th>
                            <th>Domains</th>
                            <th>Created</th>
                            <th width="120">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recipients as $recipient): ?>
                            <tr>
                                <td>
                                    <input type="checkbox" class="form-check-input recipient-checkbox" 
                                           name="selected_recipients[]" value="<?php echo $recipient['id']; ?>" form="bulkForm">
                                </td>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <i class="bi bi-person text-muted me-2"></i>
                                        <div>
                                            <strong><?php echo htmlspecialchars($recipient['email']); ?></strong>
                                            <?php if ($recipient['recipient_name']): ?>
                                                <br><small class="text-muted"><?php echo htmlspecialchars($recipient['recipient_name']); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($recipient['enabled']): ?>
                                        <span class="badge bg-success">Enabled</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Disabled</span>
                                    <?php endif; ?>
                                </td>
                                
                                <td>
                                    <?php if ($recipient['verified']): ?>
                                        <span class="badge bg-success">
                                            <i class="bi bi-check-circle me-1"></i>Verified
                                        </span>
                                        <?php if ($recipient['email_verified_at']): ?>
                                            <br><small class="text-muted"><?php echo date('M j, Y', strtotime($recipient['email_verified_at'])); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-warning">
                                            <i class="bi bi-clock me-1"></i>Pending
                                        </span>
                                    <?php endif; ?>
                                </td>
                                
                                <td>
                                    <span class="badge bg-<?php echo $recipient['report_frequency'] === 'daily' ? 'primary' : 'secondary'; ?>">
                                        <?php echo ucfirst($recipient['report_frequency']); ?>
                                    </span>
                                </td>
                                
                                <td>
                                    <?php if ($total_active_domains > 0 && $recipient['domain_count'] >= $total_active_domains): ?>
                                        <span class="badge bg-info">All domains</span>
                                    <?php elseif ($recipient['domain_count'] == 0): ?>
                                        <span class="badge bg-secondary">No domains</span>
                                    <?php else: ?>
                                        <span class="badge bg-info"><?php echo $recipient['domain_count']; ?> of <?php echo $total_active_domains; ?> domains</span>
                                    <?php endif; ?>
                                </td>
                                
                                <td>
                                    <small class="text-muted">
                                        <?php echo date('M j, Y', strtotime($recipient['created_time'])); ?>
                                        <br><?php echo date('g:i A', strtotime($recipient['created_time'])); ?>
                                    </small>
                                </td>
                                
                                <td>
                                    <div class="btn-group btn-group-sm">
                                        <a href="/recipients/edit.php?id=<?php echo $recipient['id']; ?>" 
                                           class="btn btn-outline-primary" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        
                                        <?php if (hasAdminPermission('delete_recipients')): ?>
                                        <form method="POST" action="/recipients/edit.php?id=<?php echo $recipient['id']; ?>" class="d-inline" onsubmit="return confirm('Delete this recipient? This permanently removes the recipient and their domain selections for summary reports. This action cannot be undone.');">
                                            <?php echo generateCSRFField(); ?>
                                            <input type="hidden" name="action" value="delete_recipient">
                                            <button type="submit" class="btn btn-outline-danger" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    
    <!-- Pagination -->
    <?php if ($total_pages > 1): ?>
        <div class="card-footer">
            <nav aria-label="Recipients pagination">
                <ul class="pagination pagination-sm justify-content-center mb-0">
                    <?php if ($page > 1): ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">
                                <i class="bi bi-chevron-left"></i>
                            </a>
                        </li>
                    <?php endif; ?>
                    
                    <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                        <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>">
                                <?php echo $i; ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                    
                    <?php if ($page < $total_pages): ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">
                                <i class="bi bi-chevron-right"></i>
                            </a>
                        </li>
                    <?php endif; ?>
                </ul>
            </nav>
            
            <div class="text-center mt-2">
                <small class="text-muted">
                    Showing <?php echo number_format($offset + 1); ?> to <?php echo number_format(min($offset + $per_page, $total_recipients)); ?> 
                    of <?php echo number_format($total_recipients); ?> recipients
                </small>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
// Select all functionality
document.getElementById('selectAll').addEventListener('change', function() {
    const checkboxes = document.querySelectorAll('.recipient-checkbox');
    checkboxes.forEach(checkbox => {
        checkbox.checked = this.checked;
    });
});

// Update select all when individual checkboxes change
document.querySelectorAll('.recipient-checkbox').forEach(checkbox => {
    checkbox.addEventListener('change', function() {
        const allCheckboxes = document.querySelectorAll('.recipient-checkbox');
        const checkedBoxes = document.querySelectorAll('.recipient-checkbox:checked');
        const selectAll = document.getElementById('selectAll');
        
        if (checkedBoxes.length === 0) {
            selectAll.indeterminate = false;
            selectAll.checked = false;
        } else if (checkedBoxes.length === allCheckboxes.length) {
            selectAll.indeterminate = false;
            selectAll.checked = true;
        } else {
            selectAll.indeterminate = true;
        }
    });
});

// Confirm bulk actions
function confirmBulkAction() {
    const selectedRecipients = document.querySelectorAll('.recipient-checkbox:checked');
    const action = document.querySelector('select[name="bulk_action"]').value;
    
    if (!action) {
        alert('Please select a bulk action.');
        return false;
    }
    
    if (selectedRecipients.length === 0) {
        alert('Please select at least one recipient.');
        return false;
    }
    
    let message = `Are you sure you want to ${action} ${selectedRecipients.length} recipient(s)?`;
    
    if (action === 'delete') {
        message = `WARNING: This will permanently delete ${selectedRecipients.length} recipient(s) and all domain assignments. This action cannot be undone. Are you sure?`;
    }
    
    return confirm(message);
}

</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
