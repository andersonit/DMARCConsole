<?php
/**
 * Admin Dashboard
 */

require_once __DIR__ . '/inc/bootstrap.php';

// Require admin login
requireAdminLogin();

// Page configuration
$page_title = 'Dashboard';
$page_header = 'Admin Dashboard';
$page_description = 'Overview of your DMARC reports and system status';
$breadcrumb = [
    ['title' => 'Dashboard']
];

// Get dashboard statistics
$stats = getSystemStats();
$recentActivity = getRecentAdminActivity(5);
$recentReports = getRecentReports(8);

// Get current admin info
$admin = getCurrentAdmin();

?>
<?php include __DIR__ . '/inc/header.php'; ?>

<!-- Stats Cards -->
<div class="row g-4 mb-4">
    <div class="col-xl-3 col-md-6">
        <div class="card stats-card border-0 bg-primary text-white">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-white bg-opacity-25 me-3">
                        <i class="bi bi-people"></i>
                    </div>
                    <div>
                        <div class="fs-2 fw-bold"><?php echo formatNumber($stats['total_domains']); ?></div>
                        <div class="opacity-75">Total Domains</div>
                    </div>
                </div>
                <div class="mt-3">
                    <small class="opacity-75">
                        <i class="bi bi-check-circle me-1"></i>
                        <?php echo formatNumber($stats['active_domains']); ?> active
                    </small>
                </div>
            </div>
        </div>
    </div>
    
    <div class="col-xl-3 col-md-6">
        <div class="card stats-card border-0 bg-success text-white">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-white bg-opacity-25 me-3">
                        <i class="bi bi-globe"></i>
                    </div>
                    <div>
                        <div class="fs-2 fw-bold"><?php echo formatNumber($stats['active_domains']); ?></div>
                        <div class="opacity-75">Protected Domains</div>
                    </div>
                </div>
                <div class="mt-3">
                    <small class="opacity-75">
                        <i class="bi bi-shield-check me-1"></i>
                        Under monitoring
                    </small>
                </div>
            </div>
        </div>
    </div>
    
    <div class="col-xl-3 col-md-6">
        <div class="card stats-card border-0 bg-info text-white">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-white bg-opacity-25 me-3">
                        <i class="bi bi-envelope"></i>
                    </div>
                    <div>
                        <div class="fs-2 fw-bold"><?php echo formatNumber($stats['total_recipients']); ?></div>
                        <div class="opacity-75">Recipients</div>
                    </div>
                </div>
                <div class="mt-3">
                    <small class="opacity-75">
                        <i class="bi bi-bell me-1"></i>
                        Receiving alerts
                    </small>
                </div>
            </div>
        </div>
    </div>
    
    <div class="col-xl-3 col-md-6">
        <div class="card stats-card border-0 bg-warning text-white">
            <div class="card-body">
                <div class="d-flex align-items-center">
                    <div class="stats-icon bg-white bg-opacity-25 me-3">
                        <i class="bi bi-file-text"></i>
                    </div>
                    <div>
                        <div class="fs-2 fw-bold"><?php echo formatNumber($stats['reports_30days']); ?></div>
                        <div class="opacity-75">Reports (30d)</div>
                    </div>
                </div>
                <div class="mt-3">
                    <small class="opacity-75">
                        <i class="bi bi-graph-up me-1"></i>
                        DMARC reports processed
                    </small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Main Content Row -->
