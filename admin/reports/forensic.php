<?php
/**
 * Admin Reports - DMARC Forensic / Failure Reports (RFC 6591) Overview
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/shared_functions.php'; // getGeoIPInfo()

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
$where_conditions = ['f.loaded_time >= DATE_SUB(NOW(), INTERVAL ? DAY)'];
$params = [$period];
$param_types = 'i';

if (!empty($domain_filter)) {
    $where_conditions[] = '(f.reported_domain LIKE ? OR dd.fqdn LIKE ?)';
    $params[] = '%' . $domain_filter . '%';
    $params[] = '%' . $domain_filter . '%';
    $param_types .= 'ss';
}

$where_clause = 'WHERE ' . implode(' AND ', $where_conditions);

// Total count for pagination
$count_query = "
    SELECT COUNT(*) as total
    FROM forensic_reports f
    LEFT JOIN dmarc_domains dd ON f.domain_id = dd.id
    {$where_clause}
";
$count_stmt = $conn->prepare($count_query);
$count_stmt->bind_param($param_types, ...$params);
$count_stmt->execute();
$total_reports = $count_stmt->get_result()->fetch_assoc()['total'] ?? 0;
$total_pages = $total_reports > 0 ? ceil($total_reports / $limit) : 1;

// Reports
$reports_query = "
    SELECT
        f.id, f.loaded_time, f.arrival_date, f.source_ip, f.reported_domain,
        f.subject, f.auth_failure, f.feedback_type, f.delivery_result, f.seen,
        dd.fqdn as monitored_domain
    FROM forensic_reports f
    LEFT JOIN dmarc_domains dd ON f.domain_id = dd.id
    {$where_clause}
    ORDER BY f.loaded_time DESC
    LIMIT ? OFFSET ?
";
$params[] = $limit;
$params[] = $offset;
$param_types .= 'ii';

$stmt = $conn->prepare($reports_query);
$stmt->bind_param($param_types, ...$params);
$stmt->execute();
$reports = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// GeoIP country lookup, cached per distinct IP on this page
$geo_cache = [];
foreach ($reports as &$report_row) {
    $ip = $report_row['source_ip'];
    if ($ip) {
        if (!array_key_exists($ip, $geo_cache)) {
            $geo = getGeoIPInfo($ip);
            $geo_cache[$ip] = ($geo['success'] ?? false) ? ($geo['country'] ?? null) : null;
        }
        $report_row['country'] = $geo_cache[$ip];
    } else {
        $report_row['country'] = null;
    }
}
unset($report_row);

$page_title = 'Forensic Reports';
$page_header = 'DMARC Forensic Reports';
$page_description = 'Per-message failure (ruf) reports (RFC 6591) received for your domains';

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
            <i class="bi bi-bug me-2"></i>Forensic Reports
            <span class="badge bg-secondary ms-2"><?php echo number_format($total_reports); ?></span>
        </h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($reports)): ?>
            <div class="p-4 text-center text-muted">
                No forensic reports found for the selected filters. Forensic reports arrive once you
                add a <code>ruf=</code> address to your DMARC record (many large receivers no longer send them).
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Received</th>
                            <th>Domain</th>
                            <th>Source IP</th>
                            <th>Subject (original message)</th>
                            <th>Auth Failure</th>
                            <th>Delivery</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reports as $report): ?>
                            <tr class="<?php echo $report['seen'] ? '' : 'fw-bold'; ?>">
                                <td><?php echo htmlspecialchars(formatAdminDate($report['arrival_date'] ?? $report['loaded_time'])); ?></td>
                                <td>
                                    <?php echo htmlspecialchars($report['monitored_domain'] ?? $report['reported_domain'] ?? '—'); ?>
                                    <?php if (empty($report['monitored_domain']) && !empty($report['reported_domain'])): ?>
                                        <span class="badge bg-warning text-dark" title="Not a monitored domain">unmonitored</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($report['source_ip'] ?? '—'); ?>
                                    <?php if (!empty($report['country'])): ?>
                                        <div class="small text-muted"><?php echo htmlspecialchars($report['country']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['subject'] ?? '—'); ?></td>
                                <td>
                                    <?php if (!empty($report['auth_failure'])): ?>
                                        <span class="badge bg-danger"><?php echo htmlspecialchars($report['auth_failure']); ?></span>
                                    <?php elseif (!empty($report['feedback_type'])): ?>
                                        <span class="badge bg-secondary"><?php echo htmlspecialchars($report['feedback_type']); ?></span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['delivery_result'] ?? '—'); ?></td>
                                <td class="text-end">
                                    <a href="/reports/forensic-view.php?report_id=<?php echo intval($report['id']); ?>"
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
            <nav aria-label="Forensic reports pagination">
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
