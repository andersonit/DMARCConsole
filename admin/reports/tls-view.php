<?php
/**
 * Admin Reports - View Individual TLS-RPT Report Details (RFC 8460)
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('view_reports')) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Access denied.</div>';
    exit();
}

$report_id = intval($_GET['report_id'] ?? 0);

if (!$report_id) {
    echo '<div class="alert alert-danger">Invalid report ID.</div>';
    exit();
}

$report_query = $conn->prepare("
    SELECT
        t.id, t.domain, t.org_name, t.report_id as external_report_id, t.contact_email,
        t.begin_time, t.end_time, t.loaded_time, t.seen,
        dd.fqdn as monitored_domain
    FROM tlsrpt_reports t
    LEFT JOIN dmarc_domains dd ON t.domain_id = dd.id
    WHERE t.id = ?
");
$report_query->bind_param("i", $report_id);
$report_query->execute();
$report = $report_query->get_result()->fetch_assoc();

if (!$report) {
    echo '<div class="alert alert-danger">Report not found.</div>';
    exit();
}

// Mark report as seen
if (!$report['seen']) {
    $mark_seen = $conn->prepare("UPDATE tlsrpt_reports SET seen = 1 WHERE id = ?");
    $mark_seen->bind_param("i", $report_id);
    $mark_seen->execute();
}

// Phase 3.18: prev/next follow the reports list order (end_time DESC,
// id DESC tiebreak) - Previous is the row above in the list (newer),
// Next is the row below it (older).
$prev_query = $conn->prepare("SELECT id FROM tlsrpt_reports WHERE (end_time > ? OR (end_time = ? AND id > ?)) ORDER BY end_time ASC, id ASC LIMIT 1");
$prev_query->bind_param("ssi", $report['end_time'], $report['end_time'], $report_id);
$prev_query->execute();
$prev_id = $prev_query->get_result()->fetch_assoc()['id'] ?? null;

$next_query = $conn->prepare("SELECT id FROM tlsrpt_reports WHERE (end_time < ? OR (end_time = ? AND id < ?)) ORDER BY end_time DESC, id DESC LIMIT 1");
$next_query->bind_param("ssi", $report['end_time'], $report['end_time'], $report_id);
$next_query->execute();
$next_id = $next_query->get_result()->fetch_assoc()['id'] ?? null;

$policies_query = $conn->prepare("
    SELECT id, policy_type, policy_domain, mx_host, sending_mta_ip,
           successful_session_count, failed_session_count,
           failure_details_count, failure_details
    FROM tlsrpt_policies
    WHERE report_id = ?
    ORDER BY id ASC
");
$policies_query->bind_param("i", $report_id);
$policies_query->execute();
$policies = $policies_query->get_result()->fetch_all(MYSQLI_ASSOC);

$total_success = array_sum(array_column($policies, 'successful_session_count'));
$total_failed = array_sum(array_column($policies, 'failed_session_count'));

$page_title = 'TLS Report Details';
$page_header = 'TLS Report for ' . htmlspecialchars($report['monitored_domain'] ?? $report['domain']);
$page_description = 'SMTP TLS report (RFC 8460) from ' . htmlspecialchars($report['org_name']);
$page_actions = '
    <div class="btn-group" role="group" aria-label="Report navigation">
        ' . ($prev_id
            ? '<a href="/reports/tls-view.php?report_id=' . intval($prev_id) . '" class="btn btn-outline-secondary"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>') . '
        <a href="/reports/tls.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-2"></i>Back to TLS Reports</a>
        ' . ($next_id
            ? '<a href="/reports/tls-view.php?report_id=' . intval($next_id) . '" class="btn btn-outline-secondary">Next Report<i class="bi bi-chevron-right ms-1"></i></a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true">Next Report<i class="bi bi-chevron-right ms-1"></i></a>') . '
    </div>
';

include __DIR__ . '/../inc/header.php';
?>

<div class="row mb-4">
    <div class="col-md-3">
        <div class="card bg-success text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($total_success); ?></div>
                <div class="small">Successful Sessions</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-<?php echo $total_failed > 0 ? 'danger' : 'secondary'; ?> text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format($total_failed); ?></div>
                <div class="small">Failed Sessions</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-info text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo number_format(count($policies)); ?></div>
                <div class="small">Policy Summaries</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card bg-primary text-white">
            <div class="card-body text-center">
                <div class="h3 mb-1"><?php echo htmlspecialchars(date('M j, Y', strtotime($report['begin_time']))); ?></div>
                <div class="small">Report Date</div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0"><i class="bi bi-info-circle me-2"></i>Report Information</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-0">
                    <tr>
                        <th style="width: 40%;">Domain:</th>
                        <td>
                            <?php echo htmlspecialchars($report['monitored_domain'] ?? $report['domain']); ?>
                            <?php if (empty($report['monitored_domain'])): ?>
                                <span class="badge bg-warning text-dark">unmonitored</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Reporting Org:</th>
                        <td><?php echo htmlspecialchars($report['org_name']); ?></td>
                    </tr>
                    <tr>
                        <th>Report ID:</th>
                        <td><?php echo htmlspecialchars($report['external_report_id']); ?></td>
                    </tr>
                </table>
            </div>
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-0">
                    <tr>
                        <th style="width: 40%;">Contact:</th>
                        <td><?php echo htmlspecialchars($report['contact_email'] ?? '—'); ?></td>
                    </tr>
                    <tr>
                        <th>Period:</th>
                        <td>
                            <?php echo htmlspecialchars(formatAdminDate($report['begin_time'])); ?>
                            &ndash;
                            <?php echo htmlspecialchars(formatAdminDate($report['end_time'])); ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Loaded:</th>
                        <td><?php echo htmlspecialchars(formatAdminDate($report['loaded_time'])); ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0"><i class="bi bi-list-ul me-2"></i>Policy Summaries</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Policy Type</th>
                        <th>Policy Domain</th>
                        <th>MX Host</th>
                        <th>Sending MTA IP</th>
                        <th class="text-end">Successful</th>
                        <th class="text-end">Failed</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($policies as $policy): ?>
                        <tr>
                            <td><span class="badge bg-info text-dark"><?php echo htmlspecialchars(strtoupper($policy['policy_type'])); ?></span></td>
                            <td><?php echo htmlspecialchars($policy['policy_domain']); ?></td>
                            <td><?php echo htmlspecialchars($policy['mx_host'] ?? '—'); ?></td>
                            <td><?php echo htmlspecialchars($policy['sending_mta_ip'] ?? '—'); ?></td>
                            <td class="text-end text-success"><?php echo number_format($policy['successful_session_count']); ?></td>
                            <td class="text-end <?php echo $policy['failed_session_count'] > 0 ? 'text-danger' : ''; ?>">
                                <?php echo number_format($policy['failed_session_count']); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php foreach ($policies as $policy): ?>
    <?php
    $details = !empty($policy['failure_details']) ? json_decode($policy['failure_details'], true) : null;
    if (is_array($details) && !empty($details)):
        // Union of keys across all detail entries, in first-seen order
        $columns = [];
        foreach ($details as $detail) {
            if (is_array($detail)) {
                foreach (array_keys($detail) as $key) {
                    $columns[$key] = true;
                }
            }
        }
        $columns = array_keys($columns);
    ?>
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-exclamation-triangle me-2"></i>Failure Details &mdash;
                    <?php echo htmlspecialchars(strtoupper($policy['policy_type'])); ?> /
                    <?php echo htmlspecialchars($policy['policy_domain']); ?>
                </h5>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead>
                            <tr>
                                <?php foreach ($columns as $column): ?>
                                    <th><?php echo htmlspecialchars(ucwords(str_replace('-', ' ', $column))); ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($details as $detail): ?>
                                <tr>
                                    <?php foreach ($columns as $column): ?>
                                        <td>
                                            <?php
                                            $value = is_array($detail) ? ($detail[$column] ?? '') : '';
                                            if (is_array($value)) {
                                                $value = json_encode($value);
                                            }
                                            echo htmlspecialchars((string)$value);
                                            ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<?php include __DIR__ . '/../inc/footer.php'; ?>
