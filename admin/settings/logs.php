<?php
require_once '../inc/bootstrap.php';
requireAdminAuth();

// Phase 3.6: raw server log files are system-tier — restricted to
// super_admin ('manage_settings' is held only by super_admin under the
// unified role map in admin_auth.php). Previously login-only
// (Phase 3.4 audit, Finding 5).
if (!hasAdminPermission('manage_settings')) {
    header('Location: /403.php');
    exit();
}

$page_title = 'Raw Logs';
$page_header = 'Raw Log Files';
$page_description = 'View raw system log files';

// Security check - only allow specific log files
$allowed_logs = [
    'fetch_reports.log' => 'Fetch Reports',
    'cleanup_reports.log' => 'Cleanup Reports',
    'summary_reports.log' => 'Summary Reports',
    'geoip.log' => 'GeoIP Updates'
];

$logs_dir = __DIR__ . '/../../logs/';
$selected_log = $_GET['log'] ?? '';
$lines = (int)($_GET['lines'] ?? 100);
$search = $_GET['search'] ?? '';

// Validate selected log
if ($selected_log && !array_key_exists($selected_log, $allowed_logs)) {
    $selected_log = '';
}

// All four system logs are always listed; a missing file simply has
// no entries yet (e.g. GeoIP before its first run).
$available_logs = [];
foreach ($allowed_logs as $filename => $title) {
    $filepath = $logs_dir . $filename;
    $exists = file_exists($filepath);
    $available_logs[$filename] = [
        'title' => $title,
        'exists' => $exists,
        'size' => $exists ? filesize($filepath) : 0,
        'modified' => $exists ? filemtime($filepath) : null
    ];
}

// Read log content if a log is selected
$log_content = '';
$total_lines = 0;
if ($selected_log && isset($available_logs[$selected_log]) && $available_logs[$selected_log]['exists']) {
    $filepath = $logs_dir . $selected_log;
    
    if (file_exists($filepath) && is_readable($filepath)) {
        $content = file_get_contents($filepath);
        $total_lines = substr_count($content, "\n");
        
        // Get last N lines
        $all_lines = explode("\n", $content);
        $display_lines = array_slice($all_lines, -$lines);
        
        // Filter by search term if provided
        if ($search) {
            $display_lines = array_filter($display_lines, function($line) use ($search) {
                return stripos($line, $search) !== false;
            });
        }
        
        $log_content = implode("\n", $display_lines);
    }
}

include '../inc/header.php';
?>

