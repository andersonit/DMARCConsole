<?php
/**
 * Admin Reports Management - DMARC Reports Overview
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/shared_functions.php'; // reportingOrgDisplayName()

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    header('Location: /403.php');
    exit();
}

// Handle export request
if (isset($_GET['export']) && $_GET['export'] === '1') {
    // Redirect to export.php with current filters
    $export_params = $_GET;
    unset($export_params['export']);
    header('Location: /reports/export.php?' . http_build_query($export_params));
    exit();
}

// Get filter parameters
$domain_filter = trim($_GET['domain'] ?? '');
// Monitored domains for the filter dropdown
$domain_options = [];
$domain_options_result = $conn->query("SELECT fqdn FROM dmarc_domains WHERE active = 1 ORDER BY fqdn ASC");
if ($domain_options_result) {
    while ($domain_options_row = $domain_options_result->fetch_assoc()) {
        $domain_options[] = $domain_options_row['fqdn'];
    }
}
$period = intval($_GET['period'] ?? 30);
$failures_only = isset($_GET['failures_only']) && $_GET['failures_only'] === '1';
$page = max(1, intval($_GET['page'] ?? 1));
$limit = in_array(intval($_GET['limit'] ?? 25), [10, 25, 50, 100]) ? intval($_GET['limit'] ?? 25) : 25;
$sort_by = in_array($_GET['sort'] ?? 'end_time', ['end_time', 'begin_time', 'domain', 'org', 'total_messages', 'failures']) ? ($_GET['sort'] ?? 'end_time') : 'end_time';
$sort_order = ($_GET['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

$offset = ($page - 1) * $limit;

// Validate period
if (!in_array($period, [7, 30, 90, 365])) {
    $period = 30;
}

// Build WHERE conditions
$where_conditions = [];
$params = [];
$param_types = '';

// Date filter
$where_conditions[] = 'r.end_time >= DATE_SUB(NOW(), INTERVAL ? DAY)';
$params[] = $period;
$param_types .= 'i';

// Domain filter
if (!empty($domain_filter)) {
    $where_conditions[] = 'dd.fqdn LIKE ?';
    $params[] = '%' . $domain_filter . '%';
    $param_types .= 's';
}

$where_clause = 'WHERE ' . implode(' AND ', $where_conditions);

// Build ORDER BY clause
switch($sort_by) {
    case 'domain':
        $order_clause = 'ORDER BY dd.fqdn ' . $sort_order;
        break;
    case 'begin_time':
        $order_clause = 'ORDER BY r.begin_time ' . $sort_order;
        break;
    case 'org':
        $order_clause = 'ORDER BY r.org ' . $sort_order;
        break;
    case 'total_messages':
        $order_clause = 'ORDER BY total_messages ' . $sort_order;
        break;
    case 'failures':
        $order_clause = 'ORDER BY failures ' . $sort_order;
        break;
    default:
        $order_clause = 'ORDER BY r.end_time ' . $sort_order;
        break;
}

// Get reports with statistics
$reports_query = "
    SELECT 
        r.id,
        r.begin_time,
        r.end_time,
        r.org,
        r.external_id,
        r.policy_p,
        r.seen,
        dd.fqdn as domain,
        COALESCE(SUM(rr.rcount), 0) as total_messages,
        COALESCE(SUM(CASE 
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
            THEN rr.rcount 
            ELSE 0 
        END), 0) as failures
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY r.id, r.begin_time, r.end_time, r.org, r.external_id, r.policy_p, r.seen, 
             dd.fqdn
";

// Add failures filter if requested
if ($failures_only) {
    $reports_query .= " HAVING failures > 0";
}

$reports_query .= " {$order_clause} LIMIT ? OFFSET ?";
$params[] = $limit;
$params[] = $offset;
$param_types .= 'ii';

$stmt = $conn->prepare($reports_query);
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$reports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get total count for pagination (dedicated query — the previous string
// surgery on $reports_query never matched its multi-line SELECT, so the
// count silently came back 0 and pagination never rendered)
$count_query = "
    SELECT COUNT(*) as total FROM (
        SELECT r.id
        FROM dmarc_reports r
        JOIN dmarc_domains dd ON r.domain_id = dd.id
        LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
        {$where_clause}
        GROUP BY r.id" . ($failures_only ? "
        HAVING COALESCE(SUM(CASE
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0)
            THEN rr.rcount
            ELSE 0
        END), 0) > 0" : "") . "
    ) as counted";

// Remove the last 2 parameters (limit and offset) for count query
$count_params = array_slice($params, 0, -2);
$count_param_types = substr($param_types, 0, -2);

$count_stmt = $conn->prepare($count_query);
if (!empty($count_params)) {
    $count_stmt->bind_param($count_param_types, ...$count_params);
}
$count_stmt->execute();
$count_result = $count_stmt->get_result()->fetch_assoc();
$total_reports = $count_result['total'] ?? 0;

$total_pages = $total_reports > 0 ? ceil($total_reports / $limit) : 1;

// Get summary statistics
$stats_query = "
    SELECT 
        COUNT(DISTINCT r.id) as total_reports,
        COUNT(DISTINCT dd.id) as unique_domains,
        COALESCE(SUM(rr.rcount), 0) as total_messages,
        COALESCE(SUM(CASE 
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
            THEN rr.rcount 
            ELSE 0 
        END), 0) as total_failures,
        COUNT(CASE WHEN r.seen = 0 THEN 1 END) as unread_reports
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
";

$stats_stmt = $conn->prepare($stats_query);
if (!empty($count_params)) {
    $stats_stmt->bind_param($count_param_types, ...$count_params);
}
$stats_stmt->execute();
$stats_result = $stats_stmt->get_result()->fetch_assoc();
$stats = $stats_result ?? [
    'total_reports' => 0,
    'unique_domains' => 0,
    'total_messages' => 0,
    'total_failures' => 0,
    'unread_reports' => 0
];

// Get top domains by report count
$top_domains_query = "
    SELECT 
        dd.fqdn as domain,
        COUNT(r.id) as report_count,
        COALESCE(SUM(rr.rcount), 0) as total_messages
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY dd.fqdn
    ORDER BY report_count DESC
    LIMIT 10
";

$top_domains_stmt = $conn->prepare($top_domains_query);
if (!empty($count_params)) {
    $top_domains_stmt->bind_param($count_param_types, ...$count_params);
}
$top_domains_stmt->execute();
$top_domains = $top_domains_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$page_title = 'DMARC Reports';
$page_header = 'DMARC Reports Management';
$page_description = 'View and manage DMARC reports for all monitored domains';
$page_actions = '
    <a href="/reports/analytics.php" class="btn btn-outline-info me-2">
        <i class="bi bi-graph-up me-2"></i>Analytics
    </a>
    <a href="/reports/summary.php" class="btn btn-primary">
        <i class="bi bi-file-earmark-text me-2"></i>Summary Reports
    </a>
';

include __DIR__ . '/../inc/header.php';
?>

<!-- Statistics Cards -->
<div class="row mb-4">
    <div class="col-md-2">
        <div class="card bg-primary text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['total_reports']); ?></div>
                <div class="small">Total Reports</div>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-info text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['unique_domains']); ?></div>
                <div class="small">Unique Domains</div>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-secondary text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['total_messages']); ?></div>
                <div class="small">Total Messages</div>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-warning text-dark">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['total_failures']); ?></div>
                <div class="small">Auth Failures</div>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-danger text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['unread_reports']); ?></div>
                <div class="small">Unread Reports</div>
            </div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">
            <i class="bi bi-funnel me-2"></i>Filters & Search
        </h5>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-3">
                <label for="domain" class="form-label">Domain</label>
                <select class="form-select" id="domain" name="domain">
                    <option value="">All domains</option>
                    <?php foreach ($domain_options as $domain_option): ?>
                    <option value="<?php echo htmlspecialchars($domain_option); ?>" <?php echo $domain_filter === $domain_option ? 'selected' : ''; ?>><?php echo htmlspecialchars($domain_option); ?></option>
                    <?php endforeach; ?>
                    <?php if ($domain_filter !== '' && !in_array($domain_filter, $domain_options, true)): ?>
                    <option value="<?php echo htmlspecialchars($domain_filter); ?>" selected><?php echo htmlspecialchars($domain_filter); ?></option>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="period" class="form-label">Time Period</label>
                <select class="form-select" id="period" name="period">
                    <option value="7" <?php echo $period === 7 ? 'selected' : ''; ?>>Last 7 days</option>
                    <option value="30" <?php echo $period === 30 ? 'selected' : ''; ?>>Last 30 days</option>
                    <option value="90" <?php echo $period === 90 ? 'selected' : ''; ?>>Last 90 days</option>
                    <option value="365" <?php echo $period === 365 ? 'selected' : ''; ?>>Last year</option>
                </select>
            </div>
            <div class="col-md-2">
                <label for="limit" class="form-label">Per Page</label>
                <select class="form-select" id="limit" name="limit">
                    <option value="10" <?php echo $limit === 10 ? 'selected' : ''; ?>>10</option>
                    <option value="25" <?php echo $limit === 25 ? 'selected' : ''; ?>>25</option>
                    <option value="50" <?php echo $limit === 50 ? 'selected' : ''; ?>>50</option>
                    <option value="100" <?php echo $limit === 100 ? 'selected' : ''; ?>>100</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">&nbsp;</label>
                <div class="d-grid">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search me-2"></i>Search
                    </button>
                </div>
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="failures_only" name="failures_only" value="1"
                           <?php echo $failures_only ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="failures_only">
                        Show only reports with authentication failures
                    </label>
                </div>
            </div>
            
            <!-- Preserve sort parameters -->
            <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort_by); ?>">
            <input type="hidden" name="order" value="<?php echo $sort_order === 'ASC' ? 'asc' : 'desc'; ?>">
        </form>
    </div>
</div>

<!-- Reports Table -->
<div class="card">
    <div class="card-header">
        <div class="d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">
                <i class="bi bi-file-earmark-text me-2"></i>DMARC Reports
                <span class="badge bg-secondary"><?php echo number_format($total_reports); ?></span>
            </h5>
            <div class="btn-group btn-group-sm" role="group">
                <button type="button" class="btn btn-outline-light" onclick="markAllAsRead()">
                    <i class="bi bi-check2-all me-1"></i>Mark All Read
                </button>
                <button type="button" class="btn btn-outline-light" onclick="exportReports()">
                    <i class="bi bi-download me-1"></i>Export
                </button>
            </div>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (empty($reports)): ?>
            <div class="text-center py-5">
                <i class="bi bi-inbox display-1 text-muted"></i>
                <h4 class="mt-3">No Reports Found</h4>
                <p class="text-muted">No DMARC reports match your current filters.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th width="40">
                                <input type="checkbox" id="selectAll" onchange="toggleAll(this)">
                            </th>
                            <th>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['sort' => 'end_time', 'order' => $sort_by === 'end_time' && $sort_order === 'DESC' ? 'asc' : 'desc'])); ?>" 
                                   class="text-decoration-none">
                                    Report Period
                                    <?php if ($sort_by === 'end_time'): ?>
                                        <i class="bi bi-chevron-<?php echo $sort_order === 'ASC' ? 'up' : 'down'; ?>"></i>
                                    <?php endif; ?>
                                </a>
                            </th>
                                </a>
                            </th>
                            <th>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['sort' => 'domain', 'order' => $sort_by === 'domain' && $sort_order === 'DESC' ? 'asc' : 'desc'])); ?>" 
                                   class="text-decoration-none">
                                    Domain
                                    <?php if ($sort_by === 'domain'): ?>
                                        <i class="bi bi-chevron-<?php echo $sort_order === 'ASC' ? 'up' : 'down'; ?>"></i>
                                    <?php endif; ?>
                                </a>
                            </th>
                            <th>
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['sort' => 'org', 'order' => $sort_by === 'org' && $sort_order === 'DESC' ? 'asc' : 'desc'])); ?>" 
                                   class="text-decoration-none">
                                    Reporting Org
                                    <?php if ($sort_by === 'org'): ?>
                                        <i class="bi bi-chevron-<?php echo $sort_order === 'ASC' ? 'up' : 'down'; ?>"></i>
                                    <?php endif; ?>
                                </a>
                            </th>
                            <th class="text-center">
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['sort' => 'total_messages', 'order' => $sort_by === 'total_messages' && $sort_order === 'DESC' ? 'asc' : 'desc'])); ?>" 
                                   class="text-decoration-none">
                                    Messages
                                    <?php if ($sort_by === 'total_messages'): ?>
                                        <i class="bi bi-chevron-<?php echo $sort_order === 'ASC' ? 'up' : 'down'; ?>"></i>
                                    <?php endif; ?>
                                </a>
                            </th>
                            <th class="text-center">
                                <a href="?<?php echo http_build_query(array_merge($_GET, ['sort' => 'failures', 'order' => $sort_by === 'failures' && $sort_order === 'DESC' ? 'asc' : 'desc'])); ?>" 
                                   class="text-decoration-none">
                                    Failures
                                    <?php if ($sort_by === 'failures'): ?>
                                        <i class="bi bi-chevron-<?php echo $sort_order === 'ASC' ? 'up' : 'down'; ?>"></i>
                                    <?php endif; ?>
                                </a>
                            </th>
                            <th width="120">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reports as $report): ?>
                            <tr class="<?php echo $report['seen'] ? '' : 'table-warning'; ?>">
                                <td>
                                    <input type="checkbox" class="report-checkbox" value="<?php echo $report['id']; ?>">
                                </td>
                                <td>
                                    <div class="fw-bold"><?php echo date('M j, Y', strtotime($report['end_time'])); ?></div>
                                    <div class="small text-muted">
                                        <?php echo date('M j', strtotime($report['begin_time'])); ?> - 
                                        <?php echo date('M j', strtotime($report['end_time'])); ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($report['domain']); ?></div>
                                    <div class="small">
                                        Policy: <span class="badge bg-<?php echo $report['policy_p'] === 'reject' ? 'danger' : ($report['policy_p'] === 'quarantine' ? 'warning' : 'secondary'); ?>">
                                            <?php echo strtoupper($report['policy_p'] ?? 'none'); ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <div<?php echo reportingOrgDisplayName($report['org']) !== (string)$report['org'] ? ' title="Reported as: ' . htmlspecialchars((string)$report['org'], ENT_QUOTES) . '"' : ''; ?>><?php echo htmlspecialchars(reportingOrgDisplayName($report['org'])); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($report['external_id']); ?></div>
                                </td>
                                <td class="text-center">
                                    <div class="fw-bold"><?php echo number_format($report['total_messages']); ?></div>
                                    <?php if (!$report['seen']): ?>
                                        <span class="badge bg-primary">New</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($report['failures'] > 0): ?>
                                        <span class="fw-bold text-danger"><?php echo number_format($report['failures']); ?></span>
                                        <div class="small text-muted">
                                            <?php echo number_format(($report['failures'] / max(1, $report['total_messages'])) * 100, 1); ?>%
                                        </div>
                                    <?php else: ?>
                                        <span class="text-success">0</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <a href="/reports/view.php?report_id=<?php echo intval($report['id']); ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye"></i> View
                                    </a>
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
            <nav aria-label="Reports pagination">
                <ul class="pagination justify-content-center mb-0">
                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">Previous</a>
                    </li>
                    
                    <?php
                    $start_page = max(1, $page - 2);
                    $end_page = min($total_pages, $page + 2);
                    
                    if ($start_page > 1): ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => 1])); ?>">1</a>
                        </li>
                        <?php if ($start_page > 2): ?>
                            <li class="page-item disabled"><span class="page-link">...</span></li>
                        <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                        <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>"><?php echo $i; ?></a>
                        </li>
                    <?php endfor; ?>
                    
                    <?php if ($end_page < $total_pages): ?>
                        <?php if ($end_page < $total_pages - 1): ?>
                            <li class="page-item disabled"><span class="page-link">...</span></li>
                        <?php endif; ?>
                        <li class="page-item">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $total_pages])); ?>"><?php echo $total_pages; ?></a>
                        </li>
                    <?php endif; ?>
                    
                    <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">Next</a>
                    </li>
                </ul>
            </nav>
            <div class="text-center mt-2">
                <small class="text-muted">
                    Showing <?php echo number_format($offset + 1); ?> to <?php echo number_format(min($offset + $limit, $total_reports)); ?> 
                    of <?php echo number_format($total_reports); ?> reports
                </small>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Top Domains Sidebar -->
<?php if (!empty($top_domains)): ?>
<div class="row mt-4">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-trophy me-2"></i>Top Domains by Report Count
                </h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Domain</th>
                                <th class="text-end">Reports</th>
                                <th class="text-end">Messages</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top_domains as $domain): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($domain['domain']); ?></td>
                                    <td class="text-end"><?php echo number_format($domain['report_count']); ?></td>
                                    <td class="text-end"><?php echo number_format($domain['total_messages']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
// Toggle all checkboxes
function toggleAll(checkbox) {
    const checkboxes = document.querySelectorAll('.report-checkbox');
    checkboxes.forEach(cb => cb.checked = checkbox.checked);
}

// Mark all visible reports as read
function markAllAsRead() {
    const checkboxes = document.querySelectorAll('.report-checkbox:checked');
    if (checkboxes.length === 0) {
        alert('Please select reports to mark as read.');
        return;
    }
    
    const reportIds = Array.from(checkboxes).map(cb => cb.value);
    
    fetch('/reports/mark-read.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            report_ids: reportIds,
            csrf_token: '<?php echo $_SESSION['csrf_token'] ?? ''; ?>'
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            location.reload();
        } else {
            alert('Error: ' + data.message);
        }
    })
    .catch(error => {
        alert('Error marking reports as read');
    });
}

// Export reports
function exportReports() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', '1');
    window.location.href = '?' + params.toString();
}

// Auto-refresh unread count every 30 seconds
setInterval(function() {
    fetch('/reports/unread-count.php')
        .then(response => response.json())
        .then(data => {
            if (data.success && data.count !== undefined) {
                // Update unread count in navigation or elsewhere
                const unreadElement = document.querySelector('.unread-reports-count');
                if (unreadElement) {
                    unreadElement.textContent = data.count;
                }
            }
        })
        .catch(error => {
            // Silently fail - don't show errors for background refresh
        });
}, 30000);
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