<div class="row g-4">
    <!-- Recent Reports -->
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">
                    <i class="bi bi-envelope-open me-2"></i>
                    Recent Reports
                </h5>
                <a href="/reports/" class="btn btn-sm btn-outline-light">
                    View All
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentReports)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-inbox fs-1 mb-3 d-block opacity-50"></i>
                        <p>No reports received yet</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($recentReports as $report): ?>
                        <a href="/reports/view.php?report_id=<?php echo intval($report['id']); ?>" class="text-decoration-none text-body d-block activity-item">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong><?php echo htmlspecialchars($report['domain']); ?></strong>
                                    <?php if (!$report['seen']): ?>
                                        <span class="badge bg-info ms-1">New</span>
                                    <?php endif; ?>
                                    <div>
                                        <small class="text-muted">
                                            <?php echo htmlspecialchars($report['org']); ?> &middot;
                                            <?php echo date('M j', strtotime($report['begin_time'])); ?> &ndash; <?php echo date('M j', strtotime($report['end_time'])); ?> &middot;
                                            <?php echo formatNumber($report['total_messages']); ?> messages
                                        </small>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <?php if (intval($report['failures']) > 0): ?>
                                        <span class="badge bg-danger"><?php echo formatNumber($report['failures']); ?> failing</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">All passing</span>
                                    <?php endif; ?>
                                    <div>
                                        <small class="text-muted"><?php echo formatAdminDate($report['loaded_time'], 'M j, g:i A'); ?></small>
                                    </div>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Quick Actions, Recent Activity & System Info -->
    <div class="col-lg-4">
        <!-- Quick Actions -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-lightning me-2"></i>
                    Quick Actions
                </h5>
            </div>
            <div class="card-body">
                <div class="d-grid gap-2">
                    <?php if (hasAdminPermission('create_domains')): ?>
                        <a href="/domains/create.php" class="btn btn-primary btn-sm">
                            <i class="bi bi-globe me-2"></i>Add Domain
                        </a>
                    <?php endif; ?>

                    <?php if (hasAdminPermission('view_reports')): ?>
                        <a href="/reports/" class="btn btn-info btn-sm">
                            <i class="bi bi-graph-up me-2"></i>View Reports
                        </a>
                    <?php endif; ?>

                    <?php if (hasAdminPermission('manage_settings')): ?>
                        <a href="/settings/" class="btn btn-secondary btn-sm">
                            <i class="bi bi-gear me-2"></i>System Settings
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Recent Admin Activity (compact) -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">
                    <i class="bi bi-activity me-2"></i>
                    Admin Activity
                </h5>
                <a href="/settings/activity.php" class="btn btn-sm btn-outline-light">
                    View All
                </a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentActivity)): ?>
                    <div class="text-center py-4 text-muted">
                        <p class="mb-0">No recent activity</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($recentActivity as $activity): ?>
                        <?php
                            // Details are stored as JSON ({"message": "..."}); show the message, never the raw JSON.
                            $activityMessage = trim((string)($activity['description'] ?? ''));
                            if (!empty($activity['details'])) {
                                $decoded = json_decode($activity['details'], true);
                                if (is_array($decoded) && !empty($decoded['message'])) {
                                    $activityMessage = $decoded['message'];
                                } elseif ($activityMessage === '') {
                                    $activityMessage = $activity['details'];
                                }
                            }
                            if ($activityMessage === '') {
                                $activityMessage = ucfirst(str_replace('_', ' ', $activity['action_type']));
                            }
                        ?>
                        <div class="activity-item d-flex align-items-start">
                            <div class="activity-icon bg-<?php
                                echo match($activity['action_type']) {
                                    'create' => 'success',
                                    'update' => 'info',
                                    'delete' => 'danger',
                                    'login' => 'primary',
                                    'logout' => 'secondary',
                                    default => 'secondary'
                                };
                            ?>">
                                <i class="bi bi-<?php
                                    echo match($activity['action_type']) {
                                        'create' => 'plus-circle',
                                        'update' => 'pencil-square',
                                        'delete' => 'trash',
                                        'login' => 'box-arrow-in-right',
                                        'logout' => 'box-arrow-right',
                                        default => 'activity'
                                    };
                                ?>"></i>
                            </div>
                            <div class="flex-grow-1">
                                <div>
                                    <strong><?php echo htmlspecialchars($activity['first_name'] . ' ' . $activity['last_name']); ?></strong>
                                </div>
                                <div class="text-muted small"><?php echo htmlspecialchars($activityMessage); ?></div>
                                <small class="text-muted"><?php echo formatAdminDate($activity['created_at'], 'M j, g:i A'); ?></small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>


    </div>
</div>

<!-- Additional Stats -->
<div class="row g-4 mt-2">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-bar-chart me-2"></i>
                    System Health Status
                </h5>
            </div>
            <div class="card-body">
                <div class="row g-4">
                    <div class="col-4 text-center">
                        <div class="mb-2">
                            <i class="bi bi-server fs-1 text-success"></i>
                        </div>
                        <h6>Database</h6>
                        <span class="badge bg-success">
                            <?php
                            // Simple database connection test
                            echo $conn->ping() ? 'Connected' : 'Disconnected';
                            ?>
                        </span>
                    </div>
                    
                    <div class="col-4 text-center">
                        <div class="mb-2">
                            <i class="bi bi-envelope fs-1 text-<?php echo function_exists('mail') ? 'success' : 'warning'; ?>"></i>
                        </div>
                        <h6>Email System</h6>
                        <span class="badge bg-<?php echo function_exists('mail') ? 'success' : 'warning'; ?>">
                            <?php echo function_exists('mail') ? 'Available' : 'Limited'; ?>
                        </span>
                    </div>
                    
                    <div class="col-4 text-center">
                        <div class="mb-2">
                            <i class="bi bi-folder fs-1 text-<?php echo is_writable(dirname($_SERVER['DOCUMENT_ROOT']) . '/logs') ? 'success' : 'danger'; ?>"></i>
                        </div>
                        <h6>Log Directory</h6>
                        <span class="badge bg-<?php echo is_writable(dirname($_SERVER['DOCUMENT_ROOT']) . '/logs') ? 'success' : 'danger'; ?>">
                            <?php echo is_writable(dirname($_SERVER['DOCUMENT_ROOT']) . '/logs') ? 'Writable' : 'Read-only'; ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <!-- System Information -->
        <div class="card border-0 shadow-sm">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-info-circle me-2"></i>
                    System Information
                </h5>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-12">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">PHP Version:</span>
                            <span class="fw-medium"><?php echo PHP_VERSION; ?></span>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">MySQL Version:</span>
                            <span class="fw-medium">
                                <?php
                                $version = $conn->server_info ?? 'Unknown';
                                echo htmlspecialchars($version);
                                ?>
                            </span>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Server Time:</span>
                            <span class="fw-medium"><?php echo date('M j, Y g:i A'); ?></span>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Memory Usage:</span>
                            <span class="fw-medium">
                                <?php echo formatBytes(memory_get_usage(true)); ?>
                            </span>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Admin Role:</span>
                            <span class="badge bg-primary"><?php echo ucfirst($admin['role']); ?></span>
                        </div>
                    </div>
                </div>

                <hr class="my-3">

                <div class="text-center">
                    <small class="text-muted">
                        <i class="bi bi-clock me-1"></i>
                        Last login: <?php echo formatAdminDate($admin['last_login']); ?>
                    </small>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$page_js = "
// Auto-refresh dashboard every 5 minutes
setTimeout(function() {
    if (document.visibilityState === 'visible') {
        location.reload();
    }
}, 300000);

// Real-time clock
function updateClock() {
    const now = new Date();
    const timeString = now.toLocaleString();
    // You could update a clock element here if you add one
}

setInterval(updateClock, 1000);
";
?>

<?php include __DIR__ . '/inc/footer.php'; ?>