<div class="row mb-4">
    <div class="col-md-12">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Log File Selection</h5>
            </div>
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-4">
                        <label for="log" class="form-label">Select Log File</label>
                        <select name="log" id="log" class="form-select" onchange="this.form.submit()">
                            <option value="">Choose a log file...</option>
                            <?php foreach ($available_logs as $filename => $info): ?>
                                <option value="<?php echo htmlspecialchars($filename); ?>" 
                                        <?php echo $selected_log === $filename ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($info['title']); ?>
                                    (<?php echo $info['exists'] ? formatBytes($info['size']) : 'no entries yet'; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <?php if ($selected_log): ?>
                        <div class="col-md-3">
                            <label for="lines" class="form-label">Number of Lines</label>
                            <select name="lines" id="lines" class="form-select">
                                <option value="50" <?php echo $lines == 50 ? 'selected' : ''; ?>>Last 50 lines</option>
                                <option value="100" <?php echo $lines == 100 ? 'selected' : ''; ?>>Last 100 lines</option>
                                <option value="200" <?php echo $lines == 200 ? 'selected' : ''; ?>>Last 200 lines</option>
                                <option value="500" <?php echo $lines == 500 ? 'selected' : ''; ?>>Last 500 lines</option>
                                <option value="1000" <?php echo $lines == 1000 ? 'selected' : ''; ?>>Last 1000 lines</option>
                            </select>
                        </div>
                        
                        <div class="col-md-3">
                            <label for="search" class="form-label">Search Filter</label>
                            <input type="text" name="search" id="search" class="form-control" 
                                   placeholder="Filter log entries..." 
                                   value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        
                        <div class="col-md-2">
                            <label class="form-label">&nbsp;</label>
                            <div>
                                <button type="submit" class="btn btn-primary">Update</button>
                            </div>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
</div>

<?php if (!$selected_log): ?>
    <div class="row">
        <div class="col-md-12">
            <div class="card">
                <div class="card-body">
                    <div class="row">
                            <?php foreach ($available_logs as $filename => $info): ?>
                                <div class="col-md-6 col-lg-4 mb-3">
                                    <div class="card h-100">
                                        <div class="card-body">
                                            <h6 class="card-title">
                                                <i class="bi bi-file-earmark-text me-2"></i>
                                                <?php echo htmlspecialchars($info['title']); ?>
                                            </h6>
                                            <?php if ($info['exists']): ?>
                                            <p class="card-text">
                                                <small class="text-muted">
                                                    <strong>Size:</strong> <?php echo formatBytes($info['size']); ?><br>
                                                    <strong>Modified:</strong> <?php echo date('M j, Y g:i A', $info['modified']); ?>
                                                </small>
                                            </p>
                                            <a href="?log=<?php echo urlencode($filename); ?>" class="btn btn-primary btn-sm">
                                                View Log
                                            </a>
                                            <?php else: ?>
                                            <p class="card-text"><small class="text-muted">No entries yet.</small></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="row">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <div>
                        <h5 class="card-title mb-0">
                            <?php echo htmlspecialchars($available_logs[$selected_log]['title']); ?>
                        </h5>
                        <small class="text-white-50">
                            <?php if ($available_logs[$selected_log]['exists']): ?>
                            Total lines: <?php echo number_format($total_lines); ?> |
                            File size: <?php echo formatBytes($available_logs[$selected_log]['size']); ?> |
                            Last modified: <?php echo date('M j, Y g:i A', $available_logs[$selected_log]['modified']); ?>
                            <?php else: ?>No entries yet.<?php endif; ?>
                        </small>
                    </div>
                    <div class="d-flex gap-2">
                        <button id="refreshBtn" class="btn btn-outline-light btn-sm">
                            <i class="bi bi-arrow-clockwise"></i> Refresh
                        </button>
                        <button id="downloadBtn" class="btn btn-outline-light btn-sm">
                            <i class="bi bi-download"></i> Download
                        </button>
                    </div>
                </div>
                
                <div class="card-body p-0">
                    <?php if (empty($log_content)): ?>
                        <div class="text-center p-4">
                            <i class="bi bi-file-earmark fs-1 text-muted"></i>
                            <p class="text-muted mt-2">
                                <?php if (!$available_logs[$selected_log]['exists']): ?>
                                    No entries yet.
                                <?php elseif ($search): ?>
                                    No log entries found matching "<?php echo htmlspecialchars($search); ?>".
                                <?php else: ?>
                                    Log file is empty or could not be read.
                                <?php endif; ?>
                            </p>
                        </div>
                    <?php else: ?>
                        <div class="log-viewer">
                            <pre class="mb-0 p-3" style="font-size: 0.85rem; line-height: 1.4; max-height: 600px; overflow-y: auto; background-color: #f8f9fa;"><?php echo htmlspecialchars($log_content); ?></pre>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Auto-refresh functionality
    const refreshBtn = document.getElementById('refreshBtn');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', function() {
            window.location.reload();
        });
        
        // Auto-refresh every 30 seconds when viewing a log
        setInterval(function() {
            if (document.getElementById('autoRefresh') && document.getElementById('autoRefresh').checked) {
                window.location.reload();
            }
        }, 30000);
    }
    
    // Download functionality
    const downloadBtn = document.getElementById('downloadBtn');
    if (downloadBtn) {
        downloadBtn.addEventListener('click', function() {
            const log = new URLSearchParams(window.location.search).get('log');
            if (log) {
                window.location.href = 'download_log.php?log=' + encodeURIComponent(log);
            }
        });
    }
});
</script>

<style>
.log-viewer pre {
    white-space: pre-wrap;
    word-wrap: break-word;
    font-family: 'Courier New', Courier, monospace;
}

.log-viewer pre::-webkit-scrollbar {
    width: 8px;
}

.log-viewer pre::-webkit-scrollbar-track {
    background: #f1f1f1;
    border-radius: 4px;
}

.log-viewer pre::-webkit-scrollbar-thumb {
    background: #888;
    border-radius: 4px;
}

.log-viewer pre::-webkit-scrollbar-thumb:hover {
    background: #555;
}
</style>

<?php include '../inc/footer.php'; ?>
