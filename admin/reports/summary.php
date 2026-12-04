<?php
/**
 * Admin Reports - Summary Reports
 * For manually sending summary report emails to all recipients
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('manage_reports')) {
    header('Location: /403.php');
    exit();
}

$message = '';
$message_type = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'send_summary') {
            if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
                throw new Exception('Invalid security token. Please try again.');
            }
            $start_date = $_POST['start_date'] ?? '';
            $end_date = $_POST['end_date'] ?? '';
            if (!$start_date || !$end_date) {
                throw new Exception('Start date and end date are required.');
            }

            // Validate dates
            $start = DateTime::createFromFormat('Y-m-d', $start_date);
            $end = DateTime::createFromFormat('Y-m-d', $end_date);

            if (!$start || !$end || $start > $end) {
                throw new Exception('Invalid date range.');
            }

            // Explicit selection: only the checked recipients and domains
            $recipient_ids = array_values(array_unique(array_map('intval', (array)($_POST['recipient_ids'] ?? []))));
            $domain_ids = array_values(array_unique(array_map('intval', (array)($_POST['domain_ids'] ?? []))));
            if (!$recipient_ids) {
                throw new Exception('Select at least one recipient.');
            }
            if (!$domain_ids) {
                throw new Exception('Select at least one domain.');
            }

            // Send summary reports to the selected recipients via the backend script
            $result = sendSummaryReportNow($start_date, $end_date, null, $recipient_ids, $domain_ids);

            if ($result['success']) {
                $message = "Summary report run completed for period {$start_date} to {$end_date}. Sent to " . count($recipient_ids) . " selected recipient(s) covering " . count($domain_ids) . " selected domain(s).";
                $message_type = 'success';

                // Log the activity
                $target = count($recipient_ids) === 1
                    ? ($conn->query("SELECT email FROM dmarc_recipients WHERE id = " . $recipient_ids[0])->fetch_assoc()['email'] ?? 'selected recipients')
                    : 'selected recipients (' . count($recipient_ids) . ')';
                logAdminActivity(
                    $_SESSION['admin_id'],
                    'send_summary_report',
                    'system',
                    0,
                    "Sent summary report for period {$start_date} to {$end_date} (" . count($recipient_ids) . " recipient(s), " . count($domain_ids) . " domain(s))",
                    $target
                );
            } else {
                throw new Exception('Summary report run failed. Please check the system logs.');
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $message_type = 'danger';
    }
}

// Get recipient counts for display
$recipients_count = $conn->query("SELECT COUNT(*) as total FROM dmarc_recipients WHERE enabled = 1 AND verified = 1")->fetch_assoc()['total'];

// Recipients and domains for the selection checklists
$form_recipients = $conn->query("SELECT id, email, recipient_name, report_frequency FROM dmarc_recipients WHERE enabled = 1 AND verified = 1 ORDER BY email")->fetch_all(MYSQLI_ASSOC);
$form_domains = $conn->query("SELECT id, fqdn FROM dmarc_domains WHERE active = 1 ORDER BY fqdn")->fetch_all(MYSQLI_ASSOC);

// Get recent summary reports sent
$recent_summaries_query = "
    SELECT 
        aal.created_at,
        aal.target_identifier,
        aal.details
    FROM admin_activity_log aal
    WHERE aal.action = 'send_summary_report'
    ORDER BY aal.created_at DESC
    LIMIT 20
";

$recent_summaries_result = $conn->query($recent_summaries_query);
$recent_summaries = $recent_summaries_result->fetch_all(MYSQLI_ASSOC);

$page_title = 'Summary Reports';
$page_header = 'Summary Reports';
$page_description = 'Send summary report emails to all recipients';
$page_actions = '
    <a href="/reports/" class="btn btn-outline-secondary me-2">
        <i class="bi bi-arrow-left me-2"></i>Back to Reports
    </a>
    <a href="/reports/analytics.php" class="btn btn-info">
        <i class="bi bi-graph-up me-2"></i>Analytics
    </a>
';

include __DIR__ . '/../inc/header.php';
?>

<!-- Alert Messages -->
<?php if ($message): ?>
    <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show alert-auto-dismiss" role="alert">
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<div class="row">
    <!-- Send Summary Form -->
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-envelope me-2"></i>Send Summary Report
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    Runs the summary report generator for the selected period and emails it to the
                    recipients you check below (<?php echo number_format($recipients_count); ?> enabled).
                    Each report covers the domains you check, limited to the domains that recipient
                    is subscribed to. Manage recipients under <a href="/recipients/">Recipients</a>.
                </p>
                <form method="POST" id="summaryForm">
                    <input type="hidden" name="action" value="send_summary">
                    <?php echo csrfTokenField(); ?>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="start_date" class="form-label">Start Date *</label>
                            <input type="date" class="form-control" id="start_date" name="start_date" required>
                        </div>
                        <div class="col-md-6">
                            <label for="end_date" class="form-label">End Date *</label>
                            <input type="date" class="form-control" id="end_date" name="end_date" required>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label">Recipients</label>
                            <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Recipient presets">
                                <button type="button" class="btn btn-outline-secondary" onclick="setRecipients('all')">All</button>
                                <button type="button" class="btn btn-outline-secondary" onclick="setRecipients('daily')">Daily only</button>
                                <button type="button" class="btn btn-outline-secondary" onclick="setRecipients('weekly')">Weekly only</button>
                                <button type="button" class="btn btn-outline-secondary" onclick="setRecipients('none')">None</button>
                            </div>
                            <div class="border rounded p-2" style="max-height: 220px; overflow-y: auto;">
                                <?php foreach ($form_recipients as $r): ?>
                                <div class="form-check">
                                    <input class="form-check-input recipient-check" type="checkbox" name="recipient_ids[]" value="<?php echo intval($r['id']); ?>" id="rec_<?php echo intval($r['id']); ?>" data-frequency="<?php echo htmlspecialchars($r['report_frequency']); ?>" checked>
                                    <label class="form-check-label" for="rec_<?php echo intval($r['id']); ?>">
                                        <?php echo htmlspecialchars(trim($r['recipient_name']) !== '' ? $r['recipient_name'] . ' — ' : ''); ?><?php echo htmlspecialchars($r['email']); ?>
                                        <span class="text-muted small">(<?php echo htmlspecialchars($r['report_frequency']); ?>)</span>
                                    </label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Domains</label>
                            <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Domain presets">
                                <button type="button" class="btn btn-outline-secondary" onclick="setDomains(true)">All</button>
                                <button type="button" class="btn btn-outline-secondary" onclick="setDomains(false)">None</button>
                            </div>
                            <div class="border rounded p-2" style="max-height: 220px; overflow-y: auto;">
                                <?php foreach ($form_domains as $d): ?>
                                <div class="form-check">
                                    <input class="form-check-input domain-check" type="checkbox" name="domain_ids[]" value="<?php echo intval($d['id']); ?>" id="dom_<?php echo intval($d['id']); ?>" checked>
                                    <label class="form-check-label" for="dom_<?php echo intval($d['id']); ?>"><?php echo htmlspecialchars($d['fqdn']); ?></label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="form-text">A recipient only ever receives domains they are subscribed to — the checkmarks narrow that set further for this send.</div>
                        </div>
                    </div>

                    <!-- Quick Date Presets -->
                    <div class="mb-3">
                        <label class="form-label">Quick Date Presets:</label>
                        <div class="btn-group" role="group">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="setDateRange(-1)">Last 1 day</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="setDateRange(-7)">Last 7 days</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="setDateRange(-30)">Last 30 days</button>
                        </div>
                    </div>
                    
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-send me-2"></i>Send Summary Report
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Recent Activity Sidebar -->
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-clock-history me-2"></i>Recent Summary Reports
                </h5>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recent_summaries)): ?>
                    <div class="p-3 text-muted text-center">
                        <i class="bi bi-inbox display-4 d-block mb-2"></i>
                        No summary reports sent yet.
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recent_summaries as $summary): ?>
                            <div class="list-group-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <div class="fw-bold">
                                            <?php echo htmlspecialchars($summary['target_identifier'] ?: 'All recipients'); ?>
                                        </div>
                                        <div class="small mt-1">
                                            <i class="bi bi-calendar3 me-1"></i>
                                            <?php
                                            $details_decoded = json_decode($summary['details'], true);
                                            echo htmlspecialchars(is_array($details_decoded) && isset($details_decoded['message']) ? $details_decoded['message'] : $summary['details']);
                                            ?>
                                        </div>
                                    </div>
                                    <small class="text-muted">
                                        <?php echo date('M j, Y', strtotime($summary['created_at'])); ?>
                                    </small>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
function setRecipients(mode) {
    document.querySelectorAll('.recipient-check').forEach(function (cb) {
        cb.checked = (mode === 'all') || (mode !== 'none' && cb.dataset.frequency === mode);
    });
}

function setDomains(all) {
    document.querySelectorAll('.domain-check').forEach(function (cb) {
        cb.checked = all;
    });
}

function setDateRange(preset) {
    const startDate = document.getElementById('start_date');
    const endDate = document.getElementById('end_date');
    const today = new Date();
    
    const start = new Date(today);
    start.setDate(today.getDate() + preset);
    const end = new Date(today);
    
    startDate.value = start.toISOString().split('T')[0];
    endDate.value = end.toISOString().split('T')[0];
}

// Form validation
document.getElementById('summaryForm').addEventListener('submit', function(e) {
    const startDate = document.getElementById('start_date').value;
    const endDate = document.getElementById('end_date').value;
    
    if (!startDate || !endDate) {
        e.preventDefault();
        alert('Please select both start and end dates.');
        return;
    }
    
    if (new Date(startDate) > new Date(endDate)) {
        e.preventDefault();
        alert('Start date must be before end date.');
        return;
    }

    if (!document.querySelector('.recipient-check:checked')) {
        e.preventDefault();
        alert('Select at least one recipient.');
        return;
    }

    if (!document.querySelector('.domain-check:checked')) {
        e.preventDefault();
        alert('Select at least one domain.');
        return;
    }

    // Show loading state
    const btn = this.querySelector('button[type="submit"]');
    const originalText = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Sending...';
    btn.disabled = true;
    
    // Re-enable button after form submission completes
    setTimeout(() => {
        btn.innerHTML = originalText;
        btn.disabled = false;
    }, 5000);
});
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
