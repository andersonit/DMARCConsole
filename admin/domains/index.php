<?php
/**
 * Admin Domain Management - All Domains Overview
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/dns_check_functions.php';

// Compact Pass/Fail pill for one DNS check column on the domains list.
// null = that check has never run for this domain.
function dnsStatusPill($status): string
{
    if ($status === null) {
        return '<span class="badge bg-secondary">Not checked</span>';
    }
    return $status
        ? '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Pass</span>'
        : '<span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Fail</span>';
}


// Check permissions
requireAdminLogin();
if (!hasAdminPermission('manage_domains')) {
    header('Location: /403.php');
    exit();
}

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action']) && isset($_POST['selected_domains'])) {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
        $error_message = 'Invalid security token. Please try again.';
    } else {
        $bulk_action = $_POST['bulk_action'];
        $selected_domains = array_map('intval', $_POST['selected_domains']);
        $success_count = 0;
        
        if (!empty($selected_domains)) {
            $placeholders = implode(',', array_fill(0, count($selected_domains), '?'));
            
            try {
                switch ($bulk_action) {
                    case 'activate':
                        $stmt = $conn->prepare("UPDATE dmarc_domains SET active = 1, updated_time = NOW() WHERE id IN ($placeholders)");
                        $stmt->bind_param(str_repeat('i', count($selected_domains)), ...$selected_domains);
                        $stmt->execute();
                        $success_count = $stmt->affected_rows;
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_activate_domains',
                            'domain',
                            null,
                            ['domain_ids' => $selected_domains, 'count' => $success_count]
                        );
                        
                        $success_message = "Successfully activated $success_count domain(s).";
                        break;
                        
                    case 'deactivate':
                        $stmt = $conn->prepare("UPDATE dmarc_domains SET active = 0, updated_time = NOW() WHERE id IN ($placeholders)");
                        $stmt->bind_param(str_repeat('i', count($selected_domains)), ...$selected_domains);
                        $stmt->execute();
                        $success_count = $stmt->affected_rows;
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_deactivate_domains',
                            'domain',
                            null,
                            ['domain_ids' => $selected_domains, 'count' => $success_count]
                        );
                        
                        $success_message = "Successfully deactivated $success_count domain(s).";
                        break;
                        
                    case 'dns_check':
                        // Run the shared checker for each selected domain
                        $report_address = getDmarcReportAddress($conn);
                        $fqdn_stmt = $conn->prepare("SELECT fqdn FROM dmarc_domains WHERE id = ?");
                        foreach ($selected_domains as $did) {
                            $fqdn_stmt->bind_param("i", $did);
                            $fqdn_stmt->execute();
                            $fqdn_row = $fqdn_stmt->get_result()->fetch_assoc();
                            if ($fqdn_row) {
                                runDomainDnsCheck($conn, $did, $fqdn_row['fqdn'], $report_address);
                                $success_count++;
                            }
                        }
                        $fqdn_stmt->close();
                        $success_message = "DNS check completed for " . $success_count . " domain(s).";
                        
                        logAdminActivity(
                            getCurrentAdmin()['id'],
                            'bulk_dns_check_domains',
                            'domain',
                            null,
                            ['domain_ids' => $selected_domains, 'count' => count($selected_domains)]
                        );
                        break;
                        
                    case 'delete':
                        if (hasAdminPermission('delete_domains')) {
                            // Delete related records first
                            $stmt = $conn->prepare("DELETE FROM dmarc_dns_status WHERE dom_id IN ($placeholders)");
                            $stmt->bind_param(str_repeat('i', count($selected_domains)), ...$selected_domains);
                            $stmt->execute();
                            
                            $stmt = $conn->prepare("DELETE FROM dmarc_reports WHERE domain_id IN ($placeholders)");
                            $stmt->bind_param(str_repeat('i', count($selected_domains)), ...$selected_domains);
                            $stmt->execute();
                            
                            $stmt = $conn->prepare("DELETE FROM dmarc_domains WHERE id IN ($placeholders)");
                            $stmt->bind_param(str_repeat('i', count($selected_domains)), ...$selected_domains);
                            $stmt->execute();
                            $success_count = $stmt->affected_rows;
                            
                            logAdminActivity(
                                getCurrentAdmin()['id'],
                                'bulk_delete_domains',
                                'domain',
                                null,
                                ['domain_ids' => $selected_domains, 'count' => $success_count]
                            );
                            
                            $success_message = "Successfully deleted $success_count domain(s).";
                        } else {
                            $error_message = 'You do not have permission to delete domains.';
                        }
                        break;
                }
            } catch (Exception $e) {
                $error_message = 'Error performing bulk action: ' . $e->getMessage();
            }
        } else {
            $error_message = 'No domains selected for bulk action.';
        }
    }
}

// Get filter parameters
$search = trim($_GET['search'] ?? '');
$status_filter = $_GET['status'] ?? '';
$dns_filter = $_GET['dns'] ?? '';

// Pagination
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 25;
$offset = ($page - 1) * $per_page;

// Build query
$where_conditions = ['1=1'];
$params = [];
$param_types = '';

if (!empty($search)) {
    $where_conditions[] = 'd.fqdn LIKE ?';
    $params[] = "%$search%";
    $param_types .= 's';
}

if ($status_filter !== '') {
    $where_conditions[] = 'd.active = ?';
    $params[] = intval($status_filter);
    $param_types .= 'i';
}

if (!empty($dns_filter)) {
    if ($dns_filter === 'healthy') {
        $where_conditions[] = 'dns.spf_status = 1 AND dns.dkim_status = 1 AND dns.dmarc_status = 1';
    } elseif ($dns_filter === 'issues') {
        $where_conditions[] = '(dns.spf_status = 0 OR dns.dkim_status = 0 OR dns.dmarc_status = 0)';
    } elseif ($dns_filter === 'unchecked') {
        $where_conditions[] = 'dns.dns_last_checked IS NULL';
    }
}

$where_clause = implode(' AND ', $where_conditions);

// Get total count
$count_query = "
    SELECT COUNT(*) as total
    FROM dmarc_domains d
    LEFT JOIN dmarc_dns_status dns ON d.id = dns.dom_id
    WHERE $where_clause
";

if (!empty($params)) {
    $count_stmt = $conn->prepare($count_query);
    $count_stmt->bind_param($param_types, ...$params);
    $count_stmt->execute();
    $total_domains = $count_stmt->get_result()->fetch_assoc()['total'];
} else {
    $count_result = $conn->query($count_query);
    $total_domains = $count_result->fetch_assoc()['total'];
}
$total_pages = ceil($total_domains / $per_page);

// Get domains
$query = "
    SELECT d.*,
           dns.dns_status, dns.dns_last_checked, dns.spf_status, dns.dkim_status, dns.dmarc_status, dns.tlsrpt_status, dns.mtasts_status,
           dns.spf_rec, dns.dkim_rec, dns.dmarc_rec,
           (SELECT COUNT(*) FROM dmarc_reports WHERE domain_id = d.id AND DATE(loaded_time) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) as reports_30_days
    FROM dmarc_domains d
    LEFT JOIN dmarc_dns_status dns ON d.id = dns.dom_id
    WHERE $where_clause
    ORDER BY d.updated_time DESC, d.fqdn ASC
    LIMIT ? OFFSET ?
";

$params[] = $per_page;
$params[] = $offset;
$param_types .= 'ii';

$stmt = $conn->prepare($query);
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$domains = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get domain statistics
$stats_query = "
    SELECT 
        COUNT(*) as total_domains,
        SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END) as active_domains,
        SUM(CASE WHEN dns.spf_status = 1 AND dns.dkim_status = 1 AND dns.dmarc_status = 1 THEN 1 ELSE 0 END) as healthy_domains,
        SUM(CASE WHEN (SELECT COUNT(*) FROM dmarc_reports WHERE domain_id = d.id AND DATE(loaded_time) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) > 0 THEN 1 ELSE 0 END) as domains_with_reports
    FROM dmarc_domains d
    LEFT JOIN dmarc_dns_status dns ON d.id = dns.dom_id
";
$stats_result = $conn->query($stats_query);
$stats = $stats_result->fetch_assoc();

$page_title = 'All Domains';
$page_header = 'Domain Management';
$page_description = 'Manage all monitored domains';

include __DIR__ . '/../inc/header.php';
?>

<!-- Page Actions -->
<?php if (hasAdminPermission('create_domains')): ?>
    <div class="d-flex justify-content-end mb-4">
        <a href="/domains/create.php" class="btn btn-primary">
            <i class="bi bi-plus-circle me-2"></i>Add Domain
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
                        <i class="bi bi-globe"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['total_domains']); ?></div>
                        <div class="text-muted small">Total Domains</div>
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
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['active_domains']); ?></div>
                        <div class="text-muted small">Active Domains</div>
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
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['healthy_domains']); ?></div>
                        <div class="text-muted small">DNS Healthy</div>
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
                        <i class="bi bi-file-text"></i>
                    </div>
                    <div>
                        <div class="fs-5 fw-bold"><?php echo number_format($stats['domains_with_reports']); ?></div>
                        <div class="text-muted small">With Reports</div>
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
                <label for="search" class="form-label">Search Domains</label>
                <input type="text" class="form-control" id="search" name="search" 
                       value="<?php echo htmlspecialchars($search); ?>" 
                       placeholder="Domain name...">
            </div>
            
            <div class="col-md-2">
                <label for="status" class="form-label">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Status</option>
                    <option value="1" <?php echo $status_filter === '1' ? 'selected' : ''; ?>>Active</option>
                    <option value="0" <?php echo $status_filter === '0' ? 'selected' : ''; ?>>Inactive</option>
                </select>
            </div>
            
            <div class="col-md-2">
                <label for="dns" class="form-label">DNS Status</label>
                <select class="form-select" id="dns" name="dns">
                    <option value="">All DNS</option>
                    <option value="healthy" <?php echo $dns_filter === 'healthy' ? 'selected' : ''; ?>>Healthy</option>
                    <option value="issues" <?php echo $dns_filter === 'issues' ? 'selected' : ''; ?>>Issues</option>
                    <option value="unchecked" <?php echo $dns_filter === 'unchecked' ? 'selected' : ''; ?>>Unchecked</option>
                </select>
            </div>
            
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary me-2">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
                <a href="/domains/" class="btn btn-outline-secondary">
                    <i class="bi bi-x-circle me-1"></i>Clear
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Domains Table -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="bi bi-globe me-2"></i>
                Domains (<?php echo number_format($total_domains); ?>)
            </h5>
            
            <!-- Bulk Actions -->
            <form method="POST" id="bulkForm" class="d-flex align-items-center">
                <?php echo generateCSRFField(); ?>
                <select name="bulk_action" class="form-select form-select-sm me-2" style="width: auto;">
                    <option value="">Bulk Actions...</option>
                    <option value="activate">Activate</option>
                    <option value="deactivate">Deactivate</option>
                    <option value="dns_check">DNS Check</option>
                    <?php if (hasAdminPermission('delete_domains')): ?>
                        <option value="delete">Delete</option>
                    <?php endif; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-light" onclick="return confirmBulkAction()">
                    Apply
                </button>
            </form>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (empty($domains)): ?>
            <div class="text-center py-5">
                <i class="bi bi-globe text-muted" style="font-size: 3rem;"></i>
                <h5 class="text-muted mt-3">No domains found</h5>
                <p class="text-muted">No domains match your current filters.</p>
                <?php if (hasAdminPermission('create_domains')): ?>
                    <a href="/domains/create.php" class="btn btn-primary">
                        <i class="bi bi-plus-circle me-2"></i>Add First Domain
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
                            <th>Domain</th>
                            <th>Status</th>
                            <th class="text-center">SPF</th>
                            <th class="text-center">DKIM</th>
                            <th class="text-center">DMARC</th>
                            <th class="text-center">TLS-RPT</th>
                            <th class="text-center">MTA-STS</th>
                            <th>Reports (30d)</th>
                            <th>Last Check</th>
                            <th width="120">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($domains as $domain): ?>
                            <tr>
                                <td>
                                    <input type="checkbox" class="form-check-input domain-checkbox" 
                                           name="selected_domains[]" value="<?php echo $domain['id']; ?>" form="bulkForm">
                                </td>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <i class="bi bi-globe text-muted me-2"></i>
                                        <div>
                                            <strong><?php echo htmlspecialchars($domain['fqdn']); ?></strong>
                                            <br><small class="text-muted">ID: <?php echo $domain['id']; ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php echo getStatusBadge($domain['active']); ?>
                                </td>
                                <td class="text-center"><?php echo dnsStatusPill($domain['spf_status']); ?></td>
                                <td class="text-center"><?php echo dnsStatusPill($domain['dkim_status']); ?></td>
                                <td class="text-center"><?php echo dnsStatusPill($domain['dmarc_status']); ?></td>
                                <td class="text-center"><?php echo dnsStatusPill($domain['tlsrpt_status']); ?></td>
                                <td class="text-center"><?php echo dnsStatusPill($domain['mtasts_status']); ?></td>
                                <td>
                                    <span class="badge bg-info"><?php echo number_format($domain['reports_30_days']); ?></span>
                                </td>
                                <td>
                                    <?php if ($domain['dns_last_checked']): ?>
                                        <small class="text-muted">
                                            <?php echo date('M j, Y', strtotime($domain['dns_last_checked'])); ?>
                                            <br><?php echo date('g:i A', strtotime($domain['dns_last_checked'])); ?>
                                        </small>
                                    <?php else: ?>
                                        <span class="text-muted">Never</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="btn-group btn-group-sm">
                                        <a href="/domains/edit.php?id=<?php echo $domain['id']; ?>" 
                                           class="btn btn-outline-primary" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <a href="/domains/dns-check.php?id=<?php echo $domain['id']; ?>"
                                           class="btn btn-outline-primary" title="DNS Check">
                                            <i class="bi bi-search"></i>
                                        </a>
                                        
                                        <?php if ($domain['reports_30_days'] > 0): ?>
                                        <a href="/reports/index.php?domain=<?php echo urlencode($domain['fqdn']); ?>"
                                           class="btn btn-outline-primary" title="View Reports">
                                            <i class="bi bi-file-text"></i>
                                        </a>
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
            <nav aria-label="Domains pagination">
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
                    Showing <?php echo number_format($offset + 1); ?> to <?php echo number_format(min($offset + $per_page, $total_domains)); ?> 
                    of <?php echo number_format($total_domains); ?> domains
                </small>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
// Select all functionality
document.getElementById('selectAll').addEventListener('change', function() {
    const checkboxes = document.querySelectorAll('.domain-checkbox');
    checkboxes.forEach(checkbox => {
        checkbox.checked = this.checked;
    });
});

// Update select all when individual checkboxes change
document.querySelectorAll('.domain-checkbox').forEach(checkbox => {
    checkbox.addEventListener('change', function() {
        const allCheckboxes = document.querySelectorAll('.domain-checkbox');
        const checkedBoxes = document.querySelectorAll('.domain-checkbox:checked');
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
    const selectedDomains = document.querySelectorAll('.domain-checkbox:checked');
    const action = document.querySelector('select[name="bulk_action"]').value;
    
    if (!action) {
        alert('Please select a bulk action.');
        return false;
    }
    
    if (selectedDomains.length === 0) {
        alert('Please select at least one domain.');
        return false;
    }
    
    let message = `Are you sure you want to ${action} ${selectedDomains.length} domain(s)?`;
    
    if (action === 'delete') {
        message = `WARNING: This will permanently delete ${selectedDomains.length} domain(s) and all associated reports. This action cannot be undone. Are you sure?`;
    }
    
    return confirm(message);
}
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
