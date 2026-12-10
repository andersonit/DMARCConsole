<?php
/**
 * Admin Reports - SMTP TLS Reports (RFC 8460) Overview
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    header('Location: /403.php');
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
$page = max(1, intval($_GET['page'] ?? 1));
$limit = in_array(intval($_GET['limit'] ?? 25), [10, 25, 50, 100]) ? intval($_GET['limit'] ?? 25) : 25;
$offset = ($page - 1) * $limit;

if (!in_array($period, [7, 30, 90, 365])) {
    $period = 30;
}

// Build WHERE conditions
$where_conditions = ['t.end_time >= DATE_SUB(NOW(), INTERVAL ? DAY)'];
$params = [$period];
$param_types = 'i';

if (!empty($domain_filter)) {
    $where_conditions[] = '(t.domain LIKE ? OR dd.fqdn LIKE ?)';
    $params[] = '%' . $domain_filter . '%';
    $params[] = '%' . $domain_filter . '%';
    $param_types .= 'ss';
}

$where_clause = 'WHERE ' . implode(' AND ', $where_conditions);

// Total count for pagination
$count_query = "
    SELECT COUNT(*) as total
    FROM tlsrpt_reports t
    LEFT JOIN dmarc_domains dd ON t.domain_id = dd.id
    {$where_clause}
";
$count_stmt = $conn->prepare($count_query);
$count_stmt->bind_param($param_types, ...$params);
$count_stmt->execute();
$total_reports = $count_stmt->get_result()->fetch_assoc()['total'] ?? 0;
$total_pages = $total_reports > 0 ? ceil($total_reports / $limit) : 1;

// Reports with policy aggregates
$reports_query = "
    SELECT
        t.id, t.domain, t.org_name, t.begin_time, t.end_time, t.loaded_time, t.seen,
        dd.fqdn as monitored_domain,
        COUNT(p.id) as policy_count,
        COALESCE(SUM(p.successful_session_count), 0) as success_total,
        COALESCE(SUM(p.failed_session_count), 0) as failed_total
    FROM tlsrpt_reports t
    LEFT JOIN dmarc_domains dd ON t.domain_id = dd.id
    LEFT JOIN tlsrpt_policies p ON p.report_id = t.id
    {$where_clause}
    GROUP BY t.id, t.domain, t.org_name, t.begin_time, t.end_time, t.loaded_time, t.seen, dd.fqdn
    ORDER BY t.end_time DESC
    LIMIT ? OFFSET ?
";
$params[] = $limit;
$params[] = $offset;
$param_types .= 'ii';

$stmt = $conn->prepare($reports_query);
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$reports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$page_title = 'TLS Reports';
$page_header = 'SMTP TLS Reports';
$page_description = 'TLS-RPT aggregate reports (RFC 8460) received for your domains';

include __DIR__ . '/../inc/header.php';
?>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">
            <i class="bi bi-funnel me-2"></i>Filters & Search
        </h5>
    </div>
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-4">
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
            <div class="col-md-3">
                <label for="period" class="form-label">Time Period</label>
                <select class="form-select" id="period" name="period">
                    <option value="7" <?php echo $period === 7 ? 'selected' : ''; ?>>Last 7 days</option>
                    <option value="30" <?php echo $period === 30 ? 'selected' : ''; ?>>Last 30 days</option>
                    <option value="90" <?php echo $period === 90 ? 'selected' : ''; ?>>Last 90 days</option>
                    <option value="365" <?php echo $period === 365 ? 'selected' : ''; ?>>Last year</option>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-search me-1"></i>Filter
                </button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h5 class="card-title mb-0">
            <i class="bi bi-shield-lock me-2"></i>TLS Reports
            <span class="badge bg-secondary ms-2"><?php echo number_format($total_reports); ?></span>
        </h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($reports)): ?>
            <div class="p-4 text-center text-muted">
                No TLS reports found for the selected filters. TLS-RPT reports arrive once you
                publish a <code>_smtp._tls</code> TXT record pointing at your report mailbox.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Report Period</th>
                            <th>Domain</th>
                            <th>Reporting Org</th>
                            <th class="text-center">Policies</th>
                            <th class="text-end">Successful Sessions</th>
                            <th class="text-end">Failed Sessions</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reports as $report): ?>
                            <tr class="<?php echo $report['seen'] ? '' : 'fw-bold'; ?>">
                                <td>
                                    <?php echo htmlspecialchars(date('M j, Y', strtotime($report['begin_time']))); ?>
                                    &ndash;
                                    <?php echo htmlspecialchars(date('M j, Y', strtotime($report['end_time']))); ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($report['monitored_domain'] ?? $report['domain']); ?>
                                    <?php if (empty($report['monitored_domain'])): ?>
                                        <span class="badge bg-warning text-dark" title="Not a monitored domain">unmonitored</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['org_name']); ?></td>
                                <td class="text-center"><?php echo number_format($report['policy_count']); ?></td>
                                <td class="text-end text-success"><?php echo number_format($report['success_total']); ?></td>
                                <td class="text-end <?php echo $report['failed_total'] > 0 ? 'text-danger' : ''; ?>">
                                    <?php echo number_format($report['failed_total']); ?>
                                </td>
                                <td class="text-end">
                                    <a href="/reports/tls-view.php?report_id=<?php echo intval($report['id']); ?>"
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
    <?php if ($total_pages > 1): ?>
        <div class="card-footer">
            <nav aria-label="TLS reports pagination">
                <ul class="pagination justify-content-center mb-0">
                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">Previous</a>
                    </li>
                    <?php
                    $start_page = max(1, $page - 2);
                    $end_page = min($total_pages, $page + 2);
                    for ($i = $start_page; $i <= $end_page; $i++):
                    ?>
                        <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>"><?php echo $i; ?></a>
                        </li>
                    <?php endfor; ?>
                    <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">Next</a>
                    </li>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../inc/footer.php'; ?>
