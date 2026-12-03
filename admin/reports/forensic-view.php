<?php
/**
 * Admin Reports - View Individual Forensic Report Details (RFC 6591)
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../../inc/shared_functions.php'; // getGeoIPInfo()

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
        f.id, f.message_id, f.loaded_time, f.arrival_date, f.source_ip,
        f.reported_domain, f.original_mail_from, f.original_rcpt_to, f.subject,
        f.auth_results, f.auth_failure, f.feedback_type, f.user_agent,
        f.delivery_result, f.raw_headers, f.raw_feedback, f.seen,
        dd.fqdn as monitored_domain
    FROM forensic_reports f
    LEFT JOIN dmarc_domains dd ON f.domain_id = dd.id
    WHERE f.id = ?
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
    $mark_seen = $conn->prepare("UPDATE forensic_reports SET seen = 1 WHERE id = ?");
    $mark_seen->bind_param("i", $report_id);
    $mark_seen->execute();
}

// Phase 3.18: prev/next follow the reports list order (loaded_time DESC,
// id DESC tiebreak) - Previous is the row above in the list (newer),
// Next is the row below it (older).
$prev_query = $conn->prepare("SELECT id FROM forensic_reports WHERE (loaded_time > ? OR (loaded_time = ? AND id > ?)) ORDER BY loaded_time ASC, id ASC LIMIT 1");
$prev_query->bind_param("ssi", $report['loaded_time'], $report['loaded_time'], $report_id);
$prev_query->execute();
$prev_id = $prev_query->get_result()->fetch_assoc()['id'] ?? null;

$next_query = $conn->prepare("SELECT id FROM forensic_reports WHERE (loaded_time < ? OR (loaded_time = ? AND id < ?)) ORDER BY loaded_time DESC, id DESC LIMIT 1");
$next_query->bind_param("ssi", $report['loaded_time'], $report['loaded_time'], $report_id);
$next_query->execute();
$next_id = $next_query->get_result()->fetch_assoc()['id'] ?? null;

// GeoIP for the source IP
$geo = null;
if (!empty($report['source_ip'])) {
    $geo = getGeoIPInfo($report['source_ip']);
}

$page_title = 'Forensic Report Details';
$page_header = 'Forensic Report — ' . htmlspecialchars($report['monitored_domain'] ?? $report['reported_domain'] ?? 'Unknown domain');
$page_description = 'DMARC failure report (RFC 6591)';
$page_actions = '
    <div class="btn-group" role="group" aria-label="Report navigation">
        ' . ($prev_id
            ? '<a href="/reports/forensic-view.php?report_id=' . intval($prev_id) . '" class="btn btn-outline-secondary"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true"><i class="bi bi-chevron-left me-1"></i>Previous Report</a>') . '
        <a href="/reports/forensic.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-2"></i>Back to Forensic Reports</a>
        ' . ($next_id
            ? '<a href="/reports/forensic-view.php?report_id=' . intval($next_id) . '" class="btn btn-outline-secondary">Next Report<i class="bi bi-chevron-right ms-1"></i></a>'
            : '<a class="btn btn-outline-secondary disabled" aria-disabled="true">Next Report<i class="bi bi-chevron-right ms-1"></i></a>') . '
    </div>
';

include __DIR__ . '/../inc/header.php';
?>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0"><i class="bi bi-info-circle me-2"></i>Report Details</h5>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-0">
                    <tr>
                        <th style="width: 42%;">Reported Domain:</th>
                        <td>
                            <?php echo htmlspecialchars($report['monitored_domain'] ?? $report['reported_domain'] ?? '—'); ?>
                            <?php if (empty($report['monitored_domain']) && !empty($report['reported_domain'])): ?>
                                <span class="badge bg-warning text-dark">unmonitored</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Source IP:</th>
                        <td>
                            <?php echo htmlspecialchars($report['source_ip'] ?? '—'); ?>
                            <?php if ($geo && ($geo['success'] ?? false)): ?>
                                <div class="small text-muted">
                                    <?php echo htmlspecialchars($geo['city'] ?? ''); ?>,
                                    <?php echo htmlspecialchars($geo['region'] ?? ''); ?>,
                                    <?php echo htmlspecialchars($geo['country'] ?? ''); ?>
                                    (<?php echo htmlspecialchars($geo['country_code'] ?? ''); ?>)
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Feedback Type:</th>
                        <td><?php echo htmlspecialchars($report['feedback_type'] ?? '—'); ?></td>
                    </tr>
                    <tr>
                        <th>Auth Failure:</th>
                        <td>
                            <?php if (!empty($report['auth_failure'])): ?>
                                <span class="badge bg-danger"><?php echo htmlspecialchars($report['auth_failure']); ?></span>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Delivery Result:</th>
                        <td><?php echo htmlspecialchars($report['delivery_result'] ?? '—'); ?></td>
                    </tr>
                </table>
            </div>
            <div class="col-md-6">
                <table class="table table-sm table-borderless mb-0">
                    <tr>
                        <th style="width: 42%;">Original Mail From:</th>
                        <td><?php echo htmlspecialchars($report['original_mail_from'] ?? '—'); ?></td>
                    </tr>
                    <tr>
                        <th>Original Rcpt To:</th>
                        <td><?php echo htmlspecialchars($report['original_rcpt_to'] ?? '—'); ?></td>
                    </tr>
                    <tr>
                        <th>Original Subject:</th>
                        <td><?php echo htmlspecialchars($report['subject'] ?? '—'); ?></td>
                    </tr>
                    <tr>
                        <th>Arrival Date:</th>
                        <td><?php echo $report['arrival_date'] ? htmlspecialchars(formatAdminDate($report['arrival_date'])) : '—'; ?></td>
                    </tr>
                    <tr>
                        <th>Loaded:</th>
                        <td><?php echo htmlspecialchars(formatAdminDate($report['loaded_time'])); ?></td>
                    </tr>
                    <tr>
                        <th>Reporting User-Agent:</th>
                        <td><?php echo htmlspecialchars($report['user_agent'] ?? '—'); ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($report['auth_results'])): ?>
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="bi bi-key me-2"></i>Authentication Results (as reported)</h5>
        </div>
        <div class="card-body">
            <code><?php echo htmlspecialchars($report['auth_results']); ?></code>
        </div>
    </div>
<?php endif; ?>

<?php if (!empty($report['raw_headers'])): ?>
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="bi bi-envelope-paper me-2"></i>Original Message Headers</h5>
        </div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap; word-break: break-word;"><?php echo htmlspecialchars($report['raw_headers']); ?></pre>
        </div>
    </div>
<?php endif; ?>

<?php if (!empty($report['raw_feedback'])): ?>
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="bi bi-file-earmark-code me-2"></i>Raw Feedback Report</h5>
        </div>
        <div class="card-body">
            <pre class="mb-0" style="white-space: pre-wrap; word-break: break-word;"><?php echo htmlspecialchars($report['raw_feedback']); ?></pre>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/../inc/footer.php'; ?>
