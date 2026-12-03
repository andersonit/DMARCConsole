<?php
/**
 * Admin Reports - Analytics Dashboard
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/shared_functions.php'; // reportingOrgDisplayName()

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    header('Location: /403.php');
    exit();
}

// Get filter parameters
$period = intval($_GET['period'] ?? 30);

// Validate period
if (!in_array($period, [7, 30, 90, 365])) {
    $period = 30;
}

// Build WHERE conditions for filters
$where_conditions = ['r.end_time >= DATE_SUB(NOW(), INTERVAL ? DAY)'];
$params = [$period];
$param_types = 'i';

$where_clause = 'WHERE ' . implode(' AND ', $where_conditions);

// Get overall statistics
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
        COALESCE(SUM(CASE WHEN rr.disposition = 2 THEN rr.rcount ELSE 0 END), 0) as rejected_messages,
        COALESCE(SUM(CASE WHEN rr.disposition = 1 THEN rr.rcount ELSE 0 END), 0) as quarantined_messages
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
";

$stats_stmt = $conn->prepare($stats_query);
$stats_stmt->bind_param($param_types, ...$params);
$stats_stmt->execute();
$stats = $stats_stmt->get_result()->fetch_assoc();

// Get daily report trends
$trend_query = "
    SELECT 
        DATE(r.end_time) as report_date,
        COUNT(DISTINCT r.id) as daily_reports,
        COALESCE(SUM(rr.rcount), 0) as daily_messages,
        COALESCE(SUM(CASE 
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
            THEN rr.rcount 
            ELSE 0 
        END), 0) as daily_failures
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY DATE(r.end_time)
    ORDER BY report_date DESC
    LIMIT 30
";

$trend_stmt = $conn->prepare($trend_query);
$trend_stmt->bind_param($param_types, ...$params);
$trend_stmt->execute();
$trends = array_reverse($trend_stmt->get_result()->fetch_all(MYSQLI_ASSOC));

// Get top domains by report volume
$top_domains_query = "
    SELECT 
        dd.fqdn as domain,
        COUNT(DISTINCT r.id) as report_count,
        COALESCE(SUM(rr.rcount), 0) as message_count,
        COALESCE(SUM(CASE 
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
            THEN rr.rcount 
            ELSE 0 
        END), 0) as failure_count
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY dd.fqdn
    ORDER BY report_count DESC
    LIMIT 10
";

$top_domains_stmt = $conn->prepare($top_domains_query);
$top_domains_stmt->bind_param($param_types, ...$params);
$top_domains_stmt->execute();
$top_domains = $top_domains_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get policy distribution
$policy_query = "
    SELECT 
        COALESCE(r.policy_p, 'none') as policy,
        COUNT(DISTINCT r.id) as report_count,
        COALESCE(SUM(rr.rcount), 0) as message_count
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY r.policy_p
    ORDER BY report_count DESC
";

$policy_stmt = $conn->prepare($policy_query);
$policy_stmt->bind_param($param_types, ...$params);
$policy_stmt->execute();
$policies = $policy_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get top failing domains
$failing_domains_query = "
    SELECT 
        dd.fqdn as domain,
        COUNT(DISTINCT r.id) as report_count,
        COALESCE(SUM(rr.rcount), 0) as total_messages,
        COALESCE(SUM(CASE 
            WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
            THEN rr.rcount 
            ELSE 0 
        END), 0) as failure_count,
        ROUND(
            COALESCE(SUM(CASE 
                WHEN (rr.dkim_align = 0 AND rr.spf_align = 0) 
                THEN rr.rcount 
                ELSE 0 
            END), 0) * 100.0 / NULLIF(SUM(rr.rcount), 0), 2
        ) as failure_rate
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY dd.fqdn
    HAVING failure_count > 0
    ORDER BY failure_rate DESC, failure_count DESC
    LIMIT 10
";

$failing_domains_stmt = $conn->prepare($failing_domains_query);
$failing_domains_stmt->bind_param($param_types, ...$params);
$failing_domains_stmt->execute();
$failing_domains = $failing_domains_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get top reporting organizations
$reporting_orgs_query = "
    SELECT 
        r.org as organization,
        COUNT(DISTINCT r.id) as report_count,
        COALESCE(SUM(rr.rcount), 0) as message_count,
        COUNT(DISTINCT dd.fqdn) as domains_reported
    FROM dmarc_reports r
    JOIN dmarc_domains dd ON r.domain_id = dd.id
    LEFT JOIN dmarc_rptrecords rr ON r.id = rr.report_id
    {$where_clause}
    GROUP BY r.org
    ORDER BY report_count DESC
    LIMIT 10
";

$reporting_orgs_stmt = $conn->prepare($reporting_orgs_query);
$reporting_orgs_stmt->bind_param($param_types, ...$params);
$reporting_orgs_stmt->execute();
$reporting_orgs = $reporting_orgs_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$page_title = 'DMARC Analytics';
$page_header = 'DMARC Analytics Dashboard';
$page_description = 'Advanced analytics and trends for DMARC reports';
$page_actions = '
    <a href="/reports/" class="btn btn-outline-secondary me-2">
        <i class="bi bi-arrow-left me-2"></i>Back to Reports
    </a>
    <a href="/reports/summary.php" class="btn btn-primary">
        <i class="bi bi-file-earmark-text me-2"></i>Summary Reports
    </a>
';

include __DIR__ . '/../inc/header.php';
?>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-4">
                <label for="period" class="form-label">Time Period</label>
                <select class="form-select" id="period" name="period" onchange="this.form.submit()">
                    <option value="7" <?php echo $period === 7 ? 'selected' : ''; ?>>Last 7 days</option>
                    <option value="30" <?php echo $period === 30 ? 'selected' : ''; ?>>Last 30 days</option>
                    <option value="90" <?php echo $period === 90 ? 'selected' : ''; ?>>Last 90 days</option>
                    <option value="365" <?php echo $period === 365 ? 'selected' : ''; ?>>Last year</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">&nbsp;</label>
                <div class="d-grid">
                    <button type="submit" class="btn btn-primary">Apply</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Overview Statistics -->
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
                <div class="small">Domains</div>
            </div>
        </div>
    </div>
    <div class="col-md-2">
        <div class="card bg-success text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($stats['total_failures']); ?></div>
                <div class="small">Total Failures</div>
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
                <div class="h3 mb-1">
                    <?php echo $stats['total_messages'] > 0 ? number_format(($stats['total_failures'] / $stats['total_messages']) * 100, 1) : 0; ?>%
                </div>
                <div class="small">Failure Rate</div>
            </div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row mb-4">
    <!-- Daily Trends Chart -->
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-graph-up me-2"></i>Daily Report Trends
                </h5>
            </div>
            <div class="card-body">
                <canvas id="trendsChart" height="300"></canvas>
            </div>
        </div>
    </div>
    
    <!-- Policy Distribution -->
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-pie-chart me-2"></i>DMARC Policy Distribution
                </h5>
            </div>
            <div class="card-body">
                <canvas id="policyChart" height="300"></canvas>
            </div>
        </div>
    </div>
</div>

<!-- Data Tables Row -->
<div class="row mb-4">
    <!-- Top Domains -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-trophy me-2"></i>Top Domains by Activity
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Domain</th>
                                <th class="text-center">Reports</th>
                                <th class="text-center">Messages</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top_domains as $domain): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($domain['domain']); ?></div>
                                    </td>
                                    <td class="text-center"><?php echo number_format($domain['report_count']); ?></td>
                                    <td class="text-center">
                                        <?php echo number_format($domain['message_count']); ?>
                                        <?php if ($domain['failure_count'] > 0): ?>
                                            <div class="small text-danger">
                                                <?php echo number_format($domain['failure_count']); ?> failures
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Top Failing Domains -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-exclamation-triangle me-2"></i>Domains with High Failure Rates
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Domain</th>
                                <th class="text-center">Failure Rate</th>
                                <th class="text-center">Failures</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($failing_domains as $domain): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($domain['domain']); ?></div>
                                        <div class="small text-muted"><?php echo number_format($domain['total_messages']); ?> total messages</div>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-<?php echo $domain['failure_rate'] > 10 ? 'danger' : ($domain['failure_rate'] > 5 ? 'warning' : 'secondary'); ?>">
                                            <?php echo number_format($domain['failure_rate'], 1); ?>%
                                        </span>
                                    </td>
                                    <td class="text-center text-danger fw-bold">
                                        <?php echo number_format($domain['failure_count']); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Reporting Organizations -->
<div class="row">
    <div class="col-lg-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-building me-2"></i>Top Reporting Organizations
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Organization</th>
                                <th class="text-center">Reports</th>
                                <th class="text-center">Messages</th>
                                <th class="text-center">Domains Reported</th>
                                <th class="text-center">Avg Messages/Report</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reporting_orgs as $org): ?>
                                <tr>
                                    <td class="fw-bold"<?php echo reportingOrgDisplayName($org['organization']) !== (string)$org['organization'] ? ' title="Reported as: ' . htmlspecialchars((string)$org['organization'], ENT_QUOTES) . '"' : ''; ?>><?php echo htmlspecialchars(reportingOrgDisplayName($org['organization'])); ?></td>
                                    <td class="text-center"><?php echo number_format($org['report_count']); ?></td>
                                    <td class="text-center"><?php echo number_format($org['message_count']); ?></td>
                                    <td class="text-center"><?php echo number_format($org['domains_reported']); ?></td>
                                    <td class="text-center">
                                        <?php echo number_format($org['report_count'] > 0 ? $org['message_count'] / $org['report_count'] : 0, 0); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// Daily Trends Chart
const trendsCtx = document.getElementById('trendsChart').getContext('2d');
const trendsData = <?php echo json_encode($trends); ?>;

new Chart(trendsCtx, {
    type: 'line',
    data: {
        labels: trendsData.map(d => new Date(d.report_date).toLocaleDateString()),
        datasets: [
            {
                label: 'Reports',
                data: trendsData.map(d => d.daily_reports),
                borderColor: 'rgb(75, 192, 192)',
                backgroundColor: 'rgba(75, 192, 192, 0.1)',
                yAxisID: 'y'
            },
            {
                label: 'Messages',
                data: trendsData.map(d => d.daily_messages),
                borderColor: 'rgb(54, 162, 235)',
                backgroundColor: 'rgba(54, 162, 235, 0.1)',
                yAxisID: 'y1'
            },
            {
                label: 'Failures',
                data: trendsData.map(d => d.daily_failures),
                borderColor: 'rgb(255, 99, 132)',
                backgroundColor: 'rgba(255, 99, 132, 0.1)',
                yAxisID: 'y1'
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
            y: {
                type: 'linear',
                display: true,
                position: 'left',
                title: {
                    display: true,
                    text: 'Reports'
                }
            },
            y1: {
                type: 'linear',
                display: true,
                position: 'right',
                title: {
                    display: true,
                    text: 'Messages'
                },
                grid: {
                    drawOnChartArea: false,
                }
            }
        },
        plugins: {
            legend: {
                display: true,
                position: 'top'
            }
        }
    }
});

// Policy Distribution Chart
const policyCtx = document.getElementById('policyChart').getContext('2d');
const policyData = <?php echo json_encode($policies); ?>;

new Chart(policyCtx, {
    type: 'doughnut',
    data: {
        labels: policyData.map(p => p.policy.toUpperCase()),
        datasets: [{
            data: policyData.map(p => p.report_count),
            backgroundColor: [
                '#6c757d', // none - gray
                '#ffc107', // quarantine - yellow
                '#dc3545'  // reject - red
            ],
            borderWidth: 2
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                position: 'bottom'
            }
        }
    }
});
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
